<template>
  <div class="erp-dt-root" :style="rootCssVars">
    <!-- Table Container (Normal Mode & Fullscreen Expanded Workspace Mode) -->
    <Teleport
      :to="fullscreenTeleportTarget || 'body'"
      :disabled="!isExpandedView || effectiveFullscreenInDialog || !fullscreenTeleportTarget"
    >
      <div
        class="erp-dt-container"
        :style="rootCssVars"
        :class="{
          'erp-dt-fullscreen-mode': isExpandedView,
          'erp-dt-fullscreen-in-dialog': isExpandedView && effectiveFullscreenInDialog,
          ['density-' + tableDensity]: true,
        }"
      >
      <!-- Unified Command Toolbar -->
      <div v-if="showToolbar" class="erp-dt-toolbar mb-3 pa-3 rounded-xl">
        <!-- Expanded View Context Header Strip -->
        <div v-if="isExpandedView" class="erp-dt-fs-strip">
          <div class="d-flex align-center ga-2 flex-wrap">
            <div class="d-flex align-center ga-2 mr-1">
              <v-avatar size="32" :color="accentHex" variant="flat" rounded="lg">
                <v-icon size="18" :style="{ color: accentForeground }">{{ icon || 'mdi-table' }}</v-icon>
              </v-avatar>
              <div>
                <div class="text-caption font-weight-bold" :style="{ lineHeight: 1.2, color: accentHex }">
                  {{ title || $t('records') }}
                </div>
                <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">
                  {{ subtitle || $t('expand_view') }}
                </div>
              </div>
            </div>

            <v-chip
              size="small"
              variant="tonal"
              :color="accentHex"
              rounded="pill"
              class="font-weight-bold fnm-currency-num"
            >
              <v-icon start size="14">mdi-counter</v-icon>
              {{ sortedItems.length }} / {{ effectiveTotalCount }} {{ $t('records') }}
            </v-chip>

            <slot
              name="fullscreen-kpis"
              :filtered-items="sortedItems"
              :items="items"
              :selected="selected"
              :selected-items="selectedItems"
            ></slot>
          </div>

          <v-btn
            variant="flat"
            color="error"
            rounded="pill"
            size="small"
            prepend-icon="mdi-fullscreen-exit"
            class="erp-dt-btn font-weight-bold text-white"
            @click="exitExpandedView"
          >
            {{ $t('exit_expand_view') }}
            <v-chip
              size="x-small"
              color="white"
              variant="outlined"
              class="ml-1 font-weight-bold px-1"
              style="height: 18px; font-size: 10px;"
            >
              ESC
            </v-chip>
          </v-btn>
        </div>

        <div class="erp-dt-row-main">
          <!-- Left Side: Quick Search, Extra Controls, Bulk Actions, Clear Filters -->
          <div class="erp-dt-left">
            <v-text-field
              v-if="showSearch"
              :model-value="effectiveSearch"
              density="compact"
              variant="outlined"
              rounded="pill"
              hide-details
              clearable
              :color="accentHex"
              class="erp-dt-search"
              prepend-inner-icon="mdi-magnify"
              :placeholder="searchPlaceholder || $t('search_records_placeholder') || $t('search')"
              @update:model-value="onSearchInput"
            ></v-text-field>

            <slot
              name="toolbar-left-extra"
              :filtered-items="sortedItems"
              :items="items"
              :selected="selected"
              :selected-items="selectedItems"
            ></slot>

            <slot
              v-if="selectable && selected.length > 0"
              name="bulk-actions"
              :selected="selected"
              :selected-items="selectedItems"
              :clear-selection="clearSelection"
              :is-fullscreen="isExpandedView"
            ></slot>

            <v-btn
              v-if="totalActiveFilterCount > 0"
              variant="tonal"
              color="warning"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              prepend-icon="mdi-filter-off"
              @click="clearAllFilters"
            >
              {{ $t('clear_filters') }}
              <v-badge
                :content="totalActiveFilterCount"
                color="warning"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>
          </div>

          <!-- Right Side: Record Count, Density, Expand All, Column Manager, Export, Fullscreen, Right Extra CTA -->
          <div class="erp-dt-right">
            <v-chip
              v-if="!isExpandedView"
              size="small"
              variant="tonal"
              :color="accentHex"
              rounded="pill"
              class="font-weight-medium fnm-currency-num"
            >
              {{ sortedItems.length }} / {{ effectiveTotalCount }} {{ $t('records') }}
            </v-chip>

            <div v-if="!isExpandedView" class="erp-dt-divider"></div>

            <!-- 3-Step Density Switcher -->
            <div class="erp-dt-density-group">
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
                :color="tableDensity === 'comfortable' ? accentHex : 'grey'"
                :style="tableDensity === 'comfortable' ? { color: accentForeground } : undefined"
                :title="$t('density_comfortable')"
                @click="setTableDensity('comfortable')"
              >
                <v-icon size="15">mdi-view-headline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'compact' ? 'flat' : 'text'"
                :color="tableDensity === 'compact' ? accentHex : 'grey'"
                :style="tableDensity === 'compact' ? { color: accentForeground } : undefined"
                :title="$t('density_compact')"
                @click="setTableDensity('compact')"
              >
                <v-icon size="15">mdi-view-agenda-outline</v-icon>
              </v-btn>
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'dense' ? 'flat' : 'text'"
                :color="tableDensity === 'dense' ? accentHex : 'grey'"
                :style="tableDensity === 'dense' ? { color: accentForeground } : undefined"
                :title="$t('density_dense')"
                @click="setTableDensity('dense')"
              >
                <v-icon size="15">mdi-view-sequential-outline</v-icon>
              </v-btn>
            </div>

            <!-- Expand / Collapse All Details Button -->
            <v-btn
              v-if="expandable"
              :variant="isAllExpanded ? 'flat' : 'tonal'"
              :color="isAllExpanded ? 'warning' : accentHex"
              rounded="pill"
              size="small"
              class="erp-dt-btn"
              :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
              @click="toggleExpandAll"
            >
              <v-icon size="16" class="mr-1">
                {{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}
              </v-icon>
              {{ isAllExpanded ? $t('collapse_all') : $t('expand_all') }}
              <v-badge
                v-if="expandedCount > 0"
                :content="expandedCount"
                :color="isAllExpanded ? 'warning' : accentHex"
                inline
                class="ml-1"
              ></v-badge>
            </v-btn>

            <!-- Columns Manager -->
            <TableColumnManager
              v-if="showColumnManager"
              :columns="configColumns"
              :color="accentHex"
              :hidden-columns="hiddenColumns"
              :pin-state="pinState"
              @toggle-visibility="toggleColumnVisibility"
              @show-all="showAllColumns"
              @hide-all="hideAllColumns"
              @move-up="moveColumnUp"
              @move-down="moveColumnDown"
              @set-pin="setPin($event.key, $event.side)"
              @reset="resetTableConfig"
              @reorder="onColumnManagerReorder"
            />

            <!-- Export Menu (Excel & CSV) -->
            <v-menu v-if="showExport" location="bottom end" :close-on-content-click="true">
              <template #activator="{ props: expProps }">
                <v-btn
                  v-bind="expProps"
                  variant="tonal"
                  color="#4CAF50"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-file-export-outline"
                  class="erp-dt-btn"
                >
                  {{ $t('export') || 'Export' }}
                  <v-icon end size="14">mdi-chevron-down</v-icon>
                </v-btn>
              </template>
              <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                <v-list-item prepend-icon="mdi-file-excel-outline" @click="exportToExcel()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item prepend-icon="mdi-file-delimited-outline" @click="exportToCsv()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
                <v-divider v-if="selectable && selected.length > 0" class="my-1"></v-divider>
                <v-list-item
                  v-if="selectable && selected.length > 0"
                  prepend-icon="mdi-file-excel-outline"
                  @click="exportSelectedToExcel"
                >
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item
                  v-if="selectable && selected.length > 0"
                  prepend-icon="mdi-file-delimited-outline"
                  @click="exportSelectedToCsv"
                >
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Expand View Fullscreen Toggle -->
            <v-btn
              v-if="showExpandView && !isExpandedView"
              variant="elevated"
              :color="accentHex"
              rounded="pill"
              size="small"
              class="erp-dt-btn font-weight-bold"
              :style="{ color: accentForeground }"
              prepend-icon="mdi-arrow-expand-all"
              :title="$t('expand_view')"
              @click="toggleExpandedView"
            >
              {{ $t('expand_view') }}
            </v-btn>

            <slot
              name="toolbar-right-extra"
              :filtered-items="sortedItems"
              :items="items"
              :selected="selected"
              :selected-items="selectedItems"
            ></slot>
          </div>
        </div>

        <slot
          name="toolbar-below"
          :selected="selected"
          :selected-items="selectedItems"
          :clear-selection="clearSelection"
          :filtered-items="sortedItems"
          :is-fullscreen="isExpandedView"
        ></slot>
      </div>

      <!-- Active Multi-Sorts Strip -->
      <div
        v-if="colSorts && colSorts.length > 0"
        class="erp-dt-active-sorts-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg"
      >
        <span class="text-caption font-weight-bold d-flex align-center ga-1 mr-1" :style="{ color: accentHex }">
          <v-icon size="14" :color="accentHex">mdi-sort</v-icon>
          {{ $t('sorted_by') }}:
        </span>
        <v-chip
          v-for="(s, sIdx) in colSorts"
          :key="'sort_' + s.key"
          size="x-small"
          rounded="lg"
          :color="accentHex"
          variant="flat"
          class="cursor-pointer font-weight-medium"
          :style="{ color: accentForeground }"
          closable
          @click:close="removeColSort(s.key)"
          @click="toggleSortDirection(s.key)"
        >
          <span class="font-weight-bold mr-1">{{ sIdx + 1 }}.</span>
          <span>{{ getHeaderTitle(s.key) }}</span>
          <v-icon end size="12">{{ s.dir === 'asc' ? 'mdi-arrow-up' : 'mdi-arrow-down' }}</v-icon>
        </v-chip>
        <v-btn
          size="x-small"
          variant="text"
          color="error"
          class="ml-1 text-caption font-weight-medium"
          @click="clearColSorts"
        >
          {{ $t('clear_sorts') }}
        </v-btn>
      </div>

      <!-- Active Column Filters Strip -->
      <div
        v-if="activeColFilterChips.length > 0"
        class="erp-dt-active-filters-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg"
      >
        <span class="text-caption font-weight-bold d-flex align-center ga-1 mr-1" :style="{ color: accentHex }">
          <v-icon size="14" :color="accentHex">mdi-filter-variant</v-icon>
          {{ $t('filters') }}:
        </span>
        <v-chip
          v-for="chip in activeColFilterChips"
          :key="'colfilter_' + chip.key"
          size="x-small"
          rounded="lg"
          :color="accentHex"
          variant="tonal"
          class="font-weight-medium"
          closable
          @click:close="removeColFilter(chip.key)"
        >
          {{ chip.label }}
        </v-chip>
        <v-btn
          size="x-small"
          variant="text"
          color="warning"
          class="ml-1 text-caption font-weight-medium"
          prepend-icon="mdi-filter-off"
          @click="clearColFilters"
        >
          {{ $t('clear_filters') }}
        </v-btn>
      </div>

      <!-- Data Table Scroll Wrapper -->
      <div
        ref="tableWrap"
        class="erp-dt-table-wrap"
        :style="!isExpandedView && maxHeight ? { maxHeight } : undefined"
        @scroll.passive="onTableScroll"
      >
        <table class="erp-dt-table" :style="tableMinWidthStyle">
          <thead class="erp-dt-thead">
            <tr>
              <!-- Selection Checkbox Header -->
              <th
                v-if="selectable"
                class="erp-dt-th erp-dt-th-pin erp-dt-th-checkbox text-center"
                :style="thPinStyles['__checkbox']"
              >
                <v-checkbox-btn
                  :model-value="allSelectableSelected"
                  :indeterminate="someSelectableSelected && !allSelectableSelected"
                  :color="accentHex"
                  density="compact"
                  hide-details
                  @update:model-value="toggleSelectAll"
                ></v-checkbox-btn>
              </th>

              <!-- Dynamic Column Headers -->
              <th
                v-for="h in visibleHeaders"
                :key="h.key"
                class="erp-dt-th"
                :class="{
                  'erp-dt-th-pin': isPinned(h.key) || h.fixed,
                  'erp-th-dragover': dragOverCol === h.key,
                  'erp-dt-th-actions': h.key === 'actions',
                }"
                :style="thPinStyles[h.key]"
                :draggable="!h.fixed && !isColResizing"
                @dragstart="onDragStart(h.key, $event)"
                @dragover="onDragOver(h.key, $event)"
                @dragleave="onDragLeave(h.key)"
                @dragend="onDragEnd"
                @drop="onDrop(h.key)"
              >
                <!-- Column Resizer Handle -->
                <div
                  v-if="!h.fixed"
                  class="erp-dt-col-resizer"
                  :class="{ 'erp-dt-col-resizer-active': activeResizeCol === h.key }"
                  :title="$t('resize_column')"
                  @mousedown.stop.prevent="startColResize(h.key, $event)"
                ></div>

                <div class="erp-dt-th-inner" :class="thInnerAlignClass(h)">
                  <v-icon
                    v-if="!h.fixed"
                    size="12"
                    class="erp-dt-drag-handle mr-1 flex-shrink-0"
                    color="grey-lighten-1"
                  >
                    mdi-drag-vertical
                  </v-icon>

                  <span
                    v-if="h.key !== 'expand'"
                    class="erp-dt-th-title text-truncate"
                    :class="{ 'cursor-pointer': h.sortable !== false }"
                    :title="h.sortable !== false ? $t('multi_sort_hint') : h.title"
                    @click="h.sortable !== false && toggleSort(h.key, $event)"
                  >
                    {{ h.title }}
                  </span>

                  <template v-if="h.key !== 'actions' && h.key !== 'expand'">
                    <!-- Sort Arrow Button -->
                    <v-btn
                      v-if="h.sortable !== false && sortDir(h.key)"
                      icon
                      variant="text"
                      size="16"
                      class="flex-shrink-0"
                      :title="sortDir(h.key) === 'asc' ? $t('sorted_click_to_change_to_desc') : $t('sorted_desc_click_to_remove')"
                      @click.stop="toggleMultiSort(h.key)"
                    >
                      <v-icon size="12" :color="accentHex">
                        mdi-arrow-{{ sortDir(h.key) === 'asc' ? 'up' : 'down' }}
                      </v-icon>
                    </v-btn>

                    <!-- Priority Badge for Multi-Sort -->
                    <span
                      v-if="sortIdx(h.key) && colSorts && colSorts.length > 1"
                      class="erp-dt-sort-badge flex-shrink-0"
                      :style="{ background: accentHex, color: accentForeground }"
                    >
                      {{ sortIdx(h.key) }}
                    </span>

                    <!-- Column Values Filter Menu -->
                    <TableColumnFilter
                      v-if="h.filterable !== false"
                      :model-value="colFilters[h.key] || []"
                      :options="getFilterOptions(h.key)"
                      :counts="getFilterCounts(h.key)"
                      :title="h.title"
                      :color="accentHex"
                      @update:model-value="onColFilterUpdate(h.key, $event)"
                      @change="onColFilterChange"
                    />

                    <!-- Pin / Unpin Menu -->
                    <v-menu v-if="!h.fixed" location="bottom end" :close-on-content-click="true">
                      <template #activator="{ props: pinMenuProps }">
                        <v-btn
                          v-bind="pinMenuProps"
                          icon
                          variant="text"
                          size="16"
                          class="erp-dt-th-pin-btn flex-shrink-0"
                          :title="$t('pin_column')"
                          @click.stop
                        >
                          <v-icon
                            size="11"
                            :color="pinSide(h.key) === 'left' ? accentHex : pinSide(h.key) === 'right' ? '#FF7043' : 'grey-lighten-1'"
                          >
                            {{ pinSide(h.key) === 'left' ? 'mdi-dock-left' : pinSide(h.key) === 'right' ? 'mdi-dock-right' : 'mdi-pin-outline' }}
                          </v-icon>
                        </v-btn>
                      </template>
                      <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                        <v-list-item density="compact" :active="pinSide(h.key) === 'left'" @click="setPin(h.key, 'left')">
                          <template #prepend><v-icon size="15" :color="accentHex">mdi-dock-left</v-icon></template>
                          <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_left') }}</v-list-item-title>
                        </v-list-item>
                        <v-list-item density="compact" :active="pinSide(h.key) === 'right'" @click="setPin(h.key, 'right')">
                          <template #prepend><v-icon size="15" color="#FF7043">mdi-dock-right</v-icon></template>
                          <v-list-item-title class="text-caption font-weight-medium">{{ $t('pin_right') }}</v-list-item-title>
                        </v-list-item>
                        <v-divider v-if="pinSide(h.key)" class="my-1"></v-divider>
                        <v-list-item v-if="pinSide(h.key)" density="compact" @click="setPin(h.key, 'none')">
                          <template #prepend><v-icon size="15" color="grey">mdi-pin-off-outline</v-icon></template>
                          <v-list-item-title class="text-caption text-error">{{ $t('unpin') }}</v-list-item-title>
                        </v-list-item>
                      </v-list>
                    </v-menu>
                  </template>
                </div>
              </th>
            </tr>
          </thead>

          <tbody>
            <!-- Theme-Adaptive Skeleton Loading State -->
            <template v-if="isLoading">
              <slot
                name="loading"
                :headers="visibleHeaders"
                :visible-headers="visibleHeaders"
                :selectable="selectable"
                :skeleton-rows="skeletonRows"
                :total-colspan="totalColspan"
              >
                <tr v-for="r in skeletonRows" :key="'erp-skel-' + r" class="erp-dt-row app-skeleton-table-row">
                  <td
                    v-if="selectable"
                    class="erp-dt-td erp-dt-col-pin text-center"
                    :style="cellPinStyles['__checkbox']"
                  >
                    <v-skeleton-loader type="chip" width="20" height="20" class="mx-auto app-skel-cell erp-skel-checkbox" />
                  </td>
                  <td
                    v-for="h in visibleHeaders"
                    :key="'erp-skel-' + h.key + '-' + r"
                    class="erp-dt-td"
                    :class="[
                      cellAlignClass(h),
                      { 'erp-dt-col-pin': isPinned(h.key) || h.fixed, 'erp-dt-td-actions': h.key === 'actions' },
                    ]"
                    :style="cellPinStyles[h.key]"
                  >
                    <v-skeleton-loader
                      v-if="h.key === 'expand'"
                      type="avatar"
                      width="22"
                      height="22"
                      class="mx-auto app-skel-cell"
                    />
                    <div
                      v-else-if="h.key === 'actions' || resolveSkeletonType(h) === 'actions'"
                      class="d-flex align-center justify-center ga-1"
                    >
                      <v-skeleton-loader
                        v-for="a in (h.skeletonCount || 3)"
                        :key="a"
                        type="avatar"
                        width="26"
                        height="26"
                        class="app-skel-cell"
                      />
                    </div>
                    <v-skeleton-loader
                      v-else-if="resolveSkeletonType(h) === 'avatar'"
                      type="avatar"
                      width="28"
                      height="28"
                      class="app-skel-cell"
                      :class="skeletonAlignClass(h)"
                    />
                    <div
                      v-else-if="resolveSkeletonType(h) === 'chips'"
                      class="d-flex align-center ga-1"
                      :class="thInnerAlignClass(h)"
                    >
                      <v-skeleton-loader
                        v-for="c in (h.skeletonCount || 2)"
                        :key="c"
                        type="chip"
                        :width="h.skeletonWidth || 64"
                        class="app-skel-cell"
                      />
                    </div>
                    <v-skeleton-loader
                      v-else-if="resolveSkeletonType(h) === 'switch'"
                      type="chip"
                      :width="h.skeletonWidth || 38"
                      height="20"
                      class="app-skel-cell erp-skel-switch"
                      :class="skeletonAlignClass(h)"
                    />
                    <v-skeleton-loader
                      v-else-if="resolveSkeletonType(h) === 'button'"
                      type="button"
                      :width="h.skeletonWidth || 84"
                      class="app-skel-cell"
                      :class="skeletonAlignClass(h)"
                    />
                    <v-skeleton-loader
                      v-else-if="resolveSkeletonType(h) === 'chip'"
                      type="chip"
                      :width="h.skeletonWidth || 88"
                      class="app-skel-cell"
                      :class="skeletonAlignClass(h)"
                    />
                    <v-skeleton-loader
                      v-else
                      type="text"
                      :width="h.skeletonWidth || skeletonTextWidth(r, h.key)"
                      class="app-skel-cell"
                      :class="skeletonAlignClass(h)"
                    />
                  </td>
                </tr>
              </slot>
            </template>

            <!-- Empty State -->
            <template v-else-if="sortedItems.length === 0">
              <tr>
                <td :colspan="totalColspan" class="pa-0 text-center">
                  <slot
                    name="no-data"
                    :has-filters="totalActiveFilterCount > 0"
                    :clear-filters="clearAllFilters"
                    :can-create="canCreate"
                    :create-label="createLabel"
                  >
                    <TableEmptyState
                      :icon="emptyIcon || icon || 'mdi-table'"
                      :color="accentHex"
                      :title="emptyTitle || $t('no_data_available')"
                      :description="emptyDescription"
                      :has-filters="totalActiveFilterCount > 0"
                      :can-create="canCreate"
                      :create-label="createLabel"
                      @clear-filters="clearAllFilters"
                      @create="$emit('create')"
                    />
                  </slot>
                </td>
              </tr>
            </template>

            <!-- Data Rows (Virtual Windowed above virtualThreshold when unpaginated & unexpanded) -->
            <template v-else>
              <tr
                v-if="isVirtualActive && virtualTopHeight > 0"
                class="virtual-spacer-row"
                aria-hidden="true"
              >
                <td :colspan="totalColspan" :style="{ height: virtualTopHeight + 'px' }"></td>
              </tr>

              <template v-for="(item, localIdx) in renderedItems" :key="getRowId(item, rowIndexOffset + localIdx)">
                <tr
                  class="erp-dt-row"
                  :class="[
                    {
                      'erp-dt-row-expanded': expandable && expanded[getRowId(item, rowIndexOffset + localIdx)],
                      'erp-dt-row-selected': selectable && selectedSet.has(getRowId(item, rowIndexOffset + localIdx)),
                    },
                    typeof rowClass === 'function' ? rowClass(item) : '',
                  ]"
                  @click="$emit('row-click', item)"
                  @contextmenu="$emit('row-contextmenu', { item, event: $event })"
                >
                  <!-- Selection Checkbox Cell -->
                  <td
                    v-if="selectable"
                    class="erp-dt-td erp-dt-col-pin erp-dt-td-checkbox text-center"
                    :style="cellPinStyles['__checkbox']"
                    @click.stop
                  >
                    <v-checkbox-btn
                      :model-value="selectedSet.has(getRowId(item, rowIndexOffset + localIdx))"
                      :disabled="!canSelectRow(item)"
                      :color="accentHex"
                      density="compact"
                      hide-details
                      @update:model-value="toggleItemSelect(getRowId(item, rowIndexOffset + localIdx))"
                    ></v-checkbox-btn>
                  </td>

                  <!-- Dynamic Cells -->
                  <td
                    v-for="h in visibleHeaders"
                    :key="h.key"
                    class="erp-dt-td"
                    :class="[
                      cellAlignClass(h),
                      { 'erp-dt-col-pin': isPinned(h.key) || h.fixed, 'erp-dt-td-actions': h.key === 'actions' },
                    ]"
                    :style="cellPinStyles[h.key]"
                    @click="h.key === 'actions' || h.key === 'expand' ? $event.stopPropagation() : undefined"
                  >
                    <!-- Expand Row Button -->
                    <template v-if="h.key === 'expand'">
                      <v-btn
                        icon
                        variant="text"
                        size="26"
                        :color="expanded[getRowId(item, rowIndexOffset + localIdx)] ? accentHex : undefined"
                        :title="expanded[getRowId(item, rowIndexOffset + localIdx)] ? $t('collapse') : $t('expand')"
                        @click.stop="toggleExpand(getRowId(item, rowIndexOffset + localIdx), item)"
                      >
                        <v-icon size="16">
                          {{ expanded[getRowId(item, rowIndexOffset + localIdx)] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}
                        </v-icon>
                      </v-btn>
                    </template>

                    <!-- Custom Column Slot or Default Display -->
                    <template v-else>
                      <slot
                        :name="`item.${h.key}`"
                        :item="item"
                        :value="item[h.key]"
                        :column="h"
                        :index="rowIndexOffset + localIdx"
                      >
                        <span>{{ resolveDisplayValue(item, h.key) }}</span>
                      </slot>
                    </template>
                  </td>
                </tr>

                <!-- Expanded Detail Row -->
                <tr
                  v-if="expandable && expanded[getRowId(item, rowIndexOffset + localIdx)]"
                  class="erp-dt-expanded-tr"
                >
                  <td :colspan="totalColspan" class="pa-0">
                    <div class="erp-dt-expand-content">
                      <slot name="expanded-row" :item="item" :index="rowIndexOffset + localIdx"></slot>
                    </div>
                  </td>
                </tr>
              </template>

              <tr
                v-if="isVirtualActive && virtualBottomHeight > 0"
                class="virtual-spacer-row"
                aria-hidden="true"
              >
                <td :colspan="totalColspan" :style="{ height: virtualBottomHeight + 'px' }"></td>
              </tr>
            </template>
          </tbody>

          <!-- Sticky Footer Totals Row -->
          <tfoot
            v-if="showFooter && !isLoading && sortedItems.length > 0"
            class="erp-dt-tfoot erp-tfoot"
            :style="tfootCssVars"
          >
            <slot
              name="footer"
              :headers="visibleHeaders"
              :items="sortedItems"
              :pin-styles="tfootPinStyles"
            >
              <tr>
                <td
                  v-if="selectable"
                  class="erp-dt-td erp-dt-col-pin erp-tfoot-pin erp-tfoot-pin--checkbox text-center"
                  :style="tfootPinStyles['__checkbox']"
                >
                  <span class="erp-tfoot-sigma-badge" :title="$t('table_totals_summary')">Σ</span>
                </td>
                <td
                  v-for="h in visibleHeaders"
                  :key="'foot-' + h.key"
                  class="erp-dt-td font-weight-bold"
                  :class="[
                    cellAlignClass(h),
                    { 'erp-dt-col-pin erp-tfoot-pin': isPinned(h.key) || h.fixed, 'erp-dt-td-actions': h.key === 'actions' },
                  ]"
                  :style="tfootPinStyles[h.key]"
                >
                  <slot
                    :name="`footer.${h.key}`"
                    :items="sortedItems"
                    :column="h"
                  >
                    <span v-if="footerTotals && footerTotals[h.key] != null" class="fnm-currency-num">
                      {{ footerTotals[h.key] }}
                    </span>
                  </slot>
                </td>
              </tr>
            </slot>
          </tfoot>
        </table>
      </div>

      <!-- Optional Client Pagination Bar (OFF by default: showPagination === false) -->
      <div
        v-if="showPagination && !isLoading"
        class="erp-dt-pagination mt-2 pa-2 px-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2"
      >
        <div class="d-flex align-center ga-2 text-caption text-medium-emphasis">
          <span>{{ $t('items_per_page') }}:</span>
          <v-select
            v-model="currentPerPage"
            :items="normalizedPerPageOptions"
            item-title="title"
            item-value="value"
            variant="outlined"
            density="compact"
            rounded="lg"
            :color="accentHex"
            hide-details
            style="width: 100px;"
            class="erp-dt-per-page-select"
            @update:model-value="onPerPageChange"
          ></v-select>
          <span class="fnm-currency-num ms-2">
            {{ paginationRangeText }}
          </span>
        </div>

        <div v-if="currentPerPage !== -1 && totalPages > 1" class="d-flex align-center ga-1">
          <v-btn
            size="x-small"
            variant="tonal"
            :color="accentHex"
            rounded="lg"
            icon="mdi-page-first"
            :disabled="currentPage <= 1"
            :title="$t('first_page')"
            @click="currentPage = 1"
          ></v-btn>
          <v-btn
            size="x-small"
            variant="tonal"
            :color="accentHex"
            rounded="lg"
            icon="mdi-chevron-left"
            :disabled="currentPage <= 1"
            :title="$t('ai_previous_page')"
            @click="currentPage--"
          ></v-btn>
          <span class="text-caption font-weight-bold px-2 fnm-currency-num">
            {{ $t('page') }} {{ currentPage }} {{ $t('of') }} {{ totalPages }}
          </span>
          <v-btn
            size="x-small"
            variant="tonal"
            :color="accentHex"
            rounded="lg"
            icon="mdi-chevron-right"
            :disabled="currentPage >= totalPages"
            :title="$t('ai_next_page')"
            @click="currentPage++"
          ></v-btn>
          <v-btn
            size="x-small"
            variant="tonal"
            :color="accentHex"
            rounded="lg"
            icon="mdi-page-last"
            :disabled="currentPage >= totalPages"
            :title="$t('last_page')"
            @click="currentPage = totalPages"
          ></v-btn>
        </div>
      </div>
      </div>
    </Teleport>
  </div>
</template>

<script>
import { markRaw } from 'vue';
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import TableEmptyState from '@/components/common/TableEmptyState.vue';
import { useMain } from '@/stores/Main';

export const DENSITY_ROW_HEIGHTS = {
  comfortable: 52,
  compact: 42,
  dense: 34,
};

const DEFAULT_ACCENT_HEX = '#42A5F5';
const DEFAULT_ACCENT_RGB = { hex: '#42A5F5', r: 66, g: 165, b: 245 };

export function parseHexColor(color) {
  if (!color || typeof color !== 'string') return null;
  const trimmed = color.trim();
  if (!trimmed.startsWith('#')) return null;

  let hex = trimmed.slice(1);
  if (hex.length === 3 || hex.length === 4) {
    hex = hex
      .slice(0, 3)
      .split('')
      .map((c) => c + c)
      .join('');
  } else if (hex.length === 8) {
    hex = hex.slice(0, 6);
  }
  if (!/^[0-9a-fA-F]{6}$/.test(hex)) return null;

  return {
    hex: `#${hex.toUpperCase()}`,
    r: parseInt(hex.slice(0, 2), 16),
    g: parseInt(hex.slice(2, 4), 16),
    b: parseInt(hex.slice(4, 6), 16),
  };
}

export function isLightHexColor(color) {
  const parsed = parseHexColor(color);
  if (!parsed) return false;
  const toLinear = (v) => {
    const c = v / 255;
    return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
  };
  const luminance = 0.2126 * toLinear(parsed.r) + 0.7152 * toLinear(parsed.g) + 0.0722 * toLinear(parsed.b);
  return luminance > 0.42;
}

export function lightenHexForDark(parsed, ratio = 0.45) {
  const base = parsed || DEFAULT_ACCENT_RGB;
  const mix = (ch) => Math.round(ch + (255 - ch) * ratio);
  const toHex = (v) => Math.max(0, Math.min(255, v)).toString(16).padStart(2, '0');
  return `#${toHex(mix(base.r))}${toHex(mix(base.g))}${toHex(mix(base.b))}`.toUpperCase();
}

function parseWidthPx(raw) {
  if (typeof raw === 'number' && Number.isFinite(raw) && raw > 0) return Math.round(raw);
  if (typeof raw === 'string') {
    const n = parseInt(raw, 10);
    if (Number.isFinite(n) && n > 0) return n;
  }
  return null;
}

function isEmptySortValue(v) {
  return v === null || v === undefined || v === '' || v === '—' || v === '-';
}

export default {
  name: 'ErpDataTable',
  components: {
    TableColumnFilter,
    TableColumnManager,
    TableEmptyState,
  },
  props: {
    tableKey: { type: String, required: true },
    items: { type: Array, default: () => [] },
    headers: { type: Array, default: () => [] },
    color: { type: String, default: DEFAULT_ACCENT_HEX },
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    icon: { type: String, default: 'mdi-table' },
    exportFilename: { type: String, default: 'export' },
    loading: { type: [Boolean, String], default: false },
    itemKey: { type: String, default: 'id' },
    showPagination: { type: Boolean, default: false },
    itemsPerPage: { type: Number, default: 25 },
    itemsPerPageOptions: { type: Array, default: () => [10, 25, 50, 100, -1] },
    virtualize: { type: Boolean, default: true },
    virtualThreshold: { type: Number, default: 50 },
    defaultDensity: { type: String, default: 'compact' },
    maxHeight: { type: String, default: 'calc(100vh - 300px)' },
    selectable: { type: Boolean, default: false },
    selected: { type: Array, default: () => [] },
    expandable: { type: Boolean, default: false },
    showToolbar: { type: Boolean, default: true },
    showSearch: { type: Boolean, default: true },
    showExport: { type: Boolean, default: true },
    showColumnManager: { type: Boolean, default: true },
    showExpandView: { type: Boolean, default: true },
    showFooter: { type: Boolean, default: false },
    footerTotals: { type: Object, default: () => ({}) },
    fullscreenInDialog: { type: Boolean, default: false },
    externalFilterCount: { type: Number, default: 0 },
    search: { type: String, default: undefined },
    searchPlaceholder: { type: String, default: '' },
    actionsWidth: { type: [Number, String], default: 136 },
    totalRecordsCount: { type: Number, default: null },
    skeletonRows: { type: Number, default: 8 },
    getColumnValue: { type: Function, default: null },
    getSortValue: { type: Function, default: null },
    getExportValue: { type: Function, default: null },
    getSearchText: { type: Function, default: null },
    searchFields: { type: Array, default: null },
    isRowSelectable: { type: Function, default: null },
    rowClass: { type: Function, default: null },
    emptyIcon: { type: String, default: '' },
    emptyTitle: { type: String, default: '' },
    emptyDescription: { type: String, default: '' },
    canCreate: { type: Boolean, default: false },
    createLabel: { type: String, default: '' },
  },
  emits: [
    'update:selected',
    'update:search',
    'clear-filters',
    'row-click',
    'row-contextmenu',
    'filtered-items-change',
    'expanded-change',
    'create',
  ],
  data() {
    return {
      internalSearch: '',
      colFilters: {},
      colSorts: [],
      pinState: {},
      hiddenColumns: [],
      columnOrder: null,
      colWidths: {},
      tableDensity: ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
        ? this.defaultDensity
        : 'compact',
      expanded: {},
      isExpandedView: false,
      detectedInDialog: false,
      fullscreenTeleportTarget: null,
      isColResizing: false,
      activeResizeCol: null,
      resizeStartX: 0,
      resizeStartWidth: 0,
      _colResizeRaf: null,
      _colResizeCleanup: null,
      dragCol: null,
      dragOverCol: null,
      currentPage: 1,
      currentPerPage: this.itemsPerPage ?? 25,
      // Virtual scrolling state
      tableScrollTop: 0,
      tableContainerHeight: 600,
      virtualBuffer: 8,
      _scrollRaf: null,
      _resizeRaf: null,
      _resizeObserver: null,
      _keydownAttached: false,
      _configHydrated: false,
      _unwatchRoute: null,
      _isActiveInstance: false,
    };
  },
  computed: {
    main() {
      try {
        return useMain();
      } catch (e) {
        return null;
      }
    },
    langCode() {
      return this.main?.lang?.short || this.main?.lang?.code || 'fr';
    },
    parsedAccent() {
      return parseHexColor(this.color) || DEFAULT_ACCENT_RGB;
    },
    accentHex() {
      return this.parsedAccent.hex;
    },
    accentRgbTuple() {
      const p = this.parsedAccent;
      return `${p.r}, ${p.g}, ${p.b}`;
    },
    accentIsLight() {
      return isLightHexColor(this.accentHex);
    },
    accentForeground() {
      return this.accentIsLight ? '#1a1a1a' : '#FFFFFF';
    },
    accentDarkText() {
      return lightenHexForDark(this.parsedAccent, 0.45);
    },
    rootCssVars() {
      const rgb = this.accentRgbTuple;
      return {
        '--erp-accent': this.accentHex,
        '--erp-accent-rgb': rgb,
        '--erp-accent-fg': this.accentForeground,
        '--erp-accent-soft': `rgba(${rgb}, 0.08)`,
        '--erp-accent-hover': `rgba(${rgb}, 0.05)`,
        '--erp-accent-border': `rgba(${rgb}, 0.28)`,
        '--erp-tfoot-accent': this.accentHex,
        '--erp-tfoot-rgb': rgb,
        '--erp-tfoot-dark-text': this.accentDarkText,
      };
    },
    tfootCssVars() {
      return {
        '--erp-tfoot-accent': this.accentHex,
        '--erp-tfoot-rgb': this.accentRgbTuple,
        '--erp-tfoot-dark-text': this.accentDarkText,
      };
    },
    isLoading() {
      return Boolean(this.loading);
    },
    effectiveSearch() {
      return this.search !== undefined ? (this.search || '') : this.internalSearch;
    },
    effectiveFullscreenInDialog() {
      return Boolean(this.fullscreenInDialog || this.detectedInDialog);
    },
    effectiveTotalCount() {
      return this.totalRecordsCount !== null && this.totalRecordsCount !== undefined
        ? Number(this.totalRecordsCount)
        : (this.items || []).length;
    },
    effectiveActionsWidth() {
      const actHeader = (this.headers || []).find((h) => h && h.key === 'actions');
      const headerW = parseWidthPx(actHeader?.width);
      const propW = parseWidthPx(this.actionsWidth);
      if (headerW && propW === 136) return headerW;
      return propW || headerW || 136;
    },
    allNormalizedHeaders() {
      const raw = (this.headers || []).filter(Boolean).map((h) => {
        if (h.key === 'expand') {
          return {
            ...h,
            fixed: true,
            fixedPosition: 'left',
            sortable: false,
            filterable: false,
            visible: h.visible !== false,
          };
        }
        if (h.key === 'actions') {
          const isFixed = h.fixed === undefined ? true : Boolean(h.fixed);
          return {
            ...h,
            fixed: isFixed,
            fixedPosition: h.fixedPosition || (isFixed ? 'right' : null),
            sortable: h.sortable === undefined ? false : Boolean(h.sortable),
            filterable: h.filterable === undefined ? false : Boolean(h.filterable),
            visible: h.visible !== false,
          };
        }
        const isFixed = Boolean(h.fixed);
        return {
          ...h,
          fixed: isFixed,
          fixedPosition: h.fixedPosition || (isFixed ? 'left' : null),
          sortable: h.sortable !== false,
          filterable: h.filterable !== false,
          visible: h.visible !== false,
        };
      });

      const hasExpand = raw.some((h) => h.key === 'expand');
      const result = [];
      if (this.expandable && !hasExpand) {
        result.push({
          title: '',
          key: 'expand',
          sortable: false,
          filterable: false,
          width: 40,
          fixed: true,
          fixedPosition: 'left',
          visible: true,
        });
      }
      result.push(...raw);
      return result;
    },
    toggleableHeaders() {
      return this.allNormalizedHeaders.filter((h) => !h.fixed);
    },
    toggleableKeysSignature() {
      return this.toggleableHeaders.map((h) => h.key).join('|');
    },
    defaultHiddenColumns() {
      const toggleable = this.toggleableHeaders;
      const hidden = toggleable.filter((h) => h.visible === false).map((h) => h.key);
      return hidden.length >= toggleable.length ? [] : hidden;
    },
    storageConfigKey() {
      return `blueprintfish_erp_table_${this.tableKey || 'default'}`;
    },
    visibleHeaders() {
      const all = this.allNormalizedHeaders;
      const hiddenSet = new Set(this.hiddenColumns || []);
      const pinState = this.pinState || {};

      const expandFixed = all.filter((h) => h.fixed && h.key === 'expand');
      const actionsFixed = all.filter((h) => h.fixed && h.key === 'actions');
      const otherFixedLeft = all.filter(
        (h) => h.fixed && h.key !== 'expand' && h.key !== 'actions' && h.fixedPosition !== 'right'
      );
      const otherFixedRight = all.filter(
        (h) => h.fixed && h.key !== 'expand' && h.key !== 'actions' && h.fixedPosition === 'right'
      );

      const map = Object.fromEntries(all.map((h) => [h.key, h]));
      const order = Array.isArray(this.columnOrder)
        ? this.columnOrder
        : this.toggleableHeaders.map((h) => h.key);

      const ordered = order
        .filter((k) => map[k] && !map[k].fixed && !hiddenSet.has(k))
        .map((k) => map[k]);

      return [
        ...expandFixed,
        ...otherFixedLeft,
        ...ordered.filter((h) => pinState[h.key] === 'left'),
        ...ordered.filter((h) => !pinState[h.key]),
        ...ordered.filter((h) => pinState[h.key] === 'right'),
        ...otherFixedRight,
        ...actionsFixed,
      ];
    },
    configColumns() {
      const map = Object.fromEntries(this.allNormalizedHeaders.map((h) => [h.key, h]));
      const order = Array.isArray(this.columnOrder)
        ? this.columnOrder
        : this.toggleableHeaders.map((h) => h.key);
      return order.map((k) => map[k]).filter((h) => h && !h.fixed);
    },
    totalColspan() {
      return this.visibleHeaders.length + (this.selectable ? 1 : 0);
    },
    columnFilterMeta() {
      const items = this.items || [];
      const meta = {};
      for (const h of this.allNormalizedHeaders) {
        if (h.filterable === false || h.key === 'actions' || h.key === 'expand') continue;
        const counts = {};
        const valuesSet = new Set();
        for (let i = 0; i < items.length; i++) {
          const tokens = this.resolveFilterTokens(items[i], h.key);
          for (let t = 0; t < tokens.length; t++) {
            const tok = tokens[t];
            valuesSet.add(tok);
            counts[tok] = (counts[tok] || 0) + 1;
          }
        }
        const options = [...valuesSet].sort((a, b) =>
          a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' })
        );
        meta[h.key] = { options, counts };
      }
      return meta;
    },
    colFilteredItems() {
      const items = this.items || [];
      const q = (this.effectiveSearch || '').trim().toLowerCase();
      const activeFilters = Object.entries(this.colFilters || {})
        .filter(([, vals]) => Array.isArray(vals) && vals.length > 0)
        .map(([key, vals]) => [key, new Set(vals.map(String))]);

      if (!q && activeFilters.length === 0) {
        return items;
      }

      return items.filter((item) => {
        if (q) {
          const hay = this.buildItemSearchString(item);
          if (!hay.includes(q)) return false;
        }
        for (let i = 0; i < activeFilters.length; i++) {
          const [key, allowedSet] = activeFilters[i];
          const tokens = this.resolveFilterTokens(item, key);
          let matched = false;
          for (let t = 0; t < tokens.length; t++) {
            if (allowedSet.has(tokens[t])) {
              matched = true;
              break;
            }
          }
          if (!matched) return false;
        }
        return true;
      });
    },
    sortedItems() {
      const list = this.colFilteredItems;
      const sorts = this.colSorts || [];
      if (!sorts.length) return list;

      return [...list].sort((a, b) => {
        for (let i = 0; i < sorts.length; i++) {
          const { key, dir } = sorts[i];
          const va = this.resolveComparableSortValue(a, key);
          const vb = this.resolveComparableSortValue(b, key);
          const emptyA = isEmptySortValue(va);
          const emptyB = isEmptySortValue(vb);
          if (emptyA && emptyB) continue;
          if (emptyA) return 1;
          if (emptyB) return -1;
          const cmp = this.compareValues(va, vb);
          if (cmp !== 0) {
            return dir === 'asc' ? cmp : -cmp;
          }
        }
        return 0;
      });
    },
    // Expanded rows tracking
    expandedIds() {
      if (!this.expanded) return [];
      return Object.keys(this.expanded).filter((k) => Boolean(this.expanded[k]));
    },
    expandedCount() {
      return this.expandedIds.length;
    },
    isAllExpanded() {
      const items = this.sortedItems;
      if (!items.length) return false;
      return items.every((item, idx) => Boolean(this.expanded[this.getRowId(item, idx)]));
    },
    // Virtual Windowing (active only when unpaginated, virtualize=true, above virtualThreshold, and no expanded rows)
    virtualRowHeight() {
      return DENSITY_ROW_HEIGHTS[this.tableDensity] || DENSITY_ROW_HEIGHTS.compact;
    },
    isVirtualActive() {
      return Boolean(
        !this.showPagination &&
        this.virtualize &&
        this.sortedItems.length > this.virtualThreshold &&
        this.expandedIds.length === 0
      );
    },
    virtualStartIndex() {
      if (!this.isVirtualActive) return 0;
      const idx = Math.floor(this.tableScrollTop / this.virtualRowHeight) - this.virtualBuffer;
      return Math.max(0, idx);
    },
    virtualEndIndex() {
      const total = this.sortedItems.length;
      if (!this.isVirtualActive) return total;
      const inView = Math.ceil(this.tableContainerHeight / this.virtualRowHeight);
      const idx = Math.floor(this.tableScrollTop / this.virtualRowHeight) + inView + this.virtualBuffer;
      return Math.min(total, idx);
    },
    virtualTopHeight() {
      if (!this.isVirtualActive) return 0;
      return this.virtualStartIndex * this.virtualRowHeight;
    },
    virtualBottomHeight() {
      if (!this.isVirtualActive) return 0;
      return Math.max(0, (this.sortedItems.length - this.virtualEndIndex) * this.virtualRowHeight);
    },
    // Pagination (only active when showPagination === true)
    totalPages() {
      if (this.currentPerPage === -1) return 1;
      const total = this.sortedItems.length;
      return Math.max(1, Math.ceil(total / Math.max(1, this.currentPerPage)));
    },
    paginatedItems() {
      if (!this.showPagination || this.currentPerPage === -1) {
        return this.sortedItems;
      }
      const size = Math.max(1, this.currentPerPage);
      const start = (this.currentPage - 1) * size;
      return this.sortedItems.slice(start, start + size);
    },
    renderedItems() {
      if (this.showPagination) {
        return this.paginatedItems;
      }
      if (!this.isVirtualActive) {
        return this.sortedItems;
      }
      return this.sortedItems.slice(this.virtualStartIndex, this.virtualEndIndex);
    },
    rowIndexOffset() {
      if (this.showPagination && this.currentPerPage !== -1) {
        return (this.currentPage - 1) * Math.max(1, this.currentPerPage);
      }
      if (this.isVirtualActive) {
        return this.virtualStartIndex;
      }
      return 0;
    },
    normalizedPerPageOptions() {
      return (this.itemsPerPageOptions || [10, 25, 50, 100, -1]).map((opt) => ({
        value: opt,
        title: opt === -1 ? this.$t('all') : String(opt),
      }));
    },
    paginationRangeText() {
      const total = this.sortedItems.length;
      if (total === 0) {
        return this.$t('bulk_pagination_showing', { from: 0, to: 0, total: 0 });
      }
      if (this.currentPerPage === -1) {
        return this.$t('bulk_pagination_showing', { from: 1, to: total, total });
      }
      const size = Math.max(1, this.currentPerPage);
      const from = (this.currentPage - 1) * size + 1;
      const to = Math.min(this.currentPage * size, total);
      return this.$t('bulk_pagination_showing', { from, to, total });
    },
    activeColFilterChips() {
      const filters = this.colFilters || {};
      const chips = [];
      for (const [key, vals] of Object.entries(filters)) {
        if (!Array.isArray(vals) || vals.length === 0) continue;
        const preview = vals.slice(0, 2).join(', ');
        const extra = vals.length > 2 ? ` (+${vals.length - 2})` : '';
        const title = this.getHeaderTitle(key);
        chips.push({
          key,
          title,
          values: vals,
          label: `${title}: ${preview}${extra}`,
        });
      }
      return chips;
    },
    activeInternalFilterCount() {
      let count = 0;
      if ((this.effectiveSearch || '').trim()) count++;
      if (this.colFilters) {
        Object.values(this.colFilters).forEach((arr) => {
          if (Array.isArray(arr) && arr.length > 0) count += arr.length;
        });
      }
      return count;
    },
    totalActiveFilterCount() {
      return this.activeInternalFilterCount + Number(this.externalFilterCount || 0);
    },
    // Selection
    selectedSet() {
      return new Set(this.selected || []);
    },
    selectableFilteredIds() {
      const ids = [];
      for (let i = 0; i < this.sortedItems.length; i++) {
        const item = this.sortedItems[i];
        if (this.canSelectRow(item)) {
          ids.push(this.getRowId(item, i));
        }
      }
      return ids;
    },
    allSelectableSelected() {
      const ids = this.selectableFilteredIds;
      if (!ids.length) return false;
      return ids.every((id) => this.selectedSet.has(id));
    },
    someSelectableSelected() {
      const ids = this.selectableFilteredIds;
      return ids.some((id) => this.selectedSet.has(id));
    },
    selectedItems() {
      const set = this.selectedSet;
      return (this.items || []).filter((item, idx) => set.has(this.getRowId(item, idx)));
    },
    // Pinning Offsets & Boundary Shadows
    pinStylesBundle() {
      const headers = this.visibleHeaders;
      const pinState = this.pinState || {};
      const colWidths = this.colWidths || {};
      const actionsW = this.effectiveActionsWidth;
      const hasCheckbox = Boolean(this.selectable);

      // Determine left-pinned and right-pinned visual sequences
      const leftPinnedKeys = [];
      if (hasCheckbox) leftPinnedKeys.push('__checkbox');
      for (const h of headers) {
        if ((h.fixed && h.fixedPosition !== 'right') || (!h.fixed && pinState[h.key] === 'left')) {
          leftPinnedKeys.push(h.key);
        }
      }

      const rightPinnedKeys = [];
      for (const h of headers) {
        if ((!h.fixed && pinState[h.key] === 'right') || (h.fixed && h.fixedPosition === 'right')) {
          rightPinnedKeys.push(h.key);
        }
      }

      const lastLeftKey = leftPinnedKeys.length > 0 ? leftPinnedKeys[leftPinnedKeys.length - 1] : null;
      const firstRightKey = rightPinnedKeys.length > 0 ? rightPinnedKeys[0] : null;

      const cellBg = 'var(--table-pin-bg, #ffffff)';
      const thBg = 'var(--table-pin-th-bg, #f8fafc)';
      const leftShadow = 'var(--table-pin-shadow-left, 3px 0 6px -2px rgba(0, 0, 0, 0.12))';
      const rightShadow = 'var(--table-pin-shadow-right, -3px 0 8px -2px rgba(0, 0, 0, 0.12))';

      const th = {};
      const cell = {};
      const tfoot = {};

      let leftOffset = 0;

      if (hasCheckbox) {
        const cbShadow = lastLeftKey === '__checkbox' ? leftShadow : 'none';
        th.__checkbox = {
          position: 'sticky',
          top: '0px',
          left: '0px',
          zIndex: 8,
          background: thBg,
          width: '50px',
          minWidth: '50px',
          maxWidth: '50px',
          boxShadow: cbShadow,
        };
        cell.__checkbox = {
          position: 'sticky',
          left: '0px',
          zIndex: 4,
          backgroundColor: cellBg,
          width: '50px',
          minWidth: '50px',
          maxWidth: '50px',
          ...(cbShadow !== 'none' ? { boxShadow: cbShadow } : {}),
        };
        tfoot.__checkbox = {
          position: 'sticky',
          bottom: '0px',
          left: '0px',
          zIndex: 8,
          width: '50px',
          minWidth: '50px',
          maxWidth: '50px',
          ...(cbShadow !== 'none' ? { boxShadow: cbShadow } : {}),
        };
        leftOffset += 50;
      }

      // Left-pinned & non-pinned columns in visual order
      for (let i = 0; i < headers.length; i++) {
        const h = headers[i];
        const key = h.key;

        const isLeftFixed = h.fixed && h.fixedPosition !== 'right';
        const isRightFixed = h.fixed && h.fixedPosition === 'right';
        const side = !h.fixed ? pinState[key] : null;

        if (isRightFixed || side === 'right') continue;

        if (key === 'expand') {
          const expShadow = lastLeftKey === 'expand' ? leftShadow : 'none';
          th.expand = {
            position: 'sticky',
            top: '0px',
            left: `${leftOffset}px`,
            zIndex: 7,
            backgroundColor: thBg,
            width: '40px',
            minWidth: '40px',
            maxWidth: '40px',
            boxShadow: expShadow,
          };
          cell.expand = {
            position: 'sticky',
            left: `${leftOffset}px`,
            zIndex: 3,
            backgroundColor: cellBg,
            width: '40px',
            minWidth: '40px',
            maxWidth: '40px',
            boxShadow: expShadow,
          };
          tfoot.expand = {
            position: 'sticky',
            bottom: '0px',
            left: `${leftOffset}px`,
            zIndex: 7,
            width: '40px',
            minWidth: '40px',
            maxWidth: '40px',
            boxShadow: expShadow,
          };
          leftOffset += 40;
          continue;
        }

        const explicitW = colWidths[key] || parseWidthPx(h.width);
        const minW = explicitW || parseWidthPx(h.minWidth) || this.getDefaultColWidth(key);

        if (isLeftFixed || side === 'left') {
          const w = explicitW || this.getDefaultColWidth(key);
          const shadow = key === lastLeftKey ? leftShadow : 'none';
          const zHead = isLeftFixed ? 7 : 6;
          const zCell = isLeftFixed ? 3 : 2;
          th[key] = {
            position: 'sticky',
            top: '0px',
            left: `${leftOffset}px`,
            zIndex: zHead,
            background: thBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          cell[key] = {
            position: 'sticky',
            left: `${leftOffset}px`,
            zIndex: zCell,
            backgroundColor: cellBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          tfoot[key] = {
            position: 'sticky',
            bottom: '0px',
            left: `${leftOffset}px`,
            zIndex: 7,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          leftOffset += w;
        } else {
          const styleObj = explicitW
            ? { width: `${explicitW}px`, minWidth: `${explicitW}px`, maxWidth: `${explicitW}px` }
            : { width: `${minW}px`, minWidth: `${minW}px` };
          th[key] = {
            position: 'sticky',
            top: '0px',
            zIndex: 4,
            background: thBg,
            ...styleObj,
          };
          cell[key] = { ...styleObj };
          tfoot[key] = {
            position: 'sticky',
            bottom: '0px',
            zIndex: 5,
            ...styleObj,
          };
        }
      }

      // Right-pinned columns computed right-to-left (rightmost column has right: 0px)
      let rightOffset = 0;
      for (let i = headers.length - 1; i >= 0; i--) {
        const h = headers[i];
        const key = h.key;
        const isRightFixed = h.fixed && h.fixedPosition === 'right';
        const isRightPinned = !h.fixed && pinState[key] === 'right';
        if (!isRightFixed && !isRightPinned) continue;

        const w = key === 'actions'
          ? actionsW
          : (colWidths[key] || parseWidthPx(h.width) || this.getDefaultColWidth(key));
        const shadow = key === firstRightKey ? rightShadow : 'none';
        const zHead = isRightFixed ? 7 : 6;
        const zCell = isRightFixed ? 3 : 2;

        th[key] = {
          position: 'sticky',
          top: '0px',
          right: `${rightOffset}px`,
          zIndex: zHead,
          background: thBg,
          width: `${w}px`,
          minWidth: `${w}px`,
          maxWidth: `${w}px`,
          boxShadow: shadow,
        };
        cell[key] = {
          position: 'sticky',
          right: `${rightOffset}px`,
          zIndex: zCell,
          backgroundColor: cellBg,
          width: `${w}px`,
          minWidth: `${w}px`,
          maxWidth: `${w}px`,
          boxShadow: shadow,
        };
        tfoot[key] = {
          position: 'sticky',
          bottom: '0px',
          right: `${rightOffset}px`,
          zIndex: 7,
          width: `${w}px`,
          minWidth: `${w}px`,
          maxWidth: `${w}px`,
          boxShadow: shadow,
        };
        rightOffset += w;
      }

      return { th, cell, tfoot };
    },
    thPinStyles() {
      return this.pinStylesBundle.th;
    },
    cellPinStyles() {
      return this.pinStylesBundle.cell;
    },
    tfootPinStyles() {
      return this.pinStylesBundle.tfoot;
    },
    tableMinWidthStyle() {
      let total = this.selectable ? 50 : 0;
      for (const h of this.visibleHeaders) {
        total += this.getColWidth(h.key);
      }
      return total > 0 ? { minWidth: `${total}px` } : undefined;
    },
  },
  watch: {
    tableKey() {
      this._configHydrated = false;
      this.loadTableConfig();
    },
    toggleableKeysSignature() {
      if (!this._configHydrated && this.toggleableHeaders.length > 0) {
        this.loadTableConfig();
      } else {
        this.reconcileColumnOrder();
      }
    },
    itemsPerPage(val) {
      this.currentPerPage = val ?? 25;
      this.currentPage = 1;
    },
    items() {
      this.pruneSelectedIds();
    },
    effectiveSearch() {
      this.currentPage = 1;
      this.resetTableScroll();
    },
    colFilters: {
      deep: true,
      handler() {
        this.currentPage = 1;
        this.resetTableScroll();
      },
    },
    colSorts: {
      deep: true,
      handler() {
        this.resetTableScroll();
      },
    },
    sortedItems: {
      immediate: true,
      handler(list) {
        if (this.currentPage > this.totalPages) {
          this.currentPage = this.totalPages;
        }
        this.$emit('filtered-items-change', list);
      },
    },
  },
  mounted() {
    this._isActiveInstance = true;
    this.detectDialogContext();
    this.loadTableConfig();
    this.attachGlobalKeydown();
    this.setupRouteWatcher();
    this.$nextTick(() => {
      this.setupVirtualResizeObserver();
    });
  },
  activated() {
    this._isActiveInstance = true;
    this.detectDialogContext();
    this.attachGlobalKeydown();
    if (!this._unwatchRoute) {
      this.setupRouteWatcher();
    }
    this.$nextTick(() => {
      this.setupVirtualResizeObserver();
    });
  },
  deactivated() {
    this._isActiveInstance = false;
    this.detachGlobalKeydown();
    this.teardownVirtualResizeObserver();
    this.cleanupResizeListeners();
    this.exitExpandedView();
  },
  beforeUnmount() {
    this._isActiveInstance = false;
    this.teardownRouteWatcher();
    this.detachGlobalKeydown();
    this.teardownVirtualResizeObserver();
    this.cleanupResizeListeners();
    this.exitExpandedView();
  },
  methods: {
    detectDialogContext() {
      this.detectedInDialog = Boolean(this.$el?.closest?.('.v-overlay__content'));
    },
    setupRouteWatcher() {
      this.teardownRouteWatcher();
      if (this.$route && typeof this.$watch === 'function') {
        this._unwatchRoute = this.$watch(
          () => this.$route?.fullPath,
          (nextPath, prevPath) => {
            if (nextPath !== prevPath && this.isExpandedView) {
              this.exitExpandedView();
            }
          }
        );
      }
    },
    teardownRouteWatcher() {
      if (typeof this._unwatchRoute === 'function') {
        this._unwatchRoute();
        this._unwatchRoute = null;
      }
    },
    attachGlobalKeydown() {
      if (this._keydownAttached || typeof window === 'undefined') return;
      window.addEventListener('keydown', this.handleTableGlobalKeydown, true);
      this._keydownAttached = true;
    },
    detachGlobalKeydown() {
      if (!this._keydownAttached || typeof window === 'undefined') return;
      window.removeEventListener('keydown', this.handleTableGlobalKeydown, true);
      this._keydownAttached = false;
    },
    // Virtual scrolling helpers
    cancelVirtualTableRafs() {
      if (this._scrollRaf !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(this._scrollRaf);
      }
      this._scrollRaf = null;
      if (this._resizeRaf !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(this._resizeRaf);
      }
      this._resizeRaf = null;
    },
    setupVirtualResizeObserver() {
      this.teardownVirtualResizeObserver();
      const wrap = this.$refs.tableWrap;
      if (!wrap) return;
      if (wrap.clientHeight > 0) {
        this.tableContainerHeight = wrap.clientHeight;
      }
      if (typeof window !== 'undefined' && typeof window.ResizeObserver === 'function') {
        this._resizeObserver = new window.ResizeObserver((entries) => {
          let nextHeight = null;
          for (const entry of entries) {
            if (entry.target === this.$refs.tableWrap) {
              const candidate = Math.round(entry.contentRect.height);
              if (candidate > 0 && Math.abs(candidate - this.tableContainerHeight) >= 2) {
                nextHeight = candidate;
              }
            }
          }
          if (nextHeight !== null) {
            if (this._resizeRaf !== null && typeof cancelAnimationFrame === 'function') {
              cancelAnimationFrame(this._resizeRaf);
            }
            if (typeof requestAnimationFrame === 'function') {
              let ranSync = false;
              const rafId = requestAnimationFrame(() => {
                ranSync = true;
                this._resizeRaf = null;
                if (this.$refs.tableWrap && this.$refs.tableWrap.isConnected) {
                  this.tableContainerHeight = nextHeight;
                }
              });
              this._resizeRaf = ranSync ? null : rafId;
            } else {
              this.tableContainerHeight = nextHeight;
            }
          }
        });
        this._resizeObserver.observe(wrap);
      }
    },
    teardownVirtualResizeObserver() {
      this.cancelVirtualTableRafs();
      if (this._resizeObserver) {
        this._resizeObserver.disconnect();
        this._resizeObserver = null;
      }
    },
    onTableScroll(e) {
      const target = e && e.target;
      if (!target) return;
      const st = target.scrollTop || 0;
      if (typeof requestAnimationFrame !== 'function') {
        this.tableScrollTop = st;
        return;
      }
      if (this._scrollRaf !== null) {
        cancelAnimationFrame(this._scrollRaf);
      }
      let ranSync = false;
      const rafId = requestAnimationFrame(() => {
        ranSync = true;
        this._scrollRaf = null;
        this.tableScrollTop = st;
      });
      this._scrollRaf = ranSync ? null : rafId;
    },
    resetTableScroll() {
      this.tableScrollTop = 0;
      if (this.$refs.tableWrap) {
        this.$refs.tableWrap.scrollTop = 0;
      }
    },
    // Value & row helpers
    getRowId(item, fallbackIdx = 0) {
      if (item && item[this.itemKey] !== undefined && item[this.itemKey] !== null) {
        return item[this.itemKey];
      }
      return fallbackIdx;
    },
    canSelectRow(item) {
      if (typeof this.isRowSelectable === 'function') {
        return Boolean(this.isRowSelectable(item));
      }
      return true;
    },
    getDefaultColWidth(key) {
      if (key === '__checkbox') return 50;
      if (key === 'expand') return 40;
      if (key === 'actions') return this.effectiveActionsWidth;
      const h = this.allNormalizedHeaders.find((x) => x.key === key);
      const parsed = parseWidthPx(h?.width) || parseWidthPx(h?.minWidth);
      if (parsed) return parsed;
      if (key === 'name' || key === 'description' || key === 'designation' || key === 'label') return 200;
      return 145;
    },
    getColWidth(key) {
      if (key === '__checkbox') return 50;
      if (key === 'expand') return 40;
      if (key === 'actions') return this.effectiveActionsWidth;
      return (this.colWidths && this.colWidths[key]) || this.getDefaultColWidth(key);
    },
    getHeaderTitle(key) {
      const h = this.allNormalizedHeaders.find((x) => x.key === key);
      return h ? (h.title || key) : key;
    },
    cellAlignClass(h) {
      if (h?.align === 'end' || h?.align === 'right') return 'text-end';
      if (h?.align === 'start' || h?.align === 'left') return 'text-start';
      return 'text-center';
    },
    thInnerAlignClass(h) {
      if (h?.align === 'end' || h?.align === 'right') return 'justify-end';
      if (h?.align === 'start' || h?.align === 'left') return 'justify-start';
      return 'justify-center';
    },
    skeletonAlignClass(h) {
      if (h?.align === 'end' || h?.align === 'right') return 'ml-auto';
      if (h?.align === 'start' || h?.align === 'left') return '';
      return 'mx-auto';
    },
    resolveSkeletonType(h) {
      if (h?.skeletonType) return h.skeletonType;
      const k = String(h?.key || '');
      if (k === 'expand') return 'avatar';
      if (k === 'actions') return 'actions';
      if (k === 'is_active' || k === 'enabled' || k === 'active') return 'switch';
      if (
        ['warehouses', 'variables', 'allowed_stock_regimes', 'components', 'tags'].includes(k)
      ) {
        return 'chips';
      }
      if (
        ['reference', 'category', 'type', 'code', 'status', 'stock_status', 'condition'].includes(k) ||
        k.includes('status') ||
        k.includes('category')
      ) {
        return 'chip';
      }
      return 'text';
    },
    skeletonTextWidth(rowIdx, key) {
      const mod = (rowIdx + String(key || '').length) % 3;
      if (mod === 0) return '60%';
      if (mod === 1) return '78%';
      return '88%';
    },
    extractObjectLabel(obj) {
      if (!obj || typeof obj !== 'object') return '';
      const candidate =
        obj[`name_${this.langCode}`] ??
        obj.name_fr ??
        obj.name_en ??
        obj.name ??
        obj.title ??
        obj.label ??
        obj.reference ??
        obj.code;
      if (candidate === null || candidate === undefined) return '';
      return String(candidate).trim();
    },
    normalizeArrayTokens(arr) {
      const tokens = [];
      const seen = new Set();
      for (let i = 0; i < arr.length; i++) {
        const el = arr[i];
        if (el === null || el === undefined) continue;
        let s;
        if (typeof el === 'boolean') {
          s = String(el);
        } else if (typeof el === 'number') {
          s = Number.isFinite(el) ? String(el) : '';
        } else if (typeof el === 'object') {
          s = this.extractObjectLabel(el);
        } else {
          s = String(el).trim();
        }
        if (s !== '' && s !== '-' && s !== '—' && !seen.has(s)) {
          seen.add(s);
          tokens.push(s);
        }
      }
      return tokens;
    },
    /**
     * Resolves an item's filter tokens for a column.
     * - NEVER skips falsy boolean/number values (`false`, `0`, `'No'`).
     * - Supports multi-tag array returns (`['A', 'B']`) so every tag becomes its own filter option.
     */
    resolveFilterTokens(item, key) {
      if (typeof this.getColumnValue === 'function') {
        const v = this.getColumnValue(item, key);
        if (v !== undefined) {
          if (v === null || v === '') return [];
          if (typeof v === 'boolean') return [String(v)];
          if (typeof v === 'number') return Number.isFinite(v) ? [String(v)] : [];
          if (Array.isArray(v)) return this.normalizeArrayTokens(v);
          if (typeof v === 'object') {
            const label = this.extractObjectLabel(v);
            return label !== '' && label !== '-' && label !== '—' ? [label] : [];
          }
          const s = String(v).trim();
          return s !== '' && s !== '-' && s !== '—' ? [s] : [];
        }
      }
      const raw = item ? item[key] : undefined;
      if (raw === null || raw === undefined || raw === '') return [];
      if (typeof raw === 'boolean') return [String(raw)];
      if (typeof raw === 'number') return Number.isFinite(raw) ? [String(raw)] : [];
      if (Array.isArray(raw)) return this.normalizeArrayTokens(raw);
      if (typeof raw === 'object') {
        const label = this.extractObjectLabel(raw);
        return label !== '' && label !== '-' && label !== '—' ? [label] : [];
      }
      const s = String(raw).trim();
      return s !== '' && s !== '-' && s !== '—' ? [s] : [];
    },
    resolveDisplayValue(item, key) {
      if (typeof this.getColumnValue === 'function') {
        const v = this.getColumnValue(item, key);
        if (v !== undefined) {
          if (v === null || v === '') return '—';
          if (typeof v === 'boolean') return String(v);
          if (typeof v === 'number') return Number.isFinite(v) ? String(v) : '—';
          if (Array.isArray(v)) {
            const joined = this.normalizeArrayTokens(v).join(', ');
            return joined || '—';
          }
          if (typeof v === 'object') {
            return this.extractObjectLabel(v) || '—';
          }
          return String(v);
        }
      }
      const raw = item ? item[key] : null;
      if (raw === null || raw === undefined || raw === '') return '—';
      if (typeof raw === 'boolean') return String(raw);
      if (typeof raw === 'number') return Number.isFinite(raw) ? String(raw) : '—';
      if (Array.isArray(raw)) {
        const joined = this.normalizeArrayTokens(raw).join(', ');
        return joined || '—';
      }
      if (typeof raw === 'object') {
        return this.extractObjectLabel(raw) || '—';
      }
      return String(raw);
    },
    resolveComparableSortValue(item, key) {
      if (typeof this.getSortValue === 'function') {
        const custom = this.getSortValue(item, key);
        if (custom !== undefined) return custom;
      }
      const raw = item ? item[key] : null;
      if (typeof raw === 'number') return Number.isFinite(raw) ? raw : null;
      if (typeof raw === 'boolean') return raw;
      if (raw instanceof Date) return raw.getTime();
      if (raw !== null && raw !== undefined && typeof raw !== 'object') {
        const str = String(raw).trim();
        if (str !== '' && /^-?\d+(\.\d+)?$/.test(str)) {
          return Number(str);
        }
        return str;
      }
      return this.resolveDisplayValue(item, key);
    },
    compareValues(va, vb) {
      if (typeof va === 'number' && typeof vb === 'number') {
        return va === vb ? 0 : (va < vb ? -1 : 1);
      }
      if (typeof va === 'boolean' && typeof vb === 'boolean') {
        return va === vb ? 0 : (va ? 1 : -1);
      }
      return String(va).localeCompare(String(vb), undefined, { numeric: true, sensitivity: 'base' });
    },
    buildItemSearchString(item) {
      if (!item) return '';
      if (typeof this.getSearchText === 'function') {
        return String(this.getSearchText(item) || '').toLowerCase();
      }
      const chunks = [];
      if (Array.isArray(this.searchFields) && this.searchFields.length > 0) {
        for (const f of this.searchFields) {
          const val = f.split('.').reduce((acc, part) => (acc ? acc[part] : undefined), item);
          if (val !== null && val !== undefined) {
            if (Array.isArray(val)) {
              chunks.push(this.normalizeArrayTokens(val).join(' '));
            } else if (typeof val === 'object') {
              chunks.push(this.extractObjectLabel(val));
            } else {
              chunks.push(String(val));
            }
          }
        }
      }
      for (const h of this.allNormalizedHeaders) {
        if (h.key === 'actions' || h.key === 'expand') continue;
        chunks.push(this.resolveDisplayValue(item, h.key));
      }
      return chunks.join(' ').toLowerCase();
    },
    // Filter actions
    getFilterOptions(key) {
      return this.columnFilterMeta[key]?.options || [];
    },
    getFilterCounts(key) {
      return this.columnFilterMeta[key]?.counts || {};
    },
    onSearchInput(val) {
      const next = val || '';
      this.internalSearch = next;
      this.$emit('update:search', next);
    },
    onColFilterUpdate(key, values) {
      const next = { ...(this.colFilters || {}) };
      if (Array.isArray(values) && values.length > 0) {
        next[key] = [...values];
      } else {
        delete next[key];
      }
      this.colFilters = next;
    },
    onColFilterChange() {
      this.currentPage = 1;
      this.resetTableScroll();
    },
    removeColFilter(key) {
      if (!this.colFilters || !(key in this.colFilters)) return;
      const next = { ...this.colFilters };
      delete next[key];
      this.colFilters = next;
      this.currentPage = 1;
      this.resetTableScroll();
    },
    clearColFilters() {
      this.colFilters = {};
      this.currentPage = 1;
      this.resetTableScroll();
    },
    clearAllFilters() {
      this.internalSearch = '';
      this.$emit('update:search', '');
      this.colFilters = {};
      this.currentPage = 1;
      this.resetTableScroll();
      this.$emit('clear-filters');
    },
    // Selection
    toggleItemSelect(id) {
      const next = [...(this.selected || [])];
      const idx = next.indexOf(id);
      if (idx > -1) {
        next.splice(idx, 1);
      } else {
        next.push(id);
      }
      this.$emit('update:selected', next);
    },
    toggleSelectAll(val) {
      if (val) {
        this.$emit('update:selected', [...this.selectableFilteredIds]);
      } else {
        this.$emit('update:selected', []);
      }
    },
    clearSelection() {
      this.$emit('update:selected', []);
    },
    pruneSelectedIds() {
      if (!this.selectable || !Array.isArray(this.selected) || !this.selected.length) return;
      const validIds = new Set((this.items || []).map((item, idx) => this.getRowId(item, idx)));
      const next = this.selected.filter((id) => validIds.has(id));
      if (next.length !== this.selected.length) {
        this.$emit('update:selected', next);
      }
    },
    // Pagination
    onPerPageChange() {
      this.currentPage = 1;
    },
    // Expanding Rows
    toggleExpand(id, item) {
      const nextVal = !this.expanded[id];
      const next = { ...this.expanded };
      if (nextVal) {
        next[id] = true;
      } else {
        delete next[id];
      }
      this.expanded = next;
      this.$emit('expanded-change', { id, item, expanded: nextVal, map: this.expanded });
    },
    toggleExpandAll() {
      if (this.isAllExpanded) {
        this.expanded = {};
      } else {
        const next = {};
        this.sortedItems.forEach((item, idx) => {
          next[this.getRowId(item, idx)] = true;
        });
        this.expanded = next;
      }
      this.$emit('expanded-change', { map: this.expanded });
    },
    // Sorting (Single + Multi-Column Priority Sort)
    toggleSort(key, event) {
      const isMulti = Boolean(event && (event.shiftKey || event.ctrlKey || event.metaKey));
      if (isMulti) {
        this.toggleMultiSort(key);
        return;
      }
      const current = this.colSorts || [];
      if (current.length === 1 && current[0].key === key) {
        if (current[0].dir === 'asc') {
          this.colSorts = [{ key, dir: 'desc' }];
        } else {
          this.colSorts = [];
        }
      } else {
        this.colSorts = [{ key, dir: 'asc' }];
      }
      this.saveTableConfig();
    },
    toggleMultiSort(key) {
      const next = [...(this.colSorts || [])];
      const i = next.findIndex((s) => s.key === key);
      if (i === -1) {
        next.push({ key, dir: 'asc' });
      } else if (next[i].dir === 'asc') {
        next[i] = { ...next[i], dir: 'desc' };
      } else {
        next.splice(i, 1);
      }
      this.colSorts = next;
      this.saveTableConfig();
    },
    toggleSortDirection(key) {
      const next = [...(this.colSorts || [])];
      const i = next.findIndex((s) => s.key === key);
      if (i === -1) return;
      next[i] = { ...next[i], dir: next[i].dir === 'asc' ? 'desc' : 'asc' };
      this.colSorts = next;
      this.saveTableConfig();
    },
    sortDir(key) {
      const s = (this.colSorts || []).find((x) => x.key === key);
      return s ? s.dir : null;
    },
    sortIdx(key) {
      const idx = (this.colSorts || []).findIndex((x) => x.key === key);
      return idx >= 0 ? idx + 1 : null;
    },
    removeColSort(key) {
      this.colSorts = (this.colSorts || []).filter((s) => s.key !== key);
      this.saveTableConfig();
    },
    clearColSorts() {
      this.colSorts = [];
      this.saveTableConfig();
    },
    // Pinning
    isPinned(key) {
      return Boolean(this.pinState && this.pinState[key]);
    },
    pinSide(key) {
      return (this.pinState && this.pinState[key]) || null;
    },
    setPin(key, side) {
      if (!key || key === 'actions' || key === 'expand' || key === '__checkbox') return;
      const header = this.allNormalizedHeaders.find((h) => h.key === key);
      if (header?.fixed) return;
      const next = { ...(this.pinState || {}) };
      if (!side || side === 'none') {
        delete next[key];
      } else if (side === 'left' || side === 'right') {
        next[key] = side;
      }
      this.pinState = next;
      this.saveTableConfig();
    },
    // Column Manager & Visibility
    toggleColumnVisibility(key) {
      if (!key) return;
      const current = [...(this.hiddenColumns || [])];
      const idx = current.indexOf(key);
      if (idx > -1) {
        current.splice(idx, 1);
      } else {
        const toggleableKeys = this.toggleableHeaders.map((h) => h.key);
        const remainingVisible = toggleableKeys.filter((k) => !current.includes(k) && k !== key);
        if (remainingVisible.length === 0) {
          if (this.main?.add_snackbar) {
            this.main.add_snackbar({
              show: true,
              message: this.$t('at_least_one_column_required') || 'At least one column must remain visible',
              color: 'warning',
            });
          }
          return;
        }
        current.push(key);
      }
      this.hiddenColumns = current;
      this.saveTableConfig();
    },
    showAllColumns() {
      this.hiddenColumns = [];
      this.saveTableConfig();
    },
    hideAllColumns() {
      const keys = this.toggleableHeaders.map((h) => h.key);
      if (keys.length > 1) {
        this.hiddenColumns = keys.slice(1);
      }
      this.saveTableConfig();
    },
    moveColumn(key, direction) {
      const order = [...(this.columnOrder || this.toggleableHeaders.map((h) => h.key))];
      const idx = order.indexOf(key);
      if (idx === -1) return;
      const targetIdx = direction === 'up' ? idx - 1 : idx + 1;
      if (targetIdx < 0 || targetIdx >= order.length) return;
      const [moved] = order.splice(idx, 1);
      order.splice(targetIdx, 0, moved);
      this.columnOrder = order;
      this.saveTableConfig();
    },
    moveColumnUp(key) {
      this.moveColumn(key, 'up');
    },
    moveColumnDown(key) {
      this.moveColumn(key, 'down');
    },
    onColumnManagerReorder({ fromKey, toKey }) {
      if (!fromKey || !toKey || fromKey === toKey) return;
      const order = [...(this.columnOrder || this.toggleableHeaders.map((h) => h.key))];
      const fromIdx = order.indexOf(fromKey);
      const toIdx = order.indexOf(toKey);
      if (fromIdx > -1 && toIdx > -1) {
        order.splice(fromIdx, 1);
        order.splice(toIdx, 0, fromKey);
        this.columnOrder = order;
        this.saveTableConfig();
      }
    },
    // Header Drag-and-Drop Reordering
    isFixedColumn(key) {
      const h = this.allNormalizedHeaders.find((x) => x.key === key);
      return Boolean(h?.fixed);
    },
    onDragStart(key, e) {
      if (this.isColResizing || this.isFixedColumn(key)) {
        e?.preventDefault?.();
        return;
      }
      this.dragCol = key;
      if (e?.dataTransfer) {
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', key);
      }
    },
    onDragOver(key, e) {
      if (!this.dragCol || this.dragCol === key || this.isFixedColumn(key)) return;
      e?.preventDefault?.();
      this.dragOverCol = key;
    },
    onDragLeave(key) {
      if (this.dragOverCol === key) {
        this.dragOverCol = null;
      }
    },
    onDrop(targetKey) {
      const fromKey = this.dragCol;
      if (fromKey && targetKey && fromKey !== targetKey && !this.isFixedColumn(targetKey)) {
        const order = [...(this.columnOrder || this.toggleableHeaders.map((h) => h.key))];
        const fromIdx = order.indexOf(fromKey);
        const toIdx = order.indexOf(targetKey);
        if (fromIdx > -1 && toIdx > -1) {
          order.splice(fromIdx, 1);
          order.splice(toIdx, 0, fromKey);
          this.columnOrder = order;
          this.saveTableConfig();
        }
      }
      this.dragCol = null;
      this.dragOverCol = null;
    },
    onDragEnd() {
      this.dragCol = null;
      this.dragOverCol = null;
    },
    // Column Resizing (rAF-throttled, 70..600px)
    cleanupResizeListeners() {
      if (this._colResizeRaf !== null && typeof window !== 'undefined') {
        window.cancelAnimationFrame(this._colResizeRaf);
        this._colResizeRaf = null;
      }
      if (typeof this._colResizeCleanup === 'function') {
        this._colResizeCleanup();
        this._colResizeCleanup = null;
      }
      this.isColResizing = false;
      this.activeResizeCol = null;
    },
    startColResize(key, e) {
      if (!key || key === 'actions' || key === 'expand' || key === '__checkbox') return;
      if (typeof window === 'undefined' || typeof document === 'undefined') return;
      e?.preventDefault?.();
      e?.stopPropagation?.();

      this.cleanupResizeListeners();

      this.isColResizing = true;
      this.activeResizeCol = key;
      this.resizeStartX = e.pageX || e.clientX || 0;
      const thEl = e.currentTarget?.closest?.('th');
      const domWidth = thEl ? Math.round(thEl.getBoundingClientRect().width) : 0;
      this.resizeStartWidth = (this.colWidths && this.colWidths[key]) || domWidth || this.getColWidth(key);

      document.body.style.cursor = 'col-resize';
      document.body.style.userSelect = 'none';

      let pendingWidth = null;

      const applyPendingWidth = () => {
        if (pendingWidth === null) return;
        this.colWidths = {
          ...(this.colWidths || {}),
          [key]: pendingWidth,
        };
      };

      const onMouseMove = (moveEvent) => {
        if (!this.isColResizing) return;
        const currentX = moveEvent.pageX || moveEvent.clientX || 0;
        const delta = currentX - this.resizeStartX;
        pendingWidth = Math.max(70, Math.min(600, Math.round(this.resizeStartWidth + delta)));
        if (this._colResizeRaf === null) {
          let ranSync = false;
          const rafId = window.requestAnimationFrame(() => {
            ranSync = true;
            this._colResizeRaf = null;
            if (!this.isColResizing) return;
            applyPendingWidth();
          });
          this._colResizeRaf = ranSync ? null : rafId;
        }
      };

      const cleanupListeners = () => {
        window.removeEventListener('mousemove', onMouseMove);
        window.removeEventListener('mouseup', onMouseUp);
        document.body.style.cursor = '';
        document.body.style.userSelect = '';
        if (this._colResizeRaf !== null) {
          window.cancelAnimationFrame(this._colResizeRaf);
          this._colResizeRaf = null;
        }
        this._colResizeCleanup = null;
      };

      const onMouseUp = () => {
        if (this._colResizeRaf !== null) {
          window.cancelAnimationFrame(this._colResizeRaf);
          this._colResizeRaf = null;
        }
        if (pendingWidth !== null) {
          applyPendingWidth();
        }
        this.isColResizing = false;
        this.activeResizeCol = null;
        cleanupListeners();
        this.saveTableConfig();
      };

      this._colResizeCleanup = cleanupListeners;
      window.addEventListener('mousemove', onMouseMove);
      window.addEventListener('mouseup', onMouseUp);
    },
    // Dialog-Safe Fullscreen Workspace Mode
    resolveFullscreenTeleportTarget() {
      if (
        this.effectiveFullscreenInDialog ||
        typeof document === 'undefined' ||
        typeof document.querySelector !== 'function'
      ) {
        return null;
      }
      const target = document.querySelector('.v-main');
      return target ? markRaw(target) : null;
    },
    syncTableWrapMetrics() {
      const wrap = this.$refs.tableWrap;
      if (wrap) {
        if (wrap.clientHeight > 0) {
          this.tableContainerHeight = wrap.clientHeight;
        }
        // Trigger layout measurement of scroll width & keep virtual scrollTop synced after Teleport move
        void wrap.scrollWidth;
        if (typeof wrap.scrollTop === 'number') {
          this.tableScrollTop = wrap.scrollTop;
        }
        if (this._isActiveInstance && wrap.isConnected !== false) {
          this.setupVirtualResizeObserver();
        }
      }
      if (typeof window !== 'undefined') {
        window.dispatchEvent(new Event('resize'));
      }
    },
    handleTableGlobalKeydown(e) {
      if (e && e.key === 'Escape' && this.isExpandedView) {
        e.preventDefault();
        e.stopPropagation();
        if (typeof e.stopImmediatePropagation === 'function') {
          e.stopImmediatePropagation();
        }
        this.exitExpandedView();
      }
    },
    toggleExpandedView() {
      if (this.isExpandedView) {
        this.exitExpandedView();
      } else {
        this.detectDialogContext();
        this.fullscreenTeleportTarget = this.resolveFullscreenTeleportTarget();
        this.isExpandedView = true;
        if (typeof document !== 'undefined') {
          document.body.classList.add('table-expanded-active');
          document.documentElement.classList.add('table-expanded-active');
          document.body.style.overflow = 'hidden';
        }
        this.$nextTick(() => {
          this.syncTableWrapMetrics();
        });
      }
    },
    exitExpandedView() {
      if (this.isExpandedView) {
        this.isExpandedView = false;
        this.fullscreenTeleportTarget = null;
        if (typeof document !== 'undefined') {
          document.body.classList.remove('table-expanded-active');
          document.documentElement.classList.remove('table-expanded-active');
          document.body.style.overflow = '';
        }
        this.$nextTick(() => {
          this.syncTableWrapMetrics();
        });
      } else if (this.fullscreenTeleportTarget !== null) {
        this.fullscreenTeleportTarget = null;
      }
    },
    // Density Switcher
    setTableDensity(density) {
      if (!['comfortable', 'compact', 'dense'].includes(density)) return;
      this.tableDensity = density;
      this.saveTableConfig();
      this.$nextTick(() => {
        if (typeof window !== 'undefined') {
          window.dispatchEvent(new Event('resize'));
        }
      });
    },
    // Export XLSX & CSV (UTF-8 BOM)
    resolveExportCellText(item, key) {
      if (typeof this.getExportValue === 'function') {
        const v = this.getExportValue(item, key);
        if (v !== undefined && v !== null) return String(v);
      }
      return this.resolveDisplayValue(item, key);
    },
    async exportToExcel(filename, customItems) {
      try {
        const rows = customItems || this.sortedItems || [];
        const cols = this.visibleHeaders.filter(
          (h) => h.key !== 'actions' && h.key !== 'expand' && h.key !== '__checkbox'
        );
        const data = rows.map((item) => {
          const out = {};
          cols.forEach((h) => {
            out[h.title || h.key] = this.resolveExportCellText(item, h.key);
          });
          return out;
        });
        const xlsxMod = await import('xlsx');
        const XLSX = xlsxMod?.utils ? xlsxMod : (xlsxMod?.default || xlsxMod);
        const ws = XLSX.utils.json_to_sheet(data);
        const wb = XLSX.utils.book_new();
        const rawSheet = (this.title || this.tableKey || 'Data').replace(/[\\/*?:[\]]/g, '').slice(0, 31) || 'Data';
        XLSX.utils.book_append_sheet(wb, ws, rawSheet);
        const dateStr = new Date().toISOString().slice(0, 10);
        const baseName = this.exportFilename || this.tableKey || 'export';
        XLSX.writeFile(wb, filename || `${baseName}_${dateStr}.xlsx`);
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('export_success') || 'Export successfully generated',
            color: 'success',
          });
        }
      } catch (e) {
        console.error('[ErpDataTable] Excel export failed:', e);
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('error') || 'Export failed',
            color: 'error',
          });
        }
      }
    },
    exportToCsv(filename, customItems) {
      try {
        const rows = customItems || this.sortedItems || [];
        const cols = this.visibleHeaders.filter(
          (h) => h.key !== 'actions' && h.key !== 'expand' && h.key !== '__checkbox'
        );
        const headerTitles = cols.map((h) => `"${String(h.title || h.key).replace(/"/g, '""')}"`);
        const csvRows = rows.map((item) =>
          cols
            .map((h) => {
              const val = this.resolveExportCellText(item, h.key);
              return `"${String(val).replace(/"/g, '""')}"`;
            })
            .join(',')
        );
        const csvContent = '\uFEFF' + [headerTitles.join(','), ...csvRows].join('\r\n');
        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement('a');
        const url = URL.createObjectURL(blob);
        const dateStr = new Date().toISOString().slice(0, 10);
        const baseName = this.exportFilename || this.tableKey || 'export';
        link.setAttribute('href', url);
        link.setAttribute('download', filename || `${baseName}_${dateStr}.csv`);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('export_success') || 'Export successfully generated',
            color: 'success',
          });
        }
      } catch (e) {
        console.error('[ErpDataTable] CSV export failed:', e);
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('error') || 'Export failed',
            color: 'error',
          });
        }
      }
    },
    exportSelectedToExcel() {
      return this.exportToExcel(null, this.selectedItems);
    },
    exportSelectedToCsv() {
      return this.exportToCsv(null, this.selectedItems);
    },
    // LocalStorage Persistence (per unique tableKey)
    reconcileColumnOrder() {
      const validKeys = this.toggleableHeaders.map((h) => h.key);
      const validSet = new Set(validKeys);
      const current = Array.isArray(this.columnOrder) ? this.columnOrder.filter((k) => validSet.has(k)) : [];
      validKeys.forEach((k) => {
        if (!current.includes(k)) current.push(k);
      });
      this.columnOrder = current;
      const nextHidden = (this.hiddenColumns || []).filter((k) => validSet.has(k));
      this.hiddenColumns = nextHidden.length >= validKeys.length ? [] : nextHidden;
      const nextPins = {};
      for (const [k, side] of Object.entries(this.pinState || {})) {
        if (validSet.has(k) && (side === 'left' || side === 'right')) {
          nextPins[k] = side;
        }
      }
      this.pinState = nextPins;
      this.colSorts = (this.colSorts || []).filter((s) => s && validSet.has(s.key));
    },
    saveTableConfig() {
      if (typeof localStorage === 'undefined') return;
      try {
        const config = {
          columnOrder: this.columnOrder || this.toggleableHeaders.map((h) => h.key),
          colWidths: { ...(this.colWidths || {}) },
          pinState: { ...(this.pinState || {}) },
          hiddenColumns: [...(this.hiddenColumns || [])],
          colSorts: [...(this.colSorts || [])],
          tableDensity: this.tableDensity || this.defaultDensity || 'compact',
        };
        localStorage.setItem(this.storageConfigKey, JSON.stringify(config));
      } catch (e) {
        console.error('[ErpDataTable] Failed to save table config:', e);
      }
    },
    loadTableConfig() {
      const defaultOrder = this.toggleableHeaders.map((h) => h.key);
      if (defaultOrder.length > 0) {
        this._configHydrated = true;
      }
      const validSet = new Set(defaultOrder);
      const fallbackDensity = ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
        ? this.defaultDensity
        : 'compact';

      if (typeof localStorage === 'undefined') {
        this.columnOrder = defaultOrder;
        this.colWidths = {};
        this.pinState = {};
        this.hiddenColumns = [...this.defaultHiddenColumns];
        this.colSorts = [];
        this.tableDensity = fallbackDensity;
        return;
      }

      try {
        const raw = localStorage.getItem(this.storageConfigKey);
        if (!raw) {
          this.columnOrder = defaultOrder;
          this.colWidths = {};
          this.pinState = {};
          this.hiddenColumns = [...this.defaultHiddenColumns];
          this.colSorts = [];
          this.tableDensity = fallbackDensity;
          return;
        }
        const config = JSON.parse(raw);

        if (Array.isArray(config.columnOrder)) {
          const filtered = config.columnOrder.filter((k) => validSet.has(k));
          defaultOrder.forEach((k) => {
            if (!filtered.includes(k)) filtered.push(k);
          });
          this.columnOrder = filtered;
        } else {
          this.columnOrder = defaultOrder;
        }

        if (config.colWidths && typeof config.colWidths === 'object') {
          const cleaned = {};
          for (const [k, v] of Object.entries(config.colWidths)) {
            if (validSet.has(k) && typeof v === 'number' && Number.isFinite(v)) {
              cleaned[k] = Math.max(70, Math.min(600, Math.round(v)));
            }
          }
          this.colWidths = cleaned;
        } else {
          this.colWidths = {};
        }

        if (config.pinState && typeof config.pinState === 'object') {
          const cleanedPins = {};
          for (const [k, side] of Object.entries(config.pinState)) {
            if (validSet.has(k) && (side === 'left' || side === 'right')) {
              cleanedPins[k] = side;
            }
          }
          this.pinState = cleanedPins;
        } else {
          this.pinState = {};
        }

        if (Array.isArray(config.hiddenColumns)) {
          const filteredHidden = config.hiddenColumns.filter((k) => validSet.has(k));
          this.hiddenColumns = filteredHidden.length >= defaultOrder.length ? [] : filteredHidden;
        } else {
          this.hiddenColumns = [...this.defaultHiddenColumns];
        }

        if (Array.isArray(config.colSorts)) {
          this.colSorts = config.colSorts.filter(
            (s) => s && validSet.has(s.key) && (s.dir === 'asc' || s.dir === 'desc')
          );
        } else {
          this.colSorts = [];
        }

        if (['comfortable', 'compact', 'dense'].includes(config.tableDensity)) {
          this.tableDensity = config.tableDensity;
        } else {
          this.tableDensity = fallbackDensity;
        }
      } catch (e) {
        console.error('[ErpDataTable] Failed to load table config:', e);
        this.columnOrder = defaultOrder;
        this.colWidths = {};
        this.pinState = {};
        this.hiddenColumns = [...this.defaultHiddenColumns];
        this.colSorts = [];
        this.tableDensity = fallbackDensity;
      }
    },
    resetTableConfig() {
      try {
        if (typeof localStorage !== 'undefined') {
          localStorage.removeItem(this.storageConfigKey);
        }
        this.columnOrder = this.toggleableHeaders.map((h) => h.key);
        this.colWidths = {};
        this.pinState = {};
        this.hiddenColumns = [...this.defaultHiddenColumns];
        this.colSorts = [];
        this.tableDensity = ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
          ? this.defaultDensity
          : 'compact';
        this.saveTableConfig();
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('table_config_reset_success'),
            color: this.accentHex,
          });
        }
        this.$nextTick(() => {
          if (typeof window !== 'undefined') {
            window.dispatchEvent(new Event('resize'));
          }
        });
      } catch (e) {
        console.error('[ErpDataTable] Failed to reset table config:', e);
      }
    },
  },
};
</script>

<style scoped>
.erp-dt-root,
.erp-dt-container {
  font-family: 'Inter', sans-serif;
}

.virtual-spacer-row,
.virtual-spacer-row td {
  padding: 0 !important;
  margin: 0 !important;
  border: none !important;
  line-height: 0 !important;
  font-size: 0 !important;
  background: transparent !important;
  pointer-events: none;
}

.erp-dt-active-sorts-strip,
.erp-dt-active-filters-strip {
  background: var(--erp-accent-soft, rgba(66, 165, 245, 0.08));
  border: 1px dashed var(--erp-accent-border, rgba(66, 165, 245, 0.28));
}

.erp-dt-table-wrap {
  overflow: auto;
  max-height: calc(100vh - 300px);
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  background: rgb(var(--v-theme-surface));
  scrollbar-width: thin !important;
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent !important;
}
.erp-dt-table-wrap:hover {
  scrollbar-color: rgba(0, 0, 0, 0.32) transparent !important;
}
.erp-dt-table-wrap::-webkit-scrollbar {
  width: 4px !important;
  height: 4px !important;
}
.erp-dt-table-wrap::-webkit-scrollbar-button {
  display: none !important;
  width: 0 !important;
  height: 0 !important;
}
.erp-dt-table-wrap::-webkit-scrollbar-track {
  background: transparent !important;
  margin: 2px 0 !important;
}
.erp-dt-table-wrap::-webkit-scrollbar-corner {
  background: transparent !important;
}
.erp-dt-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.12) !important;
  border-radius: 999px !important;
}
.erp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
.erp-dt-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(0, 0, 0, 0.32) !important;
}
.erp-dt-table-wrap::-webkit-scrollbar-thumb:active {
  background: rgba(0, 0, 0, 0.55) !important;
}

:deep(.v-theme--dark) .erp-dt-table-wrap,
.v-theme--dark .erp-dt-table-wrap {
  scrollbar-color: rgba(255, 255, 255, 0.12) transparent !important;
}
:deep(.v-theme--dark) .erp-dt-table-wrap:hover,
.v-theme--dark .erp-dt-table-wrap:hover {
  scrollbar-color: rgba(255, 255, 255, 0.32) transparent !important;
}
:deep(.v-theme--dark) .erp-dt-table-wrap::-webkit-scrollbar-thumb,
.v-theme--dark .erp-dt-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.12) !important;
}
:deep(.v-theme--dark) .erp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .erp-dt-table-wrap::-webkit-scrollbar-thumb:hover,
.v-theme--dark .erp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
.v-theme--dark .erp-dt-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(255, 255, 255, 0.32) !important;
}
:deep(.v-theme--dark) .erp-dt-table-wrap::-webkit-scrollbar-thumb:active,
.v-theme--dark .erp-dt-table-wrap::-webkit-scrollbar-thumb:active {
  background: rgba(255, 255, 255, 0.55) !important;
}

.erp-dt-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
  table-layout: fixed;
}

.erp-dt-thead {
  position: sticky;
  top: 0;
  z-index: 4;
  background: var(--table-pin-th-bg, #f8fafc);
}

.erp-dt-th {
  position: sticky;
  top: 0;
  padding: 8px 8px;
  text-align: center;
  white-space: nowrap;
  border-bottom: 2px solid rgba(var(--v-border-color), 0.12);
  background: var(--table-pin-th-bg, #f8fafc);
  transition: background-color 0.15s ease;
  overflow: hidden;
  box-sizing: border-box;
}

.erp-dt-th-actions {
  text-align: center !important;
  overflow: visible !important;
}

.erp-dt-td {
  padding: 8px 10px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.06);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
  vertical-align: middle;
}

.erp-dt-td-actions {
  overflow: visible !important;
  text-overflow: clip !important;
  padding: 4px 6px !important;
  white-space: nowrap !important;
}

.erp-dt-col-resizer {
  position: absolute;
  top: 0;
  right: 0;
  width: 6px;
  height: 100%;
  cursor: col-resize;
  user-select: none;
  z-index: 6;
  background: transparent;
  transition: background-color 0.15s ease;
}

.erp-dt-col-resizer:hover,
.erp-dt-col-resizer-active {
  background: var(--erp-accent, #42A5F5) !important;
  width: 3px !important;
}

.erp-dt-th-pin-btn {
  opacity: 0.65;
  transition: opacity 0.15s ease;
}
.erp-dt-th-pin-btn:hover {
  opacity: 1;
}

tbody .erp-dt-col-pin {
  position: sticky !important;
  z-index: 2 !important;
  background-color: var(--table-pin-bg, #ffffff) !important;
}

.erp-dt-th-pin {
  position: sticky !important;
  top: 0 !important;
  z-index: 6 !important;
  background-color: var(--table-pin-th-bg, #f8fafc) !important;
}

:deep(.v-theme--dark) tbody .erp-dt-col-pin,
:deep(.v-theme--dark) .erp-dt-th-pin,
.v-theme--dark tbody .erp-dt-col-pin,
.v-theme--dark .erp-dt-th-pin {
  background-color: var(--table-pin-bg, #1e293b) !important;
  color: #f1f5f9 !important;
}

.erp-th-dragover {
  background: var(--erp-accent-soft, rgba(66, 165, 245, 0.1)) !important;
}

.erp-dt-th-inner {
  display: flex;
  align-items: center;
  gap: 2px;
}

.erp-dt-th-title {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  opacity: 0.78;
}

.erp-dt-drag-handle {
  cursor: grab;
  opacity: 0.5;
  transition: opacity 0.15s ease;
}
.erp-dt-drag-handle:hover {
  opacity: 1;
}

.erp-dt-sort-badge {
  font-size: 9px;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
}

.erp-dt-row {
  transition: background-color 0.14s ease;
}

.erp-dt-row:hover {
  background: var(--erp-accent-hover, rgba(66, 165, 245, 0.05));
}

.erp-dt-row-selected {
  background: var(--erp-accent-soft, rgba(66, 165, 245, 0.08));
}

.erp-dt-row-expanded {
  background: var(--erp-accent-soft, rgba(66, 165, 245, 0.06));
}

.erp-dt-expand-content {
  padding: 12px 20px;
  background: rgba(var(--v-border-color), 0.03);
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
}

.erp-dt-pagination {
  background: rgba(var(--v-theme-surface), 0.95);
  border: 1px solid rgba(var(--v-border-color), 0.1);
}

.erp-skel-checkbox :deep(.v-skeleton-loader__chip) {
  border-radius: 4px !important;
  margin: 0 !important;
}

.erp-skel-switch :deep(.v-skeleton-loader__chip) {
  border-radius: 9999px !important;
  height: 20px !important;
  margin: 0 !important;
}

/* Fullscreen Expanded Workspace Mode */
.erp-dt-fullscreen-mode {
  position: fixed !important;
  top: var(--v-layout-top, 64px) !important;
  left: var(--v-layout-left, 64px) !important;
  right: 0 !important;
  bottom: 0 !important;
  width: auto !important;
  height: auto !important;
  z-index: 999 !important;
  background: rgb(var(--v-theme-surface)) !important;
  display: flex !important;
  flex-direction: column !important;
  padding: 12px 16px !important;
  box-sizing: border-box !important;
  overflow: hidden !important;
  border-radius: 0 !important;
  transition: left var(--nav-drawer-open-ms, 340ms) var(--nav-ease-drawer, cubic-bezier(0.42, 0, 0.58, 1));
}

.app-drawer-rail .erp-dt-fullscreen-mode {
  transition-duration: var(--nav-drawer-close-ms, 300ms);
}

@media (prefers-reduced-motion: reduce) {
  .erp-dt-fullscreen-mode,
  .app-drawer-rail .erp-dt-fullscreen-mode {
    transition: left 240ms cubic-bezier(0.42, 0, 0.58, 1) !important;
  }
}

.app-drawer-mobile .erp-dt-fullscreen-mode,
.app-drawer-mobile.app-drawer-rail .erp-dt-fullscreen-mode {
  left: 0 !important;
  transition: none !important;
}

@media (max-width: 959.98px) {
  .erp-dt-fullscreen-mode,
  .app-drawer-rail .erp-dt-fullscreen-mode {
    left: 0 !important;
    transition: none !important;
  }
}

.erp-dt-fullscreen-mode.erp-dt-fullscreen-in-dialog,
.app-drawer-rail .erp-dt-fullscreen-mode.erp-dt-fullscreen-in-dialog {
  top: 0 !important;
  left: 0 !important;
  z-index: 2500 !important;
  transition: none !important;
}

.erp-dt-fullscreen-mode .erp-dt-toolbar,
.erp-dt-fullscreen-mode .erp-dt-active-sorts-strip,
.erp-dt-fullscreen-mode .erp-dt-active-filters-strip,
.erp-dt-fullscreen-mode .erp-dt-pagination {
  flex-shrink: 0;
}

.erp-dt-fullscreen-mode .erp-dt-table-wrap {
  flex: 1 1 0% !important;
  min-height: 0 !important;
  height: 100% !important;
  max-height: none !important;
  overflow: auto !important;
}

/* Density Controls */
.density-comfortable tbody .erp-dt-td {
  padding: 11px 10px !important;
  font-size: 13px !important;
}
.density-comfortable .erp-dt-th {
  padding: 10px 8px !important;
}
.density-compact tbody .erp-dt-td {
  padding: 7px 8px !important;
  font-size: 12px !important;
}
.density-compact .erp-dt-th {
  padding: 8px 8px !important;
}
.density-dense tbody .erp-dt-td {
  padding: 4px 6px !important;
  font-size: 11.5px !important;
}
.density-dense .erp-dt-th {
  padding: 5px 6px !important;
}
.density-dense :deep(.v-chip) {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 6px !important;
}
.density-dense .erp-dt-td-actions :deep(.v-btn) {
  width: 24px !important;
  height: 24px !important;
  min-width: 24px !important;
  min-height: 24px !important;
}

.erp-dt-th-checkbox,
.erp-dt-td-checkbox {
  padding: 0 !important;
  overflow: visible !important;
}
</style>
