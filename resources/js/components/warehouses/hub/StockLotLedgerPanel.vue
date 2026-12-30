<template>
  <div :class="['sll-panel', { 'wh-dark-root': isDark }]">
    <!-- Top Filter & "Stock on Any Day" Control Bar -->
    <v-card
      class="rounded-xl border bg-surface pa-4 pa-md-5"
      style="border-radius: 18px !important;"
      elevation="0"
    >
      <!-- Row 1: Current Stock vs "Stock on Any Day" Picker + Action Buttons -->
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 pb-3 mb-3 border-b">
        <div class="d-flex align-center flex-wrap ga-2">
          <!-- Current Stock vs As-Of-Date Toggle Chips -->
          <v-chip
            size="small"
            :color="!asOfDate ? '#a21ee5' : undefined"
            :variant="!asOfDate ? 'flat' : 'tonal'"
            :class="['cursor-pointer font-weight-bold', { 'text-white': !asOfDate }]"
            @click="clearAsOfDate"
          >
            <v-icon start size="14">mdi-lightning-bolt-outline</v-icon>
            {{ tLabel('lot_current_stock', 'Current Stock') }}
          </v-chip>

          <!-- VCalendar Single-Date Picker for "Stock on Any Day" -->
          <v-menu v-model="dateMenuOpen" :close-on-content-click="false" location="bottom start">
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                size="small"
                :variant="asOfDate ? 'flat' : 'outlined'"
                color="#a21ee5"
                rounded="pill"
                :class="['font-weight-bold text-none px-4', { 'text-white': Boolean(asOfDate) }]"
                prepend-icon="mdi-calendar-clock"
              >
                <template v-if="asOfDate">
                  {{ tLabel('lot_stock_on_day', 'Stock on') }}: {{ formatDate(asOfDate) }}
                </template>
                <template v-else>
                  {{ tLabel('lot_pick_any_day', 'Stock on Any Day...') }}
                </template>
              </v-btn>
            </template>

            <v-card class="rounded-xl border bg-surface pa-4" elevation="14" min-width="310">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2 pb-2 border-b">
                <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #a21ee5;">
                  <v-icon size="15" color="#a21ee5">mdi-history</v-icon>
                  {{ tLabel('lot_stock_on_any_day_title', 'Reconstruct Stock on Any Day') }}
                </span>
                <div class="d-flex align-center ga-1">
                  <v-chip size="x-small" color="#a21ee5" variant="tonal" class="cursor-pointer font-weight-bold" @click="setQuickDay(0)">
                    {{ tLabel('today', 'Today') }}
                  </v-chip>
                  <v-chip size="x-small" color="#a21ee5" variant="tonal" class="cursor-pointer font-weight-bold" @click="setQuickDay(-1)">
                    {{ tLabel('yesterday', 'Yesterday') }}
                  </v-chip>
                  <v-chip
                    v-if="asOfDate"
                    size="x-small"
                    color="red-lighten-1"
                    variant="tonal"
                    class="cursor-pointer font-weight-bold"
                    @click="clearAsOfDate"
                  >
                    {{ tLabel('clear', 'Clear') }}
                  </v-chip>
                </div>
              </div>

              <DatePicker
                v-model="asOfDateModel"
                :is-dark="isDark"
                :locale="langShort"
                :max-date="new Date()"
                mode="date"
                color="purple"
                expanded
                borderless
              />
            </v-card>
          </v-menu>

          <!-- Reconciliation Health Badge -->
          <v-tooltip v-if="reconciliationInfo" location="bottom">
            <template #activator="{ props: tipProps }">
              <v-chip
                v-bind="tipProps"
                size="small"
                :color="reconciliationInfo.unresolved_missing_count > 0 ? 'warning' : '#00897B'"
                variant="tonal"
                class="font-weight-bold tabular-nums"
              >
                <v-icon start size="14">
                  {{ reconciliationInfo.unresolved_missing_count > 0 ? 'mdi-alert-circle-outline' : 'mdi-shield-check-outline' }}
                </v-icon>
                {{ formatInteger(reconciliationInfo.resolved_lots_count || 0) }} {{ tLabel('lot_status_resolved', 'Resolved') }}
                <span v-if="reconciliationInfo.legacy_duplicate_groups_count > 0" class="ml-1 opacity-80">
                  &bull; {{ formatInteger(reconciliationInfo.legacy_duplicate_groups_count) }} {{ tLabel('lot_legacy_dups_short', 'legacy dups') }}
                </span>
              </v-chip>
            </template>
            <div class="text-caption">
              <div>{{ tLabel('lot_status_resolved', 'Resolved') }}: {{ formatInteger(reconciliationInfo.resolved_lots_count || 0) }}</div>
              <div>{{ tLabel('lot_status_legacy_duplicate', 'Legacy Duplicate') }}: {{ formatInteger(reconciliationInfo.legacy_duplicate_groups_count || 0) }}</div>
              <div>{{ tLabel('lot_status_unresolved_missing', 'Missing Bon') }}: {{ formatInteger(reconciliationInfo.unresolved_missing_count || 0) }}</div>
            </div>
          </v-tooltip>
        </div>

        <!-- Primary Lot Ledger Actions -->
        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            size="small"
            color="#a21ee5"
            variant="flat"
            rounded="pill"
            prepend-icon="mdi-plus"
            class="font-weight-bold text-white text-none px-4"
            @click="openActionDialog('entry')"
          >
            {{ tLabel('lot_new_entry', 'New Lot Entry') }}
          </v-btn>

          <v-btn
            size="small"
            color="#a21ee5"
            variant="tonal"
            rounded="pill"
            prepend-icon="mdi-arrow-up-bold-box-outline"
            class="font-weight-bold text-none px-4"
            @click="openActionDialog('exit')"
          >
            {{ tLabel('lot_record_exit', 'Record Exit') }}
          </v-btn>

          <v-btn
            size="small"
            color="#a21ee5"
            variant="outlined"
            rounded="pill"
            prepend-icon="mdi-tune-variant"
            class="font-weight-bold text-none px-3"
            @click="openActionDialog('adjustment')"
          >
            {{ tLabel('lot_record_adjustment', 'Adjustment') }}
          </v-btn>

          <v-tooltip :text="tLabel('wh_timeline_export_csv', 'Export CSV')" location="top">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="tonal"
                color="#a21ee5"
                rounded="pill"
                :disabled="!lotRows.length"
                @click="exportLotsCsv"
              >
                <v-icon size="18">mdi-file-delimited-outline</v-icon>
              </v-btn>
            </template>
          </v-tooltip>

          <v-tooltip :text="tLabel('refresh', 'Refresh')" location="top">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="tonal"
                color="#a21ee5"
                rounded="pill"
                :loading="loading"
                @click="refreshAll"
              >
                <v-icon size="18">mdi-refresh</v-icon>
              </v-btn>
            </template>
          </v-tooltip>

          <v-tooltip v-if="hasActiveFilters" :text="tLabel('clear_filters', 'Clear Filters')" location="top">
            <template #activator="{ props: tipProps }">
              <v-btn
                v-bind="tipProps"
                icon
                size="small"
                variant="tonal"
                color="warning"
                rounded="pill"
                @click="resetFilters"
              >
                <v-icon size="18">mdi-filter-off</v-icon>
              </v-btn>
            </template>
          </v-tooltip>
        </div>
      </div>

      <!-- Row 2: AddCharge-Style Filter Inputs -->
      <v-row dense align="center">
        <v-col cols="12" sm="6" md="2">
          <v-autocomplete
            v-model="filters.warehouse_id"
            :items="warehouses"
            item-title="name"
            item-value="id"
            :label="tLabel('warehouse', 'Warehouse')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            prepend-inner-icon="mdi-warehouse"
            clearable
            hide-details
          />
        </v-col>

        <v-col cols="12" sm="6" md="2">
          <v-select
            v-model="filters.stockable_type"
            :items="articleTypeFilterOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('article_type', 'Article Type')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            prepend-inner-icon="mdi-shape-outline"
            hide-details
            @update:modelValue="filters.stockable_id = null"
          />
        </v-col>

        <v-col cols="12" sm="6" md="3">
          <v-autocomplete
            v-model="filters.stockable_id"
            :items="articleFilterOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('type_article', 'Fish Type / Article')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            prepend-inner-icon="mdi-fish"
            clearable
            hide-details
          />
        </v-col>

        <v-col cols="12" sm="6" md="2">
          <v-text-field
            v-model="filters.bon"
            :label="tLabel('lot_entry_bon', 'Entry Bon')"
            :placeholder="tLabel('lot_search_bon_placeholder', 'Search bon #...')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            prepend-inner-icon="mdi-barcode"
            clearable
            hide-details
          />
        </v-col>

        <v-col cols="6" sm="6" md="2">
          <v-select
            v-model="filters.status"
            :items="statusFilterOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('wh_stock_status', 'Stock Status')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            prepend-inner-icon="mdi-package-check"
            hide-details
          />
        </v-col>

        <v-col cols="6" sm="6" md="1">
          <v-select
            v-model="filters.bon_resolution_status"
            :items="resolutionFilterOptions"
            item-title="title"
            item-value="value"
            :label="tLabel('lot_bon_quality', 'Bon')"
            variant="outlined"
            density="compact"
            rounded="pill"
            color="#a21ee5"
            hide-details
          />
        </v-col>
      </v-row>
    </v-card>

    <!-- Historical Snapshot Banner + Daily Reconciliation Strip (when "Stock on any day" is selected) -->
    <v-card
      v-if="asOfDate"
      class="rounded-xl border pa-4 sll-historical-card"
      style="border-radius: 16px !important;"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-2">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-icon size="20" color="#a21ee5">mdi-calendar-check-outline</v-icon>
          <span class="text-subtitle-2 font-weight-bold" style="color: #a21ee5;">
            {{ tLabel('lot_historical_snapshot_title', 'Historical Stock Snapshot') }}: {{ formatDate(asOfDate) }}
          </span>
          <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold">
            {{ tLabel('lot_immutable_past_badge', 'Computed from movement ledger <= end of day') }}
          </v-chip>
        </div>

        <v-btn
          size="x-small"
          variant="tonal"
          color="#a21ee5"
          rounded="pill"
          class="font-weight-bold text-none"
          @click="clearAsOfDate"
        >
          {{ tLabel('lot_back_to_current', 'Back to Current Stock') }}
        </v-btn>
      </div>

      <!-- Daily Report Totals Reconciliation Strip -->
      <div v-if="dailyReport?.totals" class="sll-daily-strip mt-2 pt-2 border-t">
        <div class="sll-daily-pill">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_opening', 'Opening') }}</span>
          <span class="sll-daily-pill__val tabular-nums">{{ formatNumber(dailyReport.totals.opening_qty) }} {{ scopeUnit }}</span>
        </div>
        <div class="sll-daily-pill">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_entries', '+ Entries') }}</span>
          <span class="sll-daily-pill__val tabular-nums" style="color: #00897B;">+{{ formatNumber(dailyReport.totals.entries_qty) }} {{ scopeUnit }}</span>
        </div>
        <div class="sll-daily-pill">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_exits', '- Exits') }}</span>
          <span class="sll-daily-pill__val tabular-nums" style="color: #E65100;">-{{ formatNumber(dailyReport.totals.exits_qty) }} {{ scopeUnit }}</span>
        </div>
        <div class="sll-daily-pill">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_adjustments', 'Adjustments') }}</span>
          <span class="sll-daily-pill__val tabular-nums">{{ formatNumber(dailyReport.totals.adjustments_qty) }} {{ scopeUnit }}</span>
        </div>
        <div class="sll-daily-pill">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_reversals', 'Reversals') }}</span>
          <span class="sll-daily-pill__val tabular-nums">{{ formatNumber(dailyReport.totals.reversals_qty) }} {{ scopeUnit }}</span>
        </div>
        <div class="sll-daily-pill sll-daily-pill--closing">
          <span class="sll-daily-pill__lbl">{{ tLabel('lot_daily_closing', 'Closing') }}</span>
          <span class="sll-daily-pill__val tabular-nums font-weight-bold" style="color: #a21ee5;">
            {{ formatNumber(dailyReport.totals.closing_qty) }} {{ scopeUnit }}
          </span>
        </div>
        <v-chip
          size="small"
          :color="dailyReport.totals.reconciled ? 'success' : 'error'"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">{{ dailyReport.totals.reconciled ? 'mdi-check-decagram' : 'mdi-alert-circle' }}</v-icon>
          {{ dailyReport.totals.reconciled ? tLabel('lot_reconciled', 'Reconciled') : `${tLabel('lot_delta', 'Delta')}: ${formatNumber(dailyReport.totals.delta)}` }}
        </v-chip>
      </div>
    </v-card>

    <!-- 4-Card Summary KPI Strip -->
    <div v-if="loading && !lotData" class="sll-kpi-grid">
      <v-card v-for="k in 4" :key="'sll-kpi-sk-' + k" class="rounded-xl border bg-surface pa-4" elevation="0">
        <div class="d-flex align-center justify-space-between ga-2 mb-2">
          <v-skeleton-loader type="text" width="48%" height="12" class="app-skel-cell" />
          <div
            v-if="k === 4"
            class="skel-bone skel-pill flex-shrink-0"
            style="width: 68px; height: 20px;"
          ></div>
          <div
            v-else
            class="skel-bone skel-circle flex-shrink-0"
            style="width: 18px; height: 18px;"
          ></div>
        </div>
        <v-skeleton-loader type="heading" width="70%" height="26" class="app-skel-cell mb-2" />
        <v-skeleton-loader type="text" width="58%" height="12" class="app-skel-cell" />
      </v-card>
    </div>

    <div v-else class="sll-kpi-grid">
      <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
        <div class="d-flex align-center justify-space-between mb-1">
          <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ tLabel('lots', 'Lots') }}</span>
          <v-icon size="18" color="#a21ee5">mdi-barcode-scan</v-icon>
        </div>
        <div class="text-h5 font-weight-bold tabular-nums" style="color: #a21ee5;">
          {{ formatInteger(summary.lots_count || 0) }}
        </div>
        <div class="text-caption text-medium-emphasis mt-1">
          {{ asOfDate ? `${tLabel('lot_as_of_date', 'As of')} ${formatDate(asOfDate)}` : tLabel('lot_current_stock', 'Current Stock') }}
        </div>
      </v-card>

      <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
        <div class="d-flex align-center justify-space-between mb-1">
          <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ tLabel('lot_total_entered', 'Total Entered') }}</span>
          <v-icon size="18" color="#00897B">mdi-arrow-down-bold-circle-outline</v-icon>
        </div>
        <div class="text-h5 font-weight-bold tabular-nums" style="color: #00897B;">
          {{ formatNumber(scope === 'packaging' ? summary.total_entered_packages : summary.total_entered_weight) }}
          <span class="text-caption font-weight-medium">{{ scopeUnit }}</span>
        </div>
        <div class="text-caption text-medium-emphasis mt-1">
          {{ tLabel('lot_cumulative_entries', 'Up to selected day') }}
        </div>
      </v-card>

      <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
        <div class="d-flex align-center justify-space-between mb-1">
          <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ tLabel('lot_total_exited', 'Total Exited') }}</span>
          <v-icon size="18" color="#E65100">mdi-arrow-up-bold-circle-outline</v-icon>
        </div>
        <div class="text-h5 font-weight-bold tabular-nums" style="color: #E65100;">
          {{ formatNumber(scope === 'packaging' ? summary.total_exited_packages : summary.total_exited_weight) }}
          <span class="text-caption font-weight-medium">{{ scopeUnit }}</span>
        </div>
        <div class="text-caption text-medium-emphasis mt-1">
          {{ tLabel('lot_cumulative_exits', 'Sales, production & transfers') }}
        </div>
      </v-card>

      <v-card class="rounded-xl border bg-surface pa-4" elevation="0">
        <div class="d-flex align-center justify-space-between mb-1">
          <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ tLabel('lot_total_remaining', 'Remaining Stock') }}</span>
          <v-chip
            size="x-small"
            :color="summary.reconciled !== false ? 'success' : 'error'"
            variant="tonal"
            class="font-weight-bold"
          >
            {{ summary.reconciled !== false ? tLabel('lot_reconciled', 'Reconciled') : tLabel('lot_mismatch', 'Check') }}
          </v-chip>
        </div>
        <div class="text-h5 font-weight-bold tabular-nums" style="color: #a21ee5;">
          {{ formatNumber(scope === 'packaging' ? summary.total_remaining_packages : summary.total_remaining_weight) }}
          <span class="text-caption font-weight-medium">{{ scopeUnit }}</span>
        </div>
        <div class="text-caption text-medium-emphasis mt-1">
          {{ tLabel('lot_entered_minus_exited', 'Entered - Exited (Ledger)') }}
        </div>
      </v-card>
    </div>

    <!-- Per Fish-Type / Article Summary Strip (clickable quick filter) -->
    <v-card
      v-if="byFishType.length > 0"
      class="rounded-xl border bg-surface pa-4"
      style="border-radius: 18px !important;"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <div class="d-flex align-center ga-2">
          <v-icon size="18" color="#a21ee5">mdi-fish</v-icon>
          <span class="text-subtitle-2 font-weight-bold">
            {{ tLabel('lot_by_fish_type_summary', 'Stock Summary by Fish Type / Article') }}
          </span>
          <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatInteger(byFishType.length) }}
          </v-chip>
        </div>
        <v-btn
          v-if="filters.stockable_id"
          size="x-small"
          variant="tonal"
          color="warning"
          rounded="pill"
          class="font-weight-bold text-none"
          @click="filters.stockable_id = null"
        >
          {{ tLabel('lot_show_all_articles', 'Show All Articles') }}
        </v-btn>
      </div>

      <div class="sll-fish-grid">
        <div
          v-for="art in byFishType"
          :key="`${art.stockable_type}_${art.stockable_id}`"
          class="sll-fish-chip-card rounded-xl border pa-3 cursor-pointer"
          :class="{ 'sll-fish-chip-card--active': Number(filters.stockable_id) === Number(art.stockable_id) && filters.stockable_type === art.stockable_type }"
          @click="toggleFishTypeFilter(art)"
        >
          <div class="d-flex align-center justify-space-between ga-2 mb-1">
            <span class="font-weight-bold text-body-2 text-truncate">{{ art.article_name || `#${art.stockable_id}` }}</span>
            <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
              {{ formatInteger(art.lots_count) }} {{ tLabel('lots', 'lots') }}
            </v-chip>
          </div>
          <div class="d-flex align-center justify-space-between text-caption tabular-nums mt-1">
            <span class="text-medium-emphasis">
              +{{ formatNumber(art.entered_qty) }} / -{{ formatNumber(art.exited_qty) }}
            </span>
            <span class="font-weight-bold" style="color: #00897B;">
              {{ formatNumber(art.remaining_qty) }} {{ art.unit || scopeUnit }}
            </span>
          </div>
        </div>
      </div>
    </v-card>

    <!-- Main Lot List Data Table -->
    <v-card
      class="rounded-xl border bg-surface overflow-hidden"
      style="border-radius: 18px !important;"
      elevation="0"
    >
      <div class="px-4 py-3 border-b d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2">
          <v-icon size="18" color="#a21ee5">mdi-table-large</v-icon>
          <span class="text-subtitle-2 font-weight-bold">
            {{ tLabel('lot_ledger_table_title', 'Lots by Entry Bon') }}
          </span>
          <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold tabular-nums">
            {{ formatInteger(pagination.total) }} {{ tLabel('records', 'records') }}
          </v-chip>
        </div>

        <v-chip
          size="x-small"
          :color="loading ? '#a21ee5' : '#059669'"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-progress-circular v-if="loading" indeterminate size="10" width="2" color="#a21ee5" class="mr-2" />
          <v-icon v-else start size="10" color="#059669">mdi-circle</v-icon>
          {{ loading ? tLabel('loading', 'Loading...') : tLabel('wh_live_sync_active', 'Live') }}
        </v-chip>
      </div>

      <!-- Error Alert -->
      <v-alert v-if="loadError" type="error" variant="tonal" class="ma-4" rounded="xl">
        <div class="d-flex align-center justify-space-between ga-2">
          <span>{{ loadError }}</span>
          <v-btn size="x-small" color="error" variant="flat" rounded="pill" @click="fetchLots">
            {{ tLabel('retry', 'Retry') }}
          </v-btn>
        </div>
      </v-alert>

      <div class="sll-table-wrap">
        <v-table density="compact" fixed-header class="sll-table">
          <thead>
            <tr>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('lot_entry_bon', 'Entry Bon') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('type_article', 'Fish Type / Article') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('warehouse', 'Warehouse') }}</th>
              <th class="text-left text-caption font-weight-bold text-uppercase">{{ tLabel('lot_entry_date', 'Entry Date') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('lot_entered_qty', 'Entered') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('lot_exited_qty', 'Exited') }}</th>
              <th class="text-right text-caption font-weight-bold text-uppercase">{{ tLabel('lot_remaining_qty', 'Remaining') }}</th>
              <th class="text-center text-caption font-weight-bold text-uppercase">{{ tLabel('status', 'Status') }}</th>
              <th class="text-center text-caption font-weight-bold text-uppercase">{{ tLabel('lot_movements_col', 'Movements') }}</th>
              <th class="text-center text-caption font-weight-bold text-uppercase">{{ tLabel('actions', 'Actions') }}</th>
            </tr>
          </thead>

          <!-- Loading Skeleton -->
          <tbody v-if="loading">
            <tr v-for="r in 8" :key="'sll-sk-' + r" class="app-skeleton-table-row">
              <td>
                <v-skeleton-loader type="chip" width="96" height="20" class="app-skel-cell" />
              </td>
              <td>
                <v-skeleton-loader type="text" width="136" height="12" class="app-skel-cell" />
              </td>
              <td>
                <v-skeleton-loader type="text" width="108" height="12" class="app-skel-cell" />
              </td>
              <td>
                <v-skeleton-loader type="text" width="82" height="12" class="app-skel-cell" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="74" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="74" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-right">
                <v-skeleton-loader type="text" width="78" height="12" class="app-skel-cell ml-auto" />
              </td>
              <td class="text-center">
                <v-skeleton-loader type="chip" width="72" height="20" class="app-skel-cell mx-auto" />
              </td>
              <td class="text-center">
                <v-skeleton-loader type="chip" width="48" height="20" class="app-skel-cell mx-auto" />
              </td>
              <td class="text-center">
                <div class="d-inline-flex align-center justify-center ga-1">
                  <v-skeleton-loader v-for="a in 3" :key="'sll-act-' + r + '-' + a" type="avatar" width="24" height="24" class="app-skel-cell" />
                </div>
              </td>
            </tr>
          </tbody>

          <!-- Empty State -->
          <tbody v-else-if="!lotRows.length">
            <tr>
              <td colspan="10" class="text-center py-12 px-4">
                <v-icon size="38" color="#a21ee5" class="mb-2">mdi-barcode-off</v-icon>
                <div class="text-subtitle-1 font-weight-bold mb-1">
                  {{ tLabel('lot_empty_title', 'No stock lots match the active filters') }}
                </div>
                <div class="text-caption text-medium-emphasis mb-3">
                  {{ tLabel('lot_empty_desc', 'Adjust the date, warehouse, fish type, or bon filter, or create a new lot entry.') }}
                </div>
                <v-btn
                  v-if="hasActiveFilters"
                  size="small"
                  variant="tonal"
                  color="warning"
                  rounded="pill"
                  prepend-icon="mdi-filter-off"
                  class="font-weight-bold text-none"
                  @click="resetFilters"
                >
                  {{ tLabel('clear_filters', 'Clear Filters') }}
                </v-btn>
              </td>
            </tr>
          </tbody>

          <!-- Loaded Lots -->
          <tbody v-else>
            <tr
              v-for="lot in lotRows"
              :key="lot.id"
              class="sll-row cursor-pointer"
              @click="openMovementsDialog(lot)"
            >
              <!-- Entry Bon -->
              <td class="text-no-wrap">
                <div class="d-flex align-center ga-1 flex-wrap">
                  <v-chip size="x-small" color="#a21ee5" variant="tonal" class="font-weight-bold font-mono">
                    {{ lot.entry_bon || lot.reception_tracking_number || `#${lot.id}` }}
                  </v-chip>
                  <v-chip
                    v-if="lot.bon_resolution_status && lot.bon_resolution_status !== 'resolved'"
                    size="x-small"
                    color="warning"
                    variant="outlined"
                    class="font-weight-bold"
                  >
                    {{ resolutionLabel(lot.bon_resolution_status) }}
                  </v-chip>
                </div>
              </td>

              <!-- Fish Type / Article -->
              <td>
                <div class="d-flex align-center ga-2">
                  <v-icon size="15" :color="tColor(lot.stockable_type)">{{ tIcon(lot.stockable_type) }}</v-icon>
                  <span class="font-weight-semibold text-body-2">{{ lot.article_name || `#${lot.stockable_id}` }}</span>
                </div>
              </td>

              <!-- Warehouse -->
              <td class="text-caption font-weight-medium">
                {{ lot.warehouse_name || `#${lot.warehouse_id}` }}
              </td>

              <!-- Entry Date -->
              <td class="text-no-wrap tabular-nums text-caption">
                {{ formatDate(lot.entry_date) }}
              </td>

              <!-- Entered -->
              <td class="text-right text-no-wrap tabular-nums text-caption">
                <span class="font-weight-medium">{{ formatNumber(lot.entered_qty) }}</span>
                <span class="text-medium-emphasis ml-1">{{ lot.unit || scopeUnit }}</span>
              </td>

              <!-- Exited -->
              <td class="text-right text-no-wrap tabular-nums text-caption" style="color: #E65100;">
                <span class="font-weight-medium">{{ formatNumber(lot.exited_qty) }}</span>
                <span class="text-medium-emphasis ml-1">{{ lot.unit || scopeUnit }}</span>
              </td>

              <!-- Remaining -->
              <td class="text-right text-no-wrap tabular-nums">
                <span class="font-weight-bold text-body-2" :style="{ color: Number(lot.remaining_qty) > 0 ? '#00897B' : '#546E7A' }">
                  {{ formatNumber(lot.remaining_qty) }}
                </span>
                <span class="text-caption text-medium-emphasis ml-1">{{ lot.unit || scopeUnit }}</span>
              </td>

              <!-- Status -->
              <td class="text-center">
                <v-chip
                  size="x-small"
                  :color="lotStatusColor(lot.status)"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  {{ lotStatusLabel(lot.status) }}
                </v-chip>
              </td>

              <!-- Movements Count -->
              <td class="text-center">
                <v-chip
                  size="x-small"
                  color="#a21ee5"
                  variant="outlined"
                  class="font-weight-bold tabular-nums"
                >
                  <v-icon start size="12">mdi-history</v-icon>
                  {{ formatInteger(lot.movements_count || 0) }}
                </v-chip>
              </td>

              <!-- Actions -->
              <td class="text-center text-no-wrap" @click.stop>
                <div class="d-inline-flex align-center ga-1">
                  <v-tooltip :text="tLabel('lot_view_history', 'View Movement History')" location="top">
                    <template #activator="{ props: tipProps }">
                      <v-btn
                        v-bind="tipProps"
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#a21ee5"
                        @click="openMovementsDialog(lot)"
                      >
                        <v-icon size="15">mdi-timeline-text-outline</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>

                  <v-tooltip :text="tLabel('lot_record_exit', 'Record Exit')" location="top">
                    <template #activator="{ props: tipProps }">
                      <v-btn
                        v-bind="tipProps"
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#a21ee5"
                        :disabled="Number(lot.remaining_qty) <= 0 || Boolean(asOfDate)"
                        @click="openActionDialog('exit', lot)"
                      >
                        <v-icon size="15">mdi-arrow-up-bold-box-outline</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>

                  <v-tooltip :text="tLabel('lot_record_adjustment', 'Adjustment')" location="top">
                    <template #activator="{ props: tipProps }">
                      <v-btn
                        v-bind="tipProps"
                        icon
                        size="x-small"
                        variant="tonal"
                        color="#a21ee5"
                        :disabled="Boolean(asOfDate)"
                        @click="openActionDialog('adjustment', lot)"
                      >
                        <v-icon size="15">mdi-tune-variant</v-icon>
                      </v-btn>
                    </template>
                  </v-tooltip>
                </div>
              </td>
            </tr>
          </tbody>
        </v-table>
      </div>

      <!-- Server Pagination Bar -->
      <div
        v-if="pagination.last_page > 1"
        class="px-4 py-3 border-t d-flex align-center justify-space-between flex-wrap ga-2"
      >
        <span class="text-caption text-medium-emphasis tabular-nums">
          {{ tLabel('page', 'Page') }} {{ pagination.current_page }} / {{ pagination.last_page }}
          ({{ formatInteger(pagination.total) }} {{ tLabel('records', 'records') }})
        </span>
        <v-pagination
          v-model="currentPage"
          :length="pagination.last_page"
          :total-visible="7"
          density="compact"
          active-color="#a21ee5"
          rounded="circle"
        />
      </div>
    </v-card>

    <!-- Per-Lot Movement History & Reversal Dialog -->
    <StockLotMovementsDialog
      v-model="movementsDialogOpen"
      :lot="activeHistoryLot"
      :as-of-date="asOfDate"
      :refresh-version="localRefreshTick"
      @reversed="onMovementReversed"
      @open-action="onActionFromHistory"
    />

    <!-- Direct Entry / Exit / Adjustment Dialog -->
    <StockLotActionDialog
      v-model="actionDialogOpen"
      :initial-mode="actionDialogMode"
      :initial-lot="actionDialogLot"
      :warehouses="warehouses"
      :scope="scope"
      @completed="onActionCompleted"
    />

    <!-- Summary Snackbar (Rule 5 — AddCharge Style with Countdown Progress Bar) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="350"
      max-width="430"
      @update:modelValue="val => { if (!val) stopSnackbarTimer(); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#a21ee5" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-2">
        <v-icon color="success" class="mr-2">mdi-check-circle</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider color="#a21ee5" class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.operation">
          <v-icon size="14" color="#a21ee5" class="mr-1">mdi-swap-vertical</v-icon>
          <span class="text-medium-emphasis">{{ tLabel('operation', 'Operation') }}:</span>
          <strong class="ml-1">{{ summarySnackbar.operation }}</strong>
        </div>
        <div v-if="summarySnackbar.bon">
          <v-icon size="14" color="#a21ee5" class="mr-1">mdi-barcode</v-icon>
          <span class="text-medium-emphasis">{{ tLabel('lot_entry_bon', 'Entry Bon') }}:</span>
          <strong class="ml-1 font-mono">{{ summarySnackbar.bon }}</strong>
        </div>
        <div v-if="summarySnackbar.article">
          <v-icon size="14" color="#a21ee5" class="mr-1">mdi-fish</v-icon>
          <span class="text-medium-emphasis">{{ tLabel('type_article', 'Article') }}:</span>
          <strong class="ml-1">{{ summarySnackbar.article }}</strong>
        </div>
        <div v-if="summarySnackbar.date">
          <v-icon size="14" color="#a21ee5" class="mr-1">mdi-calendar</v-icon>
          <span class="text-medium-emphasis">{{ tLabel('date', 'Date') }}:</span>
          <strong class="ml-1">{{ formatDate(summarySnackbar.date) }}</strong>
        </div>
        <v-divider class="my-1" />
        <div class="d-flex ga-4 flex-wrap tabular-nums">
          <div v-if="summarySnackbar.qty">
            <v-icon size="14" color="#a21ee5" class="mr-1">mdi-weight-kilogram</v-icon>
            <span class="text-medium-emphasis">{{ tLabel('quantity', 'Quantity') }}:</span>
            <strong class="ml-1" style="color: #a21ee5;">{{ summarySnackbar.qty }}</strong>
          </div>
          <div v-if="summarySnackbar.remaining">
            <v-icon size="14" color="success" class="mr-1">mdi-package-check</v-icon>
            <span class="text-medium-emphasis">{{ tLabel('lot_remaining_qty', 'Remaining') }}:</span>
            <strong class="ml-1 text-success">{{ summarySnackbar.remaining }}</strong>
          </div>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import axios from 'axios';
import moment from 'moment';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';
import StockLotMovementsDialog from './StockLotMovementsDialog.vue';
import StockLotActionDialog from './StockLotActionDialog.vue';

defineOptions({ name: 'StockLotLedgerPanel' });

const props = defineProps({
  scope: {
    type: String,
    default: 'company',
  },
  warehouses: {
    type: Array,
    default: () => [],
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
});

const auth = useAuth();
const main = useMain();
const {
  isDark,
  tLabel,
  formatNumber,
  formatInteger,
  formatDate,
  lotStatusColor,
  lotStatusLabel,
  tIcon,
  tColor,
  exportRowsToCsv,
  locale,
} = useWarehouseFormatters();

const loading = ref(false);
const loadError = ref('');
const lotData = ref(null);
const dailyReport = ref(null);
const reconciliationInfo = ref(null);

const dateMenuOpen = ref(false);
const asOfDate = ref(null);
const currentPage = ref(1);
const perPage = ref(25);
const localRefreshTick = ref(0);

const filters = reactive({
  warehouse_id: null,
  stockable_type: props.scope === 'packaging' ? 'PackageType' : 'all',
  stockable_id: null,
  bon: '',
  status: 'in_stock',
  bon_resolution_status: 'all',
});

// Dialogs
const movementsDialogOpen = ref(false);
const activeHistoryLot = ref(null);

const actionDialogOpen = ref(false);
const actionDialogMode = ref('entry');
const actionDialogLot = ref(null);

// Summary Snackbar (AddCharge style)
const summarySnackbar = reactive({
  show: false,
  title: '',
  operation: '',
  bon: '',
  article: '',
  qty: '',
  remaining: '',
  date: '',
});
const snackbarProgress = ref(100);
let snackbarTimer = null;

function stopSnackbarTimer() {
  if (snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
}

function showSummarySnackbar(title, details = {}) {
  stopSnackbarTimer();
  Object.assign(summarySnackbar, {
    show: true,
    title: title || tLabel('lot_operation_success', 'Stock lot updated'),
    operation: details.operation || '',
    bon: details.bon || '',
    article: details.article || '',
    qty: details.qty || '',
    remaining: details.remaining || '',
    date: details.date || '',
  });
  snackbarProgress.value = 100;
  snackbarTimer = setInterval(() => {
    snackbarProgress.value = Math.max(0, snackbarProgress.value - 1.25);
    if (snackbarProgress.value <= 0) {
      stopSnackbarTimer();
      summarySnackbar.show = false;
    }
  }, 100);
}

const lang = computed(() => main.lang?.code || locale.value || 'en');
const langShort = computed(() => main.lang?.short || main.lang?.code || 'en');
const scopeUnit = computed(() => (props.scope === 'packaging' ? tLabel('units', 'units') : 'Kg'));

const asOfDateModel = computed({
  get: () => {
    if (!asOfDate.value) return null;
    const [y, m, d] = asOfDate.value.split('-').map(Number);
    return Number.isFinite(y) && Number.isFinite(m) && Number.isFinite(d) ? new Date(y, m - 1, d) : null;
  },
  set: (val) => {
    asOfDate.value = val ? moment(val).format('YYYY-MM-DD') : null;
    dateMenuOpen.value = false;
    currentPage.value = 1;
  },
});

const articleTypeFilterOptions = computed(() => {
  if (props.scope === 'packaging') {
    return [{ title: tLabel('packages', 'Packaging'), value: 'PackageType' }];
  }
  return [
    { title: tLabel('all', 'All'), value: 'all' },
    { title: tLabel('fish', 'Fish'), value: 'FishType' },
    { title: tLabel('guano', 'Guano'), value: 'GuanoType' },
    { title: tLabel('packages', 'Packaging'), value: 'PackageType' },
  ];
});

const articleFilterOptions = computed(() => {
  const l = lang.value;
  const type = filters.stockable_type;
  if (type === 'GuanoType') {
    return (auth.guano_type?.list || []).map((g) => ({
      title: g[`name_${l}`] || g.name_en || g.name_fr || `#${g.id}`,
      value: g.id,
    }));
  }
  if (type === 'PackageType') {
    return (auth.package_type?.list || []).map((p) => ({
      title: p[`name_${l}`] || p.name_en || p.name_fr || `#${p.id}`,
      value: p.id,
    }));
  }
  return (auth.fish_type?.list || []).map((f) => ({
    title: f[`name_${l}`] || f.name_en || f.name_fr || `#${f.id}`,
    value: f.id,
  }));
});

const statusFilterOptions = computed(() => [
  { title: tLabel('wh_status_in_stock', 'In Stock'), value: 'in_stock' },
  { title: tLabel('wh_status_all', 'All Lots'), value: 'all' },
  { title: tLabel('wh_status_partially_out', 'Partially Out'), value: 'partially_out' },
  { title: tLabel('wh_status_depleted', 'Depleted'), value: 'depleted' },
]);

const resolutionFilterOptions = computed(() => [
  { title: tLabel('all', 'All'), value: 'all' },
  { title: tLabel('lot_status_resolved', 'Resolved'), value: 'resolved' },
  { title: tLabel('lot_status_legacy_duplicate', 'Legacy Dup'), value: 'legacy_duplicate' },
  { title: tLabel('lot_status_unresolved_missing', 'Missing Bon'), value: 'unresolved_missing' },
]);

const summary = computed(() => lotData.value?.summary || {});
const byFishType = computed(() => (Array.isArray(lotData.value?.by_fish_type) ? lotData.value.by_fish_type : []));
const lotRows = computed(() => (Array.isArray(lotData.value?.lots?.data) ? lotData.value.lots.data : []));
const pagination = computed(() => ({
  current_page: Number(lotData.value?.lots?.current_page || 1),
  last_page: Number(lotData.value?.lots?.last_page || 1),
  per_page: Number(lotData.value?.lots?.per_page || perPage.value),
  total: Number(lotData.value?.lots?.total || 0),
}));

const hasActiveFilters = computed(() =>
  Boolean(
    asOfDate.value ||
    filters.warehouse_id ||
    filters.stockable_id ||
    String(filters.bon || '').trim() ||
    filters.status !== 'in_stock' ||
    filters.bon_resolution_status !== 'all' ||
    (props.scope !== 'packaging' && filters.stockable_type !== 'all')
  )
);

function resolutionLabel(status) {
  if (status === 'legacy_duplicate') return tLabel('lot_status_legacy_duplicate', 'Legacy Duplicate');
  if (status === 'unresolved_missing') return tLabel('lot_status_unresolved_missing', 'Missing Bon');
  return tLabel('lot_status_resolved', 'Resolved');
}

function setQuickDay(offsetDays) {
  asOfDate.value = moment().add(offsetDays, 'days').format('YYYY-MM-DD');
  dateMenuOpen.value = false;
  currentPage.value = 1;
}

function clearAsOfDate() {
  asOfDate.value = null;
  dailyReport.value = null;
  dateMenuOpen.value = false;
  currentPage.value = 1;
}

function resetFilters() {
  asOfDate.value = null;
  dailyReport.value = null;
  filters.warehouse_id = null;
  filters.stockable_type = props.scope === 'packaging' ? 'PackageType' : 'all';
  filters.stockable_id = null;
  filters.bon = '';
  filters.status = 'in_stock';
  filters.bon_resolution_status = 'all';
  currentPage.value = 1;
}

function toggleFishTypeFilter(art) {
  if (Number(filters.stockable_id) === Number(art.stockable_id) && filters.stockable_type === art.stockable_type) {
    filters.stockable_id = null;
  } else {
    filters.stockable_type = art.stockable_type;
    filters.stockable_id = Number(art.stockable_id);
  }
  currentPage.value = 1;
}

let fetchSeq = 0;
let debounceTimer = null;

function buildQueryParams() {
  const params = {
    scope: props.scope || 'company',
    status: filters.status || 'in_stock',
    per_page: perPage.value,
    page: currentPage.value,
  };
  if (asOfDate.value) params.as_of_date = asOfDate.value;
  if (filters.warehouse_id) params.warehouse_id = Number(filters.warehouse_id);
  if (filters.stockable_type && filters.stockable_type !== 'all') params.stockable_type = filters.stockable_type;
  if (filters.stockable_id) params.stockable_id = Number(filters.stockable_id);
  if (String(filters.bon || '').trim()) params.bon = String(filters.bon).trim();
  if (filters.bon_resolution_status && filters.bon_resolution_status !== 'all') {
    params.bon_resolution_status = filters.bon_resolution_status;
  }
  return params;
}

async function fetchLots() {
  const seq = ++fetchSeq;
  loading.value = true;
  loadError.value = '';

  try {
    const params = buildQueryParams();
    const requests = [axios.get('/api/stock-lots', { params })];
    if (asOfDate.value) {
      const reportParams = {
        date: asOfDate.value,
        scope: props.scope || 'company',
      };
      if (filters.warehouse_id) reportParams.warehouse_id = Number(filters.warehouse_id);
      if (filters.stockable_type && filters.stockable_type !== 'all') reportParams.stockable_type = filters.stockable_type;
      if (filters.stockable_id) reportParams.stockable_id = Number(filters.stockable_id);
      requests.push(axios.get('/api/stock-lots/daily-report', { params: reportParams }));
    }

    const [lotsRes, reportRes] = await Promise.all(requests);
    if (seq !== fetchSeq) return;
    lotData.value = lotsRes.data || null;
    dailyReport.value = reportRes ? (reportRes.data || null) : null;
  } catch (err) {
    if (seq !== fetchSeq) return;
    console.error('[StockLotLedgerPanel] fetch error:', err);
    loadError.value = err.response?.data?.message || tLabel('lot_load_failed', 'Failed to load stock lots');
  } finally {
    if (seq === fetchSeq) {
      loading.value = false;
    }
  }
}

async function fetchReconciliation() {
  try {
    const res = await axios.get('/api/stock-lots/reconciliation');
    reconciliationInfo.value = res.data || null;
  } catch {
    // Non-blocking badge
  }
}

function refreshAll() {
  localRefreshTick.value += 1;
  fetchLots();
  fetchReconciliation();
}

function scheduleFetch() {
  if (debounceTimer) clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => {
    fetchLots();
  }, 180);
}

function openMovementsDialog(lot) {
  if (!lot?.id) return;
  activeHistoryLot.value = lot;
  movementsDialogOpen.value = true;
}

function openActionDialog(mode, lot = null) {
  actionDialogMode.value = mode;
  actionDialogLot.value = lot;
  actionDialogOpen.value = true;
}

function onActionFromHistory({ mode, lot }) {
  movementsDialogOpen.value = false;
  openActionDialog(mode, lot);
}

function onActionCompleted(payload) {
  refreshAll();
  showSummarySnackbar(tLabel('lot_operation_success', 'Stock lot movement recorded'), payload?.summary || {});
}

function onMovementReversed(payload) {
  refreshAll();
  showSummarySnackbar(tLabel('lot_reversal_success', 'Movement reversed cleanly'), payload?.summary || {});
}

function exportLotsCsv() {
  const headers = [
    tLabel('lot_entry_bon', 'Entry Bon'),
    tLabel('type_article', 'Article'),
    tLabel('warehouse', 'Warehouse'),
    tLabel('lot_entry_date', 'Entry Date'),
    tLabel('lot_entered_qty', 'Entered'),
    tLabel('lot_exited_qty', 'Exited'),
    tLabel('lot_remaining_qty', 'Remaining'),
    tLabel('status', 'Status'),
  ];
  const rows = lotRows.value.map((l) => [
    l.entry_bon || l.reception_tracking_number || `#${l.id}`,
    l.article_name || `#${l.stockable_id}`,
    l.warehouse_name || `#${l.warehouse_id}`,
    l.entry_date || '',
    l.entered_qty ?? 0,
    l.exited_qty ?? 0,
    l.remaining_qty ?? 0,
    lotStatusLabel(l.status),
  ]);
  const suffix = asOfDate.value ? `_as_of_${asOfDate.value}` : '_current';
  exportRowsToCsv({
    headers,
    rows,
    filename: `stock_lots_${props.scope}${suffix}.csv`,
  });
}

watch(
  () => props.scope,
  (nextScope) => {
    filters.stockable_type = nextScope === 'packaging' ? 'PackageType' : 'all';
    filters.warehouse_id = null;
    filters.stockable_id = null;
    currentPage.value = 1;
    scheduleFetch();
  }
);

watch(
  () => [
    asOfDate.value,
    filters.warehouse_id,
    filters.stockable_type,
    filters.stockable_id,
    filters.bon,
    filters.status,
    filters.bon_resolution_status,
  ],
  () => {
    currentPage.value = 1;
    scheduleFetch();
  }
);

watch(currentPage, () => {
  fetchLots();
});

watch(
  () => props.refreshVersion,
  () => {
    refreshAll();
  }
);

onMounted(() => {
  fetchLots();
  fetchReconciliation();
});

onBeforeUnmount(() => {
  if (debounceTimer) clearTimeout(debounceTimer);
  stopSnackbarTimer();
});
</script>

<style scoped>
.sll-panel {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.sll-historical-card {
  border-color: rgba(162, 30, 229, 0.35) !important;
  background: rgba(162, 30, 229, 0.05) !important;
}

.sll-daily-strip {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 10px;
}

.sll-daily-pill {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border-radius: 999px;
  background: rgb(var(--v-theme-surface));
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  font-size: 0.78rem;
}

.sll-daily-pill--closing {
  border-color: rgba(162, 30, 229, 0.45);
}

.sll-daily-pill__lbl {
  color: rgba(var(--v-theme-on-surface), 0.65);
  font-weight: 600;
}

.sll-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}

.sll-fish-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 10px;
}

.sll-fish-chip-card {
  background: rgb(var(--v-theme-surface));
  border-color: rgba(var(--v-border-color), var(--v-border-opacity));
  transition: border-color 0.16s ease, transform 0.16s ease, background-color 0.16s ease;
}

.sll-fish-chip-card:hover {
  border-color: rgba(162, 30, 229, 0.45);
}

.sll-fish-chip-card--active {
  border-color: #a21ee5 !important;
  background: rgba(162, 30, 229, 0.08) !important;
}

.sll-table-wrap {
  max-height: calc(100vh - 360px);
  overflow: auto;
}

.sll-row:hover {
  background: rgba(162, 30, 229, 0.05);
}

.font-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

@media (max-width: 960px) {
  .sll-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
