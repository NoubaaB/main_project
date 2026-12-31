<template>
  <v-card class="view-prod-card" elevation="0">
    <!-- Futuristic Command-Center Hero -->
    <div class="vp-hero">
      <div class="vp-hero-glow"></div>
      <div class="vp-hero-inner">
        <div class="d-flex align-center ga-4 flex-wrap">
          <div class="vp-hero-icon">
            <v-icon size="28" color="white">mdi-factory</v-icon>
          </div>
          <div>
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="vp-hero-title">{{ $t('view_production') }} #{{ production?.id || $route.params.id }}</span>
              <v-chip v-if="productionCategoryName" size="x-small" color="white" variant="tonal" class="font-weight-bold">
                {{ productionCategoryName }}
              </v-chip>
              <v-chip v-if="production?.production_type" size="x-small" color="white" variant="outlined" class="font-weight-bold">
                {{ $t(production.production_type) }}
              </v-chip>
              <v-chip
                v-if="linkedChargeId"
                size="x-small"
                color="#42A5F5"
                variant="elevated"
                prepend-icon="mdi-receipt-text-outline"
                class="font-weight-bold text-white cursor-pointer"
                @click="$router.push({ name: 'view_charge', params: { id: linkedChargeId } })"
              >
                {{ $t('charge') }} #{{ linkedChargeId }}
              </v-chip>
              <button
                v-if="hasDetailPackages"
                type="button"
                class="vp-hero-pkg-pill fnm-currency-num"
                :title="$t('detail_package_section_title')"
                @click="scrollToPackagingSection"
              >
                <v-icon size="14" color="white">mdi-package-variant-closed</v-icon>
                <span>{{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}</span>
                <template v-if="viewTotalPackagingCost > 0">
                  <span class="vp-hero-pkg-pill__sep">&middot;</span>
                  <span>{{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}</span>
                </template>
              </button>
              <v-chip
                v-if="priceMismatchCount > 0"
                size="x-small"
                color="#F59E0B"
                variant="elevated"
                prepend-icon="mdi-tag-alert-outline"
                class="font-weight-bold text-white cursor-pointer"
                @click="scrollToDetailsTable"
              >
                {{ $t('pkg_price_mismatch_count_badge', { count: priceMismatchCount }) }}
              </v-chip>
            </div>
            <div class="text-white text-caption mt-1 d-flex align-center ga-3 flex-wrap" style="opacity: .82">
              <span v-if="production"><v-icon size="13" class="mr-1">mdi-calendar</v-icon>{{ main.formateDate(production.date) }}</span>
              <span v-if="supplierNames.length"><v-icon size="13" class="mr-1">mdi-truck-delivery</v-icon>{{ supplierNames.join(', ') }}</span>
              <span v-if="clientNames.length"><v-icon size="13" class="mr-1">mdi-account-group</v-icon>{{ clientNames.join(', ') }}</span>
            </div>
          </div>
        </div>

        <!-- Hero Toolbar Icon Actions -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn icon variant="tonal" color="white" size="small" @click="$router.push({ name: 'production_list' })">
            <v-icon size="18">mdi-arrow-left</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('back') }}</v-tooltip>
          </v-btn>

          <v-btn
            v-if="production && canEdit"
            icon
            variant="tonal"
            color="white"
            size="small"
            @click="$router.push({ name: 'edit_production', params: { id: production.id } })"
          >
            <v-icon size="18">mdi-pencil-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('edit') }}</v-tooltip>
          </v-btn>

          <v-btn
            v-if="production && canDelete"
            icon
            variant="tonal"
            color="white"
            size="small"
            @click="deleteDialog = true"
          >
            <v-icon size="18">mdi-delete-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('delete') }}</v-tooltip>
          </v-btn>

          <v-btn
            v-if="canViewQc && qualityControls.length"
            icon
            variant="tonal"
            color="white"
            size="small"
            @click="printAllQc"
          >
            <v-icon size="18">mdi-printer</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('qc_print_all_certificates') }}</v-tooltip>
          </v-btn>

          <v-btn v-if="production" icon variant="tonal" color="white" size="small" @click="issueDialog = true">
            <v-icon size="18">mdi-flag-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('record_issues') }}</v-tooltip>
          </v-btn>

          <v-btn v-if="production" icon variant="tonal" color="white" size="small" @click="auditDialog = true">
            <v-icon size="18">mdi-history</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('audit_log') }}</v-tooltip>
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Dialogs -->
    <AuditLogDialog v-model="auditDialog" auditable-type="Production" :auditable-id="Number($route.params.id)" module-color="#00897B" />
    <RecordIssueDialog v-model="issueDialog" record-type="Production" :record-id="Number($route.params.id)" module-color="#00897B" />

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl pa-2">
        <v-card-title class="d-flex align-center ga-2 text-error font-weight-bold">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          {{ $t('delete') }} #{{ production?.id }}
        </v-card-title>
        <v-card-text class="text-body-2">{{ $t('delete_confirm') }}</v-card-text>
        <v-card-actions class="justify-end ga-2 px-4 pb-3">
          <v-btn variant="text" color="red-lighten-1" :disabled="deleting" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn variant="elevated" color="error" :loading="deleting" @click="confirmDelete">{{ $t('confirm') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Zero-CLS Mirrored Skeleton -->
    <v-card-text v-if="loading" class="pa-4 pa-md-6">
      <!-- KPI Telemetry Cards Skeleton (4 cards matching md="3") -->
      <v-row dense>
        <v-col cols="12" sm="6" md="3" v-for="k in 4" :key="'vp-skel-' + k">
          <div class="vp-kpi-card d-flex flex-column align-center">
            <div class="skel-bone mb-2" style="width: 34px; height: 34px; border-radius: 10px;"></div>
            <div class="skel-bone" style="width: 60%; height: 11px; margin-top: 2px;"></div>
            <div class="skel-bone" style="width: 75%; height: 18px; margin-top: 6px;"></div>
          </div>
        </v-col>
      </v-row>

      <!-- Logistics Context & Tracking Numbers Skeleton (2-col md="6") -->
      <v-row dense class="mt-4">
        <v-col cols="12" md="6">
          <div class="vp-glass-panel pa-4 h-100">
            <div class="d-flex align-center ga-2 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 148px; height: 12px;"></div>
            </div>
            <v-row dense>
              <v-col cols="6" sm="4" v-for="m in 5" :key="'vp-log-skel-' + m">
                <div class="d-flex flex-column ga-2 py-1">
                  <div class="skel-bone" style="width: 58%; height: 10px;"></div>
                  <div class="skel-bone" style="width: 82%; height: 14px;"></div>
                </div>
              </v-col>
            </v-row>
          </div>
        </v-col>

        <v-col cols="12" md="6">
          <div class="vp-glass-panel pa-4 h-100">
            <div class="d-flex align-center ga-2 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 172px; height: 12px;"></div>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <div class="skel-bone skel-pill" style="width: 96px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 108px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 88px; height: 26px;"></div>
            </div>
            <div class="d-flex align-center ga-2 mt-4 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 154px; height: 12px;"></div>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <div class="skel-bone skel-pill" style="width: 94px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 104px; height: 26px;"></div>
            </div>
          </div>
        </v-col>
      </v-row>

      <!-- Warehouse Flow Summary Bar Skeleton -->
      <div class="vp-glass-panel pa-4 mt-4">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-2">
            <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
            <div class="skel-bone" style="width: 98px; height: 12px;"></div>
          </div>
          <div class="d-flex align-center flex-wrap ga-2">
            <div class="skel-bone skel-pill" style="width: 112px; height: 26px;"></div>
            <div class="skel-bone skel-pill" style="width: 136px; height: 26px;"></div>
            <div class="skel-bone skel-pill" style="width: 120px; height: 26px;"></div>
          </div>
        </div>
      </div>

      <!-- Detail Breakdown Table Skeleton -->
      <div class="mt-5">
        <div class="mb-3 d-flex align-center ga-2">
          <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 5px;"></div>
          <div class="skel-bone" style="width: 78px; height: 16px;"></div>
          <div class="skel-bone skel-pill" style="width: 28px; height: 20px;"></div>
        </div>
        <div class="vp-glass-panel rounded-xl overflow-hidden">
          <div class="overflow-x-auto">
            <table class="vp-skel-table">
              <thead>
                <tr>
                  <th class="text-start"><div class="skel-bone" style="width: 90px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 68px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 56px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 64px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 72px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 74px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 68px; height: 11px;"></div></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in 4" :key="'vp-tbl-skel-' + r">
                  <td class="text-start"><div class="skel-bone" style="width: 140px; height: 13px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill" style="width: 74px; height: 20px;"></div></td>
                  <td class="text-end"><div class="skel-bone" style="width: 66px; height: 13px;"></div></td>
                  <td class="text-end"><div class="skel-bone" style="width: 54px; height: 13px;"></div></td>
                  <td class="text-end"><div class="skel-bone" style="width: 82px; height: 13px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill" style="width: 78px; height: 20px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill" style="width: 68px; height: 20px;"></div></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>

      <!-- Analytics & Statistics 4-Panel Skeleton -->
      <div class="mt-5">
        <div class="mb-3 d-flex align-center ga-2">
          <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 5px;"></div>
          <div class="skel-bone" style="width: 176px; height: 16px;"></div>
        </div>
        <v-row dense>
          <!-- Col 1: Weight & Price by Detail Category -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel h-100">
              <div class="vp-stat-panel-header ga-2">
                <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 128px; height: 12px;"></div>
              </div>
              <div v-for="c in 2" :key="'vp-cat-skel-' + c" class="vp-stat-item mb-2">
                <div class="d-flex align-center justify-space-between mb-2">
                  <div class="skel-bone skel-pill" style="width: 96px; height: 20px;"></div>
                  <div class="skel-bone skel-pill" style="width: 44px; height: 20px;"></div>
                </div>
                <div class="skel-bone skel-pill d-block mb-2" style="width: 100%; height: 5px;"></div>
                <div class="d-flex flex-column ga-1">
                  <div class="skel-bone" style="width: 78%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 70%; height: 11px;"></div>
                  <div class="skel-bone" style="width: 64%; height: 11px;"></div>
                </div>
              </div>
            </div>
          </v-col>

          <!-- Col 2: Production Balance -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel h-100">
              <div class="vp-stat-panel-header ga-2">
                <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 132px; height: 12px;"></div>
              </div>
              <div v-for="b in 3" :key="'vp-bal-skel-' + b" class="vp-stat-item mb-2">
                <div class="d-flex align-center justify-space-between ga-2 mb-2">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone skel-circle" style="width: 16px; height: 16px;"></div>
                    <div class="skel-bone" style="width: 88px; height: 11px;"></div>
                  </div>
                  <div class="skel-bone" style="width: 58px; height: 12px;"></div>
                </div>
                <div class="skel-bone skel-pill d-block" style="width: 100%; height: 4px;"></div>
              </div>
              <v-divider class="my-2"></v-divider>
              <div class="vp-stat-item mb-2">
                <div class="d-flex align-center justify-space-between ga-2">
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone skel-circle" style="width: 18px; height: 18px;"></div>
                    <div class="skel-bone" style="width: 68px; height: 11px;"></div>
                  </div>
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone" style="width: 60px; height: 15px;"></div>
                    <div class="skel-bone skel-pill" style="width: 52px; height: 20px;"></div>
                  </div>
                </div>
              </div>
              <v-divider class="my-2"></v-divider>
              <div class="d-flex flex-column ga-2">
                <div class="skel-bone" style="width: 80%; height: 11px;"></div>
                <div class="skel-bone" style="width: 72%; height: 11px;"></div>
                <div class="skel-bone" style="width: 66%; height: 11px;"></div>
              </div>
            </div>
          </v-col>

          <!-- Col 3: Packaging Consumption -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel h-100 d-flex flex-column">
              <div class="vp-stat-panel-header justify-space-between mb-2">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px;"></div>
                  <div class="skel-bone" style="width: 118px; height: 12px;"></div>
                </div>
                <div class="skel-bone skel-pill" style="width: 64px; height: 20px;"></div>
              </div>
              <div class="d-flex flex-column ga-2 flex-grow-1">
                <div
                  v-for="sp in 4"
                  :key="'vp-sp-skel-' + sp"
                  class="vp-stat-item px-2 py-2 rounded d-flex align-center justify-space-between ga-2"
                >
                  <div class="skel-bone" style="width: 46%; height: 11px;"></div>
                  <div class="d-flex align-center ga-2">
                    <div class="skel-bone" style="width: 34px; height: 11px;"></div>
                    <div class="skel-bone" style="width: 52px; height: 11px;"></div>
                  </div>
                </div>
              </div>
            </div>
          </v-col>

          <!-- Col 4: Weight Distribution Donut Chart (240px) -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel h-100 d-flex flex-column">
              <div class="vp-stat-panel-header ga-2">
                <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px;"></div>
                <div class="skel-bone" style="width: 132px; height: 12px;"></div>
              </div>
              <div class="d-flex flex-column align-center justify-center flex-grow-1 ga-4" style="min-height: 240px;">
                <div class="skel-bone skel-circle vp-donut-skel"></div>
                <div class="d-flex align-center justify-center flex-wrap ga-3">
                  <div v-for="lgItem in 3" :key="'vp-dl-' + lgItem" class="d-flex align-center ga-1">
                    <div class="skel-bone skel-circle" style="width: 9px; height: 9px;"></div>
                    <div class="skel-bone" style="width: 48px; height: 10px;"></div>
                  </div>
                </div>
              </div>
            </div>
          </v-col>
        </v-row>
      </div>
    </v-card-text>

    <!-- Loaded Content -->
    <v-card-text v-else-if="production" class="pa-4 pa-md-6">
      <!-- KPI Telemetry Cards -->
      <div class="vp-kpi-grid" :class="{ 'vp-kpi-grid--has-pkg': hasDetailPackages }">
        <div class="vp-kpi-card">
          <div class="vp-kpi-icon" style="background: rgba(0, 137, 123, 0.12);">
            <v-icon size="20" color="#00897B">mdi-tag-outline</v-icon>
          </div>
          <div class="info-label">{{ $t('production_category') }}</div>
          <div class="info-value">{{ productionCategoryName || `#${production.production_category_id}` }}</div>
        </div>
        <div class="vp-kpi-card">
          <div class="vp-kpi-icon" style="background: rgba(0, 137, 123, 0.12);">
            <v-icon size="20" color="#00897B">mdi-weight-kilogram</v-icon>
          </div>
          <div class="info-label">{{ $t('total_weight') }}</div>
          <div class="info-value fnm-currency-num">{{ main.formatDisplayNumber(production.total_weight) }} Kg</div>
        </div>
        <div class="vp-kpi-card">
          <div class="vp-kpi-icon" style="background: rgba(76, 175, 80, 0.12);">
            <v-icon size="20" color="success">mdi-cash</v-icon>
          </div>
          <div class="info-label">{{ $t('total_price') }}</div>
          <div class="info-value text-success fnm-currency-num">{{ main.formatDisplayNumber(production.total_price) }} {{ main.currency }}</div>
        </div>
        <div class="vp-kpi-card">
          <div class="vp-kpi-icon" style="background: rgba(0, 137, 123, 0.12);">
            <v-icon size="20" color="#00897B">mdi-calculator-variant-outline</v-icon>
          </div>
          <div class="info-label">{{ $t('avg_price_per_kg') }}</div>
          <div class="info-value fnm-currency-num">{{ main.formatDisplayNumber(avgUnitPrice) }} {{ main.currency }}/Kg</div>
        </div>
        <div
          v-if="hasDetailPackages"
          class="vp-kpi-card vp-kpi-card--pkg cursor-pointer"
          role="button"
          tabindex="0"
          :title="$t('detail_package_section_title')"
          @click="scrollToPackagingSection"
          @keydown.enter.prevent="scrollToPackagingSection"
        >
          <div class="vp-kpi-icon" style="background: rgba(0, 137, 123, 0.16);">
            <v-icon size="20" color="#00897B">mdi-package-variant-closed</v-icon>
          </div>
          <div class="info-label">{{ $t('packaging_consumption') }}</div>
          <div class="info-value vp-pkg-accent fnm-currency-num">
            {{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
          </div>
          <div class="vp-kpi-sub d-flex align-center justify-center flex-wrap ga-1 mt-1 fnm-currency-num">
            <span class="text-caption text-medium-emphasis">
              {{ main.formatDisplayNumber(viewTotalPackagingBoxes) }} {{ $t('boxes') }}
            </span>
            <v-chip
              v-if="viewTotalPackagingCost > 0"
              size="x-small"
              color="#546E7A"
              variant="tonal"
              class="font-weight-bold fnm-currency-num"
            >
              {{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}
            </v-chip>
          </div>
        </div>
      </div>

      <!-- Logistics Context & Tracking Numbers -->
      <v-row dense class="mt-4">
        <v-col cols="12" md="6">
          <div class="vp-glass-panel pa-4 h-100">
            <div class="vp-panel-title">
              <v-icon size="18" color="#00897B" class="mr-2">mdi-compass-outline</v-icon>
              {{ $t('operations_logistics') }}
            </div>
            <v-row dense class="mt-2">
              <v-col cols="6" sm="4" v-if="supplierNames.length">
                <div class="info-label">{{ $t('suppliers') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ supplierNames.join(', ') }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="clientNames.length">
                <div class="info-label">{{ $t('clients') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ clientNames.join(', ') }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="production.fishery">
                <div class="info-label">{{ $t('fishery') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ production.fishery.name }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="production.ship">
                <div class="info-label">{{ $t('ship') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ production.ship.name }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="production.origin">
                <div class="info-label">{{ $t('origin') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ production.origin.name }}</div>
              </v-col>
              <v-col cols="12" v-if="production.description || production.notes">
                <div class="info-label">{{ $t('notes') }}</div>
                <div class="text-body-2 mt-1 text-medium-emphasis">{{ production.description || production.notes }}</div>
              </v-col>
            </v-row>
          </div>
        </v-col>

        <v-col cols="12" md="6">
          <div class="vp-glass-panel pa-4 h-100">
            <div class="vp-panel-title">
              <v-icon size="18" color="#00897B" class="mr-2">mdi-barcode-scan</v-icon>
              {{ $t('production_tracking_numbers') }}
            </div>
            <div v-if="production.production_tracking_number?.length" class="d-flex flex-wrap ga-2 mt-2">
              <v-chip
                v-for="tn in production.production_tracking_number"
                :key="'ptn-' + tn"
                color="#00897B"
                variant="tonal"
                size="small"
                append-icon="mdi-content-copy"
                class="cursor-pointer font-weight-bold"
                @click="copyTracking(tn)"
              >
                {{ tn }}
              </v-chip>
            </div>
            <div v-else class="text-caption text-medium-emphasis mt-2">—</div>

            <template v-if="production.reception_tracking_number?.length">
              <div class="vp-panel-title mt-4">
                <v-icon size="18" color="#42A5F5" class="mr-2">mdi-barcode</v-icon>
                {{ $t('reception_tracking_number') }}
              </div>
              <div class="d-flex flex-wrap ga-2 mt-2">
                <v-chip
                  v-for="rtn in production.reception_tracking_number"
                  :key="'rtn-' + rtn"
                  color="#42A5F5"
                  variant="tonal"
                  size="small"
                  append-icon="mdi-content-copy"
                  class="cursor-pointer font-weight-bold"
                  @click="copyTracking(rtn)"
                >
                  {{ rtn }}
                </v-chip>
              </div>
            </template>
          </div>
        </v-col>
      </v-row>

      <!-- Warehouse Flow Summary -->
      <div v-if="warehouseFlow.warehouses.length || warehouseFlow.stockIn > 0 || warehouseFlow.stockOut > 0" class="vp-glass-panel pa-4 mt-4">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="vp-panel-title mb-0">
            <v-icon size="18" color="#a21ee5" class="mr-2">mdi-warehouse</v-icon>
            {{ $t('warehouses') }}
          </div>
          <div class="d-flex align-center flex-wrap ga-2">
            <v-chip v-for="w in warehouseFlow.warehouses" :key="w" size="small" color="#a21ee5" variant="tonal" prepend-icon="mdi-warehouse">
              {{ w }}
            </v-chip>
            <v-chip v-if="warehouseFlow.stockIn > 0" size="small" color="success" variant="tonal" prepend-icon="mdi-arrow-down-bold-circle-outline">
              {{ $t('stock_in') }}: {{ main.formatDisplayNumber(warehouseFlow.stockIn) }} Kg
            </v-chip>
            <v-chip v-if="warehouseFlow.stockOut > 0" size="small" color="warning" variant="tonal" prepend-icon="mdi-arrow-up-bold-circle-outline">
              {{ $t('stock_out') }}: {{ main.formatDisplayNumber(warehouseFlow.stockOut) }} Kg
            </v-chip>
          </div>
        </div>
      </div>

      <!-- Detail Breakdown Table -->
      <div ref="detailsSection" class="mt-5">
        <div class="text-subtitle-1 font-weight-bold mb-3 d-flex align-center">
          <v-icon size="20" color="#00897B" class="mr-2">mdi-table</v-icon>
          {{ $t('details') }}
          <v-chip size="x-small" color="#00897B" variant="tonal" class="ml-2 font-weight-bold">
            {{ (production.detail_productions || []).length }}
          </v-chip>
        </div>

        <!-- Unit Price Mismatch Banner -->
        <v-alert
          v-if="priceMismatchItems.length > 0"
          color="#F59E0B"
          variant="tonal"
          density="compact"
          rounded="xl"
          icon="mdi-tag-alert-outline"
          class="mb-3 vp-price-mismatch-alert"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-1">
            <span class="text-subtitle-2 font-weight-bold">{{ $t('unit_price_mismatch_banner_title') }}</span>
            <v-chip size="x-small" color="#F59E0B" variant="flat" class="text-white font-weight-bold">
              {{ $t('pkg_price_mismatch_count_badge', { count: priceMismatchItems.length }) }}
            </v-chip>
          </div>
          <div class="d-flex flex-wrap ga-2 text-caption">
            <v-chip
              v-for="(m, mi) in priceMismatchItems"
              :key="'vp-pm-' + mi"
              size="x-small"
              color="#F59E0B"
              variant="outlined"
              class="font-weight-medium fnm-currency-num"
            >
              <strong class="mr-1">{{ m.name }}:</strong>
              {{ $t('pkg_price_entered_label') }} {{ main.formatDisplayNumber(m.entered) }} vs {{ $t('pkg_price_configured_label') }} {{ main.formatDisplayNumber(m.expected) }} · Δ {{ formatSignedPriceDiff(m.diff) }} {{ main.currency }}
            </v-chip>
          </div>
        </v-alert>

        <v-data-table
          :headers="detailHeaders"
          :items="production.detail_productions || []"
          :row-props="getDetailRowProps"
          density="comfortable"
          class="rounded-xl border"
          hover
        >
          <template v-slot:[`item.article`]="{ item }">
            <span v-if="item.article_description" class="font-weight-medium">{{ item.article_description }}</span>
            <span v-else-if="item.stockable?.name" class="font-weight-medium">{{ item.stockable.name }}</span>
            <span v-else-if="item.stockable_type" class="font-weight-medium">{{ main.getStockableName(item.stockable_id, item.stockable_type) }}</span>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
          <template v-slot:[`item.package_type`]="{ item }">
            <v-chip v-if="item.package_type" size="x-small" color="#546E7A" variant="tonal">
              {{ item.package_type.name_fr || item.package_type.name_en || `#${item.package_type_id}` }}
            </v-chip>
            <span v-else-if="item.package_type_id">#{{ item.package_type_id }}</span>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
          <template v-slot:[`item.nbr_box`]="{ item }">
            <v-chip v-if="item.nbr_box != null" size="x-small" color="#546E7A" variant="tonal" class="font-weight-bold">
              {{ item.nbr_box }} {{ $t('boxes') }}
            </v-chip>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
          <template v-slot:[`item.weight`]="{ item }">
            <span class="font-weight-bold">{{ item.weight ? main.formatDisplayNumber(item.weight) + ' Kg' : '-' }}</span>
          </template>
          <template v-slot:[`item.unit_price`]="{ item }">
            <div class="d-inline-flex align-center justify-end ga-1 flex-wrap">
              <span class="fnm-currency-num">{{ item.unit_price != null ? main.formatDisplayNumber(item.unit_price) : '-' }}</span>
              <template v-for="pInfo in [getDetailPriceMismatch(item)]" :key="'vp-up-' + (item.id || item.stockable_id)">
                <v-tooltip v-if="pInfo && pInfo.mismatch && pInfo.expected != null" location="top">
                  <template #activator="{ props: upTip }">
                    <v-chip
                      v-bind="upTip"
                      size="x-small"
                      color="#F59E0B"
                      variant="tonal"
                      prepend-icon="mdi-tag-alert-outline"
                      class="font-weight-bold fnm-currency-num"
                    >
                      vs {{ main.formatDisplayNumber(pInfo.expected) }} · Δ {{ formatSignedPriceDiff(pInfo.diff) }}
                    </v-chip>
                  </template>
                  <div class="text-caption">
                    <div class="font-weight-bold">{{ $t('pkg_price_mismatch') }}</div>
                    <div>{{ $t('pkg_price_entered_label') }}: {{ main.formatDisplayNumber(item.unit_price) }} {{ main.currency }}</div>
                    <div>{{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}</div>
                    <div>{{ $t('pkg_price_diff_label') }}: Δ {{ formatSignedPriceDiff(pInfo.diff) }} {{ main.currency }}</div>
                    <div v-if="pInfo.rule?.date_start" class="opacity-80 mt-1">
                      {{ main.formateDate(pInfo.rule.date_start) }} → {{ pInfo.rule.date_end ? main.formateDate(pInfo.rule.date_end) : $t('ongoing') }}
                    </div>
                  </div>
                </v-tooltip>
                <v-tooltip v-else-if="pInfo && (pInfo.is_readonly || pInfo.rule?.is_readonly) && pInfo.expected != null" location="top">
                  <template #activator="{ props: lockTip }">
                    <v-icon v-bind="lockTip" size="13" color="#00897B">mdi-lock-outline</v-icon>
                  </template>
                  <span>{{ (item.price_rule_source === 'guano' || String(item.stockable_type || '').includes('GuanoType')) ? $t('guano_price_readonly_locked_hint') : $t('fish_price_readonly_locked_hint') }}</span>
                </v-tooltip>
              </template>
            </div>
          </template>
          <template v-slot:[`item.total_price`]="{ item }">
            <span class="font-weight-bold text-success">{{ item.total_price ? main.formatDisplayNumber(item.total_price) + ' ' + main.currency : '-' }}</span>
          </template>
          <template v-slot:[`item.truck`]="{ item }">
            <v-chip v-if="item.truck" size="x-small" color="#00897B" variant="tonal">
              {{ item.truck.registration_plate || item.truck.name }}
            </v-chip>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
          <template v-slot:[`item.warehouse`]="{ item }">
            <v-chip v-if="item.warehouse" size="x-small" color="#a21ee5" variant="tonal">
              {{ item.warehouse.name }}
            </v-chip>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
          <template v-slot:[`item.warehouse_operation`]="{ item }">
            <v-chip v-if="item.warehouse_operation" :color="item.warehouse_operation === 'stock_in' ? 'success' : 'warning'" size="x-small" variant="tonal">
              {{ $t(item.warehouse_operation) }}
            </v-chip>
            <span v-else class="text-medium-emphasis">-</span>
          </template>
        </v-data-table>
      </div>

      <!-- Packaging Consumption Section -->
      <div v-if="hasDetailPackages" id="vp-packaging-section" class="mt-5">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div class="text-subtitle-1 font-weight-bold d-flex align-center flex-wrap ga-2">
            <span class="d-inline-flex align-center">
              <v-icon size="20" color="#00897B" class="mr-2">mdi-package-variant-closed</v-icon>
              {{ $t('detail_package_section_title') }}
            </span>
            <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
              {{ production.detail_production_packages.length }}
            </v-chip>
          </div>
          <div class="d-flex align-center flex-wrap ga-2">
            <v-chip size="small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
              <v-icon start size="14">mdi-cube-outline</v-icon>
              {{ $t('total_packaging_boxes') }}: {{ main.formatDisplayNumber(viewTotalPackagingBoxes) }}
            </v-chip>
            <v-chip size="small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
              <v-icon start size="14">mdi-package-variant</v-icon>
              {{ $t('total_packaging_consumed') }}: {{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
            </v-chip>
            <v-chip
              v-if="viewTotalPackagingCost > 0"
              size="small"
              color="#546E7A"
              variant="tonal"
              class="font-weight-bold fnm-currency-num"
            >
              <v-icon start size="14">mdi-cash</v-icon>
              {{ $t('pkg_stats_total_cost') }}: {{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}
            </v-chip>
          </div>
        </div>

        <div class="vp-glass-panel vp-pkg-table-panel overflow-hidden">
          <v-data-table
            :headers="packageDetailHeaders"
            :items="production.detail_production_packages"
            density="comfortable"
            hide-default-footer
            :items-per-page="-1"
            class="vp-pkg-data-table"
            hover
          >
            <template v-slot:[`item.package_type`]="{ item }">
              <div class="d-flex align-center flex-wrap ga-1">
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                  {{ getPkgDisplayName(item.package_type, item.package_type_id) }}
                </v-chip>
                <v-chip
                  v-if="item.package_type?.type_emballage"
                  size="x-small"
                  color="#546E7A"
                  variant="tonal"
                >
                  {{ item.package_type.type_emballage }}
                </v-chip>
                <span
                  v-if="Number(item.package_type?.size || 0) > 0"
                  class="text-caption text-medium-emphasis"
                >
                  ({{ item.package_type.size }} Kg)
                </span>
              </div>
            </template>
            <template v-slot:[`item.nbr_box`]="{ item }">
              <v-chip size="x-small" color="#00897B" variant="outlined" class="font-weight-bold fnm-currency-num">
                {{ main.formatDisplayNumber(item.nbr_box || 0) }} {{ $t('boxes') }}
              </v-chip>
            </template>
            <template v-slot:[`item.multiplier`]="{ item }">
              <span class="font-weight-medium fnm-currency-num">&times; {{ formatMultiplier(item.multiplier ?? 1) }}</span>
            </template>
            <template v-slot:[`item.consumed_quantity`]="{ item }">
              <v-chip size="x-small" color="#00897B" variant="flat" class="font-weight-bold text-white fnm-currency-num">
                {{ main.formatDisplayNumber(getPkgRowConsumed(item)) }} {{ $t('packaging_units_unit') }}
              </v-chip>
            </template>
            <template v-slot:[`item.unit_price`]="{ item }">
              <span v-if="getPkgRowUnitPrice(item) > 0" class="font-weight-medium fnm-currency-num">
                {{ main.formatDisplayNumber(getPkgRowUnitPrice(item)) }} {{ main.currency }}
              </span>
              <span v-else class="text-medium-emphasis">-</span>
            </template>
            <template v-slot:[`item.total_cost`]="{ item }">
              <v-chip
                v-if="getPkgRowTotalCost(item) > 0"
                size="x-small"
                color="#546E7A"
                variant="tonal"
                class="font-weight-bold fnm-currency-num"
              >
                {{ main.formatDisplayNumber(getPkgRowTotalCost(item)) }} {{ main.currency }}
              </v-chip>
              <span v-else class="text-medium-emphasis">-</span>
            </template>
            <template v-slot:[`item.warehouse`]="{ item }">
              <v-chip v-if="item.warehouse" size="x-small" color="#a21ee5" variant="tonal" class="font-weight-medium">
                <v-icon start size="12">mdi-warehouse</v-icon>
                {{ item.warehouse.name }}
              </v-chip>
              <span v-else-if="item.warehouse_id">#{{ item.warehouse_id }}</span>
              <span v-else class="text-medium-emphasis">-</span>
            </template>
            <template v-slot:[`item.notes`]="{ item }">
              <span v-if="item.notes" class="text-caption text-medium-emphasis">{{ item.notes }}</span>
              <span v-else class="text-medium-emphasis">-</span>
            </template>
            <template v-slot:[`body.append`]>
              <tr class="vp-pkg-total-row">
                <td class="text-start font-weight-bold text-uppercase text-caption vp-pkg-accent">
                  {{ $t('total') }} ({{ production.detail_production_packages.length }})
                </td>
                <td class="text-center font-weight-bold fnm-currency-num vp-pkg-accent">
                  {{ main.formatDisplayNumber(viewTotalPackagingBoxes) }} {{ $t('boxes') }}
                </td>
                <td></td>
                <td class="text-center font-weight-bold fnm-currency-num vp-pkg-accent">
                  {{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
                </td>
                <td></td>
                <td class="text-end font-weight-bold fnm-currency-num vp-secpkg-cost">
                  <template v-if="viewTotalPackagingCost > 0">
                    {{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}
                  </template>
                  <span v-else class="text-medium-emphasis">-</span>
                </td>
                <td></td>
                <td></td>
              </tr>
            </template>
          </v-data-table>

          <div class="vp-pkg-summary-bar pa-3 px-4 d-flex align-center justify-space-between flex-wrap ga-2 border-t">
            <span class="text-caption font-weight-bold text-uppercase vp-pkg-accent">
              {{ $t('packaging_consumption_summary') }}
            </span>
            <div class="d-flex align-center flex-wrap ga-4 text-body-2 fnm-currency-num">
              <div>
                <span class="text-medium-emphasis">{{ $t('total_packaging_boxes') }}: </span>
                <strong class="vp-pkg-accent">{{ main.formatDisplayNumber(viewTotalPackagingBoxes) }}</strong>
              </div>
              <div>
                <span class="text-medium-emphasis">{{ $t('total_packaging_consumed') }}: </span>
                <strong class="vp-pkg-accent">
                  {{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
                </strong>
              </div>
              <div v-if="viewTotalPackagingCost > 0">
                <span class="text-medium-emphasis">{{ $t('pkg_stats_total_cost') }}: </span>
                <strong class="vp-secpkg-cost">
                  {{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}
                </strong>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Analytics & Statistics (Preserved Intelligence) -->
      <div class="mt-5">
        <div class="text-subtitle-1 font-weight-bold mb-3 d-flex align-center">
          <v-icon size="20" color="#00897B" class="mr-2">mdi-chart-box-outline</v-icon>{{ $t('analytics') }} & {{ $t('statistics') }}
        </div>
        <v-row dense>
          <!-- Weight & Price by Detail Category -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel" style="height:100%">
              <div class="vp-stat-panel-header"><v-icon size="16" color="#00897B" class="mr-1">mdi-tag-multiple</v-icon>{{ $t('production_category') }}</div>
              <div v-for="(grp, gi) in detailCategoryStats" :key="gi" class="vp-stat-item mb-2">
                <div class="d-flex align-center justify-space-between mb-1">
                  <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">{{ grp.name }} ({{ grp.count }})</v-chip>
                  <v-chip size="x-small" color="#00897B" variant="elevated" class="font-weight-bold text-white">{{ vpTotalWeight > 0 ? Math.round(grp.weight / vpTotalWeight * 1000) / 10 : 0 }}%</v-chip>
                </div>
                <v-progress-linear :model-value="vpTotalWeight > 0 ? (grp.weight / vpTotalWeight * 100) : 0" color="#00897B" bg-color="#B2DFDB" height="5" rounded class="mb-1"></v-progress-linear>
                <div class="d-flex flex-column ga-1 text-caption">
                  <div class="d-flex align-center ga-1"><v-icon size="12" color="#00897B">mdi-weight-kilogram</v-icon><span class="text-medium-emphasis">{{ $t('weight') }}:</span><b style="color:#00897B">{{ main.formatDisplayNumber(grp.weight) }} Kg</b></div>
                  <div class="d-flex align-center ga-1"><v-icon size="12" color="#E65100">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('total_price') }}:</span><b style="color:#E65100">{{ main.formatDisplayNumber(grp.price) }} {{ main.currency }}</b></div>
                  <div v-if="grp.weight > 0" class="d-flex align-center ga-1"><v-icon size="12" color="#42A5F5">mdi-calculator</v-icon><span class="text-medium-emphasis">{{ $t('unit_price') }}:</span><b style="color:#42A5F5">{{ main.formatDisplayNumber(grp.price / grp.weight) }} {{ main.currency }}/Kg</b></div>
                </div>
              </div>
              <div v-if="!detailCategoryStats.length" class="text-center text-caption text-medium-emphasis pa-4">—</div>
            </div>
          </v-col>

          <!-- Production Balance -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel" style="height:100%">
              <div class="vp-stat-panel-header"><v-icon size="16" color="#00897B" class="mr-1">mdi-scale-balance</v-icon>{{ $t('production_balance') }}</div>
              <div class="vp-stat-item mb-2">
                <div class="d-flex align-center ga-2 mb-1">
                  <v-icon size="16" color="#42A5F5">mdi-fishbowl-outline</v-icon>
                  <span class="text-caption font-weight-bold">{{ $t('fresh_reception') }}</span>
                  <v-spacer></v-spacer>
                  <b style="color:#42A5F5">{{ main.formatDisplayNumber(vpFreshReception) }} Kg</b>
                </div>
                <v-progress-linear :model-value="vpFreshReception > 0 ? 100 : 0" color="#42A5F5" bg-color="#BBDEFB" height="4" rounded></v-progress-linear>
              </div>
              <div class="vp-stat-item mb-2">
                <div class="d-flex align-center ga-2 mb-1">
                  <v-icon size="16" color="#AB47BC">mdi-snowflake</v-icon>
                  <span class="text-caption font-weight-bold">{{ $t('frozen_production') }}</span>
                  <v-spacer></v-spacer>
                  <b style="color:#AB47BC">{{ main.formatDisplayNumber(vpFrozenProduction) }} Kg</b>
                </div>
                <v-progress-linear :model-value="vpFreshReception > 0 ? (vpFrozenProduction / vpFreshReception * 100) : 0" color="#AB47BC" bg-color="#E1BEE7" height="4" rounded></v-progress-linear>
              </div>
              <div class="vp-stat-item mb-2">
                <div class="d-flex align-center ga-2 mb-1">
                  <v-icon size="16" color="#8D6E63">mdi-leaf</v-icon>
                  <span class="text-caption font-weight-bold">{{ $t('guano_production') }}</span>
                  <v-spacer></v-spacer>
                  <b style="color:#8D6E63">{{ main.formatDisplayNumber(vpGuanoProduction) }} Kg</b>
                </div>
                <v-progress-linear :model-value="vpFreshReception > 0 ? (vpGuanoProduction / vpFreshReception * 100) : 0" color="#8D6E63" bg-color="#D7CCC8" height="4" rounded></v-progress-linear>
              </div>
              <v-divider class="my-2"></v-divider>
              <div class="vp-stat-item" :style="{borderColor: vpEquilibrium >= 0 ? 'rgba(76,175,80,.3)' : 'rgba(239,83,80,.3)', background: vpEquilibrium >= 0 ? 'rgba(76,175,80,.05)' : 'rgba(239,83,80,.05)'}">
                <div class="d-flex align-center ga-2">
                  <v-icon size="18" :color="vpEquilibrium >= 0 ? '#4CAF50' : '#EF5350'">{{ vpEquilibrium >= 0 ? 'mdi-arrow-up-bold-circle' : 'mdi-arrow-down-bold-circle' }}</v-icon>
                  <span class="text-caption font-weight-bold">{{ $t('equilibrium') }}</span>
                  <v-spacer></v-spacer>
                  <b :style="{color: vpEquilibrium >= 0 ? '#4CAF50' : '#EF5350', fontSize: '15px'}">{{ main.formatDisplayNumber(Math.abs(vpEquilibrium)) }} Kg</b>
                  <v-chip size="x-small" :color="vpEquilibrium >= 0 ? 'success' : 'error'" variant="tonal" class="font-weight-bold">{{ $t(vpEquilibrium >= 0 ? 'surplus' : 'shortage') }}</v-chip>
                </div>
              </div>
              <v-divider class="my-2"></v-divider>
              <div v-if="vpFreshReception > 0" class="d-flex flex-column ga-1">
                <div class="d-flex align-center ga-1"><v-icon size="14" color="#FF9800">mdi-percent</v-icon><span class="text-caption font-weight-bold">{{ $t('yield') }} ({{ $t('frozen_production') }}):</span><b style="color:#FF9800" class="text-caption">{{ Math.round(vpFrozenProduction / vpFreshReception * 1000) / 10 }}%</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="14" color="#795548">mdi-percent</v-icon><span class="text-caption font-weight-bold">{{ $t('yield') }} ({{ $t('guano_production') }}):</span><b style="color:#795548" class="text-caption">{{ Math.round(vpGuanoProduction / vpFreshReception * 1000) / 10 }}%</b></div>
                <div class="d-flex align-center ga-1"><v-icon size="14" color="#00897B">mdi-percent</v-icon><span class="text-caption font-weight-bold">{{ $t('yield') }} ({{ $t('total') }}):</span><b style="color:#00897B" class="text-caption">{{ Math.round((vpFrozenProduction + vpGuanoProduction) / vpFreshReception * 1000) / 10 }}%</b></div>
              </div>
              <template v-if="vpProcessTypeStats.length">
                <v-divider class="my-2"></v-divider>
                <div class="vp-stat-panel-header" style="margin-bottom:6px"><v-icon size="14" color="#FF9800" class="mr-1">mdi-cog-outline</v-icon>{{ $t('fish_process_type') }}</div>
                <div v-for="pt in vpProcessTypeStats" :key="pt.id" class="vp-stat-item mb-2">
                  <div class="d-flex align-center ga-2 mb-1">
                    <div class="vp-pt-dot" :style="{background: pt.color}"></div>
                    <span class="text-caption font-weight-bold">{{ pt.name }}</span>
                    <v-spacer></v-spacer>
                    <b :style="{color: pt.color}" class="text-caption">{{ main.formatDisplayNumber(pt.productionWeight) }} Kg</b>
                  </div>
                  <v-progress-linear :model-value="vpTotalWeight > 0 ? (pt.productionWeight / vpTotalWeight * 100) : 0" :color="pt.color" bg-color="#E0E0E0" height="4" rounded class="mb-1"></v-progress-linear>
                  <div class="d-flex align-center ga-2 text-caption">
                    <span class="text-medium-emphasis">{{ $t('charge') }}: <b style="color:#42A5F5">{{ main.formatDisplayNumber(pt.chargeWeight) }} Kg</b></span>
                    <v-spacer></v-spacer>
                    <span class="text-medium-emphasis">{{ $t('yield') }}: <b :style="{color: pt.color}">{{ pt.chargeWeight > 0 ? Math.round(pt.productionWeight / pt.chargeWeight * 1000) / 10 : 0 }}%</b></span>
                  </div>
                </div>
              </template>
            </div>
          </v-col>

          <!-- Packaging Consumption -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel" style="height:100%;display:flex;flex-direction:column">
              <div class="vp-stat-panel-header d-flex align-center justify-space-between flex-wrap ga-1 mb-2">
                <div class="d-flex align-center">
                  <v-icon size="16" :color="secondaryPackagingStats.items.length > 0 ? '#00897B' : '#546E7A'" class="mr-1">
                    mdi-package-variant-closed
                  </v-icon>
                  <span>{{ $t('packaging_consumption') }}</span>
                </div>
                <v-chip
                  size="x-small"
                  :color="viewTotalPackagingCost > 0 ? '#00897B' : '#546E7A'"
                  variant="elevated"
                  class="font-weight-bold text-white ml-1 fnm-currency-num"
                >
                  {{ main.formatDisplayNumber(viewTotalPackagingCost) }} {{ main.currency }}
                </v-chip>
              </div>
              <div v-if="secondaryPackagingStats.totalBoxes > 0 || viewTotalPackagingConsumed > 0" class="d-flex align-center justify-end flex-wrap ga-1 mb-2">
                <v-chip v-if="secondaryPackagingStats.totalBoxes > 0" size="x-small" color="#00897B" variant="tonal" class="font-weight-bold fnm-currency-num">
                  <v-icon start size="11">mdi-cube-outline</v-icon>
                  {{ main.formatDisplayNumber(secondaryPackagingStats.totalBoxes) }} {{ $t('boxes') }}
                </v-chip>
                <v-chip v-if="viewTotalPackagingConsumed > 0" size="x-small" color="#00897B" variant="outlined" class="font-weight-bold fnm-currency-num">
                  <v-icon start size="11">mdi-package-variant</v-icon>
                  {{ main.formatDisplayNumber(viewTotalPackagingConsumed) }} {{ $t('packaging_units_unit') }}
                </v-chip>
              </div>
              <div v-if="secondaryPackagingStats.items.length > 0" class="d-flex flex-column ga-1 flex-grow-1">
                <div
                  v-for="comp in secondaryPackagingStats.items"
                  :key="comp.key"
                  class="vp-stat-item vp-pkg-stat-row px-2 py-1 rounded d-flex align-center justify-space-between ga-2"
                >
                  <span class="text-caption font-weight-medium text-truncate" :title="comp.label">
                    {{ comp.label }}
                    <span v-if="comp.unit" class="text-medium-emphasis text-caption font-weight-bold" style="opacity: 0.8">({{ comp.unit }})</span>
                  </span>
                  <div class="d-flex align-center ga-2 text-caption flex-shrink-0 fnm-currency-num">
                    <span v-if="comp.qte > 0" class="text-medium-emphasis"><b>{{ main.formatDisplayNumber(comp.qte) }}</b> {{ comp.unit || '' }}</span>
                    <span v-else class="text-medium-emphasis">-</span>
                    <b class="vp-secpkg-cost">{{ main.formatDisplayNumber(comp.total_cost) }} {{ main.currency }}</b>
                  </div>
                </div>
              </div>
              <div v-else class="d-flex flex-column align-center justify-center flex-grow-1 text-center py-6 px-2 text-caption text-medium-emphasis">
                <v-icon size="32" color="#546E7A" class="mb-2" style="opacity: 0.4;">mdi-package-variant-closed</v-icon>
                <span>{{ $t('pkg_no_packaging_consumed') }}</span>
              </div>
            </div>
          </v-col>

          <!-- Donut Chart -->
          <v-col cols="12" sm="6" lg="3">
            <div class="vp-stat-panel" style="height:100%;display:flex;flex-direction:column">
              <div class="vp-stat-panel-header"><v-icon size="16" color="#00897B" class="mr-1">mdi-chart-donut</v-icon>{{ $t('weight_distribution') }}</div>
              <apexchart v-if="balanceDonutSeries.some(v => v > 0)" type="donut" :height="240" :options="balanceDonutOptions" :series="balanceDonutSeries"></apexchart>
              <div v-else class="d-flex align-center justify-center flex-grow-1" style="opacity:.3"><v-icon size="48" color="grey">mdi-chart-donut</v-icon></div>
            </div>
          </v-col>
        </v-row>
      </div>

      <!-- Quality Control -->
      <div v-if="showQualityControlSection" class="mt-5">
        <QcRecordSummaryPanel
          source-type="production"
          :source-record="production"
          :quality-controls="qualityControls"
          :loading="qcLoading"
          :can-create="canCreateQc"
          :can-approve="canApproveQc"
          :can-edit="canEditQc"
          @create="openCreateQc"
          @edit="openEditQc"
          @approve="qc => approveQc(qc, 'approved')"
          @reject="qc => approveQc(qc, 'rejected')"
          @reinspection="qc => approveQc(qc, 'needs_reinspection')"
          @print="printSingleQc"
          @print-all="printAllQc"
        />
      </div>
    </v-card-text>

    <!-- Not Found State -->
    <v-card-text v-else class="pa-10 text-center">
      <v-icon size="60" color="grey-lighten-1" class="mb-3">mdi-file-search-outline</v-icon>
      <p class="text-body-1 text-medium-emphasis">{{ $t('record_not_found') }}</p>
      <v-btn variant="tonal" color="#00897B" class="mt-3" prepend-icon="mdi-arrow-left" @click="$router.push({ name: 'production_list' })">
        {{ $t('back') }}
      </v-btn>
    </v-card-text>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#00897B" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-2">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.subtitle" class="text-medium-emphasis">{{ summarySnackbar.subtitle }}</div>
        <div v-if="summarySnackbar.weight">
          <v-icon size="14" color="#00897B" class="mr-1">mdi-weight-kilogram</v-icon>
          <span class="text-medium-emphasis">{{ $t('total_weight') }}:</span>
          <strong> {{ summarySnackbar.weight }} Kg</strong>
        </div>
        <div v-if="summarySnackbar.totalPrice">
          <v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon>
          <span class="text-medium-emphasis">{{ $t('total_price') }}:</span>
          <strong class="text-success"> {{ summarySnackbar.totalPrice }} {{ main.currency }}</strong>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </v-card>

  <QualityControlDialog
    v-if="canViewQc || canCreateQc"
    v-model="qcDialogOpen"
    source-type="production"
    :source-record="production"
    :initial-qc-id="qcEditId"
    @update:model-value="v => { if (!v) qcEditId = null; }"
    @saved="onQcMutated"
    @deleted="onQcMutated"
  />

  <QcCertificatePrint
    v-if="canViewQc"
    ref="certPrint"
    source-type="production"
    :source-record="production"
    :quality-controls="qualityControls"
  />
</template>

<script>
import axios from 'axios';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useProductionCategory } from '@/stores/ProductionCategory';
import { useFishProcessType } from '@/stores/FishProcessType';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import mitt from '@/plugins/mitt.js';
import { fetchSingleRecordCoalesced, extractWsPayload } from '@/utils/wsTablePatch.js';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import QcRecordSummaryPanel from '@/components/quality_control/QcRecordSummaryPanel.vue';
import QcCertificatePrint from '@/components/quality_control/QcCertificatePrint.vue';
import AuditLogDialog from '@/components/shared/AuditLogDialog.vue';
import RecordIssueDialog from '@/components/shared/RecordIssueDialog.vue';

export default {
  name: 'ViewProduction',
  components: { QualityControlDialog, QcRecordSummaryPanel, QcCertificatePrint, AuditLogDialog, RecordIssueDialog },
  data() {
    return {
      production: null,
      loading: true,
      qcDialogOpen: false,
      qcEditId: null,
      qcLoading: false,
      auditDialog: false,
      issueDialog: false,
      deleteDialog: false,
      deleting: false,
      snackbarTimer: null,
      snackbarProgress: 100,
      summarySnackbar: {
        show: false,
        isError: false,
        title: '',
        subtitle: '',
        weight: '',
        totalPrice: '',
      },
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    fishTypeStore() { return useFishType(); },
    guanoTypeStore() { return useGuanoType(); },
    lang() { return this.main.lang?.code || 'en'; },
    productionDateStr() {
      const raw = this.production?.date;
      if (!raw) return '';
      return typeof raw === 'string' ? raw.slice(0, 10) : '';
    },
    priceMismatchItems() {
      void this.fishTypeStore.priceVersion;
      void this.guanoTypeStore.priceVersion;
      const details = this.production?.detail_productions || [];
      const out = [];
      for (const d of details) {
        const info = this.getDetailPriceMismatch(d);
        if (!info || !info.mismatch) continue;
        const articleType = String(d.stockable_type || '').includes('GuanoType') ? 'GuanoType' : 'FishType';
        const name = d.stockable?.[`name_${this.lang}`]
          || d.stockable?.name
          || this.main.getStockableName(d.stockable_id, d.stockable_type)
          || `#${d.stockable_id}`;
        out.push({
          id: d.id,
          articleType,
          name,
          entered: Number(d.unit_price),
          expected: info.expected,
          diff: info.diff,
          direction: info.direction,
        });
      }
      return out;
    },
    priceMismatchCount() {
      if (this.priceMismatchItems.length > 0) return this.priceMismatchItems.length;
      const allLoaded = Boolean(this.fishTypeStore?.pricesLoaded && this.guanoTypeStore?.pricesLoaded);
      if (!allLoaded) {
        if (this.production?.has_price_mismatch) {
          return Number(this.production.price_mismatch_count || 1);
        }
        if (!this.fishTypeStore?.pricesLoaded && this.production?.has_fish_price_mismatch) {
          return Number(this.production.fish_price_mismatch_count || 1);
        }
        if (!this.guanoTypeStore?.pricesLoaded && this.production?.has_guano_price_mismatch) {
          return Number(this.production.guano_price_mismatch_count || 1);
        }
      }
      return 0;
    },
    canEdit() { return this.auth.hasPermission('production.edit'); },
    canDelete() { return this.auth.hasPermission('production.delete'); },
    canViewQc() { return this.auth.hasPermission('quality_control.view'); },
    canCreateQc() { return this.auth.hasPermission('quality_control.create'); },
    canEditQc() { return this.auth.hasPermission('quality_control.edit'); },
    canApproveQc() { return this.auth.hasPermission('quality_control.edit') || this.auth.hasPermission('quality_control.manage'); },
    qualityControls() {
      if (Array.isArray(this.production?.quality_controls)) return this.production.quality_controls.filter(Boolean);
      if (this.production?.quality_control && typeof this.production.quality_control === 'object') return [this.production.quality_control];
      return [];
    },
    categoryEnableQualityControl() {
      const catId = this.production?.production_category_id || this.production?.production_category?.id;
      const storeCat = (useProductionCategory().list || []).find(c => Number(c.id) === Number(catId));
      if (storeCat && storeCat.enable_quality_control !== undefined) {
        return Boolean(storeCat.enable_quality_control);
      }
      return Boolean(this.production?.production_category?.enable_quality_control);
    },
    showQualityControlSection() {
      return Boolean(this.canViewQc && (this.categoryEnableQualityControl || this.qualityControls.length > 0));
    },
    productionCategoryName() {
      const cat = this.production?.production_category;
      return cat ? (cat[`name_${this.lang}`] || cat.name || '') : '';
    },
    linkedChargeId() {
      return this.production?.charge?.id || this.production?.charge_id || null;
    },
    supplierNames() {
      if (Array.isArray(this.production?.suppliers) && this.production.suppliers.length) {
        return this.production.suppliers.map(s => s.name).filter(Boolean);
      }
      if (this.production?.supplier?.name) return [this.production.supplier.name];
      return [];
    },
    clientNames() {
      if (Array.isArray(this.production?.clients) && this.production.clients.length) {
        return this.production.clients.map(c => c.name).filter(Boolean);
      }
      if (this.production?.client?.name) return [this.production.client.name];
      return [];
    },
    avgUnitPrice() {
      const w = Number(this.production?.total_weight || 0);
      const p = Number(this.production?.total_price || 0);
      return w > 0 ? p / w : 0;
    },
    warehouseFlow() {
      const details = this.production?.detail_productions || [];
      const wSet = new Set();
      let stockIn = 0;
      let stockOut = 0;
      details.forEach(d => {
        if (d.warehouse?.name) wSet.add(d.warehouse.name);
        const w = Number(d.weight || 0);
        if (d.warehouse_operation === 'stock_in') stockIn += w;
        else if (d.warehouse_operation === 'stock_out') stockOut += w;
      });
      return { warehouses: Array.from(wSet), stockIn, stockOut };
    },
    detailHeaders() {
      const details = this.production?.detail_productions || [];
      const h = [
        { title: this.$t('type_article'), key: 'article', align: 'start', sortable: false },
      ];
      if (details.some(d => d.package_type_id || d.nbr_box != null)) {
        h.push({ title: this.$t('package_type'), key: 'package_type', align: 'center', sortable: false });
        h.push({ title: this.$t('nbr_boxes'), key: 'nbr_box', align: 'center' });
      }
      h.push({ title: this.$t('weight'), key: 'weight', align: 'end' });
      if (details.some(d => d.unit_price != null || d.expected_unit_price != null || this.getDetailPriceMismatch(d)?.expected != null)) {
        h.push({ title: this.$t('unit_price'), key: 'unit_price', align: 'end' });
      }
      h.push({ title: this.$t('total_price'), key: 'total_price', align: 'end' });
      if (details.some(d => d.truck_id || d.truck)) {
        h.push({ title: this.$t('truck'), key: 'truck', align: 'center', sortable: false });
      }
      h.push({ title: this.$t('warehouse'), key: 'warehouse', align: 'center', sortable: false });
      if (details.some(d => d.warehouse_operation)) {
        h.push({ title: this.$t('warehouse_operation'), key: 'warehouse_operation', align: 'center', sortable: false });
      }
      return h;
    },
    hasDetailPackages() {
      return Array.isArray(this.production?.detail_production_packages) && this.production.detail_production_packages.length > 0;
    },
    packageDetailHeaders() {
      return [
        { title: this.$t('packaging_article'), key: 'package_type', align: 'start', sortable: false },
        { title: this.$t('nbr_boxes'), key: 'nbr_box', align: 'center' },
        { title: this.$t('units_per_box'), key: 'multiplier', align: 'center' },
        { title: this.$t('packaging_consumed'), key: 'consumed_quantity', align: 'center' },
        { title: this.$t('pkg_unit_price'), key: 'unit_price', align: 'end', sortable: false },
        { title: this.$t('total_cost'), key: 'total_cost', align: 'end', sortable: false },
        { title: this.$t('warehouse'), key: 'warehouse', align: 'center', sortable: false },
        { title: this.$t('notes'), key: 'notes', align: 'start', sortable: false },
      ];
    },
    packagingUnitPriceByPkgId() {
      const map = new Map();
      const comps = Array.isArray(this.parsedSecPkgBreakdown?.components) ? this.parsedSecPkgBreakdown.components : [];
      comps.forEach(c => {
        if (!c) return;
        let pid = Number(c.package_type_id || 0);
        if (!pid && typeof c.key === 'string' && c.key.startsWith('pkg_')) {
          pid = Number(c.key.slice(4));
        }
        const up = Number(c.unit_price ?? c.price ?? 0);
        if (pid > 0 && Number.isFinite(up) && up > 0) {
          map.set(pid, Math.round(up * 100) / 100);
        }
      });
      return map;
    },
    viewTotalPackagingBoxes() {
      const list = this.production?.detail_production_packages || [];
      return Math.round(list.reduce((s, r) => s + (Number(r.nbr_box) || 0), 0) * 100) / 100;
    },
    viewTotalPackagingConsumed() {
      if (this.production?.total_packaging_consumed != null) {
        return Number(this.production.total_packaging_consumed);
      }
      const list = this.production?.detail_production_packages || [];
      return Math.round(list.reduce((s, r) => s + this.getPkgRowConsumed(r), 0) * 100) / 100;
    },
    viewTotalPackagingCost() {
      const list = this.production?.detail_production_packages || [];
      if (list.length > 0) {
        const rowSum = Math.round(list.reduce((s, r) => s + this.getPkgRowTotalCost(r), 0) * 100) / 100;
        if (rowSum > 0) return rowSum;
      }
      return Number(this.secondaryPackagingStats?.total_cost || 0);
    },
    parsedSecPkgBreakdown() {
      const raw = this.production?.secondary_packaging_breakdown;
      if (raw && typeof raw === 'object') return raw;
      if (typeof raw === 'string' && raw.trim() !== '') {
        try {
          const parsed = JSON.parse(raw);
          return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
          return null;
        }
      }
      return null;
    },
    secondaryPackagingMode() {
      if ((this.production?.detail_production_packages || []).length > 0) return 'manual';
      if (this.production?.secondary_packaging_mode === 'manual') return 'manual';
      const bMode = this.parsedSecPkgBreakdown?.mode;
      if (bMode === 'manual' && Array.isArray(this.parsedSecPkgBreakdown?.components) && this.parsedSecPkgBreakdown.components.length > 0) {
        return 'manual';
      }
      return 'none';
    },
    secondaryPackagingStats() {
      if (this.secondaryPackagingMode !== 'manual') {
        return { items: [], total_cost: 0, totalBoxes: 0 };
      }

      const finalizeItems = (comps) => Object.values(comps)
        .map(c => ({
          ...c,
          qte: Math.round((Number(c.qte) || 0) * 1000) / 1000,
          total_cost: Math.round((Number(c.total_cost) || 0) * 100) / 100,
        }))
        .filter(c => c.qte > 0 || c.total_cost > 0)
        .sort((a, b) => (b.total_cost - a.total_cost) || (b.qte - a.qte));

      const breakdown = this.parsedSecPkgBreakdown;
      const manualBreakdown =
        breakdown &&
        breakdown.mode !== 'automatic' &&
        Array.isArray(breakdown.components) &&
        breakdown.components.length > 0
          ? breakdown
          : null;
      const directSum = Number(manualBreakdown?.total_cost ?? this.production?.total_secondary_packaging_cost ?? 0);

      // Primary authoritative path: manual backend secondary_packaging_breakdown
      if (manualBreakdown) {
        const comps = {};
        manualBreakdown.components.forEach(c => {
          if (!c) return;
          const k = c.key || c.name;
          if (!k) return;
          if (!comps[k]) {
            comps[k] = { key: k, label: c.name || k, unit: c.unit || '', qte: 0, total_cost: 0 };
          } else if (c.unit && !comps[k].unit) {
            comps[k].unit = c.unit;
          }
          const qte = Number(c.qte || 0);
          const up = Number(c.unit_price ?? c.price ?? 0);
          const tc = c.total_cost != null ? Number(c.total_cost) : (qte * up);
          comps[k].qte += qte;
          comps[k].total_cost += tc;
        });

        const items = finalizeItems(comps);
        const calculatedTotal = items.reduce((sum, i) => sum + i.total_cost, 0);
        const grandTotal = Math.max(Math.round(calculatedTotal * 100) / 100, Math.round(directSum * 100) / 100);
        return {
          items,
          total_cost: grandTotal,
          totalBoxes: Math.round(Number(manualBreakdown.nbr_box || this.viewTotalPackagingBoxes || 0) * 100) / 100,
        };
      }

      // Direct detail_production_packages fallback (when breakdown wasn't returned)
      const pkgs = this.production?.detail_production_packages || [];
      if (pkgs.length > 0) {
        const comps = {};
        let totalBoxes = 0;
        pkgs.forEach((pkg, idx) => {
          const pid = pkg?.package_type_id || idx;
          const key = `pkg_${pid}`;
          const qty = this.getPkgRowConsumed(pkg);
          totalBoxes += Number(pkg?.nbr_box || 0);
          if (!comps[key]) {
            comps[key] = {
              key,
              label: this.getPkgDisplayName(pkg?.package_type, pkg?.package_type_id),
              unit: this.$t('packaging_units_unit') || 'pcs',
              qte: 0,
              total_cost: 0,
            };
          }
          comps[key].qte += qty;
          comps[key].total_cost += this.getPkgRowTotalCost(pkg);
        });
        const items = finalizeItems(comps);
        const calculatedTotal = items.reduce((sum, i) => sum + i.total_cost, 0);
        const grandTotal = Math.max(Math.round(calculatedTotal * 100) / 100, Math.round(directSum * 100) / 100);
        return {
          items,
          total_cost: grandTotal,
          totalBoxes: Math.round(totalBoxes * 100) / 100,
        };
      }

      return { items: [], total_cost: 0, totalBoxes: 0 };
    },
    vpTotalWeight() { return (this.production?.detail_productions || []).reduce((s, d) => s + Number(d.weight || 0), 0); },
    vpTotalPrice() { return (this.production?.detail_productions || []).reduce((s, d) => s + Number(d.total_price || 0), 0); },
    detailCategoryStats() {
      const dps = this.production?.detail_productions || [];
      const map = {};
      dps.forEach(dc => {
        const catId = dc.detail_production_category_id || 'none';
        if (!map[catId]) {
          const cat = dc.detail_production_category;
          map[catId] = { name: cat ? (cat[`name_${this.lang}`] || cat.name || `#${catId}`) : this.$t('uncategorized'), weight: 0, price: 0, count: 0 };
        }
        map[catId].weight += Number(dc.weight || 0);
        map[catId].price += Number(dc.total_price || 0);
        map[catId].count++;
      });
      return Object.values(map).sort((a, b) => b.weight - a.weight);
    },
    vpFreshReception() {
      const charge = this.production?.charge;
      if (!charge || !charge.detail_charges) return 0;
      return charge.detail_charges
        .filter(dc => dc.stockable_type === 'FishType' && dc.stockable && dc.stockable.type === 'fresh')
        .reduce((s, dc) => s + Number(dc.weight || 0), 0);
    },
    vpFrozenProduction() {
      return (this.production?.detail_productions || [])
        .filter(dp => dp.stockable_type === 'FishType' && dp.stockable && dp.stockable.type === 'frozen')
        .reduce((s, dp) => s + Number(dp.weight || 0), 0);
    },
    vpGuanoProduction() {
      return (this.production?.detail_productions || [])
        .filter(dp => dp.stockable_type === 'GuanoType')
        .reduce((s, dp) => s + Number(dp.weight || 0), 0);
    },
    vpEquilibrium() {
      return Math.round((this.vpFrozenProduction + this.vpGuanoProduction - this.vpFreshReception) * 100) / 100;
    },
    balanceDonutSeries() {
      return [
        Math.round(this.vpFreshReception * 100) / 100,
        Math.round(this.vpFrozenProduction * 100) / 100,
        Math.round(this.vpGuanoProduction * 100) / 100,
      ];
    },
    balanceDonutOptions() {
      return {
        chart: { type: 'donut', fontFamily: 'Inter, sans-serif', background: 'transparent' },
        labels: [this.$t('fresh_reception'), this.$t('frozen_production'), this.$t('guano_production')],
        colors: ['#42A5F5', '#AB47BC', '#8D6E63'],
        legend: { position: 'bottom', fontSize: '11px', fontWeight: 600 },
        dataLabels: { enabled: true, formatter: (val) => Math.round(val) + '%', style: { fontSize: '11px', fontWeight: 700 } },
        tooltip: { y: { formatter: (v) => this.main.formatDisplayNumber(v) + ' Kg' } },
        plotOptions: { pie: { donut: { size: '60%' } } },
        theme: { mode: this.main.is_dark ? 'dark' : 'light' },
      };
    },
    fishProcessTypes() { return useFishProcessType().list; },
    vpProcessTypeStats() {
      const ptMap = {};
      const lang = this.lang;
      (this.production?.detail_productions || [])
        .filter(dp => dp.stockable_type === 'FishType' && dp.stockable && dp.stockable.type === 'frozen')
        .forEach(dp => {
          const ptId = dp.stockable.fish_process_type_id;
          if (!ptId) return;
          if (!ptMap[ptId]) {
            const pt = this.fishProcessTypes.find(p => p.id === ptId);
            ptMap[ptId] = { id: ptId, name: pt ? (pt[`name_${lang}`] || pt.name || `#${ptId}`) : `#${ptId}`, color: pt?.productivity_color || '#FF9800', productionWeight: 0, chargeWeight: 0 };
          }
          ptMap[ptId].productionWeight += Number(dp.weight || 0);
        });
      const charge = this.production?.charge;
      if (charge && charge.detail_charges) {
        charge.detail_charges
          .filter(dc => dc.stockable_type === 'FishType' && dc.stockable && dc.stockable.type === 'fresh')
          .forEach(dc => {
            const ptId = dc.stockable.fish_process_type_id;
            if (!ptId) return;
            if (!ptMap[ptId]) {
              const pt = this.fishProcessTypes.find(p => p.id === ptId);
              ptMap[ptId] = { id: ptId, name: pt ? (pt[`name_${lang}`] || pt.name || `#${ptId}`) : `#${ptId}`, color: pt?.productivity_color || '#FF9800', productionWeight: 0, chargeWeight: 0 };
            }
            ptMap[ptId].chargeWeight += Number(dc.weight || 0);
          });
      }
      return Object.values(ptMap).sort((a, b) => b.productionWeight - a.productionWeight);
    },
  },
  watch: {
    '$route.params.id'(newId, oldId) {
      if (newId && newId !== oldId) {
        this.fetchProduction();
      }
    },
  },
  mounted() {
    this.fishTypeStore.ensurePricesLoaded?.();
    this.guanoTypeStore.ensurePricesLoaded?.();
    this.fetchProduction();
    mitt.on('model-changed', this.onMC);
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    async fetchProduction(silent = false) {
      if (!silent) this.loading = true;
      try {
        const data = await fetchSingleRecordCoalesced(`/api/productions/${this.$route.params.id}`);
        this.production = data?.production || null;
      } catch (e) {
        console.error(e);
        if (!silent) this.production = null;
      }
      this.loading = false;
    },
    async copyTracking(val) {
      try {
        await navigator.clipboard.writeText(String(val));
        this.main.add_snackbar({ show: true, message: `${this.$t('tracking_number_copied')}: ${val}`, color: 'success' });
      } catch (e) {
        console.error(e);
      }
    },
    showSummarySnackbar({ isError = false, title = '', subtitle = '', weight = '', totalPrice = '' }) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, subtitle, weight, totalPrice };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
    },
    async confirmDelete() {
      if (!this.production?.id) return;
      this.deleting = true;
      const deletedId = Number(this.production.id);
      try {
        await axios.delete('/api/productions', { data: { ids: [deletedId] } });
        this.deleteDialog = false;
        this.main.add_snackbar({ show: true, message: this.$t('productions_deleted_successfully'), color: 'success' });
        mitt.emit('model-changed', { model: 'Production', action: 'deleted', record_id: deletedId, _local: true });
        this.$router.push({ name: 'production_list' });
      } catch (e) {
        console.error(e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('error'),
        });
      } finally {
        this.deleting = false;
      }
    },
    openCreateQc() {
      if (!this.canCreateQc) return;
      this.qcEditId = null;
      this.qcDialogOpen = true;
    },
    openEditQc(qcId) {
      if (!this.canViewQc && !this.canEditQc) return;
      this.qcEditId = qcId ?? null;
      this.qcDialogOpen = true;
    },
    async onQcMutated() {
      await this.fetchProduction(true);
    },
    printSingleQc(qc) {
      if (!qc) return;
      this.$refs.certPrint?.print(qc);
    },
    printAllQc() {
      if (!this.qualityControls.length) return;
      this.$refs.certPrint?.printAll();
    },
    async approveQc(qcOrId, status) {
      if (!this.canApproveQc) return;
      const qcId = typeof qcOrId === 'object' ? qcOrId?.id : qcOrId;
      if (!qcId) return;
      this.qcLoading = true;
      try {
        const res = await axios.post(`/api/quality-control/${qcId}/approve`, { approval_status: status });
        const updatedQc = res?.data?.quality_control || null;
        const refLabel = updatedQc?.reference_code || (typeof qcOrId === 'object' ? qcOrId?.reference_code : '') || `QC #${qcId}`;
        this.showSummarySnackbar({
          title: this.$t('qc_approval_updated'),
          subtitle: `${refLabel} · ${this.$t('qc_approval_' + status)}`,
        });
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'updated',
          record_id: Number(qcId),
          production_id: Number(this.production?.id || 0),
          record_data: updatedQc || undefined,
          _local: true,
        });
        await this.fetchProduction(true);
      } catch (e) {
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.qcLoading = false;
      }
    },
    getPkgDisplayName(pkg, fallbackId) {
      if (pkg) {
        return pkg[`name_${this.lang}`] || pkg.name_fr || pkg.name_en || pkg.name_es || pkg.name || `#${pkg.id || fallbackId}`;
      }
      const found = (this.auth.package_type?.list || []).find(p => Number(p.id) === Number(fallbackId));
      if (found) {
        return found[`name_${this.lang}`] || found.name_fr || found.name_en || found.name_es || found.name || `#${found.id}`;
      }
      return fallbackId ? `#${fallbackId}` : '-';
    },
    formatMultiplier(val) {
      const num = Number(val);
      if (!Number.isFinite(num)) return '1,00';
      return new Intl.NumberFormat('fr-FR', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 4,
      }).format(num);
    },
    getPkgRowConsumed(row) {
      if (!row) return 0;
      if (row.consumed_quantity != null && Number.isFinite(Number(row.consumed_quantity))) {
        return Number(row.consumed_quantity);
      }
      const boxes = Number(row.nbr_box) || 0;
      const mult = Number(row.multiplier ?? 1);
      return Math.round(boxes * (Number.isFinite(mult) && mult > 0 ? mult : 1) * 100) / 100;
    },
    scrollToPackagingSection() {
      const el = document.getElementById('vp-packaging-section');
      if (el) {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    },
    getDetailPriceMismatch(item) {
      void this.fishTypeStore.priceVersion;
      void this.guanoTypeStore.priceVersion;
      if (!item) return null;
      const st = String(item.stockable_type || '');
      const sid = Number(item.stockable_id ?? item.stockable?.id ?? 0);
      const isFish = st.includes('FishType') && sid > 0;
      const isGuano = !isFish && st.includes('GuanoType') && sid > 0;
      if (!isFish && !isGuano) return null;
      const hasEntered = item.unit_price !== null && item.unit_price !== undefined && item.unit_price !== '';
      const categoryId = this.production?.production_category_id != null && this.production.production_category_id !== ''
        ? Number(this.production.production_category_id)
        : null;
      if (isFish && this.fishTypeStore?.pricesLoaded && typeof this.fishTypeStore?.checkPriceMismatch === 'function') {
        const res = this.fishTypeStore.checkPriceMismatch(
          sid,
          'production',
          categoryId,
          this.productionDateStr,
          hasEntered ? Number(item.unit_price) : null
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (isGuano && this.guanoTypeStore?.pricesLoaded && typeof this.guanoTypeStore?.checkPriceMismatch === 'function') {
        const res = this.guanoTypeStore.checkPriceMismatch(
          sid,
          'production',
          categoryId,
          this.productionDateStr,
          hasEntered ? Number(item.unit_price) : null
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (item.expected_unit_price != null || item.price_mismatch) {
        const expected = item.expected_unit_price != null ? Number(item.expected_unit_price) : null;
        const diff = item.price_difference != null
          ? Number(item.price_difference)
          : (expected !== null && hasEntered ? Math.round((Number(item.unit_price) - expected) * 100) / 100 : null);
        return {
          expected,
          is_readonly: Boolean(item.price_rule_is_readonly),
          mismatch: Boolean(item.price_mismatch),
          diff,
          direction: item.price_mismatch_direction || (item.price_mismatch && diff != null ? (diff > 0 ? 'higher' : 'lower') : null),
          rule: null,
        };
      }
      return null;
    },
    getDetailRowProps({ item }) {
      const info = this.getDetailPriceMismatch(item);
      if (info && info.mismatch) {
        return { class: 'vp-detail-row--price-mismatch' };
      }
      return {};
    },
    formatSignedPriceDiff(diff) {
      if (diff === null || diff === undefined || !Number.isFinite(Number(diff))) return '0';
      const n = Number(diff);
      const sign = n > 0 ? '+' : n < 0 ? '-' : '';
      return `${sign}${this.main.formatDisplayNumber(Math.abs(n))}`;
    },
    scrollToDetailsTable() {
      const el = this.$refs.detailsSection;
      if (el && typeof el.scrollIntoView === 'function') {
        el.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    },
    getPkgRowUnitPrice(row) {
      if (!row) return 0;
      const direct = row.unit_price !== undefined && row.unit_price !== null ? Number(row.unit_price) : NaN;
      if (Number.isFinite(direct) && direct > 0) {
        return Math.round(direct * 100) / 100;
      }
      const pid = Number(row.package_type_id || 0);
      if (pid > 0) {
        const mapped = Number(this.packagingUnitPriceByPkgId.get(pid) || 0);
        if (Number.isFinite(mapped) && mapped > 0) {
          return Math.round(mapped * 100) / 100;
        }
      }
      const directTotal = row.total_cost !== undefined && row.total_cost !== null ? Number(row.total_cost) : NaN;
      const consumed = this.getPkgRowConsumed(row);
      if (Number.isFinite(directTotal) && directTotal > 0 && consumed > 0) {
        return Math.round((directTotal / consumed) * 100) / 100;
      }
      return 0;
    },
    getPkgRowTotalCost(row) {
      if (!row) return 0;
      const direct = row.total_cost !== undefined && row.total_cost !== null ? Number(row.total_cost) : NaN;
      if (Number.isFinite(direct) && direct > 0) {
        return Math.round(direct * 100) / 100;
      }
      const up = this.getPkgRowUnitPrice(row);
      if (up <= 0) return 0;
      return Math.round(this.getPkgRowConsumed(row) * up * 100) / 100;
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, requiresRefresh, isLocal } = extractWsPayload(d);
      const currentId = Number(this.$route.params.id);
      const isOwnActor = Boolean(
        isLocal ||
        d?._isOwnAction ||
        (d?.actor_id && Number(d.actor_id) === Number(this.auth.user?.id || 0))
      );

      if (model === 'QualityControl') {
        const prodId = Number(recordData?.production_id || d.production_id || 0);
        const matchesExistingQc = Number(recordId) > 0 && this.qualityControls.some(q => Number(q.id) === Number(recordId));
        if (prodId === currentId || matchesExistingQc) {
          await this.fetchProduction(true);
          if (!isOwnActor) {
            const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
            this.showSummarySnackbar({
              title: `${this.$t('realtime_sync')}: ${this.$t('quality_control')}`,
              subtitle: `${this.$t(actionKey)} ${recordData?.reference_code || ('#' + (recordId || currentId))}`,
            });
          }
        }
        return;
      }

      if (model === 'DetailProduction' || model === 'DetailProductionPackage') {
        const prodId = Number(recordData?.production_id || d.production_id || 0);
        const matchesExistingRow = model === 'DetailProductionPackage'
          ? (Number(recordId) > 0 && (this.production?.detail_production_packages || []).some(p => Number(p.id) === Number(recordId)))
          : (Number(recordId) > 0 && (this.production?.detail_productions || []).some(dp => Number(dp.id) === Number(recordId)));
        if (prodId === currentId || matchesExistingRow || !prodId) {
          await this.fetchProduction(true);
          if (!isOwnActor && this.production) {
            const labelKey = model === 'DetailProductionPackage' ? 'detail_package_section_title' : 'details';
            this.showSummarySnackbar({
              title: `${this.$t('realtime_sync')}: ${this.$t(labelKey)}`,
              subtitle: this.productionCategoryName || `#${currentId}`,
              weight: this.main.formatDisplayNumber(this.production.total_weight),
              totalPrice: this.main.formatDisplayNumber(this.production.total_price),
            });
          }
        }
        return;
      }

      if (model === 'DetailProductionCategory') {
        await this.fetchProduction(true);
        if (!isOwnActor && this.production) {
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('detail_production_category')}`,
            subtitle: `#${currentId}${this.productionCategoryName ? ' · ' + this.productionCategoryName : ''}`,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
        return;
      }

      if (model === 'PackageTypePrice') {
        await this.fetchProduction(true);
        if (!isOwnActor && this.production) {
          const actorName = d.actor_name || d.user_name || '';
          const subBase = `#${currentId}${this.productionCategoryName ? ' · ' + this.productionCategoryName : ''}`;
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('pkg_price_modal_title')}`,
            subtitle: actorName ? `${subBase} (${actorName})` : subBase,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
        return;
      }

      if (model === 'FishTypePrice') {
        await this.fetchProduction(true);
        if (!isOwnActor && this.production) {
          const actorName = d.actor_name || d.user_name || '';
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          const subBase = `#${currentId}${this.productionCategoryName ? ' · ' + this.productionCategoryName : ''}`;
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('fish_price_modal_title')}`,
            subtitle: actorName ? `${this.$t(actionKey)} · ${subBase} (${actorName})` : `${this.$t(actionKey)} · ${subBase}`,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
        return;
      }

      if (model === 'GuanoTypePrice') {
        await this.fetchProduction(true);
        if (!isOwnActor && this.production) {
          const actorName = d.actor_name || d.user_name || '';
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          const subBase = `#${currentId}${this.productionCategoryName ? ' · ' + this.productionCategoryName : ''}`;
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('guano_price_modal_title')}`,
            subtitle: actorName ? `${this.$t(actionKey)} · ${subBase} (${actorName})` : `${this.$t(actionKey)} · ${subBase}`,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
        return;
      }

      if (model !== 'Production') return;

      if (action === 'refresh' || (requiresRefresh && (!recordId || Number(recordId) === currentId))) {
        await this.fetchProduction(true);
        if (!isOwnActor && this.production) {
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('record_updated')} #${currentId}`,
            subtitle: this.productionCategoryName,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
        return;
      }

      if (Number(recordId) !== currentId) return;

      if (action === 'updated') {
        if (recordData && !recordData._ws_details_omitted && Array.isArray(recordData.detail_productions)) {
          this.production = recordData;
        } else {
          await this.fetchProduction(true);
        }
        if (!isOwnActor && this.production) {
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('record_updated')} #${currentId}`,
            subtitle: this.productionCategoryName,
            weight: this.main.formatDisplayNumber(this.production.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.production.total_price),
          });
        }
      } else if (action === 'deleted') {
        if (!isOwnActor) {
          this.main.add_snackbar({
            show: true,
            message: `${this.$t('realtime_sync')}: ${this.$t('record_deleted')} #${currentId}`,
            color: 'warning',
          });
          this.$router.push({ name: 'production_list' });
        }
      }
    },
  },
};
</script>

<style scoped>
.view-prod-card {
  border-radius: 20px !important;
  font-family: 'Inter', sans-serif;
  overflow: hidden;
}
.vp-hero {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%);
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
  min-height: 88px;
}
.vp-hero-glow {
  position: absolute;
  top: -60px;
  right: -40px;
  width: 240px;
  height: 240px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.18) 0%, rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.vp-hero-inner {
  position: relative;
  z-index: 1;
  padding: 20px 24px;
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
}
.vp-hero-icon {
  width: 48px;
  height: 48px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.vp-hero-title {
  font-size: 18px;
  font-weight: 800;
  letter-spacing: -0.2px;
}
.vp-hero-pkg-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 10px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(8px);
  -webkit-backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.34);
  color: #ffffff;
  font-size: 11.5px;
  font-weight: 700;
  line-height: 1.3;
  cursor: pointer;
  transition: background 0.16s ease, transform 0.16s ease;
}
.vp-hero-pkg-pill:hover {
  background: rgba(255, 255, 255, 0.28);
  transform: translateY(-1px);
}
.vp-hero-pkg-pill__sep {
  opacity: 0.65;
}
.vp-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 10px;
}
.vp-kpi-grid--has-pkg {
  grid-template-columns: repeat(5, minmax(0, 1fr));
}
@media (max-width: 1180px) {
  .vp-kpi-grid--has-pkg {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}
@media (max-width: 959.98px) {
  .vp-kpi-grid,
  .vp-kpi-grid--has-pkg {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (max-width: 599.98px) {
  .vp-kpi-grid,
  .vp-kpi-grid--has-pkg {
    grid-template-columns: 1fr;
  }
}
.vp-kpi-card {
  padding: 16px 14px;
  border-radius: 16px;
  border: 1px solid rgba(0, 137, 123, 0.18);
  background: rgba(var(--v-theme-surface), 0.72);
  backdrop-filter: blur(10px);
  text-align: center;
  height: 100%;
  transition: transform 0.18s ease, border-color 0.18s ease;
}
.vp-kpi-card--pkg {
  border-color: rgba(0, 137, 123, 0.36);
  background: linear-gradient(180deg, rgba(0, 137, 123, 0.08) 0%, rgba(var(--v-theme-surface), 0.85) 100%);
}
:deep(.v-theme--dark) .vp-kpi-card--pkg,
.v-theme--dark .vp-kpi-card--pkg {
  border-color: rgba(38, 166, 154, 0.44);
  background: linear-gradient(180deg, rgba(0, 137, 123, 0.18) 0%, rgba(var(--v-theme-surface), 0.9) 100%);
}
.vp-kpi-card:hover {
  transform: translateY(-2px);
  border-color: rgba(0, 137, 123, 0.4);
}
.vp-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 8px;
}
.vp-glass-panel {
  border-radius: 16px;
  border: 1px solid rgba(0, 137, 123, 0.16);
  background: rgba(var(--v-theme-surface), 0.75);
  backdrop-filter: blur(10px);
}
.vp-panel-title {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: rgba(var(--v-theme-on-surface), 0.7);
  display: flex;
  align-items: center;
}
.info-card {
  padding: 12px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  text-align: center;
}
.info-label {
  font-size: 11px;
  font-weight: 600;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: rgba(var(--v-theme-on-surface), 0.55);
}
.info-value {
  font-size: 15px;
  font-weight: 800;
  margin-top: 3px;
}
.vp-stat-panel {
  border: 1px solid rgba(0, 137, 123, 0.18);
  border-radius: 16px;
  padding: 14px;
  background: rgba(var(--v-theme-surface), 0.8);
  backdrop-filter: blur(8px);
}
.vp-stat-panel-header {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  opacity: 0.75;
  margin-bottom: 10px;
  display: flex;
  align-items: center;
}
.vp-stat-item {
  padding: 8px 10px;
  border-radius: 10px;
  background: rgba(0, 137, 123, 0.04);
  border: 1px solid rgba(0, 137, 123, 0.08);
}
.vp-pt-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  flex-shrink: 0;
}
.vp-skel-table {
  width: 100%;
  border-collapse: collapse;
}
.vp-skel-table th {
  padding: 14px 16px;
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.vp-skel-table td {
  padding: 14px 16px;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  vertical-align: middle;
}
.vp-skel-table tbody tr:last-child td {
  border-bottom: none;
}
.vp-donut-skel {
  width: 176px;
  height: 176px;
  -webkit-mask-image: radial-gradient(farthest-side, transparent calc(54% - 1px), #000 54%);
  mask-image: radial-gradient(farthest-side, transparent calc(54% - 1px), #000 54%);
}
.vp-pkg-accent {
  color: #00897B;
}
:deep(.v-theme--dark) .vp-pkg-accent,
.v-theme--dark .vp-pkg-accent {
  color: #4DB6AC;
}
.vp-pkg-total-row td {
  background: rgba(0, 137, 123, 0.07) !important;
  border-top: 1.5px solid rgba(0, 137, 123, 0.24) !important;
  padding-top: 10px !important;
  padding-bottom: 10px !important;
}
:deep(.v-theme--dark) .vp-pkg-total-row td,
.v-theme--dark .vp-pkg-total-row td {
  background: rgba(0, 137, 123, 0.16) !important;
  border-top-color: rgba(38, 166, 154, 0.36) !important;
}
.vp-pkg-summary-bar {
  background: rgba(0, 137, 123, 0.06);
}
:deep(.v-theme--dark) .vp-pkg-summary-bar,
.v-theme--dark .vp-pkg-summary-bar {
  background: rgba(0, 137, 123, 0.14);
}
.vp-pkg-stat-row {
  background: rgba(84, 110, 122, 0.08);
  border: 1px solid rgba(84, 110, 122, 0.14);
}
:deep(.v-theme--dark) .vp-pkg-stat-row,
.v-theme--dark .vp-pkg-stat-row {
  background: rgba(176, 190, 197, 0.09);
  border-color: rgba(176, 190, 197, 0.16);
}
.vp-secpkg-cost {
  color: #37474F;
}
:deep(.v-theme--dark) .vp-secpkg-cost,
.v-theme--dark .vp-secpkg-cost {
  color: #CFD8DC;
}
.vp-price-mismatch-alert {
  border: 1px solid rgba(245, 158, 11, 0.35);
}
:deep(.vp-detail-row--price-mismatch) {
  background: rgba(245, 158, 11, 0.08) !important;
  box-shadow: inset 3px 0 0 #F59E0B;
}
:global(.v-theme--dark) .view-prod-card :deep(.vp-detail-row--price-mismatch) {
  background: rgba(245, 158, 11, 0.15) !important;
}
</style>
