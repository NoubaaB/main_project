<template>
  <v-card class="fm-card" elevation="0">
    <!-- Hero Header -->
    <div class="fm-hero">
      <div class="fm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="fm-hero-icon">
            <v-icon size="28" color="white">mdi-fish</v-icon>
          </div>
          <div>
            <div class="fm-hero-title">{{ $t('fish_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('manage_fish_families_types') }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Toolbar with SegmentedPillToggle (Activity Breakdown style) -->
    <div class="fm-toolbar-card mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <div class="d-flex flex-wrap align-center ga-3">
        <SegmentedPillToggle
          v-model="activeTab"
          :items="[
            { value: 'families', label: $t('fish_families'), icon: 'mdi-family-tree', badge: families.length },
            { value: 'types', label: $t('fish_types'), icon: 'mdi-fish', badge: filteredTypes.length },
            { value: 'process_types', label: $t('process_types'), icon: 'mdi-cog-outline', badge: processTypes.length }
          ]"
          color="#1565C0"
        />
      </div>
    </div>

    <v-card-text class="pa-4">
      <v-window v-model="activeTab">
        <!-- ============= FISH FAMILIES TAB ============= -->
        <v-window-item value="families">
          <div class="param-top-toolbar d-flex align-center justify-space-between mb-4 flex-wrap ga-3">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-chip size="small" variant="tonal" color="#1565C0" class="font-weight-bold fnm-currency-num px-3" rounded="lg">
                <v-icon start size="14">mdi-family-tree</v-icon>
                {{ filteredFamilies.length }} {{ $t('records') }}
              </v-chip>
              <v-btn v-if="hasActiveFamilyFilters" variant="tonal" color="warning" rounded="lg" size="small" prepend-icon="mdi-filter-off" @click="familyColumnFilters = {}">{{ $t('clear_filters') }}</v-btn>
            </div>
            <v-btn color="#1565C0" variant="flat" rounded="xl" height="38" prepend-icon="mdi-plus" class="param-add-btn text-white text-capitalize font-weight-bold px-4" @click="openFamilyDialog(null)">{{ $t('add_fish_family') }}</v-btn>
          </div>

          <v-data-table :headers="familyHeaders" :items="filteredFamilies" :loading="loadingFamilies ? '#1565C0' : false" :multi-sort="true" density="comfortable" class="rounded-xl param-table" hover>
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'fish-fam-skel-' + r" class="app-skeleton-table-row">
                <td v-for="col in familyHeaders" :key="'fish-fam-c-' + col.key + '-' + r" class="pa-3 text-center">
                  <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                    <v-skeleton-loader v-for="a in 2" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="col.key === 'fish_types_count'"
                    type="chip"
                    width="76"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="col.key === 'name_fr' ? (r % 2 === 0 ? 120 : 104) : (r % 3 === 0 ? 115 : 98)"
                    class="app-skel-cell mx-auto"
                  />
                </td>
              </tr>
            </template>
            <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
              <tr>
                <th v-for="col in columns" :key="col.key" class="param-th" :style="col.width ? { width: col.width } : {}">
                  <div class="param-th-label" @click="col.sortable !== false ? toggleSort(col) : null" :style="{ cursor: col.sortable !== false ? 'pointer' : 'default' }">
                    {{ col.title }}
                    <v-icon v-if="isSorted(col)" size="14" class="ms-1">{{ getSortIcon(col) }}</v-icon>
                  </div>
                </th>
              </tr>
              <tr class="param-filter-row">
                <th v-for="col in columns" :key="col.key + '-f'" class="param-filter-th" :style="col.width ? { width: col.width } : {}">
                  <v-autocomplete v-if="col.key !== 'actions'" v-model="familyColumnFilters[col.key]" :items="getFamilyColumnOptions(col.key)" density="compact" variant="outlined" color="#1565C0" class="param-filter-input" style="color:#1565C0" hide-details clearable multiple chips closable-chips :placeholder="$t('filter')">
                    <template #chip="{ item, props }"><v-chip v-bind="props" size="x-small" color="#1565C0" variant="tonal" closable>{{ item.title }}</v-chip></template>
                  </v-autocomplete>
                </th>
              </tr>
            </template>
            <template v-slot:[`item.fish_types_count`]="{ item }"><v-chip color="#1565C0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.fish_types_count || 0 }}</v-chip></template>
            <template v-slot:[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openFamilyDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteFamily(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </v-data-table>
        </v-window-item>

        <!-- ============= FISH TYPES TAB ============= -->
        <v-window-item value="types">
          <div class="param-top-toolbar d-flex align-center justify-space-between mb-4 flex-wrap ga-3">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-chip size="small" variant="tonal" color="#1565C0" class="font-weight-bold fnm-currency-num px-3" rounded="lg">
                <v-icon start size="14">mdi-fish</v-icon>
                {{ filteredTypes.length }} {{ $t('records') }}
              </v-chip>
              <v-btn v-if="hasActiveTypeFilters" variant="tonal" color="warning" rounded="lg" size="small" prepend-icon="mdi-filter-off" @click="typeColumnFilters = {}">{{ $t('clear_filters') }}</v-btn>
            </div>
            <v-btn color="#1565C0" variant="flat" rounded="xl" height="38" prepend-icon="mdi-plus" class="param-add-btn text-white text-capitalize font-weight-bold px-4" @click="openTypeDialog(null)">{{ $t('add_fish_type') }}</v-btn>
          </div>

          <v-data-table :headers="typeHeaders" :items="filteredTypes" :loading="loadingTypes ? '#1565C0' : false" :multi-sort="true" density="comfortable" class="rounded-xl param-table" hover>
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'fish-type-skel-' + r" class="app-skeleton-table-row">
                <td v-for="col in typeHeaders" :key="'fish-type-c-' + col.key + '-' + r" class="pa-3 text-center">
                  <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                    <v-skeleton-loader v-for="a in 3" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="col.key === 'image'"
                    type="avatar"
                    width="32"
                    height="32"
                    class="app-skel-cell app-skel-square-avatar mx-auto"
                  />
                  <div v-else-if="col.key === 'productivity_color'" class="d-flex align-center justify-center ga-2">
                    <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell" />
                    <v-skeleton-loader type="text" width="56" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="col.key === 'type'"
                    type="chip"
                    width="78"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else-if="col.key === 'fish_family' || col.key === 'fish_process_type'"
                    type="chip"
                    :width="r % 2 === 0 ? 102 : 90"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="col.key === 'name_in_invoice' ? (r % 2 === 0 ? 126 : 108) : (r % 2 === 0 ? 112 : 96)"
                    class="app-skel-cell mx-auto"
                  />
                </td>
              </tr>
            </template>
            <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
              <tr>
                <th v-for="col in columns" :key="col.key" class="param-th" :style="col.width ? { width: col.width } : {}">
                  <div class="param-th-label" @click="col.sortable !== false ? toggleSort(col) : null" :style="{ cursor: col.sortable !== false ? 'pointer' : 'default' }">
                    {{ col.title }}
                    <v-icon v-if="isSorted(col)" size="14" class="ms-1">{{ getSortIcon(col) }}</v-icon>
                  </div>
                </th>
              </tr>
              <tr class="param-filter-row">
                <th v-for="col in columns" :key="col.key + '-f'" class="param-filter-th" :style="col.width ? { width: col.width } : {}">
                  <v-autocomplete v-if="col.key !== 'actions'" v-model="typeColumnFilters[col.key]" :items="getTypeColumnOptions(col.key)" density="compact" variant="outlined" color="#1565C0" class="param-filter-input" style="color:#1565C0" hide-details clearable multiple chips closable-chips :placeholder="$t('filter')">
                    <template #chip="{ item, props }"><v-chip v-bind="props" size="x-small" color="#1565C0" variant="tonal" closable>{{ item.title }}</v-chip></template>
                  </v-autocomplete>
                </th>
              </tr>
            </template>
            <template v-slot:[`item.type`]="{ item }">
              <v-chip v-if="item.type" size="small" variant="tonal" :color="item.type === 'fresh' ? 'teal' : 'blue'">{{ $t(item.type) }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template v-slot:[`item.fish_family`]="{ item }">
              <v-chip v-if="item.fish_family" color="teal" size="small" variant="tonal">{{ item.fish_family['name_' + main.lang.short] || item.fish_family.name_en }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template v-slot:[`item.fish_process_type`]="{ item }">
              <v-chip v-if="item.fish_process_type" size="small" variant="tonal" :color="item.productivity_color || 'info'">{{ item.fish_process_type.name }}</v-chip>
              <span v-else class="text-grey">-</span>
            </template>
            <template v-slot:[`item.productivity_color`]="{ item }">
              <div v-if="item.productivity_color" class="d-flex align-center justify-center">
                <div class="fm-color-dot" :style="{ background: item.productivity_color }"></div>
                <span class="text-caption ml-1 fnm-currency-num">{{ item.productivity_color }}</span>
              </div>
              <span v-else class="text-grey">-</span>
            </template>
            <template v-slot:[`item.image`]="{ item }">
              <v-avatar v-if="item.image" size="32" rounded="lg"><v-img :src="item.image" :alt="item.name_en" cover></v-img></v-avatar>
              <span v-else class="text-grey">-</span>
            </template>
            <template v-slot:[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('wap_config')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="openWapDialog(item)">
                      <v-icon size="15">mdi-calculator</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openTypeDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteType(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </v-data-table>
        </v-window-item>

        <!-- ============= PROCESS TYPES TAB ============= -->
        <v-window-item value="process_types">
          <div class="param-top-toolbar d-flex align-center justify-space-between mb-4 flex-wrap ga-3">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-chip size="small" variant="tonal" color="#1565C0" class="font-weight-bold fnm-currency-num px-3" rounded="lg">
                <v-icon start size="14">mdi-cog-outline</v-icon>
                {{ filteredProcessTypes.length }} {{ $t('records') }}
              </v-chip>
              <v-btn v-if="hasActiveProcessFilters" variant="tonal" color="warning" rounded="lg" size="small" prepend-icon="mdi-filter-off" @click="processColumnFilters = {}">{{ $t('clear_filters') }}</v-btn>
            </div>
            <v-btn color="#1565C0" variant="flat" rounded="xl" height="38" prepend-icon="mdi-plus" class="param-add-btn text-white text-capitalize font-weight-bold px-4" @click="openProcessDialog(null)">{{ $t('add_process_type') }}</v-btn>
          </div>

          <v-data-table :headers="processHeaders" :items="filteredProcessTypes" :loading="loadingProcessTypes ? '#1565C0' : false" :multi-sort="true" density="comfortable" class="rounded-xl param-table" hover>
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'fish-proc-skel-' + r" class="app-skeleton-table-row">
                <td v-for="col in processHeaders" :key="'fish-proc-c-' + col.key + '-' + r" class="pa-3 text-center">
                  <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                    <v-skeleton-loader v-for="a in 2" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="col.key === 'fish_types_count'"
                    type="chip"
                    width="76"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="col.key === 'description' ? (r % 2 === 0 ? 160 : 136) : (r % 2 === 0 ? 118 : 102)"
                    class="app-skel-cell mx-auto"
                  />
                </td>
              </tr>
            </template>
            <template v-slot:headers="{ columns, isSorted, getSortIcon, toggleSort }">
              <tr>
                <th v-for="col in columns" :key="col.key" class="param-th" :style="col.width ? { width: col.width } : {}">
                  <div class="param-th-label" @click="col.sortable !== false ? toggleSort(col) : null" :style="{ cursor: col.sortable !== false ? 'pointer' : 'default' }">
                    {{ col.title }}
                    <v-icon v-if="isSorted(col)" size="14" class="ms-1">{{ getSortIcon(col) }}</v-icon>
                  </div>
                </th>
              </tr>
              <tr class="param-filter-row">
                <th v-for="col in columns" :key="col.key + '-f'" class="param-filter-th" :style="col.width ? { width: col.width } : {}">
                  <v-autocomplete v-if="col.key !== 'actions'" v-model="processColumnFilters[col.key]" :items="getProcessColumnOptions(col.key)" density="compact" variant="outlined" color="#1565C0" class="param-filter-input" style="color:#1565C0" hide-details clearable multiple chips closable-chips :placeholder="$t('filter')">
                    <template #chip="{ item, props }"><v-chip v-bind="props" size="x-small" color="#1565C0" variant="tonal" closable>{{ item.title }}</v-chip></template>
                  </v-autocomplete>
                </th>
              </tr>
            </template>
            <template v-slot:[`item.fish_types_count`]="{ item }"><v-chip color="#1565C0" size="small" variant="tonal" class="fnm-currency-num font-weight-bold">{{ item.fish_types_count || 0 }}</v-chip></template>
            <template v-slot:[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#1565C0" class="param-action-btn" @click="openProcessDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteProcess(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </v-data-table>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- ============= FAMILY DIALOG ============= -->
    <v-dialog v-model="familyDialog" max-width="520" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-family-tree</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingFamily ? $t('edit_fish_family') : $t('add_fish_family') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_families') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="familyDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12"><v-text-field v-model="familyForm.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-text-field v-model="familyForm.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
            <v-col cols="12"><v-text-field v-model="familyForm.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field></v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="familyDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveFamily" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= FISH TYPE DIALOG ============= -->
    <v-dialog v-model="typeDialog" max-width="720" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-fish</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingType ? $t('edit_fish_type') : $t('add_fish_type') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_types') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="typeDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-row dense>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_fr" :label="$t('name_fr')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_en" :label="$t('name_en')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field v-model="typeForm.name_es" :label="$t('name_es')" prepend-inner-icon="mdi-translate" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.name_in_invoice" :label="$t('name_in_invoice')" prepend-inner-icon="mdi-receipt-text-outline" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.scientific_name" :label="$t('scientific_name')" prepend-inner-icon="mdi-dna" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="typeForm.fish_family_id"
                :items="families"
                :item-title="familyTitle"
                item-value="id"
                :label="$t('select_family')"
                prepend-inner-icon="mdi-family-tree"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" color="#1565C0" variant="tonal">{{ item.title }}</v-chip>
                </template>
              </v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="typeForm.type"
                :items="fishTypeOptions"
                item-title="label"
                item-value="value"
                :label="$t('fish_category_type')"
                prepend-inner-icon="mdi-shape-outline"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" :color="item.raw.value === 'fresh' ? 'teal' : 'blue'" variant="tonal">{{ item.title }}</v-chip>
                </template>
              </v-autocomplete>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.process" :label="$t('fish_process')" prepend-inner-icon="mdi-cogs" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto"></v-text-field>
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field v-model="typeForm.image" :label="$t('image_url')" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" prepend-inner-icon="mdi-image-outline"></v-text-field>
            </v-col>
            <v-col cols="12">
              <v-textarea v-model="typeForm.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" rows="2"></v-textarea>
            </v-col>
          </v-row>

          <v-divider class="my-4"></v-divider>

          <!-- Productivity Section -->
          <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center">
            <v-icon color="#1565C0" class="mr-2" size="20">mdi-chart-line</v-icon>
            {{ $t('productivity_type') }}
          </div>

          <v-row dense>
            <v-col cols="12" sm="8">
              <v-autocomplete
                v-model="typeForm.fish_process_type_id"
                :items="processTypes"
                item-title="name"
                item-value="id"
                :label="$t('select_productivity_type')"
                :placeholder="$t('type_and_enter_to_create')"
                prepend-inner-icon="mdi-chart-line"
                variant="outlined"
                density="compact"
                rounded="lg"
                clearable
                chips
                color="#1565C0"
                hide-details="auto"
                :search="processTypeSearch"
                @update:search="processTypeSearch = $event"
                @keydown.enter.prevent="onProcessTypeEnter"
                :loading="creatingProcessType"
              >
                <template #chip="{ item, index }">
                  <v-chip :key="index" class="text-white" :color="typeForm.productivity_color || 'info accent-4'" variant="tonal">{{ item.title }}</v-chip>
                </template>
                <template #no-data>
                  <v-list-item>
                    <v-list-item-title class="text-caption text-grey">
                      <v-icon size="16" class="mr-1">mdi-keyboard-return</v-icon>
                      {{ $t('type_and_enter_to_create') }}
                    </v-list-item-title>
                  </v-list-item>
                </template>
              </v-autocomplete>

              <!-- Created success message -->
              <v-slide-y-transition>
                <v-alert
                  v-if="processTypeCreatedMsg"
                  type="success"
                  variant="tonal"
                  density="compact"
                  class="mt-2 rounded-lg"
                  closable
                  @click:close="processTypeCreatedMsg = ''"
                >
                  {{ processTypeCreatedMsg }}
                </v-alert>
              </v-slide-y-transition>
            </v-col>
            <v-col cols="12" sm="4">
              <div class="text-caption text-grey mb-1">{{ $t('productivity_color') }}</div>
              <v-menu :close-on-content-click="false" location="bottom">
                <template v-slot:activator="{ props }">
                  <v-btn
                    v-bind="props"
                    variant="outlined"
                    rounded="lg"
                    block
                    class="fm-color-btn"
                    :style="{ borderColor: typeForm.productivity_color || '#ccc' }"
                  >
                    <div class="fm-color-dot mr-2" :style="{ background: typeForm.productivity_color || '#ccc' }"></div>
                    {{ typeForm.productivity_color || $t('select') }}
                  </v-btn>
                </template>
                <v-color-picker
                  v-model="typeForm.productivity_color"
                  :modes="['hexa']"
                  show-swatches
                  swatches-max-height="120"
                  elevation="4"
                  rounded="lg"
                ></v-color-picker>
              </v-menu>
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="typeDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveType" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= PROCESS TYPE DIALOG ============= -->
    <v-dialog v-model="processDialog" max-width="520" persistent scrollable>
      <v-card class="param-dialog-card">
        <div class="param-dialog-header">
          <div class="d-flex align-center ga-3">
            <div class="param-dialog-icon-badge" style="background: rgba(21, 101, 192, 0.12); color: #1565C0;">
              <v-icon size="22">mdi-cog-outline</v-icon>
            </div>
            <div>
              <div class="param-dialog-title">{{ editingProcess ? $t('edit_process_type') : $t('add_process_type') }}</div>
              <div class="param-dialog-subtitle">{{ $t('parameters') }} • {{ $t('fish_process_types') }}</div>
            </div>
          </div>
          <v-btn icon variant="text" size="small" density="comfortable" @click="processDialog = false">
            <v-icon size="18">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-card-text class="param-dialog-body">
          <v-text-field v-model="processForm.name" :label="$t('name')" prepend-inner-icon="mdi-format-title" variant="outlined" density="compact" rounded="lg" color="#1565C0" class="mb-3" hide-details="auto"></v-text-field>
          <v-textarea v-model="processForm.description" :label="$t('description')" prepend-inner-icon="mdi-text" variant="outlined" density="compact" rounded="lg" color="#1565C0" hide-details="auto" rows="3"></v-textarea>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="processDialog = false" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('cancel') }}</v-btn>
          <v-btn color="#1565C0" variant="flat" rounded="lg" class="text-capitalize font-weight-bold" @click="saveProcess" :loading="saving">{{ $t('save') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= CONFIRM DELETE DIALOG ============= -->
    <v-dialog v-model="confirmDeleteDialog" max-width="440">
      <v-card class="param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(239, 68, 68, 0.12); color: #ef4444; width: 56px; height: 56px;">
            <v-icon size="28">mdi-trash-can-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-6">
            {{ $t('confirm_delete_message') }}
          </div>
          <div class="d-flex align-center ga-3 justify-center">
            <v-btn variant="tonal" rounded="lg" class="text-capitalize px-5" @click="confirmDeleteDialog = false">{{ $t('cancel') }}</v-btn>
            <v-btn color="error" variant="flat" rounded="lg" class="text-capitalize font-weight-bold px-6" elevation="2" @click="executeDelete">{{ $t('delete') }}</v-btn>
          </div>
        </div>
      </v-card>
    </v-dialog>

    <!-- ============= WAP CONFIGURATION DIALOG ============= -->
    <v-dialog v-model="wapDialog" max-width="940" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">mdi-calculator</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ $t('wap_config') }} - {{ selectedFishTypeForWap ? (selectedFishTypeForWap['name_' + main.lang.short] || selectedFishTypeForWap.name_en) : '' }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.85">{{ $t('parameters') }} • {{ $t('weighted_average_price') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="closeWapDialog" />
          </div>
        </div>
        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <!-- WAP Rule Form -->
          <v-card variant="outlined" class="rounded-xl pa-4 mb-4" style="border-color: rgba(162, 30, 229, 0.25); background: rgba(162, 30, 229, 0.03)">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="text-subtitle-2 font-weight-bold d-flex align-center" style="color: #a21ee5">
                <v-icon size="18" color="#a21ee5" class="mr-1">{{ editingWapRule ? 'mdi-pencil-outline' : 'mdi-plus-circle-outline' }}</v-icon>
                {{ editingWapRule ? $t('edit_wap_rule') : $t('add_wap_rule') }}
              </div>
              <v-chip
                size="x-small"
                color="#a21ee5"
                :variant="wapForm.warehouse_selection === '__GLOBAL__' ? 'flat' : 'tonal'"
                :class="['font-weight-bold', { 'text-white': wapForm.warehouse_selection === '__GLOBAL__' }]"
              >
                <v-icon start size="12">{{ wapForm.warehouse_selection === '__GLOBAL__' ? 'mdi-earth' : 'mdi-warehouse' }}</v-icon>
                {{ wapForm.warehouse_selection === '__GLOBAL__' ? $t('global_default_rule') : $t('chamber_override_rule') }}
              </v-chip>
            </div>
            <v-row dense>
              <v-col cols="12" sm="7">
                <v-autocomplete
                  v-model="wapForm.warehouse_selection"
                  :items="wapWarehouseOptions"
                  item-title="label"
                  item-value="value"
                  :label="$t('wap_scope') + ' *'"
                  prepend-inner-icon="mdi-warehouse"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#a21ee5"
                  class="mb-2"
                  hide-details="auto"
                >
                  <template #item="{ item, props }">
                    <v-list-item v-bind="props" :title="item.raw.label">
                      <template #prepend>
                        <v-icon size="17" :color="item.raw.isGlobal ? '#a21ee5' : (item.raw.stock_type === 'third_party' ? '#00838F' : '#a21ee5')">
                          {{ item.raw.isGlobal ? 'mdi-earth' : 'mdi-warehouse' }}
                        </v-icon>
                      </template>
                      <template #append>
                        <v-chip
                          size="x-small"
                          :color="item.raw.isGlobal ? '#a21ee5' : (item.raw.stock_type === 'third_party' ? '#00838F' : '#a21ee5')"
                          :variant="item.raw.isGlobal ? 'flat' : 'tonal'"
                          :class="{ 'text-white': item.raw.isGlobal }"
                        >
                          {{ item.raw.isGlobal ? $t('global_default_rule') : (item.raw.stock_type === 'third_party' ? $t('client_partner_stock') : $t('company_stock')) }}
                        </v-chip>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>
              </v-col>
              <v-col cols="12" sm="5">
                <v-text-field
                  v-model.number="wapForm.wap"
                  type="number"
                  step="0.01"
                  min="0"
                  :label="$t('wap') + ' (MAD/Kg) *'"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  color="#a21ee5"
                  class="mb-2"
                  hide-details="auto"
                  prepend-inner-icon="mdi-cash"
                ></v-text-field>
              </v-col>
              <v-col cols="12" class="mt-1">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="text-caption font-weight-bold" style="color: #a21ee5;">
                    <v-icon size="15" color="#a21ee5" class="mr-1">mdi-calendar-clock-outline</v-icon>
                    {{ $t('wap_duration_mode') }}
                  </div>
                  <SegmentedPillToggle
                    v-model="wapForm.period_mode"
                    size="small"
                    :items="[
                      { value: 'ongoing', label: $t('wap_ongoing_label'), icon: 'mdi-infinity' },
                      { value: 'date_range', label: $t('wap_dated_range_label'), icon: 'mdi-calendar-range' }
                    ]"
                    color="#a21ee5"
                  />
                </div>
                <v-alert
                  density="compact"
                  variant="tonal"
                  :color="wapForm.period_mode === 'ongoing' ? 'success' : '#a21ee5'"
                  class="rounded-lg text-caption mb-3"
                  :icon="wapForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-range'"
                >
                  {{ wapForm.period_mode === 'ongoing' ? $t('wap_ongoing_hint') : $t('wap_dated_hint') }}
                </v-alert>
                <!-- Extended Calendar -->
                <DatePicker
                  v-if="wapForm.period_mode === 'date_range'"
                  v-model.range="wapDateRangeVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="purple"
                  class="rounded-lg mb-2"
                />
                <DatePicker
                  v-else
                  v-model="wapSingleDateVC"
                  expanded
                  :is-dark="main.is_dark"
                  :locale="main.lang?.short || 'en'"
                  mode="date"
                  color="purple"
                  class="rounded-lg mb-2"
                />
                <div class="d-flex align-center flex-wrap ga-3 text-caption mt-2">
                  <v-chip size="small" color="#a21ee5" variant="tonal" class="font-weight-bold">
                    <v-icon start size="14">mdi-calendar-start</v-icon>
                    {{ $t('date_start') }}: {{ wapStartDateDisplay }}
                  </v-chip>
                  <v-icon size="14" color="grey">mdi-arrow-right</v-icon>
                  <v-chip
                    size="small"
                    :color="wapForm.period_mode === 'ongoing' ? 'success' : '#a21ee5'"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    <v-icon start size="14">{{ wapForm.period_mode === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                    {{ $t('date_end') }}: {{ wapEndDateDisplay }}
                  </v-chip>
                </div>
              </v-col>
              <v-col cols="12" class="d-flex align-center justify-end mt-3 ga-2">
                <v-btn v-if="editingWapRule" variant="tonal" rounded="lg" size="small" @click="resetWapForm" class="text-capitalize">{{ $t('cancel') }}</v-btn>
                <v-btn color="#a21ee5" variant="flat" rounded="lg" size="small" :loading="savingWapRule" @click="saveWapRule" prepend-icon="mdi-check" class="text-white text-capitalize font-weight-bold">
                  {{ editingWapRule ? $t('update') : $t('save') }}
                </v-btn>
              </v-col>
            </v-row>
          </v-card>

          <!-- Existing Rules Table Header with Chart Button -->
          <div class="d-flex align-center justify-space-between mb-3">
            <div class="text-subtitle-2 font-weight-bold">{{ $t('wap_by_date_range') }}</div>
            <v-btn
              color="#a21ee5"
              variant="tonal"
              rounded="lg"
              size="small"
              prepend-icon="mdi-chart-timeline-variant"
              @click="wapChartModalDialog = true"
              class="text-capitalize font-weight-bold"
            >
              {{ $t('wap_chart_statistics') }}
            </v-btn>
          </div>
          <v-data-table
            :headers="wapHeaders"
            :items="wapsList"
            :loading="loadingWaps ? '#a21ee5' : false"
            :multi-sort="true"
            density="compact"
            class="rounded-xl param-table"
            hover
          >
            <template v-slot:loading>
              <tr v-for="r in 6" :key="'fish-wap-skel-' + r" class="app-skeleton-table-row">
                <td v-for="col in wapHeaders" :key="'fish-wap-c-' + col.key + '-' + r" class="pa-3 text-center">
                  <div v-if="col.key === 'actions'" class="d-flex align-center justify-center ga-1">
                    <v-skeleton-loader v-for="a in 2" :key="a" type="avatar" width="26" height="26" class="app-skel-cell" />
                  </div>
                  <v-skeleton-loader
                    v-else-if="col.key === 'warehouse'"
                    type="chip"
                    width="115"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else-if="col.key === 'rule_status' || col.key === 'date_end'"
                    type="chip"
                    width="90"
                    class="app-skel-cell mx-auto"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="col.key === 'wap' ? 88 : 84"
                    class="app-skel-cell mx-auto"
                  />
                </td>
              </tr>
            </template>
            <template v-slot:[`item.warehouse`]="{ item }">
              <v-chip
                v-if="!item.warehouse_id"
                size="small"
                color="#a21ee5"
                variant="flat"
                class="text-white font-weight-bold"
              >
                <v-icon start size="13">mdi-earth</v-icon>
                {{ $t('all_company_chambers_global') }}
              </v-chip>
              <v-chip
                v-else
                size="small"
                color="#a21ee5"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="13">mdi-warehouse</v-icon>
                {{ item.warehouse ? item.warehouse.name : ('#' + item.warehouse_id) }}
              </v-chip>
            </template>
            <template v-slot:[`item.rule_status`]="{ item }">
              <v-chip
                size="x-small"
                :color="!item.date_end ? 'success' : '#a21ee5'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ !item.date_end ? 'mdi-infinity' : 'mdi-calendar-range' }}</v-icon>
                {{ !item.date_end ? $t('ongoing') : $t('wap_dated_badge') }}
              </v-chip>
            </template>
            <template v-slot:[`item.date_start`]="{ item }">
              <span>{{ main.formateDate(item.date_start) }}</span>
            </template>
            <template v-slot:[`item.date_end`]="{ item }">
              <v-chip size="x-small" :color="item.date_end ? '#a21ee5' : 'success'" variant="tonal" class="font-weight-bold">
                <v-icon v-if="!item.date_end" start size="12">mdi-infinity</v-icon>
                {{ item.date_end ? main.formateDate(item.date_end) : $t('ongoing') }}
              </v-chip>
            </template>
            <template v-slot:[`item.wap`]="{ item }">
              <b class="fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(item.wap) }} MAD/Kg</b>
            </template>
            <template v-slot:[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#a21ee5" class="param-action-btn" @click="editWapRule(item)">
                      <v-icon size="14">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="deleteWapRule(item)">
                      <v-icon size="14">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </v-data-table>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn @click="closeWapDialog" variant="tonal" rounded="lg" class="text-capitalize">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- ============= WAP CHART & STATISTICS DIALOG ============= -->
    <v-dialog v-model="wapChartModalDialog" max-width="920" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <div class="param-dialog-header" style="background: linear-gradient(135deg, #c015b4 0%, #a21ee5 40%, #9742f5 100%);">
          <div class="d-flex align-center justify-space-between w-100 pa-4 text-white">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(255,255,255,0.2); color: #fff;">
                <v-icon size="24">mdi-chart-timeline-variant</v-icon>
              </div>
              <div>
                <div class="param-dialog-title text-h6 font-weight-bold">{{ $t('wap_chart_statistics') }} - {{ selectedFishTypeForWap ? (selectedFishTypeForWap['name_' + main.lang.short] || selectedFishTypeForWap.name_en) : '' }}</div>
                <div class="param-dialog-subtitle text-caption" style="opacity:.85">{{ $t('parameters') }} • {{ $t('visual_analytics') }}</div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="text-white" @click="wapChartModalDialog = false" />
          </div>
        </div>
        <v-card-text class="param-dialog-body">
          <!-- Summary Statistics Cards -->
          <v-row dense class="mb-4">
            <v-col cols="12" sm="3">
              <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                <div class="text-caption text-medium-emphasis">{{ $t('min_wap') }}</div>
                <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.min) }} MAD/Kg</div>
              </v-card>
            </v-col>
            <v-col cols="12" sm="3">
              <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                <div class="text-caption text-medium-emphasis">{{ $t('avg_wap') }}</div>
                <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.avg) }} MAD/Kg</div>
              </v-card>
            </v-col>
            <v-col cols="12" sm="3">
              <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                <div class="text-caption text-medium-emphasis">{{ $t('max_wap') }}</div>
                <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ main.formatDisplayNumber(wapStats.max) }} MAD/Kg</div>
              </v-card>
            </v-col>
            <v-col cols="12" sm="3">
              <v-card variant="tonal" color="#a21ee5" class="pa-3 rounded-xl text-center">
                <div class="text-caption text-medium-emphasis">{{ $t('active_rules') }}</div>
                <div class="text-h6 font-weight-bold fnm-currency-num" style="color: #a21ee5">{{ wapsList.length }}</div>
              </v-card>
            </v-col>
          </v-row>

          <!-- ApexChart for WAP Evolution -->
          <v-card variant="outlined" class="pa-4 rounded-xl" style="border-color: rgba(162, 30, 229, 0.25)">
            <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center" style="color: #a21ee5">
              <v-icon size="18" class="mr-1">mdi-chart-line</v-icon>
              {{ $t('wap_evolution') }}
            </div>
            <apexchart
              v-if="wapChartSeries.length && wapChartSeries[0].data.length"
              type="line"
              :height="350"
              :options="wapChartOptions"
              :series="wapChartSeries"
            ></apexchart>
            <div v-else class="text-center text-caption text-grey pa-8">
              <v-icon size="40" color="grey" class="mb-2">mdi-chart-line</v-icon>
              <div>{{ $t('no_data_available') }}</div>
            </div>
          </v-card>
        </v-card-text>
        <v-card-actions class="param-dialog-actions">
          <v-spacer></v-spacer>
          <v-btn color="#a21ee5" variant="flat" rounded="lg" class="text-white text-capitalize font-weight-bold" @click="wapChartModalDialog = false">{{ $t('close') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar v-model="snackbar.show" :timeout="5000" location="top right" color="surface" rounded="lg" elevation="12" min-width="320" max-width="420">
      <v-progress-linear :model-value="snackbarProgress" :color="snackbar.accent || '#1565C0'" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-1">
        <v-icon :color="snackbar.color === 'error' ? 'error' : (snackbar.accent || 'success')" class="mr-2">{{ snackbar.color === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle' }}</v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ snackbar.text }}</span>
      </div>
      <div v-if="snackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ snackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="snackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt';
import VueApexCharts from 'vue3-apexcharts';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useWarehouse } from '@/stores/Warehouse';
import { useFishProcessType } from '@/stores/FishProcessType';
import { useFishFamily } from '@/stores/FishFamily';
import { useFishType } from '@/stores/FishType';
import { extractWsPayload, patchUnscopedList, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';
import { filterWarehousesByScope, normalizeStockType } from '@/utils/warehouseSelectHelper';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';

export default {
  name: 'FishManagement',
  components: { apexchart: VueApexCharts, SegmentedPillToggle },
  data() {
    return {
      activeTab: 'families',
      families: [],
      loadingFamilies: false,
      familyDialog: false,
      editingFamily: null,
      familyForm: { name_fr: '', name_en: '', name_es: '' },
      familyColumnFilters: {},
      fishTypes: [],
      loadingTypes: false,
      typeDialog: false,
      editingType: null,
      typeForm: {
        name_fr: '', name_en: '', name_es: '', name_in_invoice: '',
        scientific_name: '', image: '', description: '', process: '', type: null,
        fish_family_id: null, fish_process_type_id: null,
        productivity_color: '#1E88E5',
      },
      typeColumnFilters: {},
      processTypesList: [],
      loadingProcessTypes: false,
      processDialog: false,
      editingProcess: null,
      processForm: { name: '', description: '' },
      processColumnFilters: {},
      processTypeSearch: '',
      creatingProcessType: false,
      processTypeCreatedMsg: '',
      confirmDeleteDialog: false,
      deleteTarget: null,
      deleteEntityType: null,
      saving: false,
      // WAP Configuration state
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      wapDialog: false,
      wapChartModalDialog: false,
      selectedFishTypeForWap: null,
      loadingWaps: false,
      wapsList: [],
      warehousesList: [],
      editingWapRule: null,
      wapForm: { warehouse_selection: '__GLOBAL__', wap: null, period_mode: 'ongoing' },
      wapSingleDateVC: new Date(),
      wapDateRangeVC: { start: new Date(), end: new Date() },
      savingWapRule: false,
      snackbar: { show: false, text: '', detail: '', color: 'success', accent: '#1565C0' },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    fishProcessTypeStore() { return useFishProcessType(); },
    fishFamilyStore() { return useFishFamily(); },
    fishTypeStore() { return useFishType(); },
    processTypes() { return this.fishProcessTypeStore.getList; },
    wapWarehouseOptions() {
      const globalOpt = {
        value: '__GLOBAL__',
        label: this.$t('all_company_chambers_global'),
        isGlobal: true,
        stock_type: 'company',
      };
      const merchandiseChambers = filterWarehousesByScope(this.warehousesList || [], 'merchandise');
      const sortedChambers = [...merchandiseChambers].sort((a, b) => {
        const aThird = normalizeStockType(a.stock_type) === 'third_party' ? 1 : 0;
        const bThird = normalizeStockType(b.stock_type) === 'third_party' ? 1 : 0;
        if (aThird !== bThird) return aThird - bThird;
        return String(a.name || '').localeCompare(String(b.name || ''));
      }).map(w => ({
        value: w.id,
        label: w.name,
        isGlobal: false,
        stock_type: normalizeStockType(w.stock_type),
      }));
      return [globalOpt, ...sortedChambers];
    },
    fishTypeOptions() {
      return [
        { value: 'fresh', label: this.$t('fresh') },
        { value: 'frozen', label: this.$t('frozen') },
      ];
    },
    familyHeaders() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'center' },
        { title: this.$t('name_en'), key: 'name_en', align: 'center' },
        { title: this.$t('name_es'), key: 'name_es', align: 'center' },
        { title: this.$t('fish_types_count'), key: 'fish_types_count', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px', minWidth: '144px' },
      ];
    },
    typeHeaders() {
      return [
        { title: this.$t('name_fr'), key: 'name_fr', align: 'center' },
        { title: this.$t('name_in_invoice'), key: 'name_in_invoice', align: 'center' },
        { title: this.$t('fish_category_type'), key: 'type', align: 'center' },
        { title: this.$t('fish_families'), key: 'fish_family', align: 'center' },
        { title: this.$t('image'), key: 'image', align: 'center' },
        { title: this.$t('productivity_type'), key: 'fish_process_type', align: 'center' },
        { title: this.$t('productivity_color'), key: 'productivity_color', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px', minWidth: '144px' },
      ];
    },
    processHeaders() {
      return [
        { title: this.$t('name'), key: 'name', align: 'center' },
        { title: this.$t('description'), key: 'description', align: 'center' },
        { title: this.$t('fish_types_count'), key: 'fish_types_count', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px', minWidth: '144px' },
      ];
    },
    wapHeaders() {
      return [
        { title: this.$t('wap_scope'), key: 'warehouse', align: 'center' },
        { title: this.$t('wap_rule_status'), key: 'rule_status', align: 'center', sortable: false },
        { title: this.$t('date_start'), key: 'date_start', align: 'center' },
        { title: this.$t('date_end'), key: 'date_end', align: 'center' },
        { title: this.$t('wap'), key: 'wap', align: 'center' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, width: '144px', minWidth: '144px' },
      ];
    },
    wapStartDateDisplay() {
      const d = this.wapForm.period_mode === 'date_range'
        ? (this.wapDateRangeVC?.start || this.wapDateRangeVC)
        : this.wapSingleDateVC;
      return this.formatLocalDate(d) || '-';
    },
    wapEndDateDisplay() {
      if (this.wapForm.period_mode === 'ongoing') return this.$t('ongoing');
      return this.formatLocalDate(this.wapDateRangeVC?.end) || '-';
    },
    wapStats() {
      if (!this.wapsList.length) return { min: 0, max: 0, avg: 0 };
      const vals = this.wapsList.map(w => Number(w.wap || 0)).filter(v => v > 0);
      if (!vals.length) return { min: 0, max: 0, avg: 0 };
      const min = Math.min(...vals);
      const max = Math.max(...vals);
      const avg = vals.reduce((a, b) => a + b, 0) / vals.length;
      return {
        min: Math.round(min * 100) / 100,
        max: Math.round(max * 100) / 100,
        avg: Math.round(avg * 100) / 100,
      };
    },
    wapChartSeries() {
      if (!this.wapsList.length) return [];
      const warehouseGroups = {};
      this.wapsList.forEach(item => {
        const whName = item.warehouse
          ? item.warehouse.name
          : (item.warehouse_id ? (this.$t('warehouse') + ' #' + item.warehouse_id) : this.$t('global_default_rule'));
        if (!warehouseGroups[whName]) warehouseGroups[whName] = [];

        const price = Number(item.wap || 0);
        const startDate = item.date_start ? item.date_start.substring(0, 10) : '';
        if (startDate) {
          warehouseGroups[whName].push({ x: startDate, y: price });
        }
        if (item.date_end) {
          const endDate = item.date_end.substring(0, 10);
          warehouseGroups[whName].push({ x: endDate, y: price });
        }
      });

      return Object.entries(warehouseGroups).map(([whName, points]) => {
        points.sort((a, b) => new Date(a.x) - new Date(b.x));
        return {
          name: whName,
          data: points,
        };
      });
    },
    wapChartOptions() {
      return {
        chart: {
          type: 'line',
          toolbar: { show: true },
          zoom: { enabled: true },
        },
        stroke: {
          width: 3,
          curve: 'stepline',
        },
        markers: {
          size: 6,
          hover: { size: 8 },
        },
        colors: ['#9342F5', '#1565C0', '#26A69A', '#FF9800', '#EF5350', '#AB47BC'],
        xaxis: {
          type: 'category',
          title: { text: this.$t('date'), style: { fontSize: '11px', fontWeight: 600 } },
          labels: { rotate: -45, style: { fontSize: '10px' } },
        },
        yaxis: {
          title: { text: 'WAP (MAD/Kg)', style: { fontSize: '11px', fontWeight: 600 } },
          labels: { formatter: val => this.main.formatDisplayNumber(val) + ' MAD/Kg' },
        },
        tooltip: {
          shared: true,
          y: { formatter: val => this.main.formatDisplayNumber(val) + ' MAD/Kg' },
        },
        legend: { position: 'top', fontSize: '12px' },
      };
    },
    filteredFamilies() {
      return this.families.filter(item => Object.entries(this.familyColumnFilters).every(([key, sel]) => {
        if (!sel || !sel.length) return true;
        return sel.includes(String(item[key] ?? ''));
      }));
    },
    filteredTypes() {
      return this.fishTypes.filter(item => Object.entries(this.typeColumnFilters).every(([key, sel]) => {
        if (!sel || !sel.length) return true;
        return sel.includes(this.getTypeCellValue(key, item));
      }));
    },
    filteredProcessTypes() {
      return this.processTypesList.filter(item => Object.entries(this.processColumnFilters).every(([key, sel]) => {
        if (!sel || !sel.length) return true;
        return sel.includes(String(item[key] ?? ''));
      }));
    },
    hasActiveFamilyFilters() { return Object.values(this.familyColumnFilters).some(f => f && f.length > 0); },
    hasActiveTypeFilters() { return Object.values(this.typeColumnFilters).some(f => f && f.length > 0); },
    hasActiveProcessFilters() { return Object.values(this.processColumnFilters).some(f => f && f.length > 0); },
  },
  mounted() {
    this._isActive = true;
    this.loadInitialData();
    mitt.on('model-changed', this._onModelChanged);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.loadInitialData(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onModelChanged);
    clearInterval(this.snackbarTimer);
  },
  methods: {
    async loadInitialData(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      await Promise.all([
        this.fetchFamilies(),
        this.fetchTypes(),
        this.fetchProcessTypes(),
      ]);
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    },
    familyTitle(item) {
      return item['name_' + this.main.lang.short] || item.name_en;
    },
    getTypeCellValue(key, item) {
      if (key === 'type') return item.type ? this.$t(item.type) : '-';
      if (key === 'fish_family') return item.fish_family ? (item.fish_family['name_' + this.main.lang.short] || item.fish_family.name_en) : '-';
      if (key === 'fish_process_type') return item.fish_process_type ? item.fish_process_type.name : '-';
      return String(item[key] ?? '');
    },
    getFamilyColumnOptions(key) { const set = new Set(); this.families.forEach(i => set.add(String(i[key] ?? ''))); return [...set].sort(); },
    getTypeColumnOptions(key) { const set = new Set(); this.fishTypes.forEach(i => set.add(this.getTypeCellValue(key, i))); return [...set].sort(); },
    getProcessColumnOptions(key) { const set = new Set(); this.processTypesList.forEach(i => set.add(String(i[key] ?? ''))); return [...set].sort(); },
    _onModelChanged(data) {
      if (!data) return;
      const { model, action, recordId, recordData, isBulk, isBulkSummary, requiresRefresh, isLocal } = extractWsPayload(data);
      const isBulkEvent = Boolean(isBulk || isBulkSummary || (requiresRefresh && !recordId));
      const isRemote = !isLocal && this._isActive && data.actor_id && this.auth?.user?.id && Number(data.actor_id) !== Number(this.auth.user.id);
      if (model === 'FishFamily') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchFamilies();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.families, payload);
          if (res.needsFullRefresh) {
            this.fetchFamilies();
          } else if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name_en || this.$t('fish_families'), '#1565C0');
        return;
      }
      if (model === 'FishType') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchTypes();
          this.fetchFamilies();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.fishTypes, payload);
          if (res.needsFullRefresh) {
            this.fetchTypes();
            this.fetchFamilies();
          } else if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name_en || this.$t('fish_types'), '#1565C0');
        return;
      }
      if (model === 'FishProcessType') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchProcessTypes();
        } else {
          this._lastWsSeq = getWsReconnectSeq();
          const payload = { action, record_id: recordId, record_data: recordData };
          const res = patchUnscopedList(this.processTypesList, payload);
          if (res.needsFullRefresh) {
            this.fetchProcessTypes();
          } else if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
        }
        if (isRemote) this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', recordData?.name || this.$t('process_types'), '#1565C0');
        return;
      }
      if (model === 'Warehouse') {
        if (isBulkEvent || (action !== 'deleted' && !recordData)) {
          this.fetchWarehouses();
        } else if (this.warehousesList.length) {
          const res = patchUnscopedList(this.warehousesList, { action, record_id: recordId, record_data: recordData });
          if (res.needsFullRefresh) this.fetchWarehouses();
        }
        return;
      }
      if (model === 'FishTypeWap') {
        if (this.selectedFishTypeForWap) {
          if (isBulkEvent || (action !== 'deleted' && !recordData)) {
            this.fetchWapRules(this.selectedFishTypeForWap.id);
          } else if (action === 'deleted' || Number(recordData?.fish_type_id) === Number(this.selectedFishTypeForWap.id)) {
            const res = patchUnscopedList(this.wapsList, { action, record_id: recordId, record_data: recordData });
            if (res.needsFullRefresh) this.fetchWapRules(this.selectedFishTypeForWap.id);
          }
        }
        if (isRemote) {
          this.showSnackbar(this.$t('ai_snackbar_updated_by', { user: data.user_name || '-' }), 'success', this.$t('wap_config'), '#a21ee5');
        }
      }
    },

    // -- Fish Families --
    async fetchFamilies() {
      this.loadingFamilies = true;
      try {
        const res = await axios.get('/api/fish-families');
        this.families = res.data.fish_families || [];
        this.fishFamilyStore.list = this.families;
      } catch (e) { console.error(e); }
      this.loadingFamilies = false;
    },
    openFamilyDialog(item) {
      this.editingFamily = item;
      this.familyForm = item
        ? { name_fr: item.name_fr, name_en: item.name_en, name_es: item.name_es }
        : { name_fr: '', name_en: '', name_es: '' };
      this.familyDialog = true;
    },
    async saveFamily() {
      this.saving = true;
      try {
        const wasEditFam = Boolean(this.editingFamily);
        const res = wasEditFam
          ? await axios.put(`/api/fish-families/${this.editingFamily.id}`, this.familyForm)
          : await axios.post('/api/fish-families', this.familyForm);
        const saved = res.data?.fish_family || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditFam ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.families, payload);
          if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishFamily', ...payload, _local: true });
        } else {
          this.fetchFamilies();
        }
        this.showSnackbar(this.$t(wasEditFam ? 'record_updated_success' : 'record_added_success'), 'success', this.familyForm.name_en || this.familyForm.name_fr, '#1565C0');
        this.familyDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteFamily(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'family';
      this.confirmDeleteDialog = true;
    },

    // -- Fish Types --
    async fetchTypes() {
      this.loadingTypes = true;
      try {
        const res = await axios.get('/api/fish-types');
        this.fishTypes = res.data.fish_types || [];
        this.fishTypeStore.list = this.fishTypes;
      } catch (e) { console.error(e); }
      this.loadingTypes = false;
    },
    openTypeDialog(item) {
      this.editingType = item;
      this.processTypeCreatedMsg = '';
      this.processTypeSearch = '';
      if (item) {
        this.typeForm = {
          name_fr: item.name_fr, name_en: item.name_en, name_es: item.name_es,
          name_in_invoice: item.name_in_invoice,
          scientific_name: item.scientific_name || '',
          image: item.image || '',
          description: item.description || '',
          process: item.process || '',
          type: item.type || null,
          fish_family_id: item.fish_family_id,
          fish_process_type_id: item.fish_process_type_id,
          productivity_color: item.productivity_color || '#1E88E5',
        };
      } else {
        this.typeForm = {
          name_fr: '', name_en: '', name_es: '', name_in_invoice: '',
          scientific_name: '', image: '', description: '', process: '', type: null,
          fish_family_id: null, fish_process_type_id: null,
          productivity_color: '#1E88E5',
        };
      }
      this.typeDialog = true;
    },
    async saveType() {
      this.saving = true;
      try {
        const wasEditType = Boolean(this.editingType);
        const res = wasEditType
          ? await axios.put(`/api/fish-types/${this.editingType.id}`, this.typeForm)
          : await axios.post('/api/fish-types', this.typeForm);
        const saved = res.data?.fish_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditType ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.fishTypes, payload);
          if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishType', ...payload, _local: true });
        } else {
          this.fetchTypes();
          this.fetchFamilies();
        }
        this.showSnackbar(this.$t(wasEditType ? 'record_updated_success' : 'record_added_success'), 'success', this.typeForm.name_en || this.typeForm.name_fr, '#1565C0');
        this.typeDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteType(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'type';
      this.confirmDeleteDialog = true;
    },

    // -- Process Types --
    async fetchProcessTypes() {
      this.loadingProcessTypes = true;
      try {
        const res = await axios.get('/api/fish-process-types');
        this.processTypesList = res.data.fish_process_types || [];
        // Also update the store for the autocomplete
        this.fishProcessTypeStore.list = this.processTypesList;
      } catch (e) { console.error(e); }
      this.loadingProcessTypes = false;
    },
    openProcessDialog(item) {
      this.editingProcess = item;
      this.processForm = item
        ? { name: item.name, description: item.description || '' }
        : { name: '', description: '' };
      this.processDialog = true;
    },
    async saveProcess() {
      this.saving = true;
      try {
        const wasEditProc = Boolean(this.editingProcess);
        const res = wasEditProc
          ? await axios.put(`/api/fish-process-types/${this.editingProcess.id}`, this.processForm)
          : await axios.post('/api/fish-process-types', this.processForm);
        const saved = res.data?.fish_process_type || res.data?.data || res.data;
        if (saved && saved.id) {
          const payload = { action: wasEditProc ? 'updated' : 'created', record_id: Number(saved.id), record_data: saved };
          patchUnscopedList(this.processTypesList, payload);
          if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishProcessType', ...payload, _local: true });
        } else {
          this.fetchProcessTypes();
        }
        this.showSnackbar(this.$t(wasEditProc ? 'record_updated_success' : 'record_added_success'), 'success', this.processForm.name, '#1565C0');
        this.processDialog = false;
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.saving = false;
    },
    deleteProcess(item) {
      this.deleteTarget = item;
      this.deleteEntityType = 'process';
      this.confirmDeleteDialog = true;
    },

    // -- Process Type Create-on-Enter --
    async onProcessTypeEnter() {
      const name = (this.processTypeSearch || '').trim();
      if (!name) return;
      // Check if already exists
      const existing = this.processTypes.find(pt => pt.name.toLowerCase() === name.toLowerCase());
      if (existing) {
        this.typeForm.fish_process_type_id = existing.id;
        this.processTypeSearch = '';
        return;
      }
      // Create new
      this.creatingProcessType = true;
      try {
        const res = await axios.post('/api/fish-process-types', { name, description: null });
        const created = res.data.fish_process_type;
        this.fishProcessTypeStore.addFishProcessType(created);
        this.typeForm.fish_process_type_id = created.id;
        this.processTypeCreatedMsg = `${this.$t('process_type_created')}: ${created.name}`;
        this.processTypeSearch = '';
        // Auto-clear message after 3s
        setTimeout(() => { this.processTypeCreatedMsg = ''; }, 3000);
      } catch (e) { console.error(e); }
      this.creatingProcessType = false;
    },

    // -- Delete --
    async executeDelete() {
      this.confirmDeleteDialog = false;
      const item = this.deleteTarget;
      if (!item) return;
      try {
        if (this.deleteEntityType === 'family') {
          await axios.delete(`/api/fish-families/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.families, payload);
          if (this.fishFamilyStore.list !== this.families && Array.isArray(this.fishFamilyStore.list)) {
            patchUnscopedList(this.fishFamilyStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishFamily', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name_en || item.name_fr || '', '#1565C0');
        } else if (this.deleteEntityType === 'type') {
          await axios.delete(`/api/fish-types/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.fishTypes, payload);
          if (this.fishTypeStore.list !== this.fishTypes && Array.isArray(this.fishTypeStore.list)) {
            patchUnscopedList(this.fishTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishType', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name_en || item.name_fr || '', '#1565C0');
        } else if (this.deleteEntityType === 'process') {
          await axios.delete(`/api/fish-process-types/${item.id}`);
          const payload = { action: 'deleted', record_id: Number(item.id), record_data: null };
          patchUnscopedList(this.processTypesList, payload);
          if (this.fishProcessTypeStore.list !== this.processTypesList && Array.isArray(this.fishProcessTypeStore.list)) {
            patchUnscopedList(this.fishProcessTypeStore.list, payload);
          }
          mitt.emit('model-changed', { model: 'FishProcessType', ...payload, _local: true });
          this.showSnackbar(this.$t('deleted_successfully'), 'success', item.name || '', '#1565C0');
        }
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#1565C0');
      }
      this.deleteTarget = null;
      this.deleteEntityType = null;
    },

    // -- WAP Configuration Methods --
    formatLocalDate(d) {
      if (!d) return null;
      if (typeof d === 'string') return d.substring(0, 10);
      const dt = d instanceof Date ? d : new Date(d);
      if (isNaN(dt.getTime())) return null;
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    async fetchWarehouses() {
      try {
        this.warehousesList = await this.warehouseStore.fetchWarehouses();
      } catch (e) { console.error(e); }
    },
    async openWapDialog(item) {
      this.selectedFishTypeForWap = item;
      this.wapDialog = true;
      this.resetWapForm();
      await this.fetchWarehouses();
      this.fetchWapRules(item.id);
    },
    closeWapDialog() {
      this.wapDialog = false;
      this.selectedFishTypeForWap = null;
      this.wapsList = [];
      this.resetWapForm();
    },
    async fetchWapRules(fishTypeId) {
      this.loadingWaps = true;
      try {
        const res = await axios.get(`/api/fish-types/${fishTypeId}/waps`);
        this.wapsList = res.data.waps || [];
      } catch (e) { console.error(e); }
      this.loadingWaps = false;
    },
    resetWapForm() {
      this.editingWapRule = null;
      this.wapForm = { warehouse_selection: '__GLOBAL__', wap: null, period_mode: 'ongoing' };
      const today = new Date();
      this.wapSingleDateVC = today;
      this.wapDateRangeVC = { start: today, end: today };
    },
    editWapRule(item) {
      this.editingWapRule = item;
      const startStr = item.date_start ? String(item.date_start).substring(0, 10) : '';
      const endStr = item.date_end ? String(item.date_end).substring(0, 10) : '';
      const start = startStr ? new Date(startStr + 'T00:00:00') : new Date();
      const end = endStr ? new Date(endStr + 'T00:00:00') : new Date();
      this.wapSingleDateVC = start;
      this.wapDateRangeVC = { start, end };
      this.wapForm = {
        warehouse_selection: item.warehouse_id ? item.warehouse_id : '__GLOBAL__',
        wap: item.wap,
        period_mode: item.date_end ? 'date_range' : 'ongoing',
      };
    },
    async saveWapRule() {
      const hasScope = this.wapForm.warehouse_selection !== null && this.wapForm.warehouse_selection !== undefined && this.wapForm.warehouse_selection !== '';
      const hasValidWap = this.wapForm.wap !== null && this.wapForm.wap !== undefined && this.wapForm.wap !== '' && Number(this.wapForm.wap) >= 0;
      if (!this.selectedFishTypeForWap || !hasScope || !hasValidWap) {
        this.showSnackbar(this.$t('please_fill_all_required_fields'), 'error', '', '#a21ee5');
        return;
      }
      const startStr = this.wapStartDateDisplay;
      const endStr = this.wapForm.period_mode === 'date_range' ? this.formatLocalDate(this.wapDateRangeVC?.end) : null;
      if (!startStr || startStr === '-' || (this.wapForm.period_mode === 'date_range' && !endStr)) {
        this.showSnackbar(this.$t('please_fill_all_required_fields'), 'error', '', '#a21ee5');
        return;
      }
      this.savingWapRule = true;
      try {
        const resolvedWarehouseId = this.wapForm.warehouse_selection === '__GLOBAL__' ? null : Number(this.wapForm.warehouse_selection);
        const payload = {
          warehouse_id: resolvedWarehouseId,
          date_start: startStr,
          date_end: endStr,
          wap: Number(this.wapForm.wap),
        };

        const wasEditWap = Boolean(this.editingWapRule);
        const res = wasEditWap
          ? await axios.put(`/api/fish-type-waps/${this.editingWapRule.id}`, payload)
          : await axios.post(`/api/fish-types/${this.selectedFishTypeForWap.id}/waps`, payload);
        const savedWap = res.data?.wap || res.data?.fish_type_wap || res.data?.data;
        if (savedWap && savedWap.id) {
          const wsPayload = { action: wasEditWap ? 'updated' : 'created', record_id: Number(savedWap.id), record_data: savedWap };
          patchUnscopedList(this.wapsList, wsPayload);
          mitt.emit('model-changed', { model: 'FishTypeWap', ...wsPayload, _local: true });
        } else {
          this.fetchWapRules(this.selectedFishTypeForWap.id);
        }
        const scopeLabel = resolvedWarehouseId
          ? (this.warehousesList.find(w => Number(w.id) === resolvedWarehouseId)?.name || `#${resolvedWarehouseId}`)
          : this.$t('global_default_rule');
        const periodLabel = endStr ? `${startStr} → ${endStr}` : `${startStr} → ${this.$t('ongoing')}`;
        const fishLabel = this.selectedFishTypeForWap['name_' + (this.main.lang?.short || 'en')] || this.selectedFishTypeForWap.name_en;
        this.showSnackbar(
          this.$t('wap_rule_saved'),
          'success',
          `${fishLabel} • ${scopeLabel} • ${this.main.formatDisplayNumber(payload.wap)} MAD/Kg (${periodLabel})`,
          '#a21ee5'
        );
        this.resetWapForm();
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#a21ee5');
      }
      this.savingWapRule = false;
    },
    async deleteWapRule(item) {
      try {
        await axios.delete(`/api/fish-type-waps/${item.id}`);
        const wsPayload = { action: 'deleted', record_id: Number(item.id), record_data: null };
        patchUnscopedList(this.wapsList, wsPayload);
        mitt.emit('model-changed', { model: 'FishTypeWap', ...wsPayload, _local: true });
        const scopeLabel = item.warehouse ? item.warehouse.name : this.$t('global_default_rule');
        this.showSnackbar(this.$t('wap_rule_deleted'), 'success', `${scopeLabel} • ${this.main.formatDisplayNumber(item.wap)} MAD/Kg`, '#a21ee5');
      } catch (e) {
        console.error(e);
        this.showSnackbar(this.$t('an_error_occurred'), 'error', e.response?.data?.message || '', '#a21ee5');
      }
    },
    showSnackbar(text, color = 'success', detail = '', accent = '#1565C0') {
      clearInterval(this.snackbarTimer);
      this.snackbar = { show: true, text, detail, color, accent };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 2;
        if (this.snackbarProgress <= 0) {
          clearInterval(this.snackbarTimer);
        }
      }, 100);
    },
  },
};
</script>

<style scoped>
.fm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.fm-hero { background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.fm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.fm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.fm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.fm-color-dot { width: 18px; height: 18px; border-radius: 50%; border: 2px solid rgba(0,0,0,.12); display: inline-block; flex-shrink: 0; }
.fm-color-btn { text-transform: none; font-weight: 500; letter-spacing: 0; min-height: 40px; }
/* Column filter styles */
.param-th { padding: 10px 8px 4px !important; }
.param-th-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; opacity: .7; text-align: center; white-space: nowrap; }
.param-filter-row th { padding: 0 4px 6px !important; }
.param-filter-th { vertical-align: top; }
.param-filter-input { min-width: 80px; }
.param-filter-input :deep(.v-field) { font-size: 11px !important; min-height: 30px !important; border-radius: 8px !important; }
.param-filter-input :deep(.v-field__input) { padding: 2px 6px !important; min-height: 26px !important; font-size: 11px; }
.param-filter-input :deep(.v-field__clearable) { font-size: 14px; }
.param-filter-input :deep(.v-chip) { height: 18px !important; font-size: 10px !important; }
.param-table :deep(.v-data-table-rows-loading),
.param-table :deep(.v-data-table-rows-loading > td) {
  display: contents !important;
}
.param-table :deep(.app-skeleton-table-row > td) {
  height: var(--v-table-row-height, 44px);
  vertical-align: middle;
}
.param-table :deep(.app-skeleton-table-row:not(:last-child) > td) {
  border-bottom: thin solid rgba(var(--v-border-color), var(--v-border-opacity));
}
.app-skel-cell :deep(.v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 0 !important;
  min-height: 0 !important;
  max-width: 100% !important;
  max-height: 100% !important;
}
.app-skel-cell :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
}
.app-skel-cell :deep(.v-skeleton-loader__text) {
  height: 13px !important;
  border-radius: 6px !important;
}
.app-skel-square-avatar :deep(.v-skeleton-loader__avatar) {
  border-radius: 8px !important;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
