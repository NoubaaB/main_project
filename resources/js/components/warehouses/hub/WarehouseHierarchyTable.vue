<template>
  <v-card
    class="wh-hier-card rounded-xl border bg-surface overflow-hidden"
    :class="[{ 'wh-dark-root': isDark }, 'density-' + tableDensity]"
    elevation="0"
  >
    <!-- Top Toolbar Inside Table Card -->
    <div class="wh-hier-toolbar pa-4 border-b d-flex align-center justify-space-between flex-wrap ga-3">
      <!-- Article Category Filter Pills -->
      <div class="d-flex align-center flex-wrap ga-2">
        <v-btn
          v-for="cat in visibleCategoryTabs"
          :key="cat.value"
          size="small"
          rounded="pill"
          :variant="activeCategory === cat.value ? 'flat' : 'tonal'"
          :color="activeCategory === cat.value ? '#a21ee5' : cat.color"
          class="text-none font-weight-bold wh-cat-pill"
          @click="$emit('select-category', cat.value)"
        >
          <v-icon start size="15">{{ cat.icon }}</v-icon>
          <span>{{ cat.label }}</span>
          <span
            class="wh-cat-count ml-2"
            :class="{ 'wh-cat-count--active': activeCategory === cat.value }"
          >
            {{ formatInteger(cat.count) }}
          </span>
        </v-btn>
      </div>

      <!-- Search + Expand/Collapse + Density + Live Sync Indicator -->
      <div class="d-flex align-center flex-wrap ga-2 ml-auto">
        <v-text-field
          v-model="localSearch"
          variant="outlined"
          density="compact"
          rounded="pill"
          color="#a21ee5"
          prepend-inner-icon="mdi-magnify"
          clearable
          hide-details
          :placeholder="tLabel('search', 'Search') + '...'"
          class="wh-hier-search"
        />

        <v-btn
          size="small"
          variant="tonal"
          color="#a21ee5"
          rounded="pill"
          class="text-none font-weight-bold"
          :disabled="!visibleGroups.length"
          @click="toggleExpandAllGroups"
        >
          <v-icon start size="16">
            {{ allGroupsExpanded ? 'mdi-chevron-double-up' : 'mdi-chevron-double-down' }}
          </v-icon>
          {{ allGroupsExpanded ? tLabel('collapse_all', 'Collapse All') : tLabel('expand_all', 'Expand All') }}
        </v-btn>

        <!-- Table Density Selector -->
        <div class="erp-dt-density-group" role="group" :aria-label="$t('density_toggle')">
          <v-btn
            size="x-small"
            icon
            :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
            :color="tableDensity === 'comfortable' ? '#a21ee5' : 'grey'"
            :class="{ 'text-white': tableDensity === 'comfortable' }"
            :title="$t('density_comfortable')"
            @click="setTableDensity('comfortable')"
          >
            <v-icon size="15">mdi-view-headline</v-icon>
          </v-btn>
          <v-btn
            size="x-small"
            icon
            :variant="tableDensity === 'compact' ? 'flat' : 'text'"
            :color="tableDensity === 'compact' ? '#a21ee5' : 'grey'"
            :class="{ 'text-white': tableDensity === 'compact' }"
            :title="$t('density_compact')"
            @click="setTableDensity('compact')"
          >
            <v-icon size="15">mdi-view-agenda-outline</v-icon>
          </v-btn>
          <v-btn
            size="x-small"
            icon
            :variant="tableDensity === 'dense' ? 'flat' : 'text'"
            :color="tableDensity === 'dense' ? '#a21ee5' : 'grey'"
            :class="{ 'text-white': tableDensity === 'dense' }"
            :title="$t('density_dense')"
            @click="setTableDensity('dense')"
          >
            <v-icon size="15">mdi-view-sequential-outline</v-icon>
          </v-btn>
        </div>

        <v-chip
          size="small"
          :color="loading ? '#a21ee5' : '#059669'"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-progress-circular
            v-if="loading"
            indeterminate
            size="12"
            width="2"
            color="#a21ee5"
            class="mr-2"
          />
          <v-icon v-else start size="12" color="#059669">mdi-circle</v-icon>
          {{ loading ? tLabel('loading', 'Syncing...') : tLabel('wh_live_sync_active', 'Live') }}
        </v-chip>
      </div>
    </div>

    <!-- Active Filter Chips Bar & Off-Thread Worker Indicator -->
    <div
      v-if="activeFilterCount > 0 || isWorkerBusy || totalTier3FilterCount > 0"
      class="wh-active-filters-bar px-4 py-2 border-b d-flex align-center justify-space-between flex-wrap ga-2"
    >
      <div class="d-flex align-center flex-wrap ga-2">
        <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #a21ee5;">
          <v-icon size="15" color="#a21ee5">mdi-filter-check-outline</v-icon>
          {{ tLabel('active_filters', 'Active Filters') }}:
        </span>

        <v-chip
          v-for="chip in activeFilterChips"
          :key="chip.chipKey"
          size="small"
          color="#a21ee5"
          variant="tonal"
          rounded="pill"
          closable
          class="font-weight-semibold"
          @click:close="clearFilter(chip.key, chip.tier)"
        >
          <span class="wh-chip-tier-tag mr-1">
            {{ chip.tier === 'group' ? 'T1' : 'T2' }}
          </span>
          <span>{{ chip.title }}:</span>
          <span class="ml-1 font-weight-bold">
            {{ chip.values.length <= 2 ? chip.values.join(', ') : `${chip.count}` }}
          </span>
        </v-chip>

        <v-chip
          v-if="totalTier3FilterCount > 0"
          size="small"
          color="#4643a0"
          variant="tonal"
          rounded="pill"
          closable
          class="font-weight-semibold"
          @click:close="clearAllTier3Filters"
        >
          <span class="wh-chip-tier-tag wh-chip-tier-tag--t3 mr-1">T3</span>
          <span>{{ tLabel('wh_col_filter_tier3', 'Lot Filters') }}:</span>
          <span class="ml-1 font-weight-bold">{{ totalTier3FilterCount }}</span>
        </v-chip>

        <v-chip
          v-if="activeFilterCount > 0"
          size="small"
          color="#a21ee5"
          variant="outlined"
          rounded="pill"
          class="font-weight-bold tabular-nums"
        >
          {{ tLabel('wh_filtered_records', 'Filtered') }}:
          {{ formatInteger(visibleGroups.length) }} / {{ formatInteger((groups || []).length) }}
        </v-chip>
      </div>

      <div class="d-flex align-center ga-2">
        <v-chip
          v-if="isWorkerBusy"
          size="small"
          color="#a21ee5"
          variant="tonal"
          rounded="pill"
          class="font-weight-bold"
        >
          <v-progress-circular
            indeterminate
            size="12"
            width="2"
            color="#a21ee5"
            class="mr-2"
          />
          {{ tLabel('wh_worker_processing', 'Processing...') }}
        </v-chip>

        <v-btn
          v-if="activeFilterCount > 0 || totalTier3FilterCount > 0"
          size="small"
          variant="tonal"
          color="warning"
          rounded="pill"
          class="text-none font-weight-bold"
          prepend-icon="mdi-filter-off"
          @click="clearAllHierAndLotFilters"
        >
          {{ tLabel('clear_filters', 'Clear Filters') }}
        </v-btn>
      </div>
    </div>

    <!-- Bounded Scroll Hierarchical Table -->
    <div class="wh-hier-table-wrap">
      <v-table :density="tableDensity === 'dense' ? 'compact' : tableDensity" fixed-header class="wh-hier-table">
        <thead>
          <tr>
            <th style="width: 42px;" class="text-center" />
            <th
              v-for="h in tier1Columns"
              :key="'t1-h-' + h.key"
              :class="[h.align === 'right' ? 'text-right' : 'text-left', 'text-caption font-weight-bold text-uppercase']"
            >
              <div
                class="wh-th-inner"
                :class="h.align === 'right' ? 'wh-th-inner--end' : 'wh-th-inner--start'"
              >
                <span
                  class="wh-th-title"
                  :title="$t('multi_sort_hint')"
                  @click="toggleGroupSort(h.key, $event)"
                >
                  {{ h.title }}
                </span>
                <v-btn
                  v-if="getGroupSortDir(h.key)"
                  icon
                  variant="text"
                  size="14"
                  class="wh-sort-btn"
                  @click.stop="toggleGroupSort(h.key, $event)"
                >
                  <v-icon size="12" color="#a21ee5">
                    mdi-arrow-{{ getGroupSortDir(h.key) === 'asc' ? 'up' : 'down' }}
                  </v-icon>
                </v-btn>
                <span
                  v-if="getGroupSortIdx(h.key) && groupColSorts.length > 1"
                  class="wh-sort-badge"
                >
                  {{ getGroupSortIdx(h.key) }}
                </span>
                <TableColumnFilter
                  v-model="groupColFilters[h.key]"
                  :options="groupFilterOpts(h.key)"
                  :counts="groupFilterCountsFor(h.key)"
                  :title="h.title"
                  color="#a21ee5"
                />
              </div>
            </th>
          </tr>
        </thead>

        <!-- Loading Skeleton (Zero-CLS) -->
        <tbody v-if="loading">
          <tr v-for="r in 7" :key="'hier-skel-' + r" class="app-skeleton-table-row">
            <td class="text-center">
              <v-skeleton-loader type="avatar" width="24" height="24" class="mx-auto app-skel-cell" />
            </td>
            <td>
              <div class="d-flex align-center ga-2">
                <v-skeleton-loader type="chip" width="90" height="22" class="app-skel-cell" />
                <v-skeleton-loader type="text" width="140" class="app-skel-cell" />
              </div>
            </td>
            <td v-for="c in 6" :key="'hier-skel-c-' + c">
              <v-skeleton-loader
                :type="c === 5 || c === 6 ? 'chip' : 'text'"
                class="app-skel-cell ml-auto"
              />
            </td>
          </tr>
        </tbody>

        <!-- Empty State -->
        <tbody v-else-if="!visibleGroups.length">
          <tr>
            <td :colspan="8" class="text-center py-12 px-4">
              <div class="d-flex flex-column align-center justify-center">
                <div class="wh-empty-icon-ring rounded-circle d-flex align-center justify-center mb-3">
                  <v-icon size="34" color="#a21ee5">mdi-snowflake-off</v-icon>
                </div>
                <div class="text-subtitle-1 font-weight-bold mb-1">
                  {{ tLabel('wh_empty_stock_title', 'No warehouse stock matches your filters') }}
                </div>
                <div class="text-caption text-medium-emphasis mb-3" style="max-width: 420px;">
                  {{ tLabel('wh_empty_stock_desc', 'Adjust the chamber, status, date range, or category filters to explore your inventory.') }}
                </div>
                <v-btn
                  v-if="activeFilterCount > 0"
                  size="small"
                  variant="tonal"
                  color="warning"
                  rounded="pill"
                  class="text-none font-weight-bold"
                  prepend-icon="mdi-filter-off"
                  @click="clearAllHierAndLotFilters"
                >
                  {{ tLabel('clear_filters', 'Clear Filters') }}
                </v-btn>
              </div>
            </td>
          </tr>
        </tbody>

        <!-- Loaded 4-Tier Hierarchy -->
        <tbody v-else>
          <template v-for="group in visibleGroups" :key="group.group_key">
            <!-- TIER 1: Family / Guano / Packaging Category Group Row -->
            <tr
              class="wh-tier1-row cursor-pointer"
              :class="{ 'wh-tier1-row--expanded': expandedGroups[group.group_key] }"
              @click="toggleGroup(group)"
            >
              <td class="text-center">
                <v-btn
                  icon
                  size="x-small"
                  variant="text"
                  :color="groupMeta(group).color"
                  :style="{
                    transform: `rotate(${expandedGroups[group.group_key] ? 90 : 0}deg)`,
                    transition: 'transform 0.18s ease',
                  }"
                >
                  <v-icon size="18">mdi-chevron-right</v-icon>
                </v-btn>
              </td>

              <td>
                <div class="d-flex align-center ga-2 flex-wrap py-1">
                  <div
                    class="wh-group-badge rounded-lg d-flex align-center justify-center flex-shrink-0"
                    :style="{
                      backgroundColor: groupMeta(group).color + '1c',
                      border: '1px solid ' + groupMeta(group).color + '44',
                    }"
                  >
                    <v-icon size="16" :color="groupMeta(group).color">
                      {{ groupMeta(group).icon }}
                    </v-icon>
                  </div>

                  <div class="min-w-0">
                    <div class="d-flex align-center ga-2 flex-wrap">
                      <span class="font-weight-bold text-body-2">{{ group.name }}</span>
                      <v-chip
                        size="x-small"
                        :color="groupMeta(group).color"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ groupMeta(group).typeLabel }}
                      </v-chip>
                      <v-chip
                        size="x-small"
                        color="#a21ee5"
                        variant="outlined"
                        class="font-weight-bold tabular-nums"
                      >
                        {{ formatInteger(group.articles.length) }} {{ tLabel('wh_species_types', 'Articles') }}
                      </v-chip>
                    </div>
                    <div class="text-caption text-medium-emphasis" style="font-size: 11px;">
                      {{ tLabel('wh_click_to_expand_species', 'Click to expand species & articles') }}
                    </div>
                  </div>
                </div>
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                <span class="font-weight-medium">{{ formatNumber(groupTotals(group).stockIn) }}</span>
                <span class="text-caption text-medium-emphasis ml-1">{{ unitLabelFor(groupTotals(group).unit) }}</span>
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                <span class="font-weight-medium" style="color: #E65100;">
                  {{ formatNumber(groupTotals(group).stockOut) }}
                </span>
                <span class="text-caption text-medium-emphasis ml-1">{{ unitLabelFor(groupTotals(group).unit) }}</span>
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                <span class="font-weight-bold" style="color: #00897B;">
                  {{ formatNumber(groupTotals(group).remaining) }}
                </span>
                <span class="text-caption text-medium-emphasis ml-1">{{ unitLabelFor(groupTotals(group).unit) }}</span>
              </td>

              <td class="text-right tabular-nums text-no-wrap font-weight-semibold">
                {{ formatInteger(groupTotals(group).boxes) }}
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                <span class="font-weight-semibold">
                  {{ formatNumber(groupTotals(group).weightedWap) }}
                </span>
                <span class="text-caption text-medium-emphasis ml-1">
                  {{ currency }}/{{ unitLabelFor(groupTotals(group).unit) }}
                </span>
              </td>

              <td class="text-right tabular-nums text-no-wrap">
                <span class="font-weight-bold" style="color: #059669;">
                  {{ formatCurrency(groupTotals(group).valuation) }}
                </span>
              </td>
            </tr>

            <!-- TIER 2: Articles / Species Sub-Data-Table -->
            <tr v-if="expandedGroups[group.group_key]" class="wh-tier2-host-row">
              <td :colspan="8" class="pa-0">
                <div class="wh-tier2-container pa-3 pa-md-4">
                  <div class="rounded-xl border overflow-hidden wh-tier2-card">
                    <v-table density="compact" class="wh-tier2-table">
                      <thead>
                        <tr>
                          <th style="width: 38px;" />
                          <th
                            v-for="h in tier2VisibleColumns"
                            :key="'t2-h-' + h.key"
                            :class="[h.align === 'right' ? 'text-right' : 'text-left', 'text-caption font-weight-bold text-uppercase']"
                          >
                            <div
                              class="wh-th-inner"
                              :class="h.align === 'right' ? 'wh-th-inner--end' : 'wh-th-inner--start'"
                            >
                              <span
                                class="wh-th-title"
                                :title="$t('multi_sort_hint')"
                                @click="toggleArticleSort(h.key, $event)"
                              >
                                {{ h.title }}
                              </span>
                              <v-btn
                                v-if="getArticleSortDir(h.key)"
                                icon
                                variant="text"
                                size="14"
                                class="wh-sort-btn"
                                @click.stop="toggleArticleSort(h.key, $event)"
                              >
                                <v-icon size="12" color="#a21ee5">
                                  mdi-arrow-{{ getArticleSortDir(h.key) === 'asc' ? 'up' : 'down' }}
                                </v-icon>
                              </v-btn>
                              <span
                                v-if="getArticleSortIdx(h.key) && articleColSorts.length > 1"
                                class="wh-sort-badge"
                              >
                                {{ getArticleSortIdx(h.key) }}
                              </span>
                              <TableColumnFilter
                                v-model="articleColFilters[h.key]"
                                :options="articleFilterOpts(h.key)"
                                :counts="articleFilterCountsFor(h.key)"
                                :title="h.title"
                                color="#a21ee5"
                              />
                            </div>
                          </th>
                        </tr>
                      </thead>
                      <tbody>
                        <template v-for="article in group.articles" :key="articleKeyOf(article)">
                          <tr
                            class="wh-tier2-row cursor-pointer"
                            :class="{ 'wh-tier2-row--expanded': expandedArticles[articleKeyOf(article)] }"
                            @click="toggleArticle(article)"
                          >
                            <td class="text-center">
                              <v-btn
                                icon
                                size="x-small"
                                variant="text"
                                color="#a21ee5"
                                :style="{
                                  transform: `rotate(${expandedArticles[articleKeyOf(article)] ? 90 : 0}deg)`,
                                  transition: 'transform 0.18s ease',
                                }"
                              >
                                <v-icon size="16">mdi-chevron-right</v-icon>
                              </v-btn>
                            </td>

                            <td>
                              <div class="d-flex align-center ga-2 flex-wrap py-1">
                                <v-icon size="16" :color="tColor(article.stockable_type)">
                                  {{ tIcon(article.stockable_type) }}
                                </v-icon>
                                <span class="font-weight-bold text-body-2">{{ article.name }}</span>

                                <v-chip
                                  v-if="article.process"
                                  size="x-small"
                                  color="#4643a0"
                                  variant="tonal"
                                  class="font-weight-medium"
                                >
                                  {{ article.process }}
                                </v-chip>

                                <v-chip
                                  size="x-small"
                                  color="#a21ee5"
                                  variant="tonal"
                                  class="font-weight-bold tabular-nums"
                                >
                                  {{ formatInteger(article.balances_count) }} {{ tLabel('wh_balances_count', 'Lots') }}
                                </v-chip>
                              </div>
                              <div class="text-caption text-medium-emphasis" style="font-size: 10.5px;">
                                {{ tLabel('wh_click_to_expand_balances', 'Click to inspect chamber balances & lots') }}
                              </div>
                            </td>

                            <td class="text-right tabular-nums text-no-wrap text-caption">
                              {{ formatNumber(article.stock_in_qty) }}
                              <span class="text-medium-emphasis">{{ unitLabelFor(article.unit) }}</span>
                            </td>

                            <td class="text-right tabular-nums text-no-wrap text-caption" style="color: #E65100;">
                              {{ formatNumber(article.stock_out_qty) }}
                              <span class="text-medium-emphasis">{{ unitLabelFor(article.unit) }}</span>
                            </td>

                            <td class="text-right tabular-nums text-no-wrap">
                              <span class="font-weight-bold text-body-2" style="color: #00897B;">
                                {{ formatNumber(article.remaining_qty) }}
                              </span>
                              <span class="text-caption text-medium-emphasis ml-1">{{ unitLabelFor(article.unit) }}</span>
                            </td>

                            <td class="text-right tabular-nums text-no-wrap text-caption font-weight-semibold">
                              {{ formatInteger(article.remaining_boxes) }}
                            </td>

                            <!-- Inline Dynamic WAP Chart Trigger + Badge + Edit Pencil on FishType -->
                            <td class="text-right tabular-nums text-no-wrap">
                              <div class="d-inline-flex align-center justify-end ga-2">
                                <v-tooltip :text="tLabel('wh_click_wap_chart_tooltip', 'View WAP price history over time')" location="top">
                                  <template #activator="{ props: tipProps }">
                                    <button
                                      v-bind="tipProps"
                                      type="button"
                                      class="wh-wap-trend-btn d-inline-flex align-center ga-1 font-weight-bold text-caption tabular-nums"
                                      @click.stop="$emit('open-wap-chart', article)"
                                    >
                                      <v-icon size="13" class="wh-wap-trend-icon">mdi-chart-line</v-icon>
                                      <span>{{ formatNumber(article.effective_wap) }}</span>
                                      <span class="text-medium-emphasis">{{ currency }}/{{ unitLabelFor(article.unit) }}</span>
                                    </button>
                                  </template>
                                </v-tooltip>

                                <v-tooltip v-if="article.stockable_type === 'FishType'" location="top">
                                  <template #activator="{ props: tipProps }">
                                    <v-chip
                                      v-bind="tipProps"
                                      size="x-small"
                                      :color="article.is_wap_configured ? '#a21ee5' : '#546E7A'"
                                      :variant="article.is_wap_configured ? 'tonal' : 'outlined'"
                                      class="font-weight-bold"
                                    >
                                      {{
                                        article.is_wap_configured
                                          ? tLabel('wh_wap_configured', 'Configured')
                                          : tLabel('wh_wap_historical', 'Historical')
                                      }}
                                    </v-chip>
                                  </template>
                                  <div class="text-caption">
                                    <div>
                                      {{ getWapBadgeMeta(article).label }}
                                      <span v-if="getWapBadgeMeta(article).scopeLabel">
                                        ({{ getWapBadgeMeta(article).scopeLabel }})
                                      </span>
                                    </div>
                                    <div v-if="article.historical_avg_price !== undefined">
                                      {{ tLabel('wh_wap_historical', 'Historical') }}:
                                      {{ formatNumber(article.historical_avg_price) }} {{ currency }}
                                    </div>
                                  </div>
                                </v-tooltip>

                                <v-btn
                                  v-if="article.stockable_type === 'FishType'"
                                  icon
                                  size="x-small"
                                  variant="tonal"
                                  color="#a21ee5"
                                  :title="$t('wh_edit_wap')"
                                  @click.stop="$emit('edit-wap', article)"
                                >
                                  <v-icon size="13">mdi-pencil-outline</v-icon>
                                </v-btn>
                              </div>
                            </td>

                            <td class="text-right tabular-nums text-no-wrap font-weight-bold" style="color: #059669;">
                              {{ formatCurrency(article.total_valuation) }}
                            </td>
                          </tr>

                          <!-- TIER 3: Warehouse Balances / Lots Sub-Data-Table -->
                          <tr
                            v-if="expandedArticles[articleKeyOf(article)]"
                            class="wh-tier3-host-row"
                          >
                            <td :colspan="8" class="pa-0">
                              <div class="wh-tier3-container pa-3 pa-md-4">
                                <!-- Tier 3 Loading Skeleton -->
                                <div
                                  v-if="balancesLoading[articleKeyOf(article)]"
                                  class="rounded-xl border overflow-hidden wh-tier3-card"
                                >
                                  <v-table density="compact" class="wh-tier3-table">
                                    <tbody>
                                      <tr v-for="sk in 3" :key="'bal-skel-' + sk" class="app-skeleton-table-row">
                                        <td v-for="sc in 10" :key="'bal-skel-c-' + sc">
                                          <v-skeleton-loader
                                            :type="sc === 1 ? 'avatar' : (sc === 2 || sc === 9 ? 'chip' : 'text')"
                                            class="app-skel-cell"
                                          />
                                        </td>
                                      </tr>
                                    </tbody>
                                  </v-table>
                                </div>

                                <!-- Tier 3 Error State -->
                                <v-alert
                                  v-else-if="balancesError[articleKeyOf(article)]"
                                  type="error"
                                  variant="tonal"
                                  density="compact"
                                  rounded="xl"
                                >
                                  <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                                    <span class="text-caption">{{ balancesError[articleKeyOf(article)] }}</span>
                                    <v-btn
                                      size="x-small"
                                      color="error"
                                      variant="flat"
                                      rounded="pill"
                                      @click="fetchArticleBalances(article, true)"
                                    >
                                      {{ tLabel('retry', 'Retry') }}
                                    </v-btn>
                                  </div>
                                </v-alert>

                                <!-- Tier 3 Balances Table -->
                                <div v-else class="rounded-xl border overflow-hidden wh-tier3-card my-1">
                                  <div
                                    v-if="!(balancesCache[articleKeyOf(article)] || []).length"
                                    class="text-center py-5 text-caption text-medium-emphasis"
                                  >
                                    {{ tLabel('no_data', 'No balances found for this article') }}
                                  </div>

                                  <div v-else>
                                    <!-- Tier 3 Active Filter Chips Strip -->
                                    <div
                                      v-if="getLotActiveFilterChips(articleKeyOf(article)).length > 0 || isLotWorkerBusy(articleKeyOf(article))"
                                      class="wh-tier3-filter-bar px-3 py-2 border-b d-flex align-center justify-space-between flex-wrap ga-2"
                                    >
                                      <div class="d-flex align-center flex-wrap ga-2">
                                        <span class="text-caption font-weight-bold d-inline-flex align-center ga-1" style="color: #a21ee5;">
                                          <v-icon size="14" color="#a21ee5">mdi-filter-variant</v-icon>
                                          {{ tLabel('wh_col_filter_tier3', 'Lot Filters') }}:
                                        </span>
                                        <v-chip
                                          v-for="lChip in getLotActiveFilterChips(articleKeyOf(article))"
                                          :key="'t3-chip-' + articleKeyOf(article) + '-' + lChip.key"
                                          size="x-small"
                                          color="#a21ee5"
                                          variant="tonal"
                                          rounded="pill"
                                          closable
                                          class="font-weight-semibold"
                                          @click:close="clearLotFilter(articleKeyOf(article), lChip.key)"
                                        >
                                          <span>{{ lChip.title }}:</span>
                                          <span class="ml-1 font-weight-bold">
                                            {{ lChip.values.length <= 2 ? lChip.values.join(', ') : lChip.count }}
                                          </span>
                                        </v-chip>
                                        <v-chip
                                          size="x-small"
                                          color="#a21ee5"
                                          variant="outlined"
                                          rounded="pill"
                                          class="font-weight-bold tabular-nums"
                                        >
                                          {{ formatInteger(getFilteredLots(articleKeyOf(article)).length) }} / {{ formatInteger((balancesCache[articleKeyOf(article)] || []).length) }}
                                        </v-chip>
                                      </div>

                                      <div class="d-flex align-center ga-2">
                                        <v-progress-circular
                                          v-if="isLotWorkerBusy(articleKeyOf(article))"
                                          indeterminate
                                          size="13"
                                          width="2"
                                          color="#a21ee5"
                                        />
                                        <v-btn
                                          v-if="getLotActiveFilterChips(articleKeyOf(article)).length > 0"
                                          size="x-small"
                                          variant="tonal"
                                          color="warning"
                                          rounded="pill"
                                          class="text-none font-weight-bold"
                                          prepend-icon="mdi-filter-off"
                                          @click="clearAllLotFilters(articleKeyOf(article))"
                                        >
                                          {{ tLabel('clear_filters', 'Clear Filters') }}
                                        </v-btn>
                                      </div>
                                    </div>

                                    <div class="wh-tier3-scroll">
                                      <v-table density="compact" class="wh-tier3-table">
                                        <thead>
                                          <tr>
                                            <th style="width: 34px;" />
                                            <th
                                              v-for="lh in tier3Columns"
                                              :key="'t3-h-' + lh.key"
                                              :class="[
                                                lh.align === 'right' ? 'text-right' : (lh.align === 'center' ? 'text-center' : 'text-left'),
                                                'text-caption font-weight-bold text-uppercase'
                                              ]"
                                              :style="lh.minWidth ? { minWidth: lh.minWidth } : undefined"
                                            >
                                              <div
                                                class="wh-th-inner"
                                                :class="lh.align === 'right' ? 'wh-th-inner--end' : (lh.align === 'center' ? 'wh-th-inner--center' : 'wh-th-inner--start')"
                                              >
                                                <span
                                                  class="wh-th-title"
                                                  :title="$t('multi_sort_hint')"
                                                  @click="toggleLotSort(articleKeyOf(article), lh.key, $event)"
                                                >
                                                  {{ lh.title }}
                                                </span>
                                                <v-btn
                                                  v-if="getLotSortDir(articleKeyOf(article), lh.key)"
                                                  icon
                                                  variant="text"
                                                  size="14"
                                                  class="wh-sort-btn"
                                                  @click.stop="toggleLotSort(articleKeyOf(article), lh.key, $event)"
                                                >
                                                  <v-icon size="12" color="#a21ee5">
                                                    mdi-arrow-{{ getLotSortDir(articleKeyOf(article), lh.key) === 'asc' ? 'up' : 'down' }}
                                                  </v-icon>
                                                </v-btn>
                                                <span
                                                  v-if="getLotSortIdx(articleKeyOf(article), lh.key) && (lotColSorts[articleKeyOf(article)] || []).length > 1"
                                                  class="wh-sort-badge"
                                                >
                                                  {{ getLotSortIdx(articleKeyOf(article), lh.key) }}
                                                </span>
                                                <TableColumnFilter
                                                  :model-value="getLotFilterModel(articleKeyOf(article), lh.key)"
                                                  :options="lotFilterOpts(articleKeyOf(article), lh.key)"
                                                  :counts="lotFilterCountsFor(articleKeyOf(article), lh.key)"
                                                  :title="lh.title"
                                                  color="#a21ee5"
                                                  @update:model-value="(vals) => setLotFilterModel(articleKeyOf(article), lh.key, vals)"
                                                />
                                              </div>
                                            </th>
                                            <th class="text-center text-caption font-weight-bold text-uppercase">
                                              {{ tLabel('actions', 'Actions') }}
                                            </th>
                                          </tr>
                                        </thead>
                                        <tbody>
                                          <tr v-if="!getFilteredLots(articleKeyOf(article)).length">
                                            <td :colspan="12" class="text-center py-5 text-caption text-medium-emphasis">
                                              <div class="d-flex flex-column align-center ga-2">
                                                <span>{{ tLabel('wh_empty_stock_title', 'No warehouse stock matches your filters') }}</span>
                                                <v-btn
                                                  v-if="getLotActiveFilterChips(articleKeyOf(article)).length > 0"
                                                  size="x-small"
                                                  variant="tonal"
                                                  color="warning"
                                                  rounded="pill"
                                                  prepend-icon="mdi-filter-off"
                                                  @click="clearAllLotFilters(articleKeyOf(article))"
                                                >
                                                  {{ tLabel('clear_filters', 'Clear Filters') }}
                                                </v-btn>
                                              </div>
                                            </td>
                                          </tr>
                                          <template
                                            v-for="bal in getFilteredLots(articleKeyOf(article))"
                                            :key="bal.id"
                                          >
                                          <tr
                                            class="wh-tier3-row cursor-pointer"
                                            :class="{ 'wh-tier3-row--expanded': expandedBalances[bal.id] }"
                                            @click="toggleBalance(bal)"
                                          >
                                            <td class="text-center">
                                              <v-btn
                                                icon
                                                size="x-small"
                                                variant="text"
                                                color="#4643a0"
                                                :title="tLabel('wh_click_to_view_timeline', 'View balance timeline')"
                                                :style="{
                                                  transform: `rotate(${expandedBalances[bal.id] ? 90 : 0}deg)`,
                                                  transition: 'transform 0.18s ease',
                                                }"
                                              >
                                                <v-icon size="15">mdi-chevron-right</v-icon>
                                              </v-btn>
                                            </td>

                                            <!-- Lot / Tracking # + Source -->
                                            <td class="text-no-wrap">
                                              <div class="d-flex align-center ga-2">
                                                <span class="font-weight-bold font-mono text-caption">
                                                  #{{ bal.lot_number || bal.id }}
                                                </span>
                                                <v-chip
                                                  v-if="bal.source_type"
                                                  size="x-small"
                                                  :color="srcColor(bal.source_type)"
                                                  variant="tonal"
                                                  class="font-weight-semibold"
                                                >
                                                  {{ srcLabel(bal.source_type) }}
                                                  <span v-if="bal.source_id" class="ml-1">#{{ bal.source_id }}</span>
                                                </v-chip>
                                              </div>
                                            </td>

                                            <!-- Chamber + Partner/Client -->
                                            <td>
                                              <div class="font-weight-semibold text-caption">
                                                {{ bal.warehouse_name || '-' }}
                                              </div>
                                              <div class="d-flex align-center ga-1 flex-wrap mt-1">
                                                <v-chip
                                                  v-if="bal.client_name"
                                                  size="x-small"
                                                  color="#00838F"
                                                  variant="tonal"
                                                  class="font-weight-semibold"
                                                >
                                                  <v-icon start size="10">mdi-account-tie-outline</v-icon>
                                                  {{ bal.client_name }}
                                                </v-chip>
                                                <span
                                                  v-else-if="bal.supplier_name"
                                                  class="text-caption text-medium-emphasis"
                                                  style="font-size: 10.5px;"
                                                >
                                                  {{ bal.supplier_name }}
                                                </span>
                                              </div>
                                            </td>

                                            <!-- Entry Date + Séjour days -->
                                            <td class="text-no-wrap tabular-nums text-caption">
                                              <div>{{ formatDate(bal.date) }}</div>
                                              <div
                                                v-if="Number(bal.sejour_days) > 0"
                                                class="text-caption text-medium-emphasis"
                                                style="font-size: 10px;"
                                              >
                                                {{ formatInteger(bal.sejour_days) }}d {{ tLabel('sejour', 'Séjour') }}
                                              </div>
                                            </td>

                                            <!-- Stock In -->
                                            <td class="text-right text-no-wrap tabular-nums text-caption">
                                              {{ formatNumber(bal.initial_qty) }}
                                              <span class="text-medium-emphasis">{{ unitLabelFor(bal.unit || article.unit) }}</span>
                                            </td>

                                            <!-- Stock Out -->
                                            <td class="text-right text-no-wrap tabular-nums text-caption" style="color: #E65100;">
                                              {{ formatNumber(bal.exited_qty) }}
                                              <span class="text-medium-emphasis">{{ unitLabelFor(bal.unit || article.unit) }}</span>
                                            </td>

                                            <!-- Remaining Qty + Progress Fill Bar -->
                                            <td class="text-right text-no-wrap tabular-nums">
                                              <div class="d-flex flex-column align-end">
                                                <div>
                                                  <span class="font-weight-bold text-caption" style="color: #00897B;">
                                                    {{ formatNumber(bal.remaining_qty) }}
                                                  </span>
                                                  <span class="text-caption text-medium-emphasis ml-1">
                                                    {{ unitLabelFor(bal.unit || article.unit) }}
                                                  </span>
                                                </div>
                                                <v-progress-linear
                                                  :model-value="balanceFillPercent(bal)"
                                                  :color="lotStatusColor(bal.status)"
                                                  rounded
                                                  height="4"
                                                  class="mt-1"
                                                  style="width: 84px;"
                                                />
                                              </div>
                                            </td>

                                            <!-- Boxes + Packaging Type -->
                                            <td class="text-right text-no-wrap tabular-nums">
                                              <div class="font-weight-semibold text-caption">
                                                {{ formatInteger(bal.remaining_boxes) }}
                                              </div>
                                              <div
                                                v-if="bal.package_type_name"
                                                class="text-caption text-medium-emphasis"
                                                style="font-size: 10px;"
                                              >
                                                {{ bal.package_type_name }}
                                              </div>
                                            </td>

                                            <!-- WAP / Unit Price -->
                                            <td class="text-right text-no-wrap tabular-nums text-caption">
                                              <div class="d-inline-flex align-center ga-1">
                                                <span class="font-weight-semibold">{{ formatNumber(bal.unit_price) }}</span>
                                                <span class="text-medium-emphasis">{{ currency }}</span>
                                                <v-icon
                                                  v-if="bal.is_wap_configured"
                                                  size="12"
                                                  color="#a21ee5"
                                                  :title="tLabel('wh_wap_configured', 'Configured WAP')"
                                                >
                                                  mdi-check-decagram
                                                </v-icon>
                                              </div>
                                            </td>

                                            <!-- Total Valuation + Séjour amount -->
                                            <td class="text-right text-no-wrap tabular-nums">
                                              <div class="font-weight-bold text-caption" style="color: #059669;">
                                                {{ formatCurrency(bal.total_valuation) }}
                                              </div>
                                              <div
                                                v-if="Number(bal.sejour_amount) > 0"
                                                class="text-caption"
                                                style="font-size: 10px; color: #00838F;"
                                              >
                                                +{{ formatCurrency(bal.sejour_amount) }}
                                              </div>
                                            </td>

                                            <!-- Status Badge -->
                                            <td class="text-center text-no-wrap">
                                              <v-chip
                                                size="x-small"
                                                :color="lotStatusColor(bal.status)"
                                                variant="tonal"
                                                class="font-weight-bold"
                                              >
                                                {{ lotStatusLabel(bal.status) }}
                                              </v-chip>
                                            </td>

                                            <!-- Chronological Timeline & Quick Transfer Actions -->
                                            <td class="text-center text-no-wrap">
                                              <div class="d-inline-flex align-center justify-center ga-2">
                                                <v-tooltip :text="tLabel('wh_open_balance_timeline', 'Chronological Timeline')" location="top">
                                                  <template #activator="{ props: tipProps }">
                                                    <v-btn
                                                      v-bind="tipProps"
                                                      icon
                                                      size="x-small"
                                                      variant="tonal"
                                                      color="#a21ee5"
                                                      rounded="pill"
                                                      class="wh-timeline-open-btn"
                                                      @click.stop="$emit('open-timeline', bal)"
                                                    >
                                                      <v-icon size="15">mdi-timeline-clock-outline</v-icon>
                                                    </v-btn>
                                                  </template>
                                                </v-tooltip>

                                                <v-btn
                                                  v-if="Number(bal.remaining_qty) > 0"
                                                  icon
                                                  size="x-small"
                                                  variant="tonal"
                                                  color="#a21ee5"
                                                  rounded="pill"
                                                  :title="$t('quick_transfer')"
                                                  @click.stop="emitQuickTransfer(bal)"
                                                >
                                                  <v-icon size="14">mdi-swap-horizontal</v-icon>
                                                </v-btn>
                                              </div>
                                            </td>
                                          </tr>

                                          <!-- TIER 4: Balance Chronological Timeline -->
                                          <tr v-if="expandedBalances[bal.id]" class="wh-tier4-host-row">
                                            <td :colspan="12" class="pa-0">
                                              <WarehouseBalanceTimeline
                                                :balance="bal"
                                                :date-start="filters?.date_start || null"
                                                :date-end="filters?.date_end || null"
                                                :valuation-mode="filters?.valuation_mode || 'auto'"
                                                :refresh-version="refreshVersion"
                                                :unit="bal.unit || article.unit || unit"
                                              />
                                            </td>
                                          </tr>
                                        </template>
                                      </tbody>
                                    </v-table>
                                  </div>
                                  </div>
                                </div>
                              </div>
                            </td>
                          </tr>
                        </template>
                      </tbody>
                    </v-table>
                  </div>
                </div>
              </td>
            </tr>
          </template>
        </tbody>

        <!-- Sticky Totals Footer (.erp-tfoot.erp-tfoot--storage-invoice) -->
        <tfoot
          v-if="!loading && visibleGroups.length > 0"
          class="wh-hier-tfoot erp-tfoot erp-tfoot--storage-invoice"
        >
          <tr>
            <td class="text-center">
              <span class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
            </td>
            <td class="text-left">
              <div class="erp-tfoot-summary-tag">
                <span class="erp-tfoot-summary-tag__label">{{ $t('total') }}</span>
                <span class="erp-tfoot-summary-tag__count">
                  {{ formatInteger(visibleGroups.length) }} / {{ formatInteger(footerTotals.articlesCount) }}
                </span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatNumber(footerTotals.stockIn) }}</span>
                <span class="erp-tfoot-metric__unit">{{ unitLabelFor(unit) }}</span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatNumber(footerTotals.stockOut) }}</span>
                <span class="erp-tfoot-metric__unit">{{ unitLabelFor(unit) }}</span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--primary">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatNumber(footerTotals.remaining) }}</span>
                <span class="erp-tfoot-metric__unit">{{ unitLabelFor(unit) }}</span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatInteger(footerTotals.boxes) }}</span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--subtle">
                <span class="erp-tfoot-metric__sig">≈</span>
                <span class="erp-tfoot-metric__val">{{ formatNumber(footerTotals.weightedWap) }}</span>
                <span class="erp-tfoot-metric__unit">{{ currency }}/{{ unitLabelFor(unit) }}</span>
              </div>
            </td>
            <td class="text-right">
              <div class="erp-tfoot-metric erp-tfoot-metric--money">
                <span class="erp-tfoot-metric__sig">Σ</span>
                <span class="erp-tfoot-metric__val">{{ formatNumber(footerTotals.valuation) }}</span>
                <span class="erp-tfoot-metric__unit">{{ currency }}</span>
              </div>
            </td>
          </tr>
        </tfoot>
      </v-table>
    </div>
  </v-card>
</template>

<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import axios from 'axios';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import { useWarehouseFormatters } from '@/components/warehouses/composables/useWarehouseFormatters';
import {
  useWarehouseHierarchyWorker,
  runOneShotTableWorker,
} from '@/components/warehouses/composables/useWarehouseWorkerTable.js';
import WarehouseBalanceTimeline from './WarehouseBalanceTimeline.vue';

const props = defineProps({
  scope: {
    type: String,
    default: 'company',
  },
  filters: {
    type: Object,
    default: () => ({}),
  },
  groups: {
    type: Array,
    default: () => [],
  },
  categoryCounts: {
    type: Object,
    default: () => ({ all: 0, FishType: 0, GuanoType: 0, PackageType: 0 }),
  },
  unit: {
    type: String,
    default: 'Kg',
  },
  loading: {
    type: Boolean,
    default: false,
  },
  refreshVersion: {
    type: Number,
    default: 0,
  },
});

const emit = defineEmits(['select-category', 'edit-wap', 'quick-transfer', 'open-timeline', 'open-wap-chart']);

const {
  isDark,
  currency,
  tLabel,
  formatNumber,
  formatInteger,
  formatCurrency,
  formatDate,
  getWapBadgeMeta,
  lotStatusColor,
  lotStatusLabel,
  tIcon,
  tColor,
  articleTypeLabel,
  srcLabel,
  srcColor,
} = useWarehouseFormatters();

const VALID_DENSITIES = ['comfortable', 'compact', 'dense'];
function readSavedDensity() {
  try {
    const saved = localStorage.getItem('wh_hier_table_density');
    return VALID_DENSITIES.includes(saved) ? saved : 'compact';
  } catch {
    return 'compact';
  }
}

const localSearch = ref('');
const tableDensity = ref(readSavedDensity());

function setTableDensity(mode) {
  const next = VALID_DENSITIES.includes(mode) ? mode : 'compact';
  tableDensity.value = next;
  try {
    localStorage.setItem('wh_hier_table_density', next);
  } catch {
    // ignore storage errors
  }
}

const expandedGroups = reactive({});
const expandedArticles = reactive({});
const expandedBalances = reactive({});

const balancesCache = reactive({});
const balancesLoading = reactive({});
const balancesError = reactive({});
const expandedArticleDescriptors = reactive({});
const activeBalanceControllers = new Map();

const activeCategory = computed(() => props.filters?.article_category || 'all');

const groupHeaderLabel = computed(() => {
  if (props.scope === 'packaging' || activeCategory.value === 'PackageType') {
    return tLabel('wh_cat_package', 'Package');
  }
  if (activeCategory.value === 'GuanoType') {
    return tLabel('classification', 'Classification');
  }
  if (activeCategory.value === 'FishType') {
    return tLabel('wh_fish_families', 'Fish Families');
  }
  const list = Array.isArray(props.groups) ? props.groups : [];
  const hasNonFish = list.some((g) => g?.group_type && g.group_type !== 'fish_family');
  if (hasNonFish) {
    return tLabel('classification', 'Classification');
  }
  return tLabel('wh_fish_families', 'Fish Families');
});

const visibleCategoryTabs = computed(() => {
  const counts = props.categoryCounts || {};
  const allTabs = [
    {
      value: 'all',
      label: tLabel('wh_cat_all', 'All'),
      icon: 'mdi-view-grid-outline',
      color: '#a21ee5',
      count: Number(counts.all ?? 0),
    },
    {
      value: 'FishType',
      label: tLabel('wh_cat_fish', 'Fish'),
      icon: 'mdi-fish',
      color: '#00897B',
      count: Number(counts.FishType ?? 0),
    },
    {
      value: 'GuanoType',
      label: tLabel('wh_cat_guano', 'Guano'),
      icon: 'mdi-sprout',
      color: '#388E3C',
      count: Number(counts.GuanoType ?? 0),
    },
    {
      value: 'PackageType',
      label: tLabel('wh_cat_package', 'Packaging'),
      icon: 'mdi-package-variant-closed',
      color: '#546E7A',
      count: Number(counts.PackageType ?? 0),
    },
  ];

  if (props.scope === 'packaging') {
    return allTabs.filter(
      (tab) =>
        tab.value === 'all' ||
        tab.value === 'PackageType' ||
        tab.count > 0 ||
        tab.value === activeCategory.value
    );
  }

  return allTabs;
});

const hasActiveArticleFiltersOrSearch = computed(() => {
  if (String(localSearch.value || '').trim().length > 0) return true;
  return Object.values(articleColFilters).some((arr) => Array.isArray(arr) && arr.length > 0);
});

function groupTotals(group, forceArticles = false) {
  const articles = Array.isArray(group?.articles) ? group.articles : [];
  const useArticles = forceArticles || hasActiveArticleFiltersOrSearch.value;
  const stockIn =
    !useArticles && group?.stock_in_qty !== undefined
      ? Number(group.stock_in_qty)
      : articles.reduce((s, a) => s + Number(a.stock_in_qty || 0), 0);
  const stockOut =
    !useArticles && group?.stock_out_qty !== undefined
      ? Number(group.stock_out_qty)
      : articles.reduce((s, a) => s + Number(a.stock_out_qty || 0), 0);
  const remaining =
    !useArticles && group?.remaining_qty !== undefined
      ? Number(group.remaining_qty)
      : articles.reduce((s, a) => s + Number(a.remaining_qty || 0), 0);
  const boxes =
    !useArticles && group?.remaining_boxes !== undefined
      ? Number(group.remaining_boxes)
      : articles.reduce((s, a) => s + Number(a.remaining_boxes || 0), 0);
  const valuation =
    !useArticles && group?.total_valuation !== undefined
      ? Number(group.total_valuation)
      : articles.reduce((s, a) => s + Number(a.total_valuation || 0), 0);
  const weightedWap =
    !useArticles && group?.weighted_avg_wap !== undefined
      ? Number(group.weighted_avg_wap)
      : remaining > 0
      ? valuation / remaining
      : 0;
  const unit = group?.unit || articles[0]?.unit || props.unit || 'Kg';

  return { stockIn, stockOut, remaining, boxes, valuation, weightedWap, unit };
}

function rawGroupTotals(group) {
  return groupTotals(group, false);
}

const tier1Columns = computed(() => [
  {
    key: 'name',
    title: groupHeaderLabel.value,
    align: 'left',
    numeric: false,
    valueGetter: (g) => g?.name || '-',
  },
  {
    key: 'stock_in_qty',
    title: tLabel('wh_stock_in', 'Stock In'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatNumber(rawGroupTotals(g).stockIn),
    numGetter: (g) => rawGroupTotals(g).stockIn,
  },
  {
    key: 'stock_out_qty',
    title: tLabel('wh_stock_out', 'Stock Out'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatNumber(rawGroupTotals(g).stockOut),
    numGetter: (g) => rawGroupTotals(g).stockOut,
  },
  {
    key: 'remaining_qty',
    title: tLabel('wh_remaining_stock', 'Remaining'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatNumber(rawGroupTotals(g).remaining),
    numGetter: (g) => rawGroupTotals(g).remaining,
  },
  {
    key: 'remaining_boxes',
    title: tLabel('boxes', 'Boxes'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatInteger(rawGroupTotals(g).boxes),
    numGetter: (g) => rawGroupTotals(g).boxes,
  },
  {
    key: 'weighted_avg_wap',
    title: tLabel('wh_wap_price', 'Weighted Avg WAP'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatNumber(rawGroupTotals(g).weightedWap),
    numGetter: (g) => rawGroupTotals(g).weightedWap,
  },
  {
    key: 'total_valuation',
    title: tLabel('wh_total_valuation', 'Valuation'),
    align: 'right',
    numeric: true,
    valueGetter: (g) => formatNumber(rawGroupTotals(g).valuation),
    numGetter: (g) => rawGroupTotals(g).valuation,
  },
]);

const tier2Columns = computed(() => [
  {
    key: 'name',
    title: tLabel('article', 'Article / Species'),
    align: 'left',
    numeric: false,
    valueGetter: (a) => a?.name || '-',
  },
  {
    key: 'stock_in_qty',
    title: tLabel('wh_stock_in', 'Stock In'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatNumber(a?.stock_in_qty),
    numGetter: (a) => Number(a?.stock_in_qty || 0),
  },
  {
    key: 'stock_out_qty',
    title: tLabel('wh_stock_out', 'Stock Out'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatNumber(a?.stock_out_qty),
    numGetter: (a) => Number(a?.stock_out_qty || 0),
  },
  {
    key: 'remaining_qty',
    title: tLabel('wh_remaining_stock', 'Remaining'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatNumber(a?.remaining_qty),
    numGetter: (a) => Number(a?.remaining_qty || 0),
  },
  {
    key: 'remaining_boxes',
    title: tLabel('boxes', 'Boxes'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatInteger(a?.remaining_boxes),
    numGetter: (a) => Number(a?.remaining_boxes || 0),
  },
  {
    key: 'effective_wap',
    title: tLabel('wh_wap_price', 'WAP / Unit Price'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatNumber(a?.effective_wap),
    numGetter: (a) => Number(a?.effective_wap || 0),
  },
  {
    key: 'total_valuation',
    title: tLabel('wh_total_valuation', 'Valuation'),
    align: 'right',
    numeric: true,
    valueGetter: (a) => formatNumber(a?.total_valuation),
    numGetter: (a) => Number(a?.total_valuation || 0),
  },
  {
    key: '_meta_search',
    title: '',
    filterable: false,
    sortable: false,
    searchable: true,
    valueGetter: (a) => [a?.family_name, a?.process, a?.stockable_type].filter(Boolean).join(' '),
  },
]);

const tier2VisibleColumns = computed(() =>
  tier2Columns.value.filter((c) => c.filterable !== false)
);

const {
  filteredGroups,
  groupColFilters,
  groupColSorts,
  articleColFilters,
  articleColSorts,
  groupFilterOpts,
  groupFilterCountsFor,
  articleFilterOpts,
  articleFilterCountsFor,
  workerTotals,
  isWorkerBusy,
  activeFilterCount,
  activeFilterChips,
  toggleGroupSort,
  getGroupSortDir,
  getGroupSortIdx,
  toggleArticleSort,
  getArticleSortDir,
  getArticleSortIdx,
  clearFilter,
  clearAllFilters,
  recompute: recomputeHierarchyWorker,
} = useWarehouseHierarchyWorker({
  groups: () => props.groups,
  groupColumns: tier1Columns,
  articleColumns: tier2Columns,
  groupSumKeys: ['stock_in_qty', 'stock_out_qty', 'remaining_qty', 'remaining_boxes', 'total_valuation'],
  articleSumKeys: ['stock_in_qty', 'stock_out_qty', 'remaining_qty', 'remaining_boxes', 'total_valuation'],
  searchQuery: localSearch,
});

const hasCompletedInitialWorkerRun = ref(false);
watch(filteredGroups, (nextVal, prevVal) => {
  const prevLen = Array.isArray(prevVal) ? prevVal.length : 0;
  if (Array.isArray(nextVal) || prevLen >= 0) {
    hasCompletedInitialWorkerRun.value = true;
  }
});

const visibleGroups = computed(() => {
  if (
    !hasCompletedInitialWorkerRun.value &&
    Array.isArray(props.groups) &&
    props.groups.length > 0 &&
    activeFilterCount.value === 0 &&
    !String(localSearch.value || '').trim()
  ) {
    return props.groups;
  }
  return filteredGroups.value;
});

const allGroupsExpanded = computed(() => {
  if (!visibleGroups.value.length) return false;
  return visibleGroups.value.every((g) => Boolean(expandedGroups[g.group_key]));
});

function unitLabelFor(unit) {
  return unit === 'units' ? tLabel('wh_units_label', 'units') : 'Kg';
}

function groupMeta(group) {
  const gt = String(group?.group_type || '');
  const gk = String(group?.group_key || '');
  if (gt === 'guano_category' || gk.startsWith('GuanoType')) {
    return {
      color: group?.color || '#388E3C',
      icon: 'mdi-sprout',
      typeLabel: articleTypeLabel('GuanoType') || 'Guano',
    };
  }
  if (gt === 'package_category' || gk.startsWith('PackageType')) {
    return {
      color: group?.color || '#546E7A',
      icon: 'mdi-package-variant-closed',
      typeLabel: articleTypeLabel('PackageType') || 'Packaging',
    };
  }
  return {
    color: group?.color || '#00897B',
    icon: 'mdi-fish',
    typeLabel: articleTypeLabel('FishType') || 'Fish',
  };
}

const footerTotals = computed(() => {
  const wt = workerTotals.value || {};
  if (hasCompletedInitialWorkerRun.value && typeof wt.groupCount === 'number') {
    const stockIn = Number(wt.stock_in_qty ?? 0);
    const stockOut = Number(wt.stock_out_qty ?? 0);
    const remaining = Number(wt.remaining_qty ?? 0);
    const boxes = Number(wt.remaining_boxes ?? 0);
    const valuation = Number(wt.total_valuation ?? 0);
    return {
      articlesCount: Number(wt.articleCount ?? 0),
      stockIn,
      stockOut,
      remaining,
      boxes,
      valuation,
      weightedWap: remaining > 0 ? valuation / remaining : 0,
    };
  }

  let stockIn = 0;
  let stockOut = 0;
  let remaining = 0;
  let boxes = 0;
  let valuation = 0;
  let articlesCount = 0;

  for (const group of visibleGroups.value) {
    const gt = groupTotals(group);
    stockIn += gt.stockIn;
    stockOut += gt.stockOut;
    remaining += gt.remaining;
    boxes += gt.boxes;
    valuation += gt.valuation;
    articlesCount += (group.articles || []).length;
  }

  return {
    articlesCount,
    stockIn,
    stockOut,
    remaining,
    boxes,
    valuation,
    weightedWap: remaining > 0 ? valuation / remaining : 0,
  };
});

/* -------------------------------------------------------------------------- */
/* Tier 3 (Balance Lots) Off-Thread Worker Filtering & Multi-Column Sorting   */
/* -------------------------------------------------------------------------- */

const tier3Columns = computed(() => [
  {
    key: 'lot_number',
    title: tLabel('lot_number', 'Lot / Tracking #'),
    align: 'left',
    numeric: false,
    valueGetter: (bal) => '#' + (bal?.lot_number || bal?.id || '-'),
  },
  {
    key: 'warehouse_name',
    title: tLabel('warehouse', 'Chamber'),
    align: 'left',
    numeric: false,
    valueGetter: (bal) => bal?.warehouse_name || '-',
  },
  {
    key: 'date',
    title: tLabel('entry_date', 'Entry Date'),
    align: 'left',
    numeric: true,
    valueGetter: (bal) => formatDate(bal?.date),
    numGetter: (bal) => Date.parse(bal?.date || '') || 0,
  },
  {
    key: 'initial_qty',
    title: tLabel('wh_stock_in', 'Stock In'),
    align: 'right',
    numeric: true,
    valueGetter: (bal) => formatNumber(bal?.initial_qty),
    numGetter: (bal) => Number(bal?.initial_qty || 0),
  },
  {
    key: 'exited_qty',
    title: tLabel('wh_stock_out', 'Stock Out'),
    align: 'right',
    numeric: true,
    valueGetter: (bal) => formatNumber(bal?.exited_qty),
    numGetter: (bal) => Number(bal?.exited_qty || 0),
  },
  {
    key: 'remaining_qty',
    title: tLabel('wh_remaining_stock', 'Remaining'),
    align: 'right',
    numeric: true,
    minWidth: '112px',
    valueGetter: (bal) => formatNumber(bal?.remaining_qty),
    numGetter: (bal) => Number(bal?.remaining_qty || 0),
  },
  {
    key: 'remaining_boxes',
    title: tLabel('boxes', 'Boxes'),
    align: 'right',
    numeric: true,
    valueGetter: (bal) => formatInteger(bal?.remaining_boxes),
    numGetter: (bal) => Number(bal?.remaining_boxes || 0),
  },
  {
    key: 'unit_price',
    title: tLabel('wh_wap_price', 'WAP / Price'),
    align: 'right',
    numeric: true,
    valueGetter: (bal) => formatNumber(bal?.unit_price),
    numGetter: (bal) => Number(bal?.unit_price || 0),
  },
  {
    key: 'total_valuation',
    title: tLabel('valuation', 'Valuation'),
    align: 'right',
    numeric: true,
    valueGetter: (bal) => formatNumber(bal?.total_valuation),
    numGetter: (bal) => Number(bal?.total_valuation || 0),
  },
  {
    key: 'status',
    title: tLabel('status', 'Status'),
    align: 'center',
    numeric: false,
    valueGetter: (bal) => lotStatusLabel(bal?.status),
  },
]);

const lotColFilters = reactive({});
const lotColSorts = reactive({});
const lotWorkerResults = reactive({});
const lotRunSeqs = new Map();

function ensureLotState(articleKey) {
  if (!lotColFilters[articleKey]) lotColFilters[articleKey] = {};
  if (!Array.isArray(lotColSorts[articleKey])) lotColSorts[articleKey] = [];
}

function getLotFilterModel(articleKey, colKey) {
  return lotColFilters[articleKey]?.[colKey] || [];
}

function setLotFilterModel(articleKey, colKey, vals) {
  ensureLotState(articleKey);
  if (Array.isArray(vals) && vals.length > 0) {
    lotColFilters[articleKey][colKey] = [...vals];
  } else {
    delete lotColFilters[articleKey][colKey];
  }
  recomputeLotTable(articleKey);
}

function lotFilterOpts(articleKey, colKey) {
  return lotWorkerResults[articleKey]?.optionsByCol?.[colKey] || [];
}

function lotFilterCountsFor(articleKey, colKey) {
  return lotWorkerResults[articleKey]?.countsByCol?.[colKey] || {};
}

function toggleLotSort(articleKey, colKey, event) {
  ensureLotState(articleKey);
  const current = Array.isArray(lotColSorts[articleKey]) ? lotColSorts[articleKey] : [];
  const isMulti = Boolean(event && (event.shiftKey || event.ctrlKey || event.metaKey));
  const idx = current.findIndex((s) => s.key === colKey);
  const col = tier3Columns.value.find((c) => c.key === colKey);
  const numeric = Boolean(col?.numeric);

  if (idx === -1) {
    lotColSorts[articleKey] = isMulti
      ? [...current, { key: colKey, dir: 'asc', numeric }]
      : [{ key: colKey, dir: 'asc', numeric }];
  } else if (current[idx].dir === 'asc') {
    lotColSorts[articleKey] = current.map((s, i) => (i === idx ? { ...s, dir: 'desc' } : s));
  } else {
    lotColSorts[articleKey] = current.filter((_, i) => i !== idx);
  }
  recomputeLotTable(articleKey);
}

function getLotSortDir(articleKey, colKey) {
  const list = lotColSorts[articleKey];
  if (!Array.isArray(list)) return null;
  const found = list.find((s) => s.key === colKey);
  return found ? found.dir : null;
}

function getLotSortIdx(articleKey, colKey) {
  const list = lotColSorts[articleKey];
  if (!Array.isArray(list)) return null;
  const idx = list.findIndex((s) => s.key === colKey);
  return idx >= 0 ? idx + 1 : null;
}

function getFilteredLots(articleKey) {
  const res = lotWorkerResults[articleKey];
  if (res && Array.isArray(res.rows)) {
    return res.rows;
  }
  return Array.isArray(balancesCache[articleKey]) ? balancesCache[articleKey] : [];
}

function isLotWorkerBusy(articleKey) {
  return Boolean(lotWorkerResults[articleKey]?.busy);
}

function getLotActiveFilterChips(articleKey) {
  const filters = lotColFilters[articleKey];
  if (!filters || typeof filters !== 'object') return [];
  const colMap = {};
  tier3Columns.value.forEach((c) => {
    colMap[c.key] = c.title;
  });
  const chips = [];
  Object.keys(filters).forEach((k) => {
    const vals = filters[k];
    if (Array.isArray(vals) && vals.length > 0) {
      chips.push({
        key: k,
        title: colMap[k] || k,
        count: vals.length,
        values: [...vals],
      });
    }
  });
  return chips;
}

function clearLotFilter(articleKey, colKey) {
  if (lotColFilters[articleKey]) {
    delete lotColFilters[articleKey][colKey];
    recomputeLotTable(articleKey);
  }
}

function clearAllLotFilters(articleKey) {
  if (lotColFilters[articleKey]) {
    Object.keys(lotColFilters[articleKey]).forEach((k) => {
      delete lotColFilters[articleKey][k];
    });
    recomputeLotTable(articleKey);
  }
}

const totalTier3FilterCount = computed(() => {
  let count = 0;
  Object.keys(lotColFilters).forEach((artKey) => {
    const fObj = lotColFilters[artKey];
    if (fObj && typeof fObj === 'object') {
      Object.keys(fObj).forEach((colKey) => {
        if (Array.isArray(fObj[colKey])) count += fObj[colKey].length;
      });
    }
  });
  return count;
});

function clearAllTier3Filters() {
  Object.keys(lotColFilters).forEach((artKey) => {
    clearAllLotFilters(artKey);
  });
}

function clearAllHierAndLotFilters() {
  clearAllFilters();
  clearAllTier3Filters();
}

async function recomputeLotTable(articleKey) {
  const rawLots = Array.isArray(balancesCache[articleKey]) ? balancesCache[articleKey] : [];
  const cols = tier3Columns.value;
  const filters = lotColFilters[articleKey] || {};
  const sorts = Array.isArray(lotColSorts[articleKey]) ? lotColSorts[articleKey] : [];
  const nextSeq = (lotRunSeqs.get(articleKey) || 0) + 1;
  lotRunSeqs.set(articleKey, nextSeq);

  if (!lotWorkerResults[articleKey]) {
    lotWorkerResults[articleKey] = {
      rows: rawLots,
      optionsByCol: {},
      countsByCol: {},
      totals: {},
      busy: true,
    };
  } else {
    lotWorkerResults[articleKey].busy = true;
  }

  const filterKeys = cols.map((c) => c.key);
  const numKeys = ['initial_qty', 'exited_qty', 'remaining_qty', 'remaining_boxes', 'unit_price', 'total_valuation'];
  const colMap = {};
  cols.forEach((c) => {
    colMap[c.key] = c;
  });

  const snapshots = rawLots.map((bal, idx) => {
    const f = {};
    const s = [];
    const n = {};
    for (let i = 0; i < cols.length; i++) {
      const col = cols[i];
      const rawVal = col.valueGetter(bal);
      const strVal = rawVal == null ? '-' : String(rawVal);
      f[col.key] = strVal;
      if (strVal !== '' && strVal !== '-') s.push(strVal);
      if (col.numeric && typeof col.numGetter === 'function') {
        const nv = Number(col.numGetter(bal));
        n[col.key] = Number.isFinite(nv) ? nv : 0;
      }
    }
    return { __idx: idx, f, s, n };
  });

  const plainFilters = {};
  Object.keys(filters).forEach((k) => {
    const arr = filters[k];
    if (Array.isArray(arr) && arr.length > 0) {
      plainFilters[k] = arr.map(String);
    }
  });

  const plainSorts = sorts.map((s) => ({
    key: String(s.key),
    dir: s.dir === 'desc' ? 'desc' : 'asc',
    numeric: Boolean(colMap[s.key]?.numeric),
  }));

  try {
    const res = await runOneShotTableWorker({
      rows: snapshots,
      filterKeys,
      searchKeys: filterKeys,
      numKeys,
      searchQuery: '',
      colFilters: plainFilters,
      colSorts: plainSorts,
    });

    if (lotRunSeqs.get(articleKey) !== nextSeq) return;
    const latestRaw = Array.isArray(balancesCache[articleKey]) ? balancesCache[articleKey] : [];
    const indices = Array.isArray(res?.indices) ? res.indices : [];
    const nextRows = indices.map((i) => latestRaw[i]).filter((r) => r !== undefined);

    lotWorkerResults[articleKey] = {
      rows: nextRows,
      optionsByCol: res?.optionsByCol || {},
      countsByCol: res?.countsByCol || {},
      totals: res?.totals || {},
      busy: false,
    };
  } catch {
    if (lotRunSeqs.get(articleKey) !== nextSeq) return;
    lotWorkerResults[articleKey] = {
      rows: rawLots,
      optionsByCol: {},
      countsByCol: {},
      totals: {},
      busy: false,
    };
  }
}

function articleKeyOf(article) {
  return article?.article_key || `${article?.stockable_type}:${article?.stockable_id}`;
}

function toggleGroup(group) {
  const key = group.group_key;
  expandedGroups[key] = !expandedGroups[key];
}

function toggleExpandAllGroups() {
  if (allGroupsExpanded.value) {
    Object.keys(expandedGroups).forEach((k) => {
      expandedGroups[k] = false;
    });
    Object.keys(expandedArticles).forEach((k) => {
      expandedArticles[k] = false;
    });
    Object.keys(expandedBalances).forEach((k) => {
      expandedBalances[k] = false;
    });
  } else {
    visibleGroups.value.forEach((g) => {
      expandedGroups[g.group_key] = true;
    });
  }
}

async function fetchArticleBalances(article, force = false) {
  const key = articleKeyOf(article);
  if (!article?.stockable_type || !article?.stockable_id) return;

  expandedArticleDescriptors[key] = {
    article_key: key,
    stockable_type: article.stockable_type,
    stockable_id: article.stockable_id,
    unit: article.unit,
  };

  if (!force && Array.isArray(balancesCache[key])) {
    if (!lotWorkerResults[key]) {
      recomputeLotTable(key);
    }
    return;
  }

  if (activeBalanceControllers.has(key)) {
    activeBalanceControllers.get(key).abort();
  }
  const controller = new AbortController();
  activeBalanceControllers.set(key, controller);

  balancesLoading[key] = true;
  balancesError[key] = '';

  try {
    const f = props.filters || {};
    const res = await axios.get('/api/warehouses/hub/article-balances', {
      params: {
        scope: props.scope,
        stockable_type: article.stockable_type,
        stockable_id: article.stockable_id,
        warehouse_ids:
          Array.isArray(f.warehouse_ids) && f.warehouse_ids.length
            ? f.warehouse_ids
            : undefined,
        client_id: f.client_id || undefined,
        status: f.status || undefined,
        valuation_mode: f.valuation_mode || undefined,
        date_start: f.date_start || undefined,
        date_end: f.date_end || undefined,
        search: f.search || undefined,
      },
      signal: controller.signal,
    });
    balancesCache[key] = Array.isArray(res.data?.balances) ? res.data.balances : [];
    recomputeLotTable(key);
  } catch (err) {
    if (err?.code === 'ERR_CANCELED' || err?.name === 'CanceledError') return;
    balancesError[key] =
      err?.response?.data?.message ||
      err?.message ||
      tLabel('no_data', 'Failed to load balances');
  } finally {
    balancesLoading[key] = false;
    if (activeBalanceControllers.get(key) === controller) {
      activeBalanceControllers.delete(key);
    }
  }
}

function toggleArticle(article) {
  const key = articleKeyOf(article);
  const next = !expandedArticles[key];
  expandedArticles[key] = next;
  if (next) {
    fetchArticleBalances(article);
  }
}

function toggleBalance(bal) {
  expandedBalances[bal.id] = !expandedBalances[bal.id];
}

function balanceFillPercent(bal) {
  const init = Number(bal?.initial_qty || 0);
  const rem = Number(bal?.remaining_qty || 0);
  if (init <= 0) return rem > 0 ? 100 : 0;
  return Math.max(0, Math.min(100, (rem / init) * 100));
}

function emitQuickTransfer(bal) {
  emit('quick-transfer', {
    ...bal,
    remaining_weight: bal.remaining_weight ?? bal.remaining_qty,
  });
}

function clearCachesAndRefreshExpanded() {
  Object.keys(balancesCache).forEach((k) => {
    delete balancesCache[k];
  });
  Object.keys(balancesError).forEach((k) => {
    delete balancesError[k];
  });

  // Re-fetch currently expanded Tier 3 articles in place without collapsing user state
  Object.keys(expandedArticles).forEach((key) => {
    if (expandedArticles[key] && expandedArticleDescriptors[key]) {
      fetchArticleBalances(expandedArticleDescriptors[key], true);
    }
  });
}

watch(
  () => [props.refreshVersion, props.scope, JSON.stringify(props.filters || {})],
  () => {
    clearCachesAndRefreshExpanded();
  }
);

onBeforeUnmount(() => {
  activeBalanceControllers.forEach((ctrl) => ctrl.abort());
  activeBalanceControllers.clear();
});
</script>

<style scoped>
.wh-hier-card {
  background: rgb(var(--v-theme-surface));
  border-radius: 16px !important;
}

.wh-hier-toolbar {
  background: rgba(var(--v-theme-on-surface), 0.015);
}

.wh-active-filters-bar {
  background: rgba(162, 30, 229, 0.045);
}

.wh-tier3-filter-bar {
  background: rgba(162, 30, 229, 0.04);
}

.wh-chip-tier-tag {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0 5px;
  height: 15px;
  border-radius: 9999px;
  background: rgba(162, 30, 229, 0.16);
  color: #a21ee5;
  font-size: 9px;
  font-weight: 800;
  line-height: 1;
}

.wh-chip-tier-tag--t3 {
  background: rgba(70, 67, 160, 0.16);
  color: #4643a0;
}

.wh-th-inner {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  max-width: 100%;
}

.wh-th-inner--start {
  justify-content: flex-start;
}

.wh-th-inner--end {
  justify-content: flex-end;
}

.wh-th-inner--center {
  justify-content: center;
}

.wh-th-title {
  cursor: pointer;
  user-select: none;
  transition: color 120ms ease;
}

.wh-th-title:hover {
  color: #a21ee5;
}

.wh-sort-btn {
  min-width: 0 !important;
  padding: 0 !important;
}

.wh-sort-badge {
  font-size: 9px;
  background: #a21ee5;
  color: #fff;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
  flex-shrink: 0;
}

.wh-hier-card.wh-dark-root .wh-active-filters-bar,
.wh-hier-card.wh-dark-root .wh-tier3-filter-bar {
  background: rgba(162, 30, 229, 0.11);
}

.wh-hier-card.wh-dark-root .wh-chip-tier-tag {
  background: rgba(192, 132, 252, 0.22);
  color: #e9d5ff;
}

.wh-cat-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 18px;
  padding: 0 6px;
  border-radius: 9999px;
  font-size: 10.5px;
  font-weight: 800;
  font-variant-numeric: tabular-nums;
  background: rgba(var(--v-theme-on-surface), 0.09);
}

.wh-cat-count--active {
  background: rgba(255, 255, 255, 0.24);
  color: #ffffff;
}

.wh-hier-search {
  width: 230px;
  min-width: 180px;
}

.wh-hier-table-wrap {
  max-height: calc(100vh - 320px);
  overflow: auto;
}

.wh-hier-table {
  background: transparent !important;
}

.wh-hier-table > .v-table__wrapper > table > thead > tr > th {
  position: sticky;
  top: 0;
  z-index: 4;
  background: rgb(var(--v-theme-surface)) !important;
  border-bottom: 1px solid rgba(162, 30, 229, 0.22) !important;
  font-size: 11px !important;
  letter-spacing: 0.4px;
  white-space: nowrap;
  padding: 10px 12px !important;
}

.wh-hier-table > .v-table__wrapper > table > tbody > tr > td {
  padding: 10px 12px !important;
}

.wh-empty-icon-ring {
  width: 68px;
  height: 68px;
  background: rgba(162, 30, 229, 0.1);
  border: 1px solid rgba(162, 30, 229, 0.22);
}

.wh-group-badge {
  width: 32px;
  height: 32px;
}

.wh-tier1-row {
  transition: background-color 140ms ease;
}

.wh-tier1-row:hover {
  background: rgba(162, 30, 229, 0.045) !important;
}

.wh-tier1-row--expanded {
  background: rgba(162, 30, 229, 0.07) !important;
}

.wh-tier2-container {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-left: 3px solid #a21ee5;
}

.wh-tier2-card {
  background: rgb(var(--v-theme-surface));
}

.wh-tier2-table {
  background: transparent !important;
}

.wh-tier2-table thead th {
  background: rgba(162, 30, 229, 0.05) !important;
  font-size: 10.5px !important;
  white-space: nowrap;
  padding: 9px 10px !important;
}

.wh-tier2-table tbody td {
  padding: 9px 10px !important;
}

.wh-tier2-row {
  transition: background-color 140ms ease;
}

.wh-tier2-row:hover {
  background: rgba(0, 137, 123, 0.05) !important;
}

.wh-tier2-row--expanded {
  background: rgba(0, 137, 123, 0.08) !important;
}

.wh-tier3-container {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-left: 3px solid #00897B;
}

.wh-tier3-card {
  background: rgb(var(--v-theme-surface));
}

.wh-tier3-scroll {
  max-height: 400px;
  overflow: auto;
}

.wh-tier3-table {
  background: transparent !important;
}

.wh-tier3-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: rgb(var(--v-theme-surface)) !important;
  font-size: 10.5px !important;
  white-space: nowrap;
  padding: 9px 10px !important;
}

.wh-tier3-table tbody td {
  padding: 9px 10px !important;
}

.wh-tier3-row {
  transition: background-color 140ms ease;
}

.wh-tier3-row:hover {
  background: rgba(70, 67, 160, 0.05) !important;
}

.wh-tier3-row--expanded {
  background: rgba(70, 67, 160, 0.08) !important;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

.wh-hier-card.wh-dark-root .wh-tier1-row:hover {
  background: rgba(162, 30, 229, 0.11) !important;
}

.wh-hier-card.wh-dark-root .wh-tier1-row--expanded {
  background: rgba(162, 30, 229, 0.16) !important;
}

.wh-hier-card.wh-dark-root .wh-tier2-table thead th {
  background: rgba(162, 30, 229, 0.12) !important;
}

/* Clickable Article WAP Trend Pill */
.wh-wap-trend-btn {
  border: 1px solid rgba(162, 30, 229, 0.24);
  background: rgba(162, 30, 229, 0.06);
  color: inherit;
  border-radius: 9999px;
  padding: 3px 9px;
  cursor: pointer;
  line-height: 1.3;
  transition: background-color 140ms ease, border-color 140ms ease, color 140ms ease, transform 140ms ease;
}

.wh-wap-trend-btn .wh-wap-trend-icon {
  color: #a21ee5;
  transition: color 140ms ease;
}

.wh-wap-trend-btn:hover {
  background: rgba(162, 30, 229, 0.14);
  border-color: #a21ee5;
  color: #a21ee5;
  transform: translateY(-1px);
}

.wh-hier-card.wh-dark-root .wh-wap-trend-btn {
  background: rgba(162, 30, 229, 0.14);
  border-color: rgba(192, 132, 252, 0.34);
}

.wh-hier-card.wh-dark-root .wh-wap-trend-btn:hover {
  background: rgba(162, 30, 229, 0.28);
  border-color: #c084fc;
  color: #f3e8ff;
}

/* Display Density Controls across Tier 1, Tier 2 & Tier 3 */
.wh-hier-card.density-comfortable .wh-hier-table > .v-table__wrapper > table > thead > tr > th {
  padding: 11px 12px !important;
}

.wh-hier-card.density-comfortable .wh-hier-table > .v-table__wrapper > table > tbody > tr.wh-tier1-row > td {
  padding: 12px 12px !important;
  font-size: 13px !important;
}

.wh-hier-card.density-comfortable .wh-tier2-table > .v-table__wrapper > table > thead > tr > th {
  padding: 10px 10px !important;
}

.wh-hier-card.density-comfortable .wh-tier2-table > .v-table__wrapper > table > tbody > tr.wh-tier2-row > td {
  padding: 10px 10px !important;
  font-size: 12.5px !important;
}

.wh-hier-card.density-comfortable .wh-tier3-table > .v-table__wrapper > table > thead > tr > th {
  padding: 10px 10px !important;
}

.wh-hier-card.density-comfortable .wh-tier3-table > .v-table__wrapper > table > tbody > tr.wh-tier3-row > td {
  padding: 10px 10px !important;
  font-size: 12.5px !important;
}

.wh-hier-card.density-compact .wh-hier-table > .v-table__wrapper > table > thead > tr > th {
  padding: 8px 10px !important;
}

.wh-hier-card.density-compact .wh-hier-table > .v-table__wrapper > table > tbody > tr.wh-tier1-row > td {
  padding: 7px 10px !important;
  font-size: 12px !important;
}

.wh-hier-card.density-compact .wh-tier2-table > .v-table__wrapper > table > thead > tr > th {
  padding: 7px 9px !important;
}

.wh-hier-card.density-compact .wh-tier2-table > .v-table__wrapper > table > tbody > tr.wh-tier2-row > td {
  padding: 6px 9px !important;
  font-size: 12px !important;
}

.wh-hier-card.density-compact .wh-tier3-table > .v-table__wrapper > table > thead > tr > th {
  padding: 7px 9px !important;
}

.wh-hier-card.density-compact .wh-tier3-table > .v-table__wrapper > table > tbody > tr.wh-tier3-row > td {
  padding: 6px 9px !important;
  font-size: 12px !important;
}

.wh-hier-card.density-dense .wh-hier-table > .v-table__wrapper > table > thead > tr > th {
  padding: 5px 8px !important;
  font-size: 10px !important;
}

.wh-hier-card.density-dense .wh-hier-table > .v-table__wrapper > table > tbody > tr.wh-tier1-row > td {
  padding: 3px 8px !important;
  font-size: 11px !important;
}

.wh-hier-card.density-dense .wh-tier2-table > .v-table__wrapper > table > thead > tr > th {
  padding: 4px 7px !important;
  font-size: 10px !important;
}

.wh-hier-card.density-dense .wh-tier2-table > .v-table__wrapper > table > tbody > tr.wh-tier2-row > td {
  padding: 3px 7px !important;
  font-size: 11px !important;
}

.wh-hier-card.density-dense .wh-tier3-table > .v-table__wrapper > table > thead > tr > th {
  padding: 4px 7px !important;
  font-size: 10px !important;
}

.wh-hier-card.density-dense .wh-tier3-table > .v-table__wrapper > table > tbody > tr.wh-tier3-row > td {
  padding: 3px 7px !important;
  font-size: 11px !important;
}

.wh-hier-card.density-dense .wh-group-badge {
  width: 24px !important;
  height: 24px !important;
}

.wh-hier-card.density-dense .wh-tier1-row .v-chip,
.wh-hier-card.density-dense .wh-tier2-row .v-chip,
.wh-hier-card.density-dense .wh-tier3-row .v-chip {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 5px !important;
}

.wh-hier-card.density-dense .wh-tier1-row .v-btn--icon,
.wh-hier-card.density-dense .wh-tier2-row .v-btn--icon,
.wh-hier-card.density-dense .wh-tier3-row .v-btn--icon {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}

.wh-hier-card.density-dense .wh-wap-trend-btn {
  padding: 1px 6px !important;
  font-size: 11px !important;
}
</style>
