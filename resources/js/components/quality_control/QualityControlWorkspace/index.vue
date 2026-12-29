<template>
  <v-card class="qcw-card" elevation="0">
    <!-- Petrol-Cyan Hero Header -->
    <div class="qcw-hero">
      <div class="qcw-hero-glow"></div>
      <div class="qcw-hero-inner">
        <div class="d-flex align-center ga-4 flex-wrap">
          <div class="qcw-hero-icon">
            <v-icon size="28" color="white">mdi-clipboard-check-outline</v-icon>
          </div>
          <div>
            <div class="qcw-hero-title">{{ $t('quality_control_hub') }}</div>
            <div class="text-white text-caption" style="opacity: .84;">
              {{ $t('quality_control_hub_desc') }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            variant="tonal"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-refresh"
            class="text-none font-weight-medium"
            :loading="loadingInspections"
            @click="fetchInspections(true)"
          >
            {{ $t('refresh') }}
          </v-btn>

          <v-btn
            v-if="auth.hasPermission('settings.quality')"
            variant="tonal"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-tune-variant"
            class="text-none font-weight-medium"
            @click="$router.push({ name: 'quality_management' })"
          >
            {{ $t('quality_management') }}
          </v-btn>

          <v-btn
            v-if="canCreate"
            variant="flat"
            color="white"
            rounded="pill"
            size="small"
            prepend-icon="mdi-plus"
            class="text-none font-weight-bold qcw-hero-cta"
            @click="openNewInspection"
          >
            {{ $t('qc_new_inspection') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- 4 Executive KPI Cards -->
    <div class="px-4 pt-4">
      <v-row dense>
        <!-- KPI 1: Total Inspections -->
        <v-col cols="6" md="3">
          <div class="qcw-kpi-card">
            <template v-if="loadingInspections && inspections.length === 0">
              <v-skeleton-loader type="text, heading" class="bg-transparent" />
            </template>
            <template v-else>
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="qcw-kpi-label">{{ $t('qc_total_inspections') }}</span>
                <div class="qcw-kpi-icon" style="background: rgba(14, 116, 144, 0.12); color: #0E7490;">
                  <v-icon size="18">mdi-clipboard-text-multiple-outline</v-icon>
                </div>
              </div>
              <div class="qcw-kpi-value">{{ computedKpis.total }}</div>
              <div class="d-flex align-center flex-wrap ga-1 mt-2">
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                  {{ $t('qc_source_production') }}: {{ computedKpis.bySource.production }}
                </v-chip>
                <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                  {{ $t('qc_source_charge') }}: {{ computedKpis.bySource.charge }}
                </v-chip>
                <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                  {{ $t('qc_source_shipping') }}: {{ computedKpis.bySource.shipping }}
                </v-chip>
              </div>
            </template>
          </div>
        </v-col>

        <!-- KPI 2: Conformity / Pass Rate % -->
        <v-col cols="6" md="3">
          <div class="qcw-kpi-card">
            <template v-if="loadingInspections && inspections.length === 0">
              <v-skeleton-loader type="text, heading" class="bg-transparent" />
            </template>
            <template v-else>
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="qcw-kpi-label">{{ $t('qc_pass_rate') }}</span>
                <div class="qcw-kpi-icon" style="background: rgba(5, 150, 105, 0.12); color: #059669;">
                  <v-icon size="18">mdi-check-decagram-outline</v-icon>
                </div>
              </div>
              <div class="d-flex align-baseline ga-2">
                <span class="qcw-kpi-value text-success">{{ computedKpis.passRate }}%</span>
                <span class="text-caption text-medium-emphasis">
                  {{ $t('qc_conformity_score') }}: <strong>{{ computedKpis.avgScore }}%</strong>
                </span>
              </div>
              <v-progress-linear
                :model-value="computedKpis.passRate"
                color="success"
                height="5"
                rounded
                class="mt-3"
              />
            </template>
          </div>
        </v-col>

        <!-- KPI 3: Pending Approvals (Clickable Jump to Pending Tab) -->
        <v-col cols="6" md="3">
          <div
            class="qcw-kpi-card qcw-kpi-card--clickable"
            @click="pushSegmentedTab('pending')"
          >
            <template v-if="loadingInspections && inspections.length === 0">
              <v-skeleton-loader type="text, heading" class="bg-transparent" />
            </template>
            <template v-else>
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="qcw-kpi-label">{{ $t('qc_pending_approvals') }}</span>
                <div class="qcw-kpi-icon" style="background: rgba(217, 119, 6, 0.14); color: #D97706;">
                  <v-icon size="18">mdi-clock-alert-outline</v-icon>
                </div>
              </div>
              <div class="qcw-kpi-value" :class="computedKpis.pendingApproval > 0 ? 'text-warning' : ''">
                {{ computedKpis.pendingApproval }}
              </div>
              <div class="text-caption text-medium-emphasis mt-2 d-flex align-center ga-1">
                <span>{{ $t('qc_tab_pending') }}</span>
                <v-icon size="14" color="#0E7490">mdi-arrow-right</v-icon>
              </div>
            </template>
          </div>
        </v-col>

        <!-- KPI 4: Non-Conformities & Re-inspections -->
        <v-col cols="6" md="3">
          <div class="qcw-kpi-card">
            <template v-if="loadingInspections && inspections.length === 0">
              <v-skeleton-loader type="text, heading" class="bg-transparent" />
            </template>
            <template v-else>
              <div class="d-flex align-center justify-space-between mb-2">
                <span class="qcw-kpi-label">{{ $t('qc_non_conformities') }}</span>
                <div class="qcw-kpi-icon" style="background: rgba(220, 38, 38, 0.12); color: #DC2626;">
                  <v-icon size="18">mdi-shield-alert-outline</v-icon>
                </div>
              </div>
              <div class="qcw-kpi-value" :class="computedKpis.failed > 0 ? 'text-error' : ''">
                {{ computedKpis.failed }}
              </div>
              <div class="d-flex align-center flex-wrap ga-2 mt-2 text-caption text-medium-emphasis">
                <span v-if="computedKpis.warning > 0" class="text-warning font-weight-bold">
                  {{ computedKpis.warning }} {{ $t('qc_conformity_warning') }}
                </span>
                <span>
                  {{ $t('qc_reinspection_required') }}: <strong>{{ computedKpis.reinspection }}</strong>
                </span>
              </div>
            </template>
          </div>
        </v-col>
      </v-row>
    </div>

    <!-- Segmented Pill Tabs Bar -->
    <div class="mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <SegmentedPillToggle
        v-model="activeTab"
        :items="tabItems"
        color="#0E7490"
      />

      <div class="d-flex align-center flex-wrap ga-2">
        <v-chip
          v-if="dateStart || dateEnd"
          size="small"
          color="#0E7490"
          variant="tonal"
          closable
          @click:close="clearDateFilter"
        >
          <v-icon start size="14">mdi-calendar-range</v-icon>
          {{ dateStart || '…' }} → {{ dateEnd || '…' }}
        </v-chip>
      </div>
    </div>

    <!-- Tab Views -->
    <v-card-text class="pa-4 pt-2">
      <v-window v-model="activeTab">
        <!-- ============= TAB 1: ALL INSPECTIONS ============= -->
        <v-window-item value="all">
          <ErpDataTable
            table-key="qc_inspections_list"
            :items="filteredAllInspections"
            :headers="allHeaders"
            :loading="loadingInspections"
            color="#0E7490"
            :title="$t('qc_tab_all')"
            :subtitle="$t('quality_control_hub')"
            icon="mdi-clipboard-check-outline"
            export-filename="quality_control_inspections"
            :actions-width="156"
            :external-filter-count="externalFilterCount"
            :get-column-value="getColumnValue"
            :get-sort-value="getSortValue"
            :can-create="canCreate"
            :create-label="$t('qc_new_inspection')"
            @create="openNewInspection"
            @clear-filters="resetExternalFilters"
          >
            <template #toolbar-left-extra>
              <div class="d-flex align-center flex-wrap ga-2">
                <v-select
                  v-model="filterSourceType"
                  :items="sourceFilterOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('qc_source_module')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details
                  style="min-width: 150px; max-width: 175px;"
                />
                <v-select
                  v-model="filterConformity"
                  :items="conformityFilterOptions"
                  item-title="title"
                  item-value="value"
                  :label="$t('status')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details
                  style="min-width: 140px; max-width: 165px;"
                />
                <v-text-field
                  v-model="dateStart"
                  type="date"
                  :label="$t('start_date')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details
                  clearable
                  style="min-width: 145px; max-width: 160px;"
                  @update:model-value="onDateFilterChange"
                />
                <v-text-field
                  v-model="dateEnd"
                  type="date"
                  :label="$t('end_date')"
                  variant="outlined"
                  density="compact"
                  rounded="lg"
                  color="#0E7490"
                  hide-details
                  clearable
                  style="min-width: 145px; max-width: 160px;"
                  @update:model-value="onDateFilterChange"
                />
              </div>
            </template>

            <template #toolbar-right-extra>
              <v-btn
                v-if="canCreate"
                color="#0E7490"
                variant="flat"
                rounded="pill"
                size="small"
                prepend-icon="mdi-plus"
                class="erp-dt-btn text-white text-none font-weight-bold px-4"
                @click="openNewInspection"
              >
                {{ $t('qc_new_inspection') }}
              </v-btn>
            </template>

            <!-- Reference & Lot -->
            <template #[`item.reference_code`]="{ item }">
              <div class="d-flex flex-column">
                <span class="qcw-mono font-weight-bold" style="color: #0E7490;">
                  {{ item.reference_code || ('QC #' + item.id) }}
                </span>
                <span v-if="item.lot_id" class="text-caption text-medium-emphasis text-truncate" style="max-width: 130px;">
                  {{ item.lot_id }}
                </span>
              </div>
            </template>

            <!-- Clickable Source Record Badge -->
            <template #[`item.source`]="{ item }">
              <v-chip
                size="small"
                :color="sourceColor(resolveSourceType(item))"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold"
                :class="{ 'cursor-pointer': canNavigateToSource(item) }"
                @click.stop="navigateToSource(item)"
              >
                <v-icon start size="14">{{ sourceIcon(resolveSourceType(item)) }}</v-icon>
                {{ formatSourceBadge(item) }}
                <v-icon v-if="canNavigateToSource(item)" end size="12">mdi-open-in-new</v-icon>
              </v-chip>
            </template>

            <!-- Species & Storage -->
            <template #[`item.species`]="{ item }">
              <div class="d-flex flex-column">
                <span class="font-weight-bold text-truncate" style="max-width: 155px;">
                  {{ item.species || '—' }}
                </span>
                <span v-if="item.storage_type" class="text-caption text-medium-emphasis">
                  {{ $t('qc_' + item.storage_type) }}
                  <template v-if="item.quantity_kg"> · {{ main.formatDisplayNumber(item.quantity_kg) }} Kg</template>
                </span>
              </div>
            </template>

            <!-- Inspection Type -->
            <template #[`item.inspection_type`]="{ item }">
              <v-chip v-if="item.inspection_type" size="x-small" color="#0E7490" variant="outlined" class="font-weight-medium">
                {{ $t('qc_' + item.inspection_type) }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <!-- Core Temperature -->
            <template #[`item.temperature`]="{ item }">
              <v-chip
                v-if="item.temperature !== null && item.temperature !== undefined && item.temperature !== ''"
                size="x-small"
                color="#0E7490"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-thermometer</v-icon>
                {{ item.temperature }}°C
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <!-- Conformity Score Progress Chip -->
            <template #[`item.conformity_score`]="{ item }">
              <div class="d-flex align-center ga-2">
                <div style="min-width: 66px; flex: 1;">
                  <div class="d-flex align-center justify-space-between text-caption">
                    <span class="font-weight-bold" :style="{ color: conformityColor(item.conformity_status) }">
                      {{ item.conformity_score != null ? Math.round(Number(item.conformity_score)) + '%' : '—' }}
                    </span>
                    <v-icon v-if="item.critical_failed" size="13" color="error">mdi-shield-alert</v-icon>
                  </div>
                  <v-progress-linear
                    :model-value="item.conformity_score != null ? Number(item.conformity_score) : 0"
                    :color="conformityColor(item.conformity_status)"
                    height="4"
                    rounded
                  />
                </div>
                <v-chip
                  size="x-small"
                  :color="conformityColor(item.conformity_status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('qc_conformity_' + (item.conformity_status || 'pending')) }}
                </v-chip>
              </div>
            </template>

            <!-- Overall Grade -->
            <template #[`item.overall_grade`]="{ item }">
              <v-chip
                v-if="item.overall_grade"
                size="small"
                :color="gradeColor(item.overall_grade)"
                variant="flat"
                class="font-weight-bold text-white"
              >
                <v-icon start size="13">{{ gradeIcon(item.overall_grade) }}</v-icon>
                {{ $t('qc_grade_' + item.overall_grade) }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <!-- Decision -->
            <template #[`item.decision`]="{ item }">
              <v-chip
                v-if="item.decision"
                size="small"
                :color="decisionColor(item.decision)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('qc_decision_' + item.decision) }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <!-- Approval Status -->
            <template #[`item.approval_status`]="{ item }">
              <div class="d-flex align-center ga-1 flex-wrap">
                <v-chip
                  size="x-small"
                  :color="approvalColor(item.approval_status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('qc_approval_' + (item.approval_status || 'pending')) }}
                </v-chip>
                <v-icon
                  v-if="item.reinspection_required"
                  size="15"
                  color="warning"
                  :title="$t('qc_reinspection_required')"
                >
                  mdi-refresh-circle
                </v-icon>
              </div>
            </template>

            <!-- Inspector & Date -->
            <template #[`item.inspector_name`]="{ item }">
              <div class="d-flex flex-column">
                <span class="font-weight-medium text-truncate" style="max-width: 140px;">
                  {{ item.inspector_name || item.creator?.name || '—' }}
                </span>
                <span class="text-caption text-medium-emphasis">
                  {{ formatDate(item.inspection_date) }}
                </span>
              </div>
            </template>

            <!-- Actions -->
            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="canEdit ? $t('edit') : $t('view')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="openEditInspection(item)"
                    >
                      <v-icon size="15">{{ canEdit ? 'mdi-pencil-outline' : 'mdi-eye-outline' }}</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('qc_print_certificate')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="printInspection(item)"
                    >
                      <v-icon size="15">mdi-printer-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip v-if="canDelete" :text="$t('delete')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="error"
                      class="param-action-btn param-action-delete"
                      @click="promptDelete(item)"
                    >
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= TAB 2: PENDING APPROVALS & RE-INSPECTIONS ============= -->
        <v-window-item value="pending">
          <ErpDataTable
            table-key="qc_pending_approvals"
            :items="pendingInspections"
            :headers="pendingHeaders"
            :loading="loadingInspections"
            color="#0E7490"
            :title="$t('qc_tab_pending')"
            :subtitle="$t('quality_control_hub')"
            icon="mdi-clock-alert-outline"
            export-filename="quality_control_pending_approvals"
            :actions-width="168"
            :get-column-value="getColumnValue"
            :get-sort-value="getSortValue"
          >
            <template #[`item.reference_code`]="{ item }">
              <div class="d-flex flex-column">
                <span class="qcw-mono font-weight-bold" style="color: #0E7490;">
                  {{ item.reference_code || ('QC #' + item.id) }}
                </span>
                <span v-if="item.lot_id" class="text-caption text-medium-emphasis">{{ item.lot_id }}</span>
              </div>
            </template>

            <template #[`item.source`]="{ item }">
              <v-chip
                size="small"
                :color="sourceColor(resolveSourceType(item))"
                variant="tonal"
                rounded="pill"
                class="font-weight-bold"
                :class="{ 'cursor-pointer': canNavigateToSource(item) }"
                @click.stop="navigateToSource(item)"
              >
                <v-icon start size="14">{{ sourceIcon(resolveSourceType(item)) }}</v-icon>
                {{ formatSourceBadge(item) }}
              </v-chip>
            </template>

            <template #[`item.species`]="{ item }">
              <div class="d-flex flex-column">
                <span class="font-weight-bold">{{ item.species || '—' }}</span>
                <span class="text-caption text-medium-emphasis">{{ formatDate(item.inspection_date) }}</span>
              </div>
            </template>

            <template #[`item.conformity_score`]="{ item }">
              <v-chip
                size="small"
                :color="conformityColor(item.conformity_status)"
                variant="flat"
                class="font-weight-bold text-white"
              >
                <v-icon start size="14">{{ conformityIcon(item.conformity_status) }}</v-icon>
                <template v-if="item.conformity_score != null">{{ Math.round(Number(item.conformity_score)) }}% · </template>
                {{ $t('qc_conformity_' + (item.conformity_status || 'pending')) }}
              </v-chip>
            </template>

            <template #[`item.decision`]="{ item }">
              <v-chip
                v-if="item.decision"
                size="small"
                :color="decisionColor(item.decision)"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('qc_decision_' + item.decision) }}
              </v-chip>
              <span v-else class="text-medium-emphasis">—</span>
            </template>

            <template #[`item.approval_status`]="{ item }">
              <div class="d-flex align-center ga-1 flex-wrap">
                <v-chip
                  size="x-small"
                  :color="approvalColor(item.approval_status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ $t('qc_approval_' + (item.approval_status || 'pending')) }}
                </v-chip>
                <v-chip
                  v-if="item.reinspection_required"
                  size="x-small"
                  color="warning"
                  variant="flat"
                  class="font-weight-bold"
                >
                  {{ $t('qc_reinspection_required') }}
                </v-chip>
              </div>
            </template>

            <template #[`item.corrective_action`]="{ item }">
              <span class="text-caption text-truncate d-inline-block" style="max-width: 210px;" :title="item.corrective_action || item.notes || ''">
                {{ item.corrective_action || item.notes || '—' }}
              </span>
            </template>

            <template #[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip v-if="canApprove" :text="$t('qc_quick_approve')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="flat"
                      color="success"
                      class="param-action-btn text-white"
                      :loading="quickActionId === item.id + ':approved'"
                      @click="quickApprove(item, 'approved')"
                    >
                      <v-icon size="15">mdi-check</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip v-if="canApprove" :text="$t('qc_quick_reject')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="error"
                      class="param-action-btn"
                      :loading="quickActionId === item.id + ':rejected'"
                      @click="quickApprove(item, 'rejected')"
                    >
                      <v-icon size="15">mdi-close</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="openEditInspection(item)"
                    >
                      <v-icon size="15">mdi-clipboard-edit-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>

                <v-tooltip :text="$t('qc_print_certificate')" location="top">
                  <template #activator="{ props: tipProps }">
                    <v-btn
                      v-bind="tipProps"
                      icon
                      size="28"
                      variant="tonal"
                      color="#0E7490"
                      class="param-action-btn"
                      @click="printInspection(item)"
                    >
                      <v-icon size="15">mdi-printer-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= TAB 3: QUALITY ANALYTICS (Theme-Aware ApexCharts) ============= -->
        <v-window-item value="analytics">
          <v-row dense>
            <!-- Conformity Pass / Warning / Fail Trend -->
            <v-col cols="12" lg="8">
              <div class="qcw-chart-panel pa-4">
                <div class="d-flex align-center justify-space-between mb-3">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="18" color="#0E7490">mdi-chart-areaspline</v-icon>
                    <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_conformity_trend') }}</span>
                  </div>
                  <v-chip size="x-small" color="#0E7490" variant="tonal" class="font-weight-bold">
                    {{ trendData.categories.length }} {{ $t('date') }}
                  </v-chip>
                </div>

                <apexchart
                  v-if="trendData.categories.length > 0"
                  type="bar"
                  height="300"
                  :options="trendChartOptions"
                  :series="trendData.series"
                />
                <div v-else class="qcw-chart-empty">
                  <v-icon size="42" color="grey">mdi-chart-bar</v-icon>
                  <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
                </div>
              </div>
            </v-col>

            <!-- Grade Distribution Donut -->
            <v-col cols="12" lg="4">
              <div class="qcw-chart-panel pa-4">
                <div class="d-flex align-center ga-2 mb-3">
                  <v-icon size="18" color="#0E7490">mdi-chart-donut</v-icon>
                  <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_grade_distribution') }}</span>
                </div>

                <apexchart
                  v-if="gradeDonutData.series.some(v => v > 0)"
                  type="donut"
                  height="300"
                  :options="gradeDonutOptions"
                  :series="gradeDonutData.series"
                />
                <div v-else class="qcw-chart-empty">
                  <v-icon size="42" color="grey">mdi-chart-donut</v-icon>
                  <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
                </div>
              </div>
            </v-col>

            <!-- Top Defect Parameters (Pareto Bar Chart) -->
            <v-col cols="12">
              <div class="qcw-chart-panel pa-4">
                <div class="d-flex align-center justify-space-between mb-3">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="18" color="error">mdi-chart-bar-stacked</v-icon>
                    <span class="text-subtitle-2 font-weight-bold">{{ $t('qc_defect_pareto') }}</span>
                  </div>
                </div>

                <apexchart
                  v-if="paretoData.categories.length > 0"
                  type="bar"
                  height="280"
                  :options="paretoChartOptions"
                  :series="paretoData.series"
                />
                <div v-else class="qcw-chart-empty" style="min-height: 180px;">
                  <v-icon size="42" color="success">mdi-check-decagram-outline</v-icon>
                  <span class="text-caption text-medium-emphasis mt-2">{{ $t('no_data_available') }}</span>
                </div>
              </div>
            </v-col>
          </v-row>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- Unified Inspection Dialog -->
    <QualityControlDialog
      v-model="dialogOpen"
      :source-type="dialogSourceType"
      :source-record="dialogSourceRecord"
      :initial-qc-id="dialogInitialQcId"
      :allow-source-picker="dialogAllowSourcePicker"
      @saved="onDialogSaved"
      @deleted="onDialogDeleted"
    />

    <!-- Confirm Delete Dialog -->
    <v-dialog v-model="deleteDialog" max-width="420">
      <v-card class="rounded-xl pa-2">
        <v-card-title class="d-flex align-center ga-2 text-error font-weight-bold">
          <v-icon color="error">mdi-alert-circle-outline</v-icon>
          <span>{{ $t('confirm_delete') }}</span>
        </v-card-title>
        <v-card-text class="text-body-2">
          {{ $t('qc_confirm_delete_message') }}
        </v-card-text>
        <v-card-actions class="justify-end ga-2 px-4 pb-3">
          <v-btn variant="text" :disabled="deleting" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="pill" :loading="deleting" @click="confirmDelete">
            {{ $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Print Certificate -->
    <QcCertificatePrint ref="certPrint" />

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="6500"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="340"
      max-width="430"
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear
        :model-value="snackbarProgress"
        color="#0E7490"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-1">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider v-if="summarySnackbar.subtitle" class="my-2" />
      <div v-if="summarySnackbar.subtitle" class="text-caption text-medium-emphasis">
        {{ summarySnackbar.subtitle }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useQualityControl } from '@/stores/QualityControl';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch';
import QualityControlDialog from '@/components/quality_control/QualityControlDialog.vue';
import QcCertificatePrint from '@/components/quality_control/QcCertificatePrint.vue';
import {
  QC_ACCENT,
  EU_GRADES,
  GRADE_COLORS,
  GRADE_ICONS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  CONFORMITY_ICONS,
} from '@/utils/qcEvaluation';

export default {
  name: 'QualityControlWorkspace',
  components: {
    ErpDataTable,
    SegmentedPillToggle,
    QualityControlDialog,
    QcCertificatePrint,
  },
  mixins: [
    createSegmentedTabMixin({
      routeNames: 'quality_control',
      prop: 'activeTab',
      defaultTab: 'all',
      toQuery: v => (v === 'all' ? null : v),
      fromQuery: q => (['pending', 'analytics'].includes(q) ? q : 'all'),
    }),
  ],
  data() {
    return {
      filterSourceType: 'all',
      filterConformity: 'all',
      dateStart: '',
      dateEnd: '',

      dialogOpen: false,
      dialogSourceType: 'production',
      dialogSourceRecord: null,
      dialogInitialQcId: null,
      dialogAllowSourcePicker: true,

      deleteDialog: false,
      deleteTarget: null,
      deleting: false,
      quickActionId: null,

      lastWsSeq: null,
      snackbarTimer: null,
      snackbarProgress: 100,
      summarySnackbar: {
        show: false,
        isError: false,
        title: '',
        subtitle: '',
      },
    };
  },
  computed: {
    main() {
      return useMain();
    },
    auth() {
      return useAuth();
    },
    qcStore() {
      return useQualityControl();
    },
    lang() {
      return this.main.lang?.code || 'fr';
    },
    intlLocale() {
      const map = { fr: 'fr-FR', en: 'en-GB', es: 'es-ES' };
      return map[this.lang] || 'fr-FR';
    },
    canCreate() {
      return this.auth.hasPermission('quality_control.create');
    },
    canEdit() {
      return this.auth.hasPermission('quality_control.edit');
    },
    canDelete() {
      return this.auth.hasPermission('quality_control.delete');
    },
    canApprove() {
      return this.auth.hasPermission('quality_control.edit') || this.auth.hasPermission('quality_control.manage');
    },
    loadingInspections() {
      return Boolean(this.qcStore.loadingInspections);
    },
    inspections() {
      return Array.isArray(this.qcStore.inspections) ? this.qcStore.inspections : [];
    },
    kpis() {
      return this.qcStore.kpis || null;
    },
    tabItems() {
      return [
        { value: 'all', label: this.$t('qc_tab_all'), icon: 'mdi-clipboard-list-outline', badge: this.filteredAllInspections.length },
        { value: 'pending', label: this.$t('qc_tab_pending'), icon: 'mdi-clock-alert-outline', badge: this.pendingInspections.length },
        { value: 'analytics', label: this.$t('qc_tab_analytics'), icon: 'mdi-chart-box-outline' },
      ];
    },
    sourceFilterOptions() {
      return [
        { title: this.$t('qc_all_modules'), value: 'all' },
        { title: this.$t('qc_source_production'), value: 'production' },
        { title: this.$t('qc_source_charge'), value: 'charge' },
        { title: this.$t('qc_source_shipping'), value: 'shipping' },
        { title: this.$t('qc_source_standalone'), value: 'standalone' },
      ];
    },
    conformityFilterOptions() {
      return [
        { title: this.$t('all'), value: 'all' },
        { title: this.$t('qc_conformity_pass'), value: 'pass' },
        { title: this.$t('qc_conformity_warning'), value: 'warning' },
        { title: this.$t('qc_conformity_fail'), value: 'fail' },
        { title: this.$t('qc_conformity_pending'), value: 'pending' },
      ];
    },
    externalFilterCount() {
      let c = 0;
      if (this.filterSourceType !== 'all') c += 1;
      if (this.filterConformity !== 'all') c += 1;
      if (this.dateStart) c += 1;
      if (this.dateEnd) c += 1;
      return c;
    },
    filteredAllInspections() {
      return this.inspections.filter(item => {
        if (this.filterSourceType !== 'all' && this.resolveSourceType(item) !== this.filterSourceType) {
          return false;
        }
        if (this.filterConformity !== 'all' && (item.conformity_status || 'pending') !== this.filterConformity) {
          return false;
        }
        const ymd = item.inspection_date ? String(item.inspection_date).substring(0, 10) : '';
        if (this.dateStart && ymd && ymd < this.dateStart) return false;
        if (this.dateEnd && ymd && ymd > this.dateEnd) return false;
        return true;
      });
    },
    pendingInspections() {
      return this.inspections.filter(item => {
        const st = item.approval_status || 'pending';
        return st === 'pending' || st === 'needs_reinspection' || Boolean(item.reinspection_required);
      });
    },
    computedKpis() {
      const k = this.kpis;
      if (k && typeof k === 'object' && k.total !== undefined) {
        const bySrc = k.by_source || {};
        return {
          total: Number(k.total || 0),
          passed: Number(k.passed || 0),
          warning: Number(k.warning || 0),
          failed: Number(k.failed || 0),
          pendingApproval: Number(k.pending_approval || 0),
          reinspection: Number(k.reinspection_required || 0),
          avgScore: k.avg_score != null ? Math.round(Number(k.avg_score) * 10) / 10 : 0,
          passRate: k.pass_rate != null ? Math.round(Number(k.pass_rate) * 10) / 10 : 0,
          bySource: {
            production: Number(bySrc.production || 0),
            charge: Number(bySrc.charge || 0),
            shipping: Number(bySrc.shipping || 0),
          },
        };
      }
      // Client-side fallback aggregation
      const list = this.inspections;
      const total = list.length;
      let passed = 0;
      let warning = 0;
      let failed = 0;
      let pendingApproval = 0;
      let reinspection = 0;
      const bySource = { production: 0, charge: 0, shipping: 0 };
      const scores = [];

      list.forEach(item => {
        const st = item.conformity_status || 'pending';
        if (st === 'pass') passed += 1;
        else if (st === 'warning') warning += 1;
        else if (st === 'fail') failed += 1;
        if (!item.approval_status || item.approval_status === 'pending' || item.approval_status === 'needs_reinspection') {
          pendingApproval += 1;
        }
        if (item.reinspection_required) reinspection += 1;
        const src = this.resolveSourceType(item);
        if (bySource[src] !== undefined) bySource[src] += 1;
        if (item.conformity_score != null && Number.isFinite(Number(item.conformity_score))) {
          scores.push(Number(item.conformity_score));
        }
      });

      const avgScore = scores.length ? Math.round((scores.reduce((s, v) => s + v, 0) / scores.length) * 10) / 10 : 0;
      const passRate = total > 0 ? Math.round((passed / total) * 1000) / 10 : 0;
      return { total, passed, warning, failed, pendingApproval, reinspection, avgScore, passRate, bySource };
    },
    allHeaders() {
      return [
        { title: this.$t('qc_reference_code'), key: 'reference_code', width: 150, minWidth: 135, skeletonType: 'text' },
        { title: this.$t('qc_source_module'), key: 'source', width: 165, minWidth: 145, skeletonType: 'chip' },
        { title: this.$t('qc_species'), key: 'species', width: 170, minWidth: 145, skeletonType: 'text' },
        { title: this.$t('qc_inspection_type'), key: 'inspection_type', width: 140, minWidth: 120, skeletonType: 'chip' },
        { title: this.$t('qc_temperature'), key: 'temperature', align: 'center', width: 110, minWidth: 95, skeletonType: 'chip' },
        { title: this.$t('qc_conformity_score'), key: 'conformity_score', width: 185, minWidth: 165, skeletonType: 'chip' },
        { title: this.$t('qc_overall_grade'), key: 'overall_grade', align: 'center', width: 130, minWidth: 115, skeletonType: 'chip' },
        { title: this.$t('qc_decision'), key: 'decision', width: 165, minWidth: 145, skeletonType: 'chip' },
        { title: this.$t('qc_approval_status'), key: 'approval_status', width: 155, minWidth: 135, skeletonType: 'chip' },
        { title: this.$t('qc_inspector'), key: 'inspector_name', width: 155, minWidth: 135, skeletonType: 'text' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: 156, minWidth: 156, skeletonType: 'actions' },
      ];
    },
    pendingHeaders() {
      return [
        { title: this.$t('qc_reference_code'), key: 'reference_code', width: 150, minWidth: 135, skeletonType: 'text' },
        { title: this.$t('qc_source_module'), key: 'source', width: 165, minWidth: 145, skeletonType: 'chip' },
        { title: this.$t('qc_species'), key: 'species', width: 175, minWidth: 150, skeletonType: 'text' },
        { title: this.$t('qc_conformity_score'), key: 'conformity_score', width: 165, minWidth: 145, skeletonType: 'chip' },
        { title: this.$t('qc_decision'), key: 'decision', width: 165, minWidth: 145, skeletonType: 'chip' },
        { title: this.$t('qc_approval_status'), key: 'approval_status', width: 170, minWidth: 150, skeletonType: 'chip' },
        { title: this.$t('qc_corrective_action'), key: 'corrective_action', width: 220, minWidth: 180, skeletonType: 'text' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, fixed: true, width: 168, minWidth: 168, skeletonType: 'actions', skeletonCount: 4 },
      ];
    },
    trendData() {
      const apiTrend = this.kpis?.trend;
      if (Array.isArray(apiTrend) && apiTrend.length > 0) {
        return {
          categories: apiTrend.map(r => r.date || r.label || r.period || ''),
          series: [
            { name: this.$t('qc_conformity_pass'), data: apiTrend.map(r => Number(r.passed ?? r.pass ?? 0)) },
            { name: this.$t('qc_conformity_warning'), data: apiTrend.map(r => Number(r.warning ?? 0)) },
            { name: this.$t('qc_conformity_fail'), data: apiTrend.map(r => Number(r.failed ?? r.fail ?? 0)) },
          ],
        };
      }
      const buckets = {};
      this.inspections.forEach(item => {
        const key = item.inspection_date ? String(item.inspection_date).substring(0, 10) : '';
        if (!key) return;
        if (!buckets[key]) buckets[key] = { pass: 0, warning: 0, fail: 0 };
        const st = item.conformity_status || 'pending';
        if (st === 'pass') buckets[key].pass += 1;
        else if (st === 'warning') buckets[key].warning += 1;
        else if (st === 'fail') buckets[key].fail += 1;
      });
      const sorted = Object.keys(buckets).sort().slice(-20);
      return {
        categories: sorted,
        series: [
          { name: this.$t('qc_conformity_pass'), data: sorted.map(k => buckets[k].pass) },
          { name: this.$t('qc_conformity_warning'), data: sorted.map(k => buckets[k].warning) },
          { name: this.$t('qc_conformity_fail'), data: sorted.map(k => buckets[k].fail) },
        ],
      };
    },
    trendChartOptions() {
      const dark = this.main.is_dark;
      return {
        chart: {
          type: 'bar',
          stacked: true,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
        },
        colors: ['#059669', '#D97706', '#DC2626'],
        plotOptions: {
          bar: { borderRadius: 4, columnWidth: '52%' },
        },
        dataLabels: { enabled: false },
        xaxis: {
          categories: this.trendData.categories,
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        yaxis: {
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: {
          position: 'top',
          horizontalAlign: 'right',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    gradeDonutData() {
      const grades = EU_GRADES || ['extra', 'a', 'b', 'non_admis'];
      const apiByGrade = this.kpis?.by_grade;
      const counts = {};
      grades.forEach(g => { counts[g] = 0; });

      if (apiByGrade && typeof apiByGrade === 'object') {
        grades.forEach(g => {
          counts[g] = Number(apiByGrade[g] || 0);
        });
      } else {
        this.inspections.forEach(item => {
          if (item.overall_grade && counts[item.overall_grade] !== undefined) {
            counts[item.overall_grade] += 1;
          }
        });
      }

      return {
        labels: grades.map(g => this.$t('qc_grade_' + g)),
        colors: grades.map(g => GRADE_COLORS[g] || QC_ACCENT),
        series: grades.map(g => counts[g]),
      };
    },
    gradeDonutOptions() {
      const dark = this.main.is_dark;
      return {
        chart: { type: 'donut', fontFamily: 'Inter, sans-serif', background: 'transparent' },
        labels: this.gradeDonutData.labels,
        colors: this.gradeDonutData.colors,
        legend: {
          position: 'bottom',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        plotOptions: {
          pie: { donut: { size: '64%' } },
        },
        dataLabels: {
          enabled: true,
          formatter: val => `${Math.round(val)}%`,
        },
        stroke: { show: false },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
    paretoData() {
      const apiPareto = this.kpis?.defect_pareto;
      if (Array.isArray(apiPareto) && apiPareto.length > 0) {
        const top = apiPareto.slice(0, 10);
        return {
          categories: top.map(r => r[`name_${this.lang}`] || r.name_fr || r.name_en || r.name || r.label || r.code || r.parameter_code || '—'),
          series: [
            { name: this.$t('qc_fail'), data: top.map(r => Number(r.fail_count ?? r.count ?? 0)) },
            { name: this.$t('qc_conformity_warning'), data: top.map(r => Number(r.warning_count ?? 0)) },
          ],
        };
      }
      const counts = {};
      this.inspections.forEach(qc => {
        (qc.items || []).forEach(it => {
          if (it.status !== 'fail' && it.status !== 'warning') return;
          const label = it.check_name || it.parameter_code || '—';
          if (!counts[label]) counts[label] = { fail: 0, warning: 0 };
          if (it.status === 'fail') counts[label].fail += 1;
          else counts[label].warning += 1;
        });
      });
      const sorted = Object.entries(counts)
        .sort((a, b) => (b[1].fail + b[1].warning) - (a[1].fail + a[1].warning))
        .slice(0, 10);
      return {
        categories: sorted.map(([k]) => k),
        series: [
          { name: this.$t('qc_fail'), data: sorted.map(([, v]) => v.fail) },
          { name: this.$t('qc_conformity_warning'), data: sorted.map(([, v]) => v.warning) },
        ],
      };
    },
    paretoChartOptions() {
      const dark = this.main.is_dark;
      return {
        chart: {
          type: 'bar',
          stacked: true,
          fontFamily: 'Inter, sans-serif',
          background: 'transparent',
          toolbar: { show: false },
        },
        colors: ['#DC2626', '#D97706'],
        plotOptions: {
          bar: { horizontal: true, borderRadius: 4, barHeight: '58%' },
        },
        dataLabels: { enabled: false },
        xaxis: {
          categories: this.paretoData.categories,
          labels: { style: { colors: dark ? '#94A3B8' : '#475569', fontSize: '11px' } },
        },
        yaxis: {
          labels: { style: { colors: dark ? '#E2E8F0' : '#334155', fontSize: '12px' } },
        },
        grid: {
          borderColor: dark ? 'rgba(148, 163, 184, 0.14)' : 'rgba(15, 23, 42, 0.08)',
          strokeDashArray: 4,
        },
        legend: {
          position: 'top',
          horizontalAlign: 'right',
          labels: { colors: dark ? '#E2E8F0' : '#334155' },
        },
        theme: { mode: dark ? 'dark' : 'light' },
      };
    },
  },
  mounted() {
    this.lastWsSeq = getWsReconnectSeq();
    this.fetchInspections();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    if (hasMissedWsSince(this.lastWsSeq)) {
      this.fetchInspections(true);
    }
    this.lastWsSeq = getWsReconnectSeq();
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    async fetchInspections(silent = false) {
      const params = {};
      if (this.dateStart) params.date_start = this.dateStart;
      if (this.dateEnd) params.date_end = this.dateEnd;
      try {
        await Promise.all([
          this.qcStore.fetchInspections(params),
          this.qcStore.fetchParameters(),
          this.qcStore.fetchSettings(),
        ]);
        this.lastWsSeq = getWsReconnectSeq();
      } catch (e) {
        console.error('[QualityControlWorkspace] fetchInspections failed:', e);
        if (!silent) {
          this.showSummarySnackbar({
            isError: true,
            title: e?.response?.data?.message || this.$t('qc_save_error'),
          });
        }
      }
    },
    onDateFilterChange() {
      this.fetchInspections(true);
    },
    clearDateFilter() {
      this.dateStart = '';
      this.dateEnd = '';
      this.fetchInspections(true);
    },
    resetExternalFilters() {
      this.filterSourceType = 'all';
      this.filterConformity = 'all';
      const hadDate = Boolean(this.dateStart || this.dateEnd);
      this.dateStart = '';
      this.dateEnd = '';
      if (hadDate) this.fetchInspections(true);
    },
    resolveSourceType(item) {
      if (item.source_type) return item.source_type;
      if (item.production_id) return 'production';
      if (item.charge_id) return 'charge';
      if (item.shipping_id) return 'shipping';
      return 'standalone';
    },
    resolveSourceId(item) {
      return item.production_id || item.charge_id || item.shipping_id || null;
    },
    sourceColor(st) {
      const map = { production: '#00897B', charge: '#42A5F5', shipping: '#4643a0', standalone: QC_ACCENT };
      return map[st] || QC_ACCENT;
    },
    sourceIcon(st) {
      const map = {
        production: 'mdi-factory',
        charge: 'mdi-receipt-text-outline',
        shipping: 'mdi-truck-fast-outline',
        standalone: 'mdi-clipboard-check-outline',
      };
      return map[st] || 'mdi-clipboard-check-outline';
    },
    formatSourceBadge(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      const label = this.$t('qc_source_' + st);
      return id ? `${label} #${id}` : label;
    },
    canNavigateToSource(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      return Boolean(id && ['production', 'charge', 'shipping'].includes(st));
    },
    navigateToSource(item) {
      const st = this.resolveSourceType(item);
      const id = this.resolveSourceId(item);
      if (!id) return;
      if (st === 'production') {
        this.$router.push({ name: 'view_production', params: { id } });
      } else if (st === 'charge') {
        this.$router.push({ name: 'view_charge', params: { id } });
      } else if (st === 'shipping') {
        this.$router.push({ name: 'view_shipping', params: { id } });
      }
    },
    formatDate(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val).substring(0, 10);
      try {
        return new Intl.DateTimeFormat(this.intlLocale, {
          year: 'numeric',
          month: 'short',
          day: '2-digit',
        }).format(d);
      } catch (_) {
        return String(val).substring(0, 10);
      }
    },
    gradeColor(g) {
      return (g && GRADE_COLORS[g]) || '#64748B';
    },
    gradeIcon(g) {
      return (g && GRADE_ICONS[g]) || 'mdi-check-circle-outline';
    },
    decisionColor(d) {
      return (d && DECISION_COLORS[d]) || '#64748B';
    },
    approvalColor(a) {
      return APPROVAL_COLORS[a || 'pending'] || '#D97706';
    },
    conformityColor(s) {
      return CONFORMITY_COLORS[s || 'pending'] || '#64748B';
    },
    conformityIcon(s) {
      return CONFORMITY_ICONS[s || 'pending'] || 'mdi-clock-outline';
    },
    getColumnValue(item, key) {
      if (key === 'reference_code') return item.reference_code || `QC #${item.id}`;
      if (key === 'source') return this.formatSourceBadge(item);
      if (key === 'species') return item.species || '';
      if (key === 'inspection_type') return item.inspection_type ? this.$t('qc_' + item.inspection_type) : '';
      if (key === 'temperature') return item.temperature != null ? `${item.temperature}°C` : '';
      if (key === 'conformity_score') return this.$t('qc_conformity_' + (item.conformity_status || 'pending'));
      if (key === 'overall_grade') return item.overall_grade ? this.$t('qc_grade_' + item.overall_grade) : '';
      if (key === 'decision') return item.decision ? this.$t('qc_decision_' + item.decision) : '';
      if (key === 'approval_status') return this.$t('qc_approval_' + (item.approval_status || 'pending'));
      if (key === 'inspector_name') return item.inspector_name || item.creator?.name || '';
      if (key === 'corrective_action') return item.corrective_action || item.notes || '';
      return item[key] ?? '';
    },
    getSortValue(item, key) {
      if (key === 'conformity_score') return Number(item.conformity_score ?? -1);
      if (key === 'temperature') return Number(item.temperature ?? -999);
      if (key === 'inspector_name') return item.inspection_date || '';
      return this.getColumnValue(item, key);
    },
    openNewInspection() {
      this.dialogSourceType = 'production';
      this.dialogSourceRecord = null;
      this.dialogInitialQcId = null;
      this.dialogAllowSourcePicker = true;
      this.dialogOpen = true;
    },
    openEditInspection(item) {
      this.dialogSourceType = this.resolveSourceType(item);
      this.dialogSourceRecord = item.production || item.charge || item.shipping || null;
      this.dialogInitialQcId = item.id;
      this.dialogAllowSourcePicker = false;
      this.dialogOpen = true;
    },
    async printInspection(item) {
      let full = item;
      if (!Array.isArray(item.items)) {
        try {
          const res = await axios.get(`/api/quality-controls/${item.id}`);
          full = res.data?.quality_control || res.data?.data || item;
        } catch (_) {
          full = item;
        }
      }
      this.$refs.certPrint?.print(full);
    },
    async quickApprove(item, status) {
      if (!this.canApprove) return;
      this.quickActionId = `${item.id}:${status}`;
      try {
        const res = await this.qcStore.approveInspection(item.id, { approval_status: status });
        const updatedQc = res?.quality_control || res?.data || res;
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'updated',
          record_id: Number(item.id),
          record_data: updatedQc || { ...item, approval_status: status },
          _local: true,
        });
        this.showSummarySnackbar({
          title: this.$t('qc_approval_updated'),
          subtitle: `${item.reference_code || ('QC #' + item.id)} — ${this.$t('qc_approval_' + status)}`,
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[QualityControlWorkspace] quickApprove failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_approval_error'),
        });
      } finally {
        this.quickActionId = null;
      }
    },
    promptDelete(item) {
      this.deleteTarget = item;
      this.deleteDialog = true;
    },
    async confirmDelete() {
      if (!this.deleteTarget?.id) return;
      this.deleting = true;
      const target = this.deleteTarget;
      try {
        await this.qcStore.deleteInspection(target.id);
        mitt.emit('model-changed', {
          model: 'QualityControl',
          action: 'deleted',
          record_id: Number(target.id),
          record_data: { id: target.id, source_type: this.resolveSourceType(target) },
          _local: true,
        });
        this.deleteDialog = false;
        this.deleteTarget = null;
        this.showSummarySnackbar({
          title: this.$t('qc_deleted'),
          subtitle: target.reference_code || `QC #${target.id}`,
        });
        await this.fetchInspections(true);
      } catch (e) {
        console.error('[QualityControlWorkspace] delete failed:', e);
        this.showSummarySnackbar({
          isError: true,
          title: e?.response?.data?.message || this.$t('qc_delete_error'),
        });
      } finally {
        this.deleting = false;
      }
    },
    onDialogSaved() {
      this.fetchInspections(true);
    },
    onDialogDeleted() {
      this.fetchInspections(true);
    },
    _onModelChanged(d) {
      const { model, action, recordId, recordData, isLocal } = extractWsPayload(d);
      if (model === 'QualityControl') {
        if (typeof this.qcStore.patchInspectionFromWs === 'function') {
          this.qcStore.patchInspectionFromWs(action, recordId, recordData);
        }
        this.fetchInspections(true);
        if (!isLocal) {
          this.showSummarySnackbar({
            title: `${this.$t('realtime_sync')}: ${this.$t('quality_control')}`,
            subtitle: recordData?.reference_code || (recordId ? `QC #${recordId}` : ''),
          });
        }
      } else if (model === 'QualityParameter' || model === 'QualityTemplate' || model === 'QualitySetting') {
        this.qcStore.fetchParameters(true);
        this.qcStore.fetchTemplates(true);
        this.qcStore.fetchSettings(true);
      }
    },
    showSummarySnackbar({ isError = false, title = '', subtitle = '' }) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = { show: true, isError, title, subtitle };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.54);
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
          this.snackbarTimer = null;
        }
      }, 100);
    },
  },
};
</script>

<style scoped>
.qcw-card {
  font-family: 'Inter', sans-serif;
  border-radius: 20px !important;
  overflow: hidden;
  background: rgb(var(--v-theme-surface));
}
.qcw-hero {
  position: relative;
  overflow: hidden;
  background: linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%);
  color: #ffffff;
  min-height: 94px;
}
.qcw-hero-glow {
  position: absolute;
  top: -70px;
  right: -40px;
  width: 260px;
  height: 260px;
  border-radius: 50%;
  background: radial-gradient(circle, rgba(255, 255, 255, 0.2) 0%, rgba(255, 255, 255, 0) 70%);
  pointer-events: none;
}
.qcw-hero-inner {
  position: relative;
  z-index: 1;
  padding: 20px 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 14px;
}
.qcw-hero-icon {
  width: 50px;
  height: 50px;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.2);
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.qcw-hero-title {
  font-size: 20px;
  font-weight: 800;
  letter-spacing: -0.25px;
}
.qcw-hero-cta {
  color: #164E63 !important;
}
.qcw-kpi-card {
  padding: 16px 18px;
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.14);
  height: 100%;
  transition: transform 0.18s ease, border-color 0.18s ease, box-shadow 0.18s ease;
}
.qcw-kpi-card--clickable {
  cursor: pointer;
}
.qcw-kpi-card--clickable:hover {
  transform: translateY(-2px);
  border-color: rgba(14, 116, 144, 0.45);
  box-shadow: 0 6px 18px rgba(14, 116, 144, 0.1);
}
.qcw-kpi-label {
  font-size: 12px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  color: rgba(var(--v-theme-on-surface), 0.65);
}
.qcw-kpi-icon {
  width: 34px;
  height: 34px;
  border-radius: 10px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.qcw-kpi-value {
  font-size: 26px;
  font-weight: 800;
  line-height: 1.15;
}
.qcw-mono {
  font-family: 'Consolas', 'Courier New', monospace;
}
.qcw-chart-panel {
  border-radius: 16px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), 0.14);
  height: 100%;
}
.qcw-chart-empty {
  min-height: 260px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  opacity: 0.7;
}
</style>
