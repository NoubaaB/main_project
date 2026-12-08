<template>
  <div class="sp-dt-root" :style="rootCssVars">
    <!-- Unified Command Toolbar -->
    <div v-if="showToolbar" class="sp-dt-toolbar mb-3 pa-2 px-3 rounded-xl">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <!-- Left Side: Search, Extra Controls, Bulk Actions, Clear Filters -->
        <div class="d-flex align-center flex-wrap ga-2 flex-grow-1" style="min-width: 240px;">
          <v-text-field
            :model-value="effectiveSearch"
            @update:model-value="onSearchInput"
            density="compact"
            variant="outlined"
            rounded="lg"
            hide-details
            clearable
            :color="color"
            class="sp-dt-search-field"
            prepend-inner-icon="mdi-magnify"
            :placeholder="searchPlaceholder || $t('search_records_placeholder') || $t('search')"
            style="min-width: 200px; max-width: 300px;"
          ></v-text-field>

          <slot name="toolbar-left-extra" :filtered-items="sortedItems" :selected="selected" :selected-items="selectedItems"></slot>

          <slot
            v-if="selectable && selected.length > 0"
            name="bulk-actions"
            :selected="selected"
            :selected-items="selectedItems"
            :clear-selection="clearSelection"
            :is-fullscreen="false"
          ></slot>

          <v-btn
            v-if="totalActiveFilterCount > 0"
            variant="text"
            color="warning"
            rounded="lg"
            size="small"
            class="font-weight-medium"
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

        <!-- Right Side: Records Counter, Expand All, Columns Manager, Export & Expand View -->
        <div class="d-flex align-center flex-wrap ga-2">
          <slot name="toolbar-right-extra" :filtered-items="sortedItems" :selected="selected" :selected-items="selectedItems"></slot>

          <v-chip size="small" variant="tonal" :color="color" class="font-weight-medium fnm-currency-num">
            {{ sortedItems.length }} / {{ effectiveTotalCount }} {{ $t('records') }}
          </v-chip>

          <v-divider vertical class="mx-1 my-1" style="height: 22px;"></v-divider>

          <!-- Expand / Collapse All Details Button -->
          <v-btn
            v-if="expandable"
            :variant="isAllExpanded ? 'flat' : 'tonal'"
            :color="isAllExpanded ? 'warning' : color"
            rounded="lg"
            size="small"
            class="sp-dt-action-btn"
            :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
            @click="toggleExpandAll"
          >
            <v-icon size="16" class="mr-1">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
            {{ isAllExpanded ? $t('collapse_all') : $t('expand_all') }}
            <v-badge
              v-if="expandedCount > 0"
              :content="expandedCount"
              :color="isAllExpanded ? 'warning' : color"
              inline
              class="ml-1"
            ></v-badge>
          </v-btn>

          <!-- Columns Manager -->
          <TableColumnManager
            v-if="showColumnManager"
            :columns="configColumns"
            :color="color"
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
                rounded="lg"
                prepend-icon="mdi-file-export-outline"
                class="font-weight-medium"
              >
                {{ $t('export') || 'Export' }}
                <v-icon end size="14">mdi-chevron-down</v-icon>
              </v-btn>
            </template>
            <v-list density="compact" class="py-1 rounded-lg" elevation="6">
              <v-list-item prepend-icon="mdi-file-excel-outline" @click="exportTableToExcel()">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.xlsx)
                </v-list-item-title>
              </v-list-item>
              <v-list-item prepend-icon="mdi-file-delimited-outline" @click="exportTableToCsv()">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.csv)
                </v-list-item-title>
              </v-list-item>
              <v-divider v-if="selectable && selected.length > 0" class="my-1"></v-divider>
              <v-list-item v-if="selectable && selected.length > 0" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_selected_only', { count: selected.length }) }} (.xlsx)
                </v-list-item-title>
              </v-list-item>
              <v-list-item v-if="selectable && selected.length > 0" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                <v-list-item-title class="text-caption font-weight-medium">
                  {{ $t('export_selected_only', { count: selected.length }) }} (.csv)
                </v-list-item-title>
              </v-list-item>
            </v-list>
          </v-menu>

          <!-- Expand View Button -->
          <v-btn
            v-if="showExpandView"
            :variant="isExpandedView ? 'flat' : 'elevated'"
            :color="isExpandedView ? 'warning' : color"
            rounded="lg"
            size="small"
            class="sp-dt-action-btn font-weight-bold"
            :class="{ 'text-white': !isExpandedView }"
            :prepend-icon="isExpandedView ? 'mdi-arrow-collapse-all' : 'mdi-arrow-expand-all'"
            :title="isExpandedView ? $t('collapse_view') : $t('expand_view')"
            @click="toggleExpandedView"
          >
            {{ isExpandedView ? $t('collapse_view') : $t('expand_view') }}
          </v-btn>
        </div>
      </div>
    </div>

    <!-- Table Container (Supports Normal Mode and Expanded Fullscreen Mode) -->
    <div
      class="sp-dt-container"
      :class="{
        'sp-dt-fullscreen-mode': isExpandedView,
        'sp-dt-fullscreen-in-dialog': isExpandedView && effectiveFullscreenInDialog,
        ['density-' + tableDensity]: true,
      }"
    >
      <!-- Dedicated Command Bar when Expanded View is Active -->
      <div v-if="isExpandedView" class="sp-dt-fullscreen-header mb-3 pa-2 px-3 rounded-xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2">
          <!-- Left: Module Brand & Live KPI Chips -->
          <div class="d-flex align-center ga-2 flex-wrap">
            <div class="d-flex align-center ga-2 mr-1">
              <v-avatar size="32" :color="color" variant="flat" rounded="lg">
                <v-icon size="18" color="white">{{ icon }}</v-icon>
              </v-avatar>
              <div>
                <div class="text-caption font-weight-bold" :style="{ lineHeight: 1.2, color: color }">
                  {{ title || $t('records') }}
                </div>
                <div class="text-caption text-medium-emphasis" style="font-size: 10px !important;">
                  {{ subtitle || $t('expand_view') }}
                </div>
              </div>
            </div>

            <v-chip size="small" variant="tonal" :color="color" class="font-weight-bold fnm-currency-num">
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

          <!-- Right: Search, Density, Expand All, Columns Manager, Export, Bulk Actions & Exit -->
          <div class="d-flex align-center ga-2 flex-wrap">
            <v-text-field
              :model-value="effectiveSearch"
              @update:model-value="onSearchInput"
              density="compact"
              variant="outlined"
              rounded="lg"
              hide-details
              clearable
              :color="color"
              prepend-inner-icon="mdi-magnify"
              :placeholder="searchPlaceholder || $t('search_records_placeholder') || $t('search')"
              style="min-width: 170px; max-width: 240px;"
            ></v-text-field>

            <!-- 3-Step Density Switcher -->
            <div class="d-flex align-center border rounded-lg pa-1 bg-surface sp-dt-density-group">
              <v-btn
                size="x-small"
                icon
                :variant="tableDensity === 'comfortable' ? 'flat' : 'text'"
                :color="tableDensity === 'comfortable' ? color : 'grey'"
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
                :color="tableDensity === 'compact' ? color : 'grey'"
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
                :color="tableDensity === 'dense' ? color : 'grey'"
                :class="{ 'text-white': tableDensity === 'dense' }"
                :title="$t('density_dense')"
                @click="setTableDensity('dense')"
              >
                <v-icon size="15">mdi-view-sequential-outline</v-icon>
              </v-btn>
            </div>

            <!-- Expand / Collapse All Details -->
            <v-btn
              v-if="expandable"
              size="small"
              variant="tonal"
              :color="isAllExpanded ? 'warning' : color"
              rounded="lg"
              :title="isAllExpanded ? $t('collapse_all') : $t('expand_all')"
              @click="toggleExpandAll"
            >
              <v-icon size="16">{{ isAllExpanded ? 'mdi-arrow-collapse-vertical' : 'mdi-arrow-expand-vertical' }}</v-icon>
            </v-btn>

            <!-- Column Visibility & Order Manager -->
            <TableColumnManager
              v-if="showColumnManager"
              :columns="configColumns"
              :color="color"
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

            <!-- Export Menu -->
            <v-menu v-if="showExport" location="bottom end" :close-on-content-click="true">
              <template #activator="{ props: expProps }">
                <v-btn
                  v-bind="expProps"
                  variant="tonal"
                  color="#4CAF50"
                  size="small"
                  rounded="lg"
                  prepend-icon="mdi-file-export-outline"
                  class="font-weight-medium"
                >
                  {{ $t('export') || 'Export' }}
                  <v-icon end size="14">mdi-chevron-down</v-icon>
                </v-btn>
              </template>
              <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                <v-list-item prepend-icon="mdi-file-excel-outline" @click="exportTableToExcel()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item prepend-icon="mdi-file-delimited-outline" @click="exportTableToCsv()">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_all_filtered', { count: sortedItems.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
                <v-divider v-if="selectable && selected.length > 0" class="my-1"></v-divider>
                <v-list-item v-if="selectable && selected.length > 0" prepend-icon="mdi-file-excel-outline" @click="exportSelectedToExcel">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.xlsx)
                  </v-list-item-title>
                </v-list-item>
                <v-list-item v-if="selectable && selected.length > 0" prepend-icon="mdi-file-delimited-outline" @click="exportSelectedToCsv">
                  <v-list-item-title class="text-caption font-weight-medium">
                    {{ $t('export_selected_only', { count: selected.length }) }} (.csv)
                  </v-list-item-title>
                </v-list-item>
              </v-list>
            </v-menu>

            <!-- Bulk Actions in Fullscreen -->
            <slot
              v-if="selectable && selected.length > 0"
              name="bulk-actions"
              :selected="selected"
              :selected-items="selectedItems"
              :clear-selection="clearSelection"
              :is-fullscreen="true"
            ></slot>

            <v-divider vertical class="mx-1 my-1" style="height: 22px;"></v-divider>

            <!-- Exit Fullscreen Button -->
            <v-btn
              variant="flat"
              color="error"
              rounded="lg"
              size="small"
              prepend-icon="mdi-fullscreen-exit"
              @click="exitExpandedView"
              class="font-weight-bold text-white"
            >
              {{ $t('exit_expand_view') }}
              <v-chip size="x-small" color="white" variant="outlined" class="ml-1 font-weight-bold px-1" style="height: 18px; font-size: 10px;">ESC</v-chip>
            </v-btn>
          </div>
        </div>
      </div>

      <!-- Active Multi-Sorts Strip -->
      <div
        v-if="colSorts && colSorts.length > 0"
        class="sp-dt-active-sorts-strip d-flex align-center flex-wrap ga-1 px-3 py-1 mb-2 rounded-lg"
      >
        <span class="text-caption font-weight-bold d-flex align-center ga-1 mr-1" :style="{ color: color }">
          <v-icon size="14" :color="color">mdi-sort</v-icon>
          {{ $t('sorted_by') }}:
        </span>
        <v-chip
          v-for="(s, sIdx) in colSorts"
          :key="'sort_' + s.key"
          size="x-small"
          rounded="lg"
          :color="color"
          variant="flat"
          class="text-white cursor-pointer"
          closable
          @click:close="removeColSort(s.key)"
          @click="toggleMultiSort(s.key)"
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

      <!-- Data Table Wrap -->
      <div
        class="sp-dt-table-wrap"
        ref="tableWrap"
        :style="!isExpandedView && maxHeight ? { maxHeight } : undefined"
      >
        <table class="sp-dt-table">
          <thead class="sp-dt-thead">
            <tr>
              <!-- Selection Checkbox Header -->
              <th
                v-if="selectable"
                class="sp-dt-th sp-dt-th-pin text-center"
                :style="thPinStyles['__checkbox']"
              >
                <v-checkbox-btn
                  :model-value="allSelectableSelected"
                  :indeterminate="someSelectableSelected && !allSelectableSelected"
                  :color="color"
                  density="compact"
                  hide-details
                  @update:model-value="toggleSelectAll"
                ></v-checkbox-btn>
              </th>

              <!-- Dynamic Column Headers -->
              <th
                v-for="h in visibleHeaders"
                :key="h.key"
                class="sp-dt-th"
                :class="{
                  'sp-dt-th-pin': isPinned(h.key) || h.fixed,
                  'sp-dt-th-dragover': dragOverCol === h.key,
                  'sp-dt-th-actions': h.key === 'actions',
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
                  class="sp-dt-col-resizer"
                  :class="{ 'sp-dt-col-resizer-active': activeResizeCol === h.key }"
                  @mousedown.stop.prevent="startColResize(h.key, $event)"
                  :title="$t('resize_column')"
                ></div>

                <div class="sp-dt-th-inner" :class="thInnerAlignClass(h)">
                  <v-icon
                    v-if="!h.fixed"
                    size="12"
                    class="sp-dt-drag-handle mr-1 flex-shrink-0"
                    color="grey-lighten-1"
                  >mdi-drag-vertical</v-icon>

                  <span
                    v-if="h.key !== 'expand'"
                    class="sp-dt-th-title text-truncate"
                    :class="{ 'cursor-pointer': h.sortable !== false }"
                    @click="h.sortable !== false && toggleSort(h.key, $event)"
                    :title="h.sortable !== false ? $t('multi_sort_hint') : h.title"
                  >
                    {{ h.title }}
                  </span>

                  <template v-if="h.key !== 'actions' && h.key !== 'expand'">
                    <!-- Sort Arrow Button -->
                    <v-btn
                      v-if="sortDir(h.key)"
                      icon
                      variant="text"
                      size="16"
                      class="flex-shrink-0"
                      @click.stop="toggleMultiSort(h.key)"
                      :title="sortDir(h.key) === 'asc' ? $t('sorted_click_to_change_to_desc') : $t('sorted_desc_click_to_remove')"
                    >
                      <v-icon size="12" :color="color">mdi-arrow-{{ sortDir(h.key) === 'asc' ? 'up' : 'down' }}</v-icon>
                    </v-btn>

                    <!-- Priority Badge for Multi-Sort -->
                    <span
                      v-if="sortIdx(h.key) && colSorts && colSorts.length > 1"
                      class="sp-dt-sort-badge flex-shrink-0"
                      :style="{ background: color }"
                    >
                      {{ sortIdx(h.key) }}
                    </span>

                    <!-- Column Values Filter Menu -->
                    <TableColumnFilter
                      v-if="h.filterable !== false"
                      v-model="colFilters[h.key]"
                      :options="getFilterOptions(h.key)"
                      :counts="getFilterCounts(h.key)"
                      :title="h.title"
                      :color="color"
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
                          class="sp-dt-th-pin-btn flex-shrink-0"
                          :title="$t('pin_column')"
                          @click.stop
                        >
                          <v-icon
                            size="11"
                            :color="pinSide(h.key) === 'left' ? color : pinSide(h.key) === 'right' ? '#FF7043' : 'grey-lighten-1'"
                          >
                            {{ pinSide(h.key) === 'left' ? 'mdi-dock-left' : pinSide(h.key) === 'right' ? 'mdi-dock-right' : 'mdi-pin-outline' }}
                          </v-icon>
                        </v-btn>
                      </template>
                      <v-list density="compact" class="py-1 rounded-lg" elevation="6">
                        <v-list-item density="compact" :active="pinSide(h.key) === 'left'" @click="setPin(h.key, 'left')">
                          <template #prepend><v-icon size="15" :color="color">mdi-dock-left</v-icon></template>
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
              <tr v-for="r in skeletonRows" :key="'sp-skel-' + r" class="sp-dt-row app-skeleton-table-row">
                <td
                  v-if="selectable"
                  class="sp-dt-td sp-dt-col-pin text-center"
                  :style="cellPinStyles['__checkbox']"
                >
                  <v-skeleton-loader type="chip" width="20" height="20" class="mx-auto app-skel-cell" />
                </td>
                <td
                  v-for="h in visibleHeaders"
                  :key="'sp-skel-' + h.key + '-' + r"
                  class="sp-dt-td"
                  :class="[
                    cellAlignClass(h),
                    { 'sp-dt-col-pin': isPinned(h.key) || h.fixed, 'sp-dt-td-actions': h.key === 'actions' },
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
                    v-else-if="h.key === 'actions' || h.skeletonType === 'actions'"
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
            </template>

            <!-- Empty State -->
            <template v-else-if="sortedItems.length === 0">
              <tr>
                <td :colspan="totalColspan" class="pa-8 text-center">
                  <slot name="no-data" :has-filters="totalActiveFilterCount > 0" :clear-filters="clearAllFilters">
                    <div class="d-flex flex-column align-center justify-center">
                      <v-icon size="42" :color="color" class="mb-2">{{ emptyIcon }}</v-icon>
                      <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
                        {{ emptyTitle || $t('no_data_available') }}
                      </div>
                      <div v-if="emptyDescription" class="text-caption text-medium-emphasis mb-3">
                        {{ emptyDescription }}
                      </div>
                      <v-btn
                        v-if="totalActiveFilterCount > 0"
                        variant="tonal"
                        color="warning"
                        rounded="lg"
                        size="small"
                        class="mt-2"
                        prepend-icon="mdi-filter-off"
                        @click="clearAllFilters"
                      >
                        {{ $t('clear_filters') }}
                      </v-btn>
                    </div>
                  </slot>
                </td>
              </tr>
            </template>

            <!-- Data Rows -->
            <template v-else>
              <template v-for="(item, idx) in paginatedItems" :key="getRowId(item, idx)">
                <tr
                  class="sp-dt-row"
                  :class="[
                    {
                      'sp-dt-row-expanded': expandable && expanded[getRowId(item, idx)],
                      'sp-dt-row-selected': selectable && selectedSet.has(getRowId(item, idx)),
                    },
                    typeof rowClass === 'function' ? rowClass(item) : '',
                  ]"
                  @click="$emit('row-click', item)"
                >
                  <!-- Selection Checkbox Cell -->
                  <td
                    v-if="selectable"
                    class="sp-dt-td sp-dt-col-pin text-center"
                    :style="cellPinStyles['__checkbox']"
                    @click.stop
                  >
                    <v-checkbox-btn
                      :model-value="selectedSet.has(getRowId(item, idx))"
                      :disabled="!canSelectRow(item)"
                      :color="color"
                      density="compact"
                      hide-details
                      @update:model-value="toggleItemSelect(getRowId(item, idx))"
                    ></v-checkbox-btn>
                  </td>

                  <!-- Dynamic Cells -->
                  <td
                    v-for="h in visibleHeaders"
                    :key="h.key"
                    class="sp-dt-td"
                    :class="[
                      cellAlignClass(h),
                      { 'sp-dt-col-pin': isPinned(h.key) || h.fixed, 'sp-dt-td-actions': h.key === 'actions' },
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
                        :color="expanded[getRowId(item, idx)] ? color : undefined"
                        :title="expanded[getRowId(item, idx)] ? $t('collapse') : $t('expand')"
                        @click.stop="toggleExpand(getRowId(item, idx), item)"
                      >
                        <v-icon size="16">{{ expanded[getRowId(item, idx)] ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                      </v-btn>
                    </template>

                    <!-- Custom Column Slot or Default Display -->
                    <template v-else>
                      <slot
                        :name="`item.${h.key}`"
                        :item="item"
                        :value="item[h.key]"
                        :column="h"
                        :index="idx"
                      >
                        <span>{{ resolveDisplayValue(item, h.key) }}</span>
                      </slot>
                    </template>
                  </td>
                </tr>

                <!-- Expanded Detail Row -->
                <tr v-if="expandable && expanded[getRowId(item, idx)]" class="sp-dt-expanded-tr">
                  <td :colspan="totalColspan" class="pa-0">
                    <div class="sp-dt-expand-content">
                      <slot name="expanded-row" :item="item" :index="idx"></slot>
                    </div>
                  </td>
                </tr>
              </template>
            </template>
          </tbody>

          <!-- Footer Totals Row -->
          <tfoot v-if="showFooter && !isLoading && sortedItems.length > 0" class="sp-dt-tfoot">
            <slot
              name="footer"
              :headers="visibleHeaders"
              :items="sortedItems"
              :pin-styles="tfootPinStyles"
            >
              <tr>
                <td
                  v-if="selectable"
                  class="sp-dt-td sp-dt-col-pin"
                  :style="tfootPinStyles['__checkbox']"
                ></td>
                <td
                  v-for="h in visibleHeaders"
                  :key="'foot-' + h.key"
                  class="sp-dt-td font-weight-bold"
                  :class="[
                    cellAlignClass(h),
                    { 'sp-dt-col-pin': isPinned(h.key) || h.fixed, 'sp-dt-td-actions': h.key === 'actions' },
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

      <!-- Client Pagination Bar -->
      <div
        v-if="showPagination && !isLoading"
        class="sp-dt-pagination mt-2 pa-2 px-3 rounded-xl d-flex align-center justify-space-between flex-wrap ga-2"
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
            :color="color"
            hide-details
            style="width: 100px;"
            class="sp-dt-per-page-select"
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
            :color="color"
            rounded="lg"
            icon="mdi-page-first"
            :disabled="currentPage <= 1"
            :title="$t('first_page')"
            @click="currentPage = 1"
          ></v-btn>
          <v-btn
            size="x-small"
            variant="tonal"
            :color="color"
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
            :color="color"
            rounded="lg"
            icon="mdi-chevron-right"
            :disabled="currentPage >= totalPages"
            :title="$t('ai_next_page')"
            @click="currentPage++"
          ></v-btn>
          <v-btn
            size="x-small"
            variant="tonal"
            :color="color"
            rounded="lg"
            icon="mdi-page-last"
            :disabled="currentPage >= totalPages"
            :title="$t('last_page')"
            @click="currentPage = totalPages"
          ></v-btn>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
import TableColumnFilter from '@/components/common/TableColumnFilter.vue';
import TableColumnManager from '@/components/common/TableColumnManager.vue';
import { useMain } from '@/stores/Main';

function hexToRgba(hex, alpha = 0.1) {
  if (!hex || typeof hex !== 'string' || !hex.startsWith('#')) {
    return `rgba(37, 99, 235, ${alpha})`;
  }
  let clean = hex.slice(1);
  if (clean.length === 3) {
    clean = clean.split('').map((c) => c + c).join('');
  }
  if (clean.length !== 6) {
    return `rgba(37, 99, 235, ${alpha})`;
  }
  const r = parseInt(clean.slice(0, 2), 16);
  const g = parseInt(clean.slice(2, 4), 16);
  const b = parseInt(clean.slice(4, 6), 16);
  return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

function parseWidthPx(raw) {
  if (typeof raw === 'number' && Number.isFinite(raw) && raw > 0) return Math.round(raw);
  if (typeof raw === 'string') {
    const n = parseInt(raw, 10);
    if (Number.isFinite(n) && n > 0) return n;
  }
  return null;
}

export default {
  name: 'SpareDataTable',
  components: {
    TableColumnFilter,
    TableColumnManager,
  },
  props: {
    tableKey: { type: String, required: true },
    items: { type: Array, default: () => [] },
    headers: { type: Array, required: true },
    loading: { type: [Boolean, String], default: false },
    color: { type: String, default: '#2563EB' },
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    icon: { type: String, default: 'mdi-tools' },
    itemKey: { type: String, default: 'id' },
    selectable: { type: Boolean, default: false },
    selected: { type: Array, default: () => [] },
    expandable: { type: Boolean, default: false },
    search: { type: String, default: undefined },
    searchPlaceholder: { type: String, default: '' },
    searchFields: { type: Array, default: null },
    getColumnValue: { type: Function, default: null },
    getSortValue: { type: Function, default: null },
    getExportValue: { type: Function, default: null },
    getSearchText: { type: Function, default: null },
    isRowSelectable: { type: Function, default: null },
    rowClass: { type: Function, default: null },
    showFooter: { type: Boolean, default: false },
    footerTotals: { type: Object, default: () => ({}) },
    itemsPerPage: { type: Number, default: 15 },
    itemsPerPageOptions: { type: Array, default: () => [10, 15, 25, 50, -1] },
    totalRecordsCount: { type: Number, default: null },
    externalFilterCount: { type: Number, default: 0 },
    emptyIcon: { type: String, default: 'mdi-tools' },
    emptyTitle: { type: String, default: '' },
    emptyDescription: { type: String, default: '' },
    exportFilename: { type: String, default: '' },
    defaultDensity: { type: String, default: 'compact' },
    skeletonRows: { type: Number, default: 6 },
    maxHeight: { type: String, default: 'calc(100vh - 340px)' },
    actionsWidth: { type: [Number, String], default: null },
    showToolbar: { type: Boolean, default: true },
    showPagination: { type: Boolean, default: true },
    showExport: { type: Boolean, default: true },
    showColumnManager: { type: Boolean, default: true },
    showExpandView: { type: Boolean, default: true },
    fullscreenInDialog: { type: Boolean, default: false },
  },
  emits: [
    'update:selected',
    'update:search',
    'clear-filters',
    'row-click',
    'filtered-items-change',
    'expanded-change',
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
      tableDensity: this.defaultDensity || 'compact',
      expanded: {},
      isExpandedView: false,
      detectedInDialog: false,
      isColResizing: false,
      activeResizeCol: null,
      resizeStartX: 0,
      resizeStartWidth: 0,
      _colResizeRaf: null,
      _colResizeCleanup: null,
      dragCol: null,
      dragOverCol: null,
      currentPage: 1,
      currentPerPage: this.itemsPerPage ?? 15,
    };
  },
  computed: {
    main() {
      return useMain();
    },
    langCode() {
      return this.main?.lang?.short || this.main?.lang?.code || 'fr';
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
    rootCssVars() {
      return {
        '--sp-dt-accent': this.color || '#2563EB',
        '--sp-dt-accent-soft': hexToRgba(this.color, 0.08),
        '--sp-dt-accent-hover': hexToRgba(this.color, 0.05),
        '--sp-dt-accent-border': hexToRgba(this.color, 0.25),
      };
    },
    effectiveActionsWidth() {
      const propW = parseWidthPx(this.actionsWidth);
      if (propW) return propW;
      const actHeader = (this.headers || []).find((h) => h && h.key === 'actions');
      const headerW = parseWidthPx(actHeader?.width);
      return headerW || 144;
    },
    allNormalizedHeaders() {
      const raw = (this.headers || []).filter(Boolean).map((h) => ({
        ...h,
        fixed: Boolean(h.fixed || h.key === 'expand' || h.key === 'actions'),
      }));

      const hasExpand = raw.some((h) => h.key === 'expand');
      const result = [];
      if (this.expandable && !hasExpand) {
        result.push({ title: '', key: 'expand', sortable: false, filterable: false, width: 40, fixed: true });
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
    storageConfigKey() {
      return `blueprintfish_table_config_${this.tableKey || 'default'}`;
    },
    visibleHeaders() {
      const all = this.allNormalizedHeaders;
      const hiddenSet = new Set(this.hiddenColumns || []);
      const pinState = this.pinState || {};

      const leadingFixed = all.filter((h) => h.fixed && h.key === 'expand');
      const trailingFixed = all.filter((h) => h.fixed && h.key === 'actions');
      const otherFixedLeft = all.filter((h) => h.fixed && h.key !== 'expand' && h.key !== 'actions');

      const map = Object.fromEntries(all.map((h) => [h.key, h]));
      const order = Array.isArray(this.columnOrder)
        ? this.columnOrder
        : this.toggleableHeaders.map((h) => h.key);

      const ordered = order
        .filter((k) => map[k] && !map[k].fixed && !hiddenSet.has(k))
        .map((k) => map[k]);

      return [
        ...leadingFixed,
        ...otherFixedLeft,
        ...ordered.filter((h) => pinState[h.key] === 'left'),
        ...ordered.filter((h) => !pinState[h.key]),
        ...ordered.filter((h) => pinState[h.key] === 'right'),
        ...trailingFixed,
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
      for (const h of this.toggleableHeaders) {
        if (h.filterable === false) continue;
        const counts = {};
        const valuesSet = new Set();
        for (let i = 0; i < items.length; i++) {
          const val = this.resolveFilterValue(items[i], h.key);
          if (val && val !== '-' && val !== '—') {
            valuesSet.add(val);
            counts[val] = (counts[val] || 0) + 1;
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
          const val = this.resolveFilterValue(item, key);
          if (!allowedSet.has(val)) return false;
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
          const cmp = this.compareValues(va, vb);
          if (cmp !== 0) {
            return dir === 'asc' ? cmp : -cmp;
          }
        }
        return 0;
      });
    },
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
    normalizedPerPageOptions() {
      return (this.itemsPerPageOptions || [10, 15, 25, 50, -1]).map((opt) => ({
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
    expandedCount() {
      let count = 0;
      for (const k in this.expanded) {
        if (this.expanded[k]) count++;
      }
      return count;
    },
    isAllExpanded() {
      const items = this.sortedItems;
      if (!items.length) return false;
      return items.every((item, idx) => Boolean(this.expanded[this.getRowId(item, idx)]));
    },
    pinStylesBundle() {
      const headers = this.visibleHeaders;
      const pinState = this.pinState || {};
      const colWidths = this.colWidths || {};
      const actionsW = this.effectiveActionsWidth;
      const hasCheckbox = Boolean(this.selectable);
      const hasExpand = headers.some((h) => h.key === 'expand');
      const hasActions = headers.some((h) => h.key === 'actions');

      const leftCols = headers.filter((h) => !h.fixed && pinState[h.key] === 'left');
      const rightCols = headers.filter((h) => !h.fixed && pinState[h.key] === 'right');
      const lastLeftKey = leftCols.length > 0 ? leftCols[leftCols.length - 1].key : null;
      const firstRightKey = rightCols.length > 0 ? rightCols[0].key : null;

      const cellBg = 'var(--table-pin-bg, #ffffff)';
      const thBg = 'var(--table-pin-th-bg, #f8fafc)';
      const leftShadow = 'var(--table-pin-shadow-left, 3px 0 6px -2px rgba(0, 0, 0, 0.12))';
      const rightShadow = 'var(--table-pin-shadow-right, -3px 0 8px -2px rgba(0, 0, 0, 0.12))';

      const th = {};
      const cell = {};
      const tfoot = {};

      let leftOffset = 0;

      if (hasCheckbox) {
        const cbShadow = !hasExpand && !lastLeftKey ? leftShadow : 'none';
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
          background: cellBg,
          width: '50px',
          minWidth: '50px',
          maxWidth: '50px',
          boxShadow: cbShadow,
        };
        tfoot.__checkbox = {
          ...cell.__checkbox,
          background: thBg,
        };
        leftOffset += 50;
      }

      if (hasExpand) {
        const expShadow = !lastLeftKey ? leftShadow : 'none';
        th.expand = {
          position: 'sticky',
          top: '0px',
          left: `${leftOffset}px`,
          zIndex: 7,
          background: thBg,
          width: '40px',
          minWidth: '40px',
          maxWidth: '40px',
          boxShadow: expShadow,
        };
        cell.expand = {
          position: 'sticky',
          left: `${leftOffset}px`,
          zIndex: 3,
          background: cellBg,
          width: '40px',
          minWidth: '40px',
          maxWidth: '40px',
          boxShadow: expShadow,
        };
        tfoot.expand = {
          ...cell.expand,
          background: thBg,
        };
        leftOffset += 40;
      }

      for (let i = 0; i < headers.length; i++) {
        const h = headers[i];
        const key = h.key;
        if (key === 'expand' || key === 'actions') continue;

        const side = pinState[key];
        const explicitW = colWidths[key] || parseWidthPx(h.width);
        const minW = explicitW || parseWidthPx(h.minWidth) || this.getDefaultColWidth(key);

        if (side === 'left') {
          const w = explicitW || this.getDefaultColWidth(key);
          const shadow = key === lastLeftKey ? leftShadow : 'none';
          th[key] = {
            position: 'sticky',
            top: '0px',
            left: `${leftOffset}px`,
            zIndex: 6,
            background: thBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          cell[key] = {
            position: 'sticky',
            left: `${leftOffset}px`,
            zIndex: 2,
            background: cellBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          tfoot[key] = {
            ...cell[key],
            background: thBg,
          };
          leftOffset += w;
        } else if (!side) {
          const styleObj = explicitW
            ? { width: `${explicitW}px`, minWidth: `${explicitW}px`, maxWidth: `${explicitW}px` }
            : { minWidth: `${minW}px` };
          th[key] = {
            position: 'sticky',
            top: '0px',
            zIndex: 4,
            background: thBg,
            ...styleObj,
          };
          cell[key] = { ...styleObj };
          tfoot[key] = { ...styleObj };
        }
      }

      let rightOffset = 0;
      if (hasActions) {
        const actShadow = !firstRightKey ? rightShadow : 'none';
        th.actions = {
          position: 'sticky',
          top: '0px',
          right: '0px',
          zIndex: 7,
          background: thBg,
          width: `${actionsW}px`,
          minWidth: `${actionsW}px`,
          maxWidth: `${actionsW}px`,
          boxShadow: actShadow,
        };
        cell.actions = {
          position: 'sticky',
          right: '0px',
          zIndex: 3,
          background: cellBg,
          width: `${actionsW}px`,
          minWidth: `${actionsW}px`,
          maxWidth: `${actionsW}px`,
          boxShadow: actShadow,
        };
        tfoot.actions = {
          ...cell.actions,
          background: thBg,
        };
        rightOffset += actionsW;
      }

      for (let i = headers.length - 1; i >= 0; i--) {
        const h = headers[i];
        const key = h.key;
        if (key === 'expand' || key === 'actions') continue;
        if (pinState[key] === 'right') {
          const w = colWidths[key] || parseWidthPx(h.width) || this.getDefaultColWidth(key);
          const shadow = key === firstRightKey ? rightShadow : 'none';
          th[key] = {
            position: 'sticky',
            top: '0px',
            right: `${rightOffset}px`,
            zIndex: 6,
            background: thBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          cell[key] = {
            position: 'sticky',
            right: `${rightOffset}px`,
            zIndex: 2,
            background: cellBg,
            width: `${w}px`,
            minWidth: `${w}px`,
            maxWidth: `${w}px`,
            boxShadow: shadow,
          };
          tfoot[key] = {
            ...cell[key],
            background: thBg,
          };
          rightOffset += w;
        }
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
  },
  watch: {
    tableKey() {
      this.loadTableConfig();
    },
    toggleableKeysSignature() {
      this.reconcileColumnOrder();
    },
    itemsPerPage(val) {
      this.currentPerPage = val ?? 15;
      this.currentPage = 1;
    },
    items() {
      this.pruneSelectedIds();
    },
    effectiveSearch() {
      this.currentPage = 1;
    },
    colFilters: {
      deep: true,
      handler() {
        this.currentPage = 1;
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
    this.detectedInDialog = Boolean(this.$el?.closest?.('.v-overlay__content'));
    this.loadTableConfig();
    window.addEventListener('keydown', this.handleTableGlobalKeydown, true);
  },
  activated() {
    this.detectedInDialog = Boolean(this.$el?.closest?.('.v-overlay__content'));
    window.addEventListener('keydown', this.handleTableGlobalKeydown, true);
  },
  deactivated() {
    window.removeEventListener('keydown', this.handleTableGlobalKeydown, true);
    this.cleanupResizeListeners();
    this.exitExpandedView();
  },
  beforeUnmount() {
    window.removeEventListener('keydown', this.handleTableGlobalKeydown, true);
    this.cleanupResizeListeners();
    this.exitExpandedView();
  },
  methods: {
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
      const parsed = parseWidthPx(h?.width);
      if (parsed) return parsed;
      if (key === 'name' || key === 'spare_part' || key === 'context') return 210;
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
      if (
        ['reference', 'category', 'type', 'code', 'parts_count', 'status', 'stock_status', 'condition'].includes(k) ||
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
    resolveDisplayValue(item, key) {
      if (typeof this.getColumnValue === 'function') {
        const v = this.getColumnValue(item, key);
        if (v !== undefined && v !== null && v !== '') return String(v);
      }
      const raw = item ? item[key] : null;
      if (raw == null || raw === '') return '—';
      if (Array.isArray(raw)) {
        return raw.map((el) => (el && typeof el === 'object' ? (el.name || el.reference || el.title || '') : String(el))).filter(Boolean).join(', ') || '—';
      }
      if (typeof raw === 'object') {
        return (
          raw[`name_${this.langCode}`] ||
          raw.name_fr ||
          raw.name_en ||
          raw.name ||
          raw.reference ||
          raw.title ||
          '—'
        );
      }
      return String(raw);
    },
    resolveFilterValue(item, key) {
      const text = this.resolveDisplayValue(item, key);
      return text === '—' ? '-' : text;
    },
    resolveComparableSortValue(item, key) {
      if (typeof this.getSortValue === 'function') {
        const custom = this.getSortValue(item, key);
        if (custom !== undefined) return custom;
      }
      const raw = item ? item[key] : null;
      if (typeof raw === 'number' || typeof raw === 'boolean') return raw;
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
      const emptyA = va === null || va === undefined || va === '' || va === '—' || va === '-';
      const emptyB = vb === null || vb === undefined || vb === '' || vb === '—' || vb === '-';
      if (emptyA && emptyB) return 0;
      if (emptyA) return 1;
      if (emptyB) return -1;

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
          if (val !== null && val !== undefined) chunks.push(String(val));
        }
      }
      for (const h of this.toggleableHeaders) {
        chunks.push(this.resolveDisplayValue(item, h.key));
      }
      for (const extraKey of ['reference', 'oem_reference', 'barcode', 'name', 'brand', 'bin_location', 'machine_compatibility', 'work_order_ref', 'recipient_name', 'machine_name', 'reason', 'code']) {
        if (item[extraKey] !== undefined && item[extraKey] !== null) {
          chunks.push(String(item[extraKey]));
        }
      }
      return chunks.join(' ').toLowerCase();
    },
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
    onColFilterChange() {
      this.currentPage = 1;
    },
    clearAllFilters() {
      this.internalSearch = '';
      this.$emit('update:search', '');
      this.colFilters = {};
      this.currentPage = 1;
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
      this.expanded = { ...this.expanded, [id]: nextVal };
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
    // Sorting (Single + Multi-sort)
    toggleSort(key, event) {
      const isMulti = Boolean(event && (event.shiftKey || event.ctrlKey || event.metaKey));
      const next = [...(this.colSorts || [])];
      const i = next.findIndex((s) => s.key === key);

      if (i === -1) {
        if (isMulti) {
          next.push({ key, dir: 'asc' });
        } else {
          this.colSorts = [{ key, dir: 'asc' }];
          this.saveTableConfig();
          return;
        }
      } else if (next[i].dir === 'asc') {
        next[i] = { ...next[i], dir: 'desc' };
      } else {
        next.splice(i, 1);
      }
      this.colSorts = next;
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
      const next = { ...(this.pinState || {}) };
      if (!side || side === 'none') {
        delete next[key];
      } else {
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
    onDragStart(key, e) {
      if (this.isColResizing) {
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
      if (!this.dragCol || this.dragCol === key) return;
      e.preventDefault();
      this.dragOverCol = key;
    },
    onDragLeave(key) {
      if (this.dragOverCol === key) {
        this.dragOverCol = null;
      }
    },
    onDrop(targetKey) {
      const fromKey = this.dragCol;
      if (fromKey && targetKey && fromKey !== targetKey) {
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
    // Column Resizing
    cleanupResizeListeners() {
      if (this._colResizeRaf !== null) {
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
      e.preventDefault();
      e.stopPropagation();

      this.cleanupResizeListeners();

      this.isColResizing = true;
      this.activeResizeCol = key;
      this.resizeStartX = e.pageX || e.clientX;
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
        const currentX = moveEvent.pageX || moveEvent.clientX;
        const delta = currentX - this.resizeStartX;
        pendingWidth = Math.max(70, Math.min(600, Math.round(this.resizeStartWidth + delta)));
        if (this._colResizeRaf === null) {
          this._colResizeRaf = window.requestAnimationFrame(() => {
            this._colResizeRaf = null;
            if (!this.isColResizing) return;
            applyPendingWidth();
          });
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
    // Fullscreen Workspace Mode
    handleTableGlobalKeydown(e) {
      if (e.key === 'Escape' && this.isExpandedView) {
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
        this.detectedInDialog = Boolean(this.$el?.closest?.('.v-overlay__content'));
        this.isExpandedView = true;
        document.body.classList.add('table-expanded-active');
        document.documentElement.classList.add('table-expanded-active');
        document.body.style.overflow = 'hidden';
        this.$nextTick(() => window.dispatchEvent(new Event('resize')));
      }
    },
    exitExpandedView() {
      if (this.isExpandedView) {
        this.isExpandedView = false;
        document.body.classList.remove('table-expanded-active');
        document.documentElement.classList.remove('table-expanded-active');
        document.body.style.overflow = '';
        this.$nextTick(() => window.dispatchEvent(new Event('resize')));
      }
    },
    // Density Switcher
    setTableDensity(density) {
      if (!['comfortable', 'compact', 'dense'].includes(density)) return;
      this.tableDensity = density;
      this.saveTableConfig();
      this.$nextTick(() => window.dispatchEvent(new Event('resize')));
    },
    // Export XLSX & CSV
    resolveExportCellText(item, key) {
      if (typeof this.getExportValue === 'function') {
        const v = this.getExportValue(item, key);
        if (v !== undefined && v !== null) return String(v);
      }
      return this.resolveDisplayValue(item, key);
    },
    async exportTableToExcel(filename, customItems) {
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
        console.error('[SpareDataTable] Excel export failed:', e);
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('error') || 'Export failed',
            color: 'error',
          });
        }
      }
    },
    exportTableToCsv(filename, customItems) {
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
        console.error('[SpareDataTable] CSV export failed:', e);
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
      return this.exportTableToExcel(null, this.selectedItems);
    },
    exportSelectedToCsv() {
      this.exportTableToCsv(null, this.selectedItems);
    },
    // LocalStorage Persistence
    reconcileColumnOrder() {
      const validKeys = this.toggleableHeaders.map((h) => h.key);
      const validSet = new Set(validKeys);
      const current = Array.isArray(this.columnOrder) ? this.columnOrder.filter((k) => validSet.has(k)) : [];
      validKeys.forEach((k) => {
        if (!current.includes(k)) current.push(k);
      });
      this.columnOrder = current;
      this.hiddenColumns = (this.hiddenColumns || []).filter((k) => validSet.has(k));
    },
    saveTableConfig() {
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
        console.error('[SpareDataTable] Failed to save table config:', e);
      }
    },
    loadTableConfig() {
      const defaultOrder = this.toggleableHeaders.map((h) => h.key);
      const validSet = new Set(defaultOrder);
      try {
        const raw = localStorage.getItem(this.storageConfigKey);
        if (!raw) {
          this.columnOrder = defaultOrder;
          this.colWidths = {};
          this.pinState = {};
          this.hiddenColumns = [];
          this.colSorts = [];
          this.tableDensity = ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
            ? this.defaultDensity
            : 'compact';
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
          this.hiddenColumns = [];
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
          this.tableDensity = ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
            ? this.defaultDensity
            : 'compact';
        }
      } catch (e) {
        console.error('[SpareDataTable] Failed to load table config:', e);
        this.columnOrder = defaultOrder;
        this.colWidths = {};
        this.pinState = {};
        this.hiddenColumns = [];
        this.colSorts = [];
        this.tableDensity = 'compact';
      }
    },
    resetTableConfig() {
      try {
        localStorage.removeItem(this.storageConfigKey);
        this.columnOrder = this.toggleableHeaders.map((h) => h.key);
        this.colWidths = {};
        this.pinState = {};
        this.hiddenColumns = [];
        this.colSorts = [];
        this.tableDensity = ['comfortable', 'compact', 'dense'].includes(this.defaultDensity)
          ? this.defaultDensity
          : 'compact';
        this.saveTableConfig();
        if (this.main?.add_snackbar) {
          this.main.add_snackbar({
            show: true,
            message: this.$t('table_config_reset_success'),
            color: 'info',
          });
        }
        this.$nextTick(() => window.dispatchEvent(new Event('resize')));
      } catch (e) {
        console.error('[SpareDataTable] Failed to reset table config:', e);
      }
    },
  },
};
</script>

<style scoped>
.sp-dt-root {
  font-family: 'Inter', sans-serif;
}

.sp-dt-toolbar {
  background: rgba(var(--v-theme-surface), 0.95);
  border: 1px solid var(--sp-dt-accent-border, rgba(37, 99, 235, 0.22));
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
}

.sp-dt-search-field {
  max-width: 300px;
}

.sp-dt-action-btn {
  font-weight: 600;
  letter-spacing: 0.2px;
}

.sp-dt-active-sorts-strip {
  background: var(--sp-dt-accent-soft, rgba(37, 99, 235, 0.08));
  border: 1px dashed var(--sp-dt-accent-border, rgba(37, 99, 235, 0.3));
}

.sp-dt-table-wrap {
  overflow: auto;
  max-height: calc(100vh - 340px);
  border-radius: 12px;
  border: 1px solid rgba(var(--v-border-color), 0.12);
  background: rgb(var(--v-theme-surface));
  scrollbar-width: thin !important;
  scrollbar-color: rgba(0, 0, 0, 0.12) transparent !important;
}
.sp-dt-table-wrap:hover {
  scrollbar-color: rgba(0, 0, 0, 0.32) transparent !important;
}
.sp-dt-table-wrap::-webkit-scrollbar {
  width: 4px !important;
  height: 4px !important;
}
.sp-dt-table-wrap::-webkit-scrollbar-button {
  display: none !important;
  width: 0 !important;
  height: 0 !important;
}
.sp-dt-table-wrap::-webkit-scrollbar-track {
  background: transparent !important;
  margin: 2px 0 !important;
}
.sp-dt-table-wrap::-webkit-scrollbar-corner {
  background: transparent !important;
}
.sp-dt-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(0, 0, 0, 0.12) !important;
  border-radius: 999px !important;
}
.sp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
.sp-dt-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(0, 0, 0, 0.32) !important;
}

:deep(.v-theme--dark) .sp-dt-table-wrap,
.v-theme--dark .sp-dt-table-wrap {
  scrollbar-color: rgba(255, 255, 255, 0.12) transparent !important;
}
:deep(.v-theme--dark) .sp-dt-table-wrap:hover,
.v-theme--dark .sp-dt-table-wrap:hover {
  scrollbar-color: rgba(255, 255, 255, 0.32) transparent !important;
}
:deep(.v-theme--dark) .sp-dt-table-wrap::-webkit-scrollbar-thumb,
.v-theme--dark .sp-dt-table-wrap::-webkit-scrollbar-thumb {
  background: rgba(255, 255, 255, 0.12) !important;
}
:deep(.v-theme--dark) .sp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
:deep(.v-theme--dark) .sp-dt-table-wrap::-webkit-scrollbar-thumb:hover,
.v-theme--dark .sp-dt-table-wrap:hover::-webkit-scrollbar-thumb,
.v-theme--dark .sp-dt-table-wrap::-webkit-scrollbar-thumb:hover {
  background: rgba(255, 255, 255, 0.32) !important;
}

.sp-dt-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
  font-size: 13px;
  table-layout: fixed;
}

.sp-dt-thead {
  position: sticky;
  top: 0;
  z-index: 4;
  background: var(--table-pin-th-bg, #f8fafc);
}

.sp-dt-th {
  position: sticky;
  top: 0;
  padding: 8px 8px;
  text-align: center;
  white-space: nowrap;
  border-bottom: 2px solid rgba(var(--v-border-color), 0.12);
  background: var(--table-pin-th-bg, #f8fafc);
  transition: background 0.15s ease;
  overflow: hidden;
  box-sizing: border-box;
}

.sp-dt-th-actions {
  text-align: center !important;
  overflow: visible !important;
}

.sp-dt-td {
  padding: 8px 10px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.06);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  box-sizing: border-box;
  vertical-align: middle;
}

.sp-dt-td-actions {
  overflow: visible !important;
  text-overflow: clip !important;
  padding: 4px 6px !important;
  white-space: nowrap !important;
}

.sp-dt-col-resizer {
  position: absolute;
  top: 0;
  right: 0;
  width: 6px;
  height: 100%;
  cursor: col-resize;
  user-select: none;
  z-index: 6;
  background: transparent;
  transition: background 0.15s ease;
}

.sp-dt-col-resizer:hover,
.sp-dt-col-resizer-active {
  background: var(--sp-dt-accent, #2563EB) !important;
  width: 3px !important;
}

.sp-dt-th-pin-btn {
  opacity: 0.65;
  transition: opacity 0.15s ease;
}
.sp-dt-th-pin-btn:hover {
  opacity: 1;
}

.sp-dt-col-pin {
  position: sticky !important;
  z-index: 2 !important;
  background: var(--table-pin-bg, #ffffff) !important;
}

.sp-dt-th-pin {
  position: sticky !important;
  top: 0 !important;
  z-index: 6 !important;
  background: var(--table-pin-th-bg, #f8fafc) !important;
}

:deep(.v-theme--dark) .sp-dt-col-pin,
:deep(.v-theme--dark) .sp-dt-th-pin,
.v-theme--dark .sp-dt-col-pin,
.v-theme--dark .sp-dt-th-pin {
  background: var(--table-pin-bg, #1e293b) !important;
  color: #f1f5f9 !important;
}

.sp-dt-th-dragover {
  background: var(--sp-dt-accent-soft, rgba(37, 99, 235, 0.1)) !important;
}

.sp-dt-th-inner {
  display: flex;
  align-items: center;
  gap: 2px;
}

.sp-dt-th-title {
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.3px;
  opacity: 0.78;
}

.sp-dt-drag-handle {
  cursor: grab;
  opacity: 0.5;
  transition: opacity 0.15s ease;
}
.sp-dt-drag-handle:hover {
  opacity: 1;
}

.sp-dt-sort-badge {
  font-size: 9px;
  color: #fff;
  border-radius: 50%;
  width: 14px;
  height: 14px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  font-weight: 700;
}

.sp-dt-row {
  transition: background-color 0.14s ease;
}

.sp-dt-row:hover {
  background: var(--sp-dt-accent-hover, rgba(37, 99, 235, 0.04));
}

.sp-dt-row-selected {
  background: var(--sp-dt-accent-soft, rgba(37, 99, 235, 0.08));
}

.sp-dt-row-expanded {
  background: var(--sp-dt-accent-soft, rgba(37, 99, 235, 0.06));
}

.sp-dt-expand-content {
  padding: 12px 20px;
  background: rgba(var(--v-border-color), 0.03);
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
}

.sp-dt-tfoot td {
  padding: 10px 10px;
  border-top: 2px solid var(--sp-dt-accent-border, rgba(37, 99, 235, 0.25));
  background: var(--table-pin-th-bg, #f8fafc);
  color: var(--sp-dt-accent, #2563EB);
  font-size: 13px;
}

:deep(.v-theme--dark) .sp-dt-tfoot td,
.v-theme--dark .sp-dt-tfoot td {
  background: var(--table-pin-th-bg, #1e293b);
  color: #93c5fd !important;
}

.sp-dt-pagination {
  background: rgba(var(--v-theme-surface), 0.95);
  border: 1px solid rgba(var(--v-border-color), 0.1);
}

/* Fullscreen Expanded Workspace Mode */
.sp-dt-fullscreen-mode {
  position: fixed !important;
  top: var(--v-layout-top, 64px) !important;
  left: var(--v-layout-left, 64px) !important;
  right: 0 !important;
  bottom: 0 !important;
  width: auto !important;
  height: auto !important;
  z-index: 1000 !important;
  background: rgb(var(--v-theme-surface)) !important;
  display: flex !important;
  flex-direction: column !important;
  padding: 12px 16px !important;
  box-sizing: border-box !important;
  overflow: hidden !important;
  border-radius: 0 !important;
}

.sp-dt-fullscreen-in-dialog {
  top: 0 !important;
  left: 0 !important;
  z-index: 2600 !important;
}

.sp-dt-fullscreen-mode .sp-dt-table-wrap {
  flex: 1 1 0% !important;
  height: 100% !important;
  max-height: none !important;
  overflow: auto !important;
}

.sp-dt-fullscreen-header {
  background: rgba(var(--v-theme-surface), 0.98);
  border: 1px solid var(--sp-dt-accent-border, rgba(37, 99, 235, 0.25));
  box-shadow: 0 2px 12px rgba(15, 23, 42, 0.08);
  flex-shrink: 0;
}

/* Density Controls */
.density-comfortable .sp-dt-td {
  padding: 11px 10px !important;
  font-size: 13px !important;
}
.density-comfortable .sp-dt-th {
  padding: 10px 8px !important;
}
.density-compact .sp-dt-td {
  padding: 7px 8px !important;
  font-size: 12px !important;
}
.density-compact .sp-dt-th {
  padding: 8px 8px !important;
}
.density-dense .sp-dt-td {
  padding: 4px 6px !important;
  font-size: 11.5px !important;
}
.density-dense .sp-dt-th {
  padding: 5px 6px !important;
}
.density-dense :deep(.v-chip) {
  height: 18px !important;
  font-size: 10px !important;
  padding: 0 6px !important;
}
.density-dense .sp-dt-td-actions :deep(.v-btn) {
  width: 24px !important;
  height: 24px !important;
  min-width: 24px !important;
  min-height: 24px !important;
}
</style>
