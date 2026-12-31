<template>
  <v-card class="view-charge-card" elevation="0">
    <!-- Futuristic Command-Center Hero -->
    <div class="vc-hero">
      <div class="vc-hero-glow"></div>
      <div class="vc-hero-inner">
        <div class="d-flex align-center ga-4 flex-wrap">
          <div class="vc-hero-icon">
            <v-icon size="28" color="white">mdi-receipt-text-outline</v-icon>
          </div>
          <div>
            <div class="d-flex align-center flex-wrap ga-2">
              <span class="vc-hero-title">{{ $t('view_charge') }} #{{ charge?.id || $route.params.id }}</span>
              <v-chip v-if="chargeCategoryName" size="x-small" color="white" variant="tonal" class="font-weight-bold">
                {{ chargeCategoryName }}
              </v-chip>
              <v-chip
                v-if="charge && isInvoiced"
                size="x-small"
                color="#E65100"
                variant="elevated"
                prepend-icon="mdi-check-decagram"
                class="font-weight-bold text-white cursor-pointer"
                @click="goToSupplierInvoice"
              >
                {{ $t('invoiced') }}{{ invoiceLabel ? ` · ${invoiceLabel}` : '' }}
              </v-chip>
              <v-chip
                v-else-if="charge"
                size="x-small"
                color="white"
                variant="outlined"
                prepend-icon="mdi-clock-outline"
                class="font-weight-bold"
              >
                {{ $t('not_invoiced') }}
              </v-chip>
              <v-chip
                v-if="charge?.production?.id"
                size="x-small"
                color="#00897B"
                variant="elevated"
                prepend-icon="mdi-factory"
                class="font-weight-bold text-white cursor-pointer"
                @click="$router.push({ name: 'view_production', params: { id: charge.production.id } })"
              >
                {{ $t('production') }} #{{ charge.production.id }}
              </v-chip>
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
              <span v-if="charge"><v-icon size="13" class="mr-1">mdi-calendar</v-icon>{{ main.formateDate(charge.date) }}</span>
              <span v-if="supplierNames.length"><v-icon size="13" class="mr-1">mdi-truck-delivery</v-icon>{{ supplierNames.join(', ') }}</span>
            </div>
          </div>
        </div>

        <!-- Hero Toolbar Icon Actions -->
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn icon variant="tonal" color="white" size="small" @click="$router.push({ name: 'list_charge' })">
            <v-icon size="18">mdi-arrow-left</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('back') }}</v-tooltip>
          </v-btn>

          <span v-if="charge && canEdit">
            <v-btn
              icon
              variant="tonal"
              color="white"
              size="small"
              :disabled="isInvoiced"
              @click="$router.push({ name: 'edit_charge', params: { id: charge.id } })"
            >
              <v-icon size="18">mdi-pencil-outline</v-icon>
            </v-btn>
            <v-tooltip activator="parent" location="bottom">
              {{ isInvoiced ? $t('charge_locked_by_invoice') : $t('edit') }}
            </v-tooltip>
          </span>

          <span v-if="charge && canDelete">
            <v-btn
              icon
              variant="tonal"
              color="white"
              size="small"
              :disabled="isInvoiced"
              @click="deleteDialog = true"
            >
              <v-icon size="18">mdi-delete-outline</v-icon>
            </v-btn>
            <v-tooltip activator="parent" location="bottom">
              {{ isInvoiced ? $t('charge_locked_by_invoice') : $t('delete') }}
            </v-tooltip>
          </span>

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

          <v-btn v-if="charge" icon variant="tonal" color="white" size="small" @click="issueDialog = true">
            <v-icon size="18">mdi-flag-outline</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('record_issues') }}</v-tooltip>
          </v-btn>

          <v-btn v-if="charge" icon variant="tonal" color="white" size="small" @click="auditDialog = true">
            <v-icon size="18">mdi-history</v-icon>
            <v-tooltip activator="parent" location="bottom">{{ $t('audit_log') }}</v-tooltip>
          </v-btn>

          <v-btn
            v-if="charge && canViewReminders"
            variant="tonal"
            color="white"
            size="small"
            rounded="pill"
            prepend-icon="mdi-bell-ring-outline"
            class="text-none font-weight-bold"
            @click="$router.push({ name: 'list_charge', query: { tab: 'reminders' } })"
          >
            {{ $t('my_reminders') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Dialogs -->
    <AuditLogDialog v-model="auditDialog" auditable-type="Charge" :auditable-id="Number($route.params.id)" module-color="#42A5F5" />
    <RecordIssueDialog v-model="issueDialog" record-type="Charge" :record-id="Number($route.params.id)" module-color="#42A5F5" />
    <QualityControlDialog
      v-if="canViewQc || canCreateQc"
      v-model="qcDialogOpen"
      source-type="charge"
      :source-record="charge"
      :initial-qc-id="qcEditId"
      @update:model-value="v => { if (!v) qcEditId = null; }"
      @saved="onQcMutated"
      @deleted="onQcMutated"
    />
    <QcCertificatePrint
      v-if="canViewQc"
      ref="certPrint"
      source-type="charge"
      :source-record="charge"
      :quality-controls="qualityControls"
    />

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl pa-2">
        <v-card-title class="d-flex align-center ga-2 text-error font-weight-bold">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          {{ $t('delete') }} #{{ charge?.id }}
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
      <!-- KPI Telemetry Cards Skeleton (6 cards matching lg="2") -->
      <v-row dense>
        <v-col cols="12" sm="6" md="4" lg="2" v-for="k in 6" :key="'vc-skel-' + k">
          <div class="vc-kpi-card d-flex flex-column align-center">
            <div class="skel-bone mb-2" style="width: 34px; height: 34px; border-radius: 10px;"></div>
            <div class="skel-bone" style="width: 60%; height: 11px; margin-top: 2px;"></div>
            <div class="skel-bone" style="width: 75%; height: 18px; margin-top: 6px;"></div>
          </div>
        </v-col>
      </v-row>

      <!-- Logistics Context & Tracking Grid Skeleton -->
      <v-row dense class="mt-4">
        <v-col cols="12" md="6">
          <div class="vc-glass-panel pa-4 h-100">
            <div class="d-flex align-center ga-2 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 148px; height: 12px;"></div>
            </div>
            <v-row dense>
              <v-col cols="6" sm="4" v-for="m in 5" :key="'vc-log-skel-' + m">
                <div class="d-flex flex-column ga-2 py-1">
                  <div class="skel-bone" style="width: 58%; height: 10px;"></div>
                  <div class="skel-bone" style="width: 82%; height: 14px;"></div>
                </div>
              </v-col>
            </v-row>
          </div>
        </v-col>

        <v-col cols="12" md="6">
          <div class="vc-glass-panel pa-4 h-100">
            <div class="d-flex align-center ga-2 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 168px; height: 12px;"></div>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <div class="skel-bone skel-pill" style="width: 96px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 108px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 88px; height: 26px;"></div>
            </div>
            <div class="d-flex align-center ga-2 mt-4 mb-3">
              <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 5px;"></div>
              <div class="skel-bone" style="width: 142px; height: 12px;"></div>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <div class="skel-bone skel-pill" style="width: 92px; height: 26px;"></div>
              <div class="skel-bone skel-pill" style="width: 104px; height: 26px;"></div>
            </div>
          </div>
        </v-col>
      </v-row>

      <!-- Warehouse Flow Summary Bar Skeleton -->
      <div class="vc-glass-panel pa-4 mt-4">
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
        <div class="vc-glass-panel rounded-xl overflow-hidden">
          <div class="overflow-x-auto">
            <table class="vc-skel-table">
              <thead>
                <tr>
                  <th class="text-start"><div class="skel-bone" style="width: 90px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 68px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 52px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 56px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 64px; height: 11px;"></div></th>
                  <th class="text-end"><div class="skel-bone" style="width: 72px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 74px; height: 11px;"></div></th>
                  <th class="text-center"><div class="skel-bone" style="width: 68px; height: 11px;"></div></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in 5" :key="'vc-tbl-skel-' + r">
                  <td class="text-start"><div class="skel-bone" style="width: 140px; height: 13px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill" style="width: 74px; height: 20px;"></div></td>
                  <td class="text-center"><div class="skel-bone skel-pill" style="width: 58px; height: 20px;"></div></td>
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
    </v-card-text>

    <!-- Loaded Content -->
    <v-card-text v-else-if="charge" class="pa-4 pa-md-6">
      <!-- KPI Telemetry Cards -->
      <v-row dense>
        <v-col cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(66, 165, 245, 0.12); color: #42A5F5;">
              <v-icon size="20" color="#42A5F5">mdi-weight-kilogram</v-icon>
            </div>
            <div class="info-label">{{ $t('total_weight') }}</div>
            <div class="info-value">{{ main.formatDisplayNumber(charge.total_weight) }} Kg</div>
          </div>
        </v-col>

        <v-col cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(66, 165, 245, 0.12); color: #42A5F5;">
              <v-icon size="20" color="#42A5F5">mdi-scale-balance</v-icon>
            </div>
            <div class="info-label">{{ $t('total_weight_invoice') }}</div>
            <div class="info-value">{{ main.formatDisplayNumber(charge.total_weight_invoice ?? charge.total_weight) }} Kg</div>
          </div>
        </v-col>

        <v-col cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(76, 175, 80, 0.12); color: #4CAF50;">
              <v-icon size="20" color="success">mdi-cash</v-icon>
            </div>
            <div class="info-label">{{ hasTva ? $t('subtotal_ht') : $t('total_price') }}</div>
            <div class="info-value text-success">{{ main.formatDisplayNumber(charge.total_price) }} {{ main.currency }}</div>
          </div>
        </v-col>

        <v-col v-if="hasTva" cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(230, 81, 0, 0.12); color: #E65100;">
              <v-icon size="20" color="#E65100">mdi-percent-outline</v-icon>
            </div>
            <div class="info-label">{{ $t('tva_amount') }} ({{ Number(charge.tva_rate || 0) }}%)</div>
            <div class="info-value" style="color: #E65100">{{ main.formatDisplayNumber(tvaAmount) }} {{ main.currency }}</div>
          </div>
        </v-col>

        <v-col v-if="hasTva" cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(230, 81, 0, 0.12); color: #E65100;">
              <v-icon size="20" color="#E65100">mdi-cash-check</v-icon>
            </div>
            <div class="info-label">{{ $t('total_ttc') }}</div>
            <div class="info-value" style="color: #E65100">{{ main.formatDisplayNumber(totalTtc) }} {{ main.currency }}</div>
          </div>
        </v-col>

        <v-col cols="12" sm="6" md="4" lg="2">
          <div class="vc-kpi-card">
            <div class="vc-kpi-icon" style="background: rgba(66, 165, 245, 0.12); color: #42A5F5;">
              <v-icon size="20" color="#42A5F5">mdi-calculator-variant-outline</v-icon>
            </div>
            <div class="info-label">{{ $t('avg_price_per_kg') }}</div>
            <div class="info-value">{{ main.formatDisplayNumber(avgUnitPrice) }} {{ main.currency }}/Kg</div>
          </div>
        </v-col>
      </v-row>

      <!-- Logistics Context & Tracking Grid -->
      <v-row dense class="mt-4">
        <v-col cols="12" md="6">
          <div class="vc-glass-panel pa-4 h-100">
            <div class="vc-panel-title">
              <v-icon size="18" color="#42A5F5" class="mr-2">mdi-compass-outline</v-icon>
              {{ $t('operations_logistics') }}
            </div>
            <v-row dense class="mt-2">
              <v-col cols="6" sm="4" v-if="supplierNames.length">
                <div class="info-label">{{ $t('suppliers') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ supplierNames.join(', ') }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="charge.fishery">
                <div class="info-label">{{ $t('fishery') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ charge.fishery.name }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="charge.ship">
                <div class="info-label">{{ $t('ship') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ charge.ship.name }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="charge.origin">
                <div class="info-label">{{ $t('origin') }}</div>
                <div class="text-body-2 font-weight-bold mt-1">{{ charge.origin.name }}</div>
              </v-col>
              <v-col cols="6" sm="4" v-if="truckLabels.length">
                <div class="info-label">{{ $t('trucks') }}</div>
                <div class="d-flex flex-wrap ga-1 mt-1">
                  <v-chip v-for="t in truckLabels" :key="t" size="x-small" color="#42A5F5" variant="tonal">{{ t }}</v-chip>
                </div>
              </v-col>
              <v-col cols="12" v-if="charge.description">
                <div class="info-label">{{ $t('description') }}</div>
                <div class="text-body-2 mt-1 text-medium-emphasis">{{ charge.description }}</div>
              </v-col>
            </v-row>
          </div>
        </v-col>

        <v-col cols="12" md="6">
          <div class="vc-glass-panel pa-4 h-100">
            <div class="vc-panel-title">
              <v-icon size="18" color="#42A5F5" class="mr-2">mdi-barcode-scan</v-icon>
              {{ $t('reception_tracking_number') }}
            </div>
            <div v-if="charge.reception_tracking_number?.length" class="d-flex flex-wrap ga-2 mt-2">
              <v-chip
                v-for="tn in charge.reception_tracking_number"
                :key="'rec-' + tn"
                color="#42A5F5"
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

            <template v-if="charge.tracking_onp_numbers?.length">
              <div class="vc-panel-title mt-4">
                <v-icon size="18" color="#42A5F5" class="mr-2">mdi-tag-text-outline</v-icon>
                {{ $t('tracking_onp_numbers') }}
              </div>
              <div class="d-flex flex-wrap ga-2 mt-2">
                <v-chip
                  v-for="onp in charge.tracking_onp_numbers"
                  :key="'onp-' + onp"
                  color="#42A5F5"
                  variant="outlined"
                  size="small"
                  append-icon="mdi-content-copy"
                  class="cursor-pointer font-weight-bold"
                  @click="copyTracking(onp)"
                >
                  {{ onp }}
                </v-chip>
              </div>
            </template>
          </div>
        </v-col>
      </v-row>

      <!-- Warehouse Flow Summary -->
      <div v-if="warehouseFlow.warehouses.length || warehouseFlow.stockIn > 0 || warehouseFlow.stockOut > 0" class="vc-glass-panel pa-4 mt-4">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="vc-panel-title mb-0">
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
          <v-icon size="20" color="#42A5F5" class="mr-2">mdi-table</v-icon>
          {{ $t('details') }}
          <v-chip size="x-small" color="#42A5F5" variant="tonal" class="ml-2 font-weight-bold">
            {{ (charge.detail_charges || []).length }}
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
          class="mb-3 vc-price-mismatch-alert"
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
              :key="'vc-pm-' + mi"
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
          :items="charge.detail_charges || []"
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
          <template v-slot:[`item.weight_invoice`]="{ item }">
            <span>{{ item.weight_invoice != null ? main.formatDisplayNumber(item.weight_invoice) + ' Kg' : '-' }}</span>
          </template>
          <template v-slot:[`item.unit_price`]="{ item }">
            <div class="d-inline-flex align-center justify-end ga-1 flex-wrap">
              <span class="fnm-currency-num">{{ item.unit_price != null ? main.formatDisplayNumber(item.unit_price) : '-' }}</span>
              <template v-for="pInfo in [getDetailPriceMismatch(item)]" :key="'vc-up-' + (item.id || item.stockable_id)">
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
                    <v-icon v-bind="lockTip" size="13" color="#42A5F5">mdi-lock-outline</v-icon>
                  </template>
                  <span>{{ (item.price_rule_source === 'package' || String(item.stockable_type || '').includes('PackageType')) ? $t('pkg_price_readonly_locked_hint') : ((item.price_rule_source === 'guano' || String(item.stockable_type || '').includes('GuanoType')) ? $t('guano_price_readonly_locked_hint') : $t('fish_price_readonly_locked_hint')) }}</span>
                </v-tooltip>
              </template>
            </div>
          </template>
          <template v-slot:[`item.total_price`]="{ item }">
            <span class="font-weight-bold text-success">{{ item.total_price ? main.formatDisplayNumber(item.total_price) + ' ' + main.currency : '-' }}</span>
          </template>
          <template v-slot:[`item.truck`]="{ item }">
            <v-chip v-if="item.truck" size="x-small" color="#42A5F5" variant="tonal">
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

      <!-- Quality Control Section -->
      <div v-if="showQualityControlSection" class="mt-5">
        <QcRecordSummaryPanel
          source-type="charge"
          :source-record="charge"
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
      <p class="text-body-1 text-medium-emphasis">{{ $t('charge_not_found_hint') }}</p>
      <v-btn variant="tonal" color="#42A5F5" class="mt-3" prepend-icon="mdi-arrow-left" @click="$router.push({ name: 'list_charge' })">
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
      <v-progress-linear :model-value="snackbarProgress" color="#42A5F5" height="3" class="mb-2" rounded />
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
          <v-icon size="14" color="#42A5F5" class="mr-1">mdi-weight-kilogram</v-icon>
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
</template>

<script>
import axios from 'axios';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useChargeCategory } from '@/stores/ChargeCategory';
import { usePackageType } from '@/stores/PackageType';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import mitt from '@/plugins/mitt.js';
import { fetchSingleRecordCoalesced, extractWsPayload } from '@/utils/wsTablePatch.js';
import AuditLogDialog from '@/components/shared/AuditLogDialog.vue';
import RecordIssueDialog from '@/components/shared/RecordIssueDialog.vue';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import QcRecordSummaryPanel from '@/components/quality_control/QcRecordSummaryPanel.vue';
import QcCertificatePrint from '@/components/quality_control/QcCertificatePrint.vue';

export default {
  name: 'ViewCharge',
  components: { AuditLogDialog, RecordIssueDialog, QualityControlDialog, QcRecordSummaryPanel, QcCertificatePrint },
  data() {
    return {
      charge: null,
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
    packageTypeStore() { return usePackageType(); },
    fishTypeStore() { return useFishType(); },
    guanoTypeStore() { return useGuanoType(); },
    lang() { return this.main.lang?.code || 'en'; },
    chargeCategoryId() {
      return this.charge?.charge_category_id ?? this.charge?.charge_category?.id ?? null;
    },
    chargeDateStr() {
      const raw = this.charge?.date;
      if (!raw) return '';
      return typeof raw === 'string' ? raw.slice(0, 10) : '';
    },
    priceMismatchItems() {
      void this.packageTypeStore.priceVersion;
      void this.fishTypeStore.priceVersion;
      void this.guanoTypeStore.priceVersion;
      const details = this.charge?.detail_charges || [];
      const out = [];
      for (const d of details) {
        const info = this.getDetailPriceMismatch(d);
        if (!info || !info.mismatch) continue;
        const st = String(d.stockable_type || '');
        const articleType = st.includes('PackageType')
          ? 'PackageType'
          : (st.includes('GuanoType') ? 'GuanoType' : 'FishType');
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
      const allLoaded = Boolean(
        this.packageTypeStore?.pricesLoaded
        && this.fishTypeStore?.pricesLoaded
        && this.guanoTypeStore?.pricesLoaded
      );
      if (!allLoaded) {
        if (this.charge?.has_price_mismatch) {
          return Number(this.charge.price_mismatch_count || 1);
        }
        if (!this.packageTypeStore?.pricesLoaded && this.charge?.has_package_price_mismatch) {
          return Number(this.charge.package_price_mismatch_count || 1);
        }
        if (!this.fishTypeStore?.pricesLoaded && this.charge?.has_fish_price_mismatch) {
          return Number(this.charge.fish_price_mismatch_count || 1);
        }
        if (!this.guanoTypeStore?.pricesLoaded && this.charge?.has_guano_price_mismatch) {
          return Number(this.charge.guano_price_mismatch_count || 1);
        }
      }
      return 0;
    },
    canEdit() { return this.auth.hasPermission('charges.edit'); },
    canDelete() { return this.auth.hasPermission('charges.delete'); },
    canViewReminders() { return this.auth.hasPermission('charges.view'); },
    canViewQc() { return this.auth.hasPermission('quality_control.view'); },
    canCreateQc() { return this.auth.hasPermission('quality_control.create'); },
    canEditQc() { return this.auth.hasPermission('quality_control.edit'); },
    canApproveQc() { return this.auth.hasPermission('quality_control.edit') || this.auth.hasPermission('quality_control.manage'); },
    qualityControls() {
      if (Array.isArray(this.charge?.quality_controls)) return this.charge.quality_controls.filter(Boolean);
      if (this.charge?.quality_control && typeof this.charge.quality_control === 'object') return [this.charge.quality_control];
      return [];
    },
    categoryEnableQualityControl() {
      const catId = this.charge?.charge_category_id || this.charge?.charge_category?.id;
      const storeCat = (useChargeCategory().list || []).find(c => Number(c.id) === Number(catId));
      if (storeCat && storeCat.enable_quality_control !== undefined) {
        return Boolean(storeCat.enable_quality_control);
      }
      return Boolean(this.charge?.charge_category?.enable_quality_control);
    },
    showQualityControlSection() {
      return Boolean(this.canViewQc && (this.categoryEnableQualityControl || this.qualityControls.length > 0));
    },
    isInvoiced() {
      return Boolean(this.charge?.invoice_id || this.charge?.supplier_invoice?.id);
    },
    invoiceLabel() {
      const inv = this.charge?.supplier_invoice;
      return inv?.invoice_tracking_number || inv?.tracking_number || (this.charge?.invoice_id ? `#${this.charge.invoice_id}` : '');
    },
    chargeCategoryName() {
      const c = this.charge?.charge_category;
      if (c) return c[`name_${this.lang}`] || c.name || '';
      return this.charge?.charge_category_id ? this.main.getChargeCategoryName(this.charge.charge_category_id) : '';
    },
    supplierNames() {
      if (Array.isArray(this.charge?.suppliers) && this.charge.suppliers.length) {
        return this.charge.suppliers.map(s => s.name).filter(Boolean);
      }
      if (this.charge?.supplier?.name) return [this.charge.supplier.name];
      return [];
    },
    truckLabels() {
      if (!Array.isArray(this.charge?.trucks)) return [];
      return this.charge.trucks.map(t => t.registration_plate || t.name || `#${t.id}`).filter(Boolean);
    },
    hasTva() {
      return Number(this.charge?.tva_rate || 0) > 0 || Number(this.charge?.tva_amount || 0) > 0 || this.charge?.total_ttc != null;
    },
    tvaAmount() {
      if (this.charge?.tva_amount != null) return Number(this.charge.tva_amount);
      return (Number(this.charge?.total_price || 0) * Number(this.charge?.tva_rate || 0)) / 100;
    },
    totalTtc() {
      if (this.charge?.total_ttc != null) return Number(this.charge.total_ttc);
      return Number(this.charge?.total_price || 0) + this.tvaAmount;
    },
    avgUnitPrice() {
      const w = Number(this.charge?.total_weight || 0);
      const p = Number(this.charge?.total_price || 0);
      return w > 0 ? p / w : 0;
    },
    warehouseFlow() {
      const details = this.charge?.detail_charges || [];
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
      const details = this.charge?.detail_charges || [];
      const h = [
        { title: this.$t('type_article'), key: 'article', align: 'start', sortable: false },
      ];
      if (details.some(d => d.package_type_id || d.nbr_box != null)) {
        h.push({ title: this.$t('package_type'), key: 'package_type', align: 'center', sortable: false });
        h.push({ title: this.$t('nbr_boxes'), key: 'nbr_box', align: 'center' });
      }
      h.push({ title: this.$t('weight'), key: 'weight', align: 'end' });
      if (details.some(d => d.weight_invoice != null)) {
        h.push({ title: this.$t('weight_invoice'), key: 'weight_invoice', align: 'end' });
      }
      h.push({ title: this.$t('unit_price'), key: 'unit_price', align: 'end' });
      h.push({ title: this.$t('total_price'), key: 'total_price', align: 'end' });
      if (details.some(d => d.truck_id || d.truck)) {
        h.push({ title: this.$t('truck'), key: 'truck', align: 'center', sortable: false });
      }
      h.push({ title: this.$t('warehouse'), key: 'warehouse', align: 'center', sortable: false });
      h.push({ title: this.$t('warehouse_operation'), key: 'warehouse_operation', align: 'center', sortable: false });
      return h;
    },
  },
  watch: {
    '$route.params.id'(newId, oldId) {
      if (newId && newId !== oldId) {
        this.fetchCharge();
      }
    },
  },
  mounted() {
    this.packageTypeStore.ensurePricesLoaded?.();
    this.fishTypeStore.ensurePricesLoaded?.();
    this.guanoTypeStore.ensurePricesLoaded?.();
    this.fetchCharge();
    mitt.on('model-changed', this.onMC);
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    async fetchCharge(silent = false) {
      if (!silent) this.loading = true;
      try {
        const data = await fetchSingleRecordCoalesced(`/api/charge/${this.$route.params.id}`);
        this.charge = data?.charge || null;
      } catch (e) {
        console.error(e);
        if (!silent) this.charge = null;
      }
      this.loading = false;
    },
    getDetailPriceMismatch(item) {
      void this.packageTypeStore.priceVersion;
      void this.fishTypeStore.priceVersion;
      void this.guanoTypeStore.priceVersion;
      if (!item) return null;
      const st = String(item.stockable_type || '');
      const sid = Number(item.stockable_id ?? item.stockable?.id ?? 0);
      const isPkg = st.includes('PackageType') && sid > 0;
      const isFish = !isPkg && st.includes('FishType') && sid > 0;
      const isGuano = !isPkg && !isFish && st.includes('GuanoType') && sid > 0;
      if (!isPkg && !isFish && !isGuano) return null;
      const hasEntered = item.unit_price !== null && item.unit_price !== undefined && item.unit_price !== '';
      if (isPkg && this.packageTypeStore?.pricesLoaded && typeof this.packageTypeStore?.checkPriceMismatch === 'function') {
        const res = this.packageTypeStore.checkPriceMismatch(
          sid,
          this.chargeDateStr,
          'purchase_unit_price',
          hasEntered ? Number(item.unit_price) : null
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (isFish && this.fishTypeStore?.pricesLoaded && typeof this.fishTypeStore?.checkPriceMismatch === 'function') {
        const res = this.fishTypeStore.checkPriceMismatch(
          sid,
          'charge',
          this.chargeCategoryId,
          this.chargeDateStr,
          hasEntered ? Number(item.unit_price) : null
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (isGuano && this.guanoTypeStore?.pricesLoaded && typeof this.guanoTypeStore?.checkPriceMismatch === 'function') {
        const res = this.guanoTypeStore.checkPriceMismatch(
          sid,
          'charge',
          this.chargeCategoryId,
          this.chargeDateStr,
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
        return { class: 'vc-detail-row--price-mismatch' };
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
    goToSupplierInvoice() {
      const invId = this.charge?.invoice_id || this.charge?.supplier_invoice?.id;
      if (invId) {
        this.$router.push({ name: 'view_supplier_invoice', query: { ids: [invId] } });
      }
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
      if (!this.charge?.id || this.isInvoiced) return;
      this.deleting = true;
      const deletedId = Number(this.charge.id);
      try {
        await axios.delete('/api/charge', { data: { ids: [deletedId] } });
        this.deleteDialog = false;
        this.main.add_snackbar({ show: true, message: this.$t('charges_deleted_successfully'), color: 'success' });
        mitt.emit('model-changed', { model: 'Charge', action: 'deleted', record_id: deletedId, _local: true });
        this.$router.push({ name: 'list_charge' });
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
      await this.fetchCharge(true);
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
          charge_id: Number(this.charge?.id || 0),
          record_data: updatedQc || undefined,
          _local: true,
        });
        await this.fetchCharge(true);
      } catch (e) {
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.qcLoading = false;
      }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isLocal } = extractWsPayload(d);
      const currentId = Number(this.$route.params.id);

      if (model === 'PackageTypePrice') {
        await this.fetchCharge(true);
        if (!isLocal) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('pkg_price_modal_title')}`,
            subtitle: this.$t(actionKey),
          });
        }
        return;
      }

      if (model === 'FishTypePrice') {
        await this.fetchCharge(true);
        if (!isLocal) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('fish_price_modal_title')}`,
            subtitle: this.$t(actionKey),
          });
        }
        return;
      }

      if (model === 'GuanoTypePrice') {
        await this.fetchCharge(true);
        if (!isLocal) {
          const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('guano_price_modal_title')}`,
            subtitle: this.$t(actionKey),
          });
        }
        return;
      }

      if (model === 'QualityControl') {
        const chargeId = Number(recordData?.charge_id || d.charge_id || 0);
        const matchesExistingQc = Number(recordId) > 0 && this.qualityControls.some(q => Number(q.id) === Number(recordId));
        if (chargeId === currentId || matchesExistingQc) {
          await this.fetchCharge(true);
          if (!isLocal) {
            const actionKey = action === 'created' ? 'record_created' : action === 'deleted' ? 'record_deleted' : 'record_updated';
            this.showSummarySnackbar({
              title: `${this.$t('realtime_sync')}: ${this.$t('quality_control')}`,
              subtitle: `${this.$t(actionKey)} ${recordData?.reference_code || ('#' + (recordId || currentId))}`,
            });
          }
        }
        return;
      }

      if (model !== 'Charge' || Number(recordId) !== currentId) return;

      if (action === 'updated') {
        if (recordData && !recordData._ws_details_omitted && Array.isArray(recordData.detail_charges)) {
          this.charge = recordData;
        } else {
          await this.fetchCharge(true);
        }
        if (!isLocal && this.charge) {
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('record_updated')} #${currentId}`,
            subtitle: this.chargeCategoryName,
            weight: this.main.formatDisplayNumber(this.charge.total_weight),
            totalPrice: this.main.formatDisplayNumber(this.charge.total_price),
          });
        }
      } else if (action === 'deleted') {
        if (!isLocal) {
          this.main.add_snackbar({
            show: true,
            message: `${this.$t('realtime_sync')}: ${this.$t('record_deleted')} #${currentId}`,
            color: 'warning',
          });
          this.$router.push({ name: 'list_charge' });
        }
      }
    },
  },
};
</script>

<style scoped>
.view-charge-card {
  border-radius: 20px !important;
  font-family: 'Inter', sans-serif;
  overflow: hidden;
}
.vc-hero {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
  border-radius: inherit;
  border-bottom-left-radius: 0;
  border-bottom-right-radius: 0;
  min-height: 88px;
}
.vc-hero-glow {
  position: absolute;
  top: -60px;
  right: -40px;
  width: 240px;
  height: 240px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.18) 0%, rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.vc-hero-inner {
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
.vc-hero-icon {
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
.vc-hero-title {
  font-size: 18px;
  font-weight: 800;
  letter-spacing: -0.2px;
}
.vc-kpi-card {
  padding: 16px 14px;
  border-radius: 16px;
  border: 1px solid rgba(66, 165, 245, 0.18);
  background: rgba(var(--v-theme-surface), 0.72);
  backdrop-filter: blur(10px);
  text-align: center;
  height: 100%;
  transition: transform 0.18s ease, border-color 0.18s ease;
}
.vc-kpi-card:hover {
  transform: translateY(-2px);
  border-color: rgba(66, 165, 245, 0.4);
}
.vc-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  margin-bottom: 8px;
}
.vc-glass-panel {
  border-radius: 16px;
  border: 1px solid rgba(66, 165, 245, 0.16);
  background: rgba(var(--v-theme-surface), 0.75);
  backdrop-filter: blur(10px);
}
.vc-panel-title {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  color: rgba(var(--v-theme-on-surface), 0.7);
  display: flex;
  align-items: center;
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
.vc-skel-table {
  width: 100%;
  border-collapse: collapse;
}
.vc-skel-table th {
  padding: 14px 16px;
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.vc-skel-table td {
  padding: 14px 16px;
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  vertical-align: middle;
}
.vc-skel-table tbody tr:last-child td {
  border-bottom: none;
}
.vc-price-mismatch-alert {
  border: 1px solid rgba(245, 158, 11, 0.35);
}
:deep(.vc-detail-row--price-mismatch) {
  background: rgba(245, 158, 11, 0.08) !important;
  box-shadow: inset 3px 0 0 #F59E0B;
}
:global(.v-theme--dark) .view-charge-card :deep(.vc-detail-row--price-mismatch) {
  background: rgba(245, 158, 11, 0.15) !important;
}
</style>
