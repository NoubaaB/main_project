<template>
  <div class="detail-shippings">
    <!-- Category Quick Switch Bar -->
    <div v-if="detailCats.length > 0" class="category-quick-bar mb-3 pa-2 rounded-xl d-flex align-center flex-wrap ga-2">
      <span class="text-caption font-weight-bold text-medium-emphasis mr-1 d-flex align-center ga-1">
        <v-icon size="16" color="#4643a0">mdi-view-grid-outline</v-icon>
        {{ $t('categories') || 'Categories' }}:
      </span>

      <v-chip
        v-for="cat in detailCats"
        :key="cat.id"
        size="small"
        rounded="lg"
        :color="activeSections.includes(cat.id) ? '#4643a0' : undefined"
        :variant="activeSections.includes(cat.id) ? 'elevated' : 'tonal'"
        class="font-weight-medium cursor-pointer"
        @click="toggleSection(cat)"
      >
        <v-icon size="14" class="mr-1">
          {{ activeSections.includes(cat.id) ? 'mdi-check-circle' : 'mdi-plus-circle-outline' }}
        </v-icon>
        {{ cat[`name_${lang}`] || cat.name_fr || cat.name_en || `#${cat.id}` }}
        <v-badge
          v-if="getSectionItemCount(cat.id) > 0"
          :content="getSectionItemCount(cat.id)"
          inline
          color="white"
          text-color="#4643a0"
          class="ml-1 font-weight-bold"
        ></v-badge>
      </v-chip>
    </div>

    <!-- Active Detail Groups -->
    <div
      v-for="(group, gIdx) in groupedDetails"
      :key="group.category.id"
      class="detail-section-card rounded-xl pa-3 pa-sm-4 mb-4"
      :ref="'group_' + group.category.id"
    >
      <!-- Section Header -->
      <div class="d-flex align-center justify-space-between pb-3 mb-3 border-b">
        <div class="d-flex align-center ga-2">
          <div class="section-badge-icon" style="background: rgba(70, 67, 160, 0.12); color: #4643a0;">
            <v-icon size="18">mdi-truck-cargo-container</v-icon>
          </div>
          <div>
            <div class="d-flex align-center ga-2">
              <span class="text-subtitle-2 font-weight-bold text-shipping">
                {{ group.category[`name_${lang}`] || group.category.name_fr || group.category.name_en || `#${group.category.id}` }}
              </span>
              <v-chip size="x-small" color="#4643a0" variant="tonal" class="font-weight-bold">
                {{ group.items.length }} {{ $t('articles') || 'items' }}
              </v-chip>
            </div>
          </div>
        </div>

        <v-btn
          icon="mdi-close"
          size="x-small"
          variant="text"
          color="error"
          :title="$t('remove_category') || 'Remove Section'"
          @click="removeGroup(group.category.id)"
        ></v-btn>
      </div>

      <!-- Add Detail Entry Form -->
      <div v-if="entryForms[group.category.id]" class="detail-entry-grid mb-3">
        <v-row dense>
          <!-- === STAGE 7 LOT-TRACKED FLOW (allow_warehouse + stock_out: Fish Type first -> Entry Bon) === -->
          <template v-if="isWhFlow(group.category)">
            <!-- Step 1: Fish Type / Article FIRST -->
            <v-col cols="12" sm="6">
              <v-autocomplete
                v-model="entryForms[group.category.id].stockable_id"
                :items="getStockOpts(group.category)"
                :label="$t('lot_step1_fish_type')"
                chips
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                clearable
                prepend-inner-icon="mdi-fish"
                @update:modelValue="onWhArticleChange(group.category)"
              >
                <template #chip="{ item }">
                  <v-chip color="#4643a0" closable variant="tonal" @click:close="clearWhArticle(group.category)">
                    {{ item.title }}
                  </v-chip>
                </template>
              </v-autocomplete>
            </v-col>

            <!-- Step 2: Entry Bon / Lot Selector (live remaining from ledger, no auto-FIFO) -->
            <v-col cols="12" sm="6">
              <LotBonSelector
                v-model="entryForms[group.category.id].selected_balance_id"
                :stockable-type="group.category.article_type"
                :stockable-id="entryForms[group.category.id].stockable_id"
                :warehouse-id="entryForms[group.category.id].warehouse_id"
                :allowed-stock-regimes="group.category.allowed_stock_regimes || []"
                :requested-qty="getRequestedQty(group.category)"
                :local-deductions="localDeductions"
                :refresh-trigger="warehouseStore.lotVersion"
                color="#4643a0"
                :label="$t('lot_step2_entry_bon')"
                @lot-selected="lot => onLotSelected(group.category, lot)"
              />
            </v-col>

            <!-- Optional Warehouse / Chamber Filter (auto-filled from selected lot or linked client chamber) -->
            <v-col cols="12">
              <div class="chamber-selector-box pa-2 px-3 rounded-lg" :class="{ 'chamber-selector-box--linked': getWhSelectData(group.category.id).linkedChambers.length > 0 }">
                <div v-if="getWhSelectData(group.category.id).linkedChambers.length > 0" class="d-flex align-center flex-wrap ga-1 mb-2">
                  <span class="text-caption font-weight-bold text-shipping d-flex align-center ga-1 mr-1">
                    <v-icon size="15" color="#4643a0">mdi-star-circle</v-icon>
                    {{ $t('chambers_linked_to_partner', { name: getWhSelectData(group.category.id).activePartnerLabel }) }}:
                  </span>
                  <v-chip
                    v-for="lc in getWhSelectData(group.category.id).linkedChambers"
                    :key="'qp-wh-' + group.category.id + '-' + lc.value"
                    size="small"
                    rounded="lg"
                    :color="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? '#4643a0' : undefined"
                    :variant="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'elevated' : 'tonal'"
                    class="font-weight-medium cursor-pointer"
                    @click="selectQuickWarehouse(group.category, lc.value)"
                  >
                    <v-icon size="14" class="mr-1" :color="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'white' : '#4643a0'">
                      {{ Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'mdi-check-circle' : 'mdi-warehouse' }}
                    </v-icon>
                    {{ lc.name }}
                  </v-chip>
                </div>

                <div class="d-flex align-center justify-space-between flex-wrap ga-1 mb-2">
                  <div class="d-flex align-center flex-wrap ga-1">
                    <v-chip
                      v-for="pill in getWhScopePills(group.category.id)"
                      :key="'scope-wh-' + group.category.id + '-' + pill.value"
                      size="x-small"
                      rounded="pill"
                      :color="getWhScope(group.category.id) === pill.value ? '#4643a0' : undefined"
                      :variant="getWhScope(group.category.id) === pill.value ? 'flat' : 'tonal'"
                      class="cursor-pointer font-weight-medium"
                      @click="setWhScope(group.category.id, pill.value)"
                    >
                      <v-icon size="12" class="mr-1">{{ pill.icon }}</v-icon>
                      {{ pill.label }}
                      <span class="ml-1 opacity-75">({{ pill.count }})</span>
                    </v-chip>
                  </div>
                  <div class="d-flex align-center flex-wrap ga-1">
                    <template v-if="isCategoryWhRestricted(group.category)">
                      <span class="text-caption text-medium-emphasis d-inline-flex align-center ga-1 mr-1">
                        <v-icon size="12" color="#4643a0">mdi-filter-variant</v-icon>
                        <span>{{ $t('warehouse_filtered_by_regime_hint') }}:</span>
                      </span>
                      <v-chip
                        v-for="rm in getAllowedRegimeChips(group.category)"
                        :key="'regime-hint-' + group.category.id + '-' + rm.value"
                        size="x-small"
                        :color="rm.color"
                        variant="tonal"
                        class="font-weight-medium"
                      >
                        <v-icon size="11" class="mr-1">{{ rm.icon }}</v-icon>
                        {{ rm.title }}
                      </v-chip>
                    </template>
                    <span
                      v-if="isWhAutoSelected(group.category.id)"
                      class="text-caption text-medium-emphasis d-flex align-center ga-1"
                    >
                      <v-icon size="13" color="#4643a0">mdi-auto-fix</v-icon>
                      {{ $t('auto_selected_linked_chamber') }}
                    </span>
                  </div>
                </div>

                <v-autocomplete
                  v-model="entryForms[group.category.id].warehouse_id"
                  :items="getScopedWarehouses(group.category.id)"
                  :filter-keys="warehouseFilterKeys"
                  :label="$t('warehouse')"
                  chips
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-warehouse"
                  @update:modelValue="val => onWarehouseChanged(group.category, val)"
                >
                  <template #chip="{ item }">
                    <v-chip
                      :color="getWhChipColor(item.value)"
                      closable
                      variant="tonal"
                      @click:close="clearWarehouseField(group.category)"
                    >
                      <v-icon size="14" class="mr-1">{{ getWhChipIcon(item.value) }}</v-icon>
                      {{ getWhChipText(item) }}
                    </v-chip>
                  </template>

                  <template #subheader="{ props: subProps }">
                    <v-list-subheader
                      class="chamber-dropdown-subheader text-caption font-weight-bold text-uppercase"
                      :class="{ 'border-t mt-1 pt-2': !subProps.isFirst }"
                    >
                      <div class="d-flex align-center justify-space-between w-100 ga-2">
                        <span class="d-flex align-center ga-1" :style="{ color: getSubheaderColor(subProps.group) }">
                          <v-icon size="14" :color="getSubheaderColor(subProps.group)">{{ getSubheaderIcon(subProps.group) }}</v-icon>
                          {{ subProps.title }}
                        </span>
                        <v-chip size="x-small" :color="getSubheaderColor(subProps.group)" variant="tonal" class="font-weight-bold">
                          {{ subProps.count }}
                        </v-chip>
                      </div>
                    </v-list-subheader>
                  </template>

                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="18" :color="getWhBadge(item.raw).color" class="mr-2">
                          {{ getWhBadge(item.raw).icon }}
                        </v-icon>
                      </template>
                      <template #title>
                        <div class="d-flex align-center ga-1 flex-wrap">
                          <span class="text-body-2 font-weight-medium">{{ item.raw.name }}</span>
                          <v-icon v-if="item.raw.hasSejour" size="13" color="warning" :title="$t('sejour_active')">mdi-clock-outline</v-icon>
                          <v-chip
                            v-if="item.raw._preservedOutsideRegime"
                            size="x-small"
                            color="warning"
                            variant="tonal"
                            class="font-weight-medium"
                          >
                            <v-icon size="11" class="mr-1">mdi-history</v-icon>
                            {{ $t('historical_warehouse_outside_regime') }}
                          </v-chip>
                        </div>
                      </template>
                      <template #append>
                        <v-chip
                          size="x-small"
                          :color="getWhBadge(item.raw).color"
                          variant="tonal"
                          class="font-weight-medium ml-2"
                        >
                          {{ item.raw.ownerBadgeLabel }}
                        </v-chip>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>

                <div
                  v-if="isSelectedWarehouseOutsideRegime(group.category.id)"
                  class="mt-2 d-flex align-center ga-1 text-caption font-weight-medium text-warning"
                >
                  <v-icon size="14" color="warning">mdi-history</v-icon>
                  <span>{{ $t('historical_warehouse_outside_regime') }}</span>
                </div>

                <div
                  v-if="getSelectedOtherPartnerWarning(group.category.id)"
                  class="mt-2 d-flex align-center ga-1 text-caption font-weight-medium"
                  style="color: #E65100;"
                >
                  <v-icon size="14" color="#E65100">mdi-account-switch-outline</v-icon>
                  <span>{{ getSelectedOtherPartnerWarning(group.category.id) }}</span>
                </div>
              </div>
            </v-col>

            <!-- Remaining fields after entry bon selected -->
            <template v-if="entryForms[group.category.id].selected_balance_id || !isWhFlow(group.category)">
              <v-col cols="12" sm="6" v-if="group.category.allow_weight">
                <v-text-field
                  v-model.number="entryForms[group.category.id].weight"
                  type="number"
                  :label="$t('weight') + ' (Kg)'"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  min="0"
                  prepend-inner-icon="mdi-weight-kilogram"
                  @input="onWeightInput(group.category)"
                  :hint="getWtHint(group.category)"
                  persistent-hint
                  :error="isWtOver(group.category)"
                  :error-messages="isWtOver(group.category) ? [$t('exceeds_stock', { qty: main.formatDisplayNumber(getSelBalRemain(group.category)) })] : []"
                  @keydown.enter="onFormEnterKey(group.category)"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="6" v-if="group.category.allow_weight">
                <v-text-field
                  v-model.number="entryForms[group.category.id].weight_invoice"
                  type="number"
                  :label="$t('total_weight_invoice') + ' (Kg)'"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  min="0"
                  prepend-inner-icon="mdi-file-document-outline"
                  @keydown.enter="onFormEnterKey(group.category)"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="6" v-if="group.category.allow_unit_price">
                <v-text-field
                  v-model.number="entryForms[group.category.id].unit_price"
                  type="number"
                  :label="$t('unit_price') + ' (Dh)'"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  min="0"
                  :readonly="isUnitPriceReadonly(group.category)"
                  :prepend-inner-icon="isUnitPriceReadonly(group.category) ? 'mdi-lock-outline' : 'mdi-cash'"
                  @input="onUnitPriceInput(group.category)"
                  @keydown.enter="onFormEnterKey(group.category)"
                ></v-text-field>
                <template v-if="['PackageType', 'FishType', 'GuanoType'].includes(group.category.article_type) && entryForms[group.category.id].stockable_id">
                  <template v-for="pInfo in [getEntryFormPriceStatus(group.category)]" :key="'fp-wh-' + group.category.id">
                    <div v-if="pInfo && pInfo.expected !== null" class="mt-1 d-flex align-center flex-wrap ga-1">
                      <template v-if="pInfo.is_readonly && !pInfo.mismatch">
                        <v-tooltip location="top">
                          <template #activator="{ props: lockTip }">
                            <v-chip
                              v-bind="lockTip"
                              size="x-small"
                              color="#4643a0"
                              variant="tonal"
                              prepend-icon="mdi-lock-outline"
                              class="font-weight-bold fnm-currency-num"
                            >
                              {{ $t('fish_price_readonly_locked_chip') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}
                            </v-chip>
                          </template>
                          <span>{{ getReadonlyLockedHint(group.category) }}</span>
                        </v-tooltip>
                      </template>
                      <template v-else-if="pInfo.mismatch">
                        <v-tooltip v-if="pInfo.is_readonly" location="top">
                          <template #activator="{ props: lockTip }">
                            <v-chip
                              v-bind="lockTip"
                              size="x-small"
                              color="#4643a0"
                              variant="tonal"
                              prepend-icon="mdi-lock-outline"
                              class="font-weight-bold"
                            >
                              {{ $t('fish_price_readonly_locked_chip') }}
                            </v-chip>
                          </template>
                          <span>{{ getReadonlyLockedHint(group.category) }}</span>
                        </v-tooltip>
                        <v-chip
                          size="x-small"
                          color="#F59E0B"
                          variant="tonal"
                          prepend-icon="mdi-tag-alert-outline"
                          class="font-weight-bold fnm-currency-num"
                        >
                          {{ $t('pkg_price_mismatch') }} · {{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }} (Δ {{ formatSignedDiff(pInfo.diff) }})
                        </v-chip>
                        <v-tooltip location="top">
                          <template #activator="{ props: restoreTip }">
                            <v-btn
                              v-bind="restoreTip"
                              icon
                              size="x-small"
                              variant="tonal"
                              color="#F59E0B"
                              class="ds-restore-price-btn"
                              @click="applyConfiguredUnitPrice(group.category)"
                            >
                              <v-icon size="14">mdi-restore</v-icon>
                            </v-btn>
                          </template>
                          <span>{{ $t('pkg_price_apply_configured') }} ({{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }})</span>
                        </v-tooltip>
                      </template>
                      <template v-else>
                        <v-chip
                          size="x-small"
                          :color="pInfo.hasEntered ? '#10B981' : '#4643a0'"
                          variant="tonal"
                          prepend-icon="mdi-tag-check-outline"
                          class="font-weight-medium fnm-currency-num"
                        >
                          {{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}
                        </v-chip>
                        <v-tooltip v-if="!pInfo.hasEntered" location="top">
                          <template #activator="{ props: applyTip }">
                            <v-btn
                              v-bind="applyTip"
                              icon
                              size="x-small"
                              variant="tonal"
                              color="#4643a0"
                              class="ds-restore-price-btn"
                              @click="applyConfiguredUnitPrice(group.category)"
                            >
                              <v-icon size="14">mdi-restore</v-icon>
                            </v-btn>
                          </template>
                          <span>{{ $t('pkg_price_apply_configured') }}</span>
                        </v-tooltip>
                      </template>
                    </div>
                    <div v-else-if="isPriceStoreLoaded(group.category)" class="mt-1">
                      <v-chip
                        size="x-small"
                        color="grey"
                        variant="tonal"
                        prepend-icon="mdi-tag-off-outline"
                        class="font-weight-medium"
                      >
                        {{ group.category.article_type === 'FishType' ? $t('fish_price_not_configured') : (group.category.article_type === 'GuanoType' ? $t('guano_price_not_configured') : $t('pkg_price_not_configured')) }}
                      </v-chip>
                    </div>
                  </template>
                </template>
              </v-col>

              <v-col cols="12" sm="6" v-if="group.category.allow_price">
                <v-text-field
                  v-model.number="entryForms[group.category.id].total_price"
                  type="number"
                  :label="$t('total_price') + ' (Dh)'"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  min="0"
                  prepend-inner-icon="mdi-currency-usd"
                  :readonly="(group.category.allow_weight || (group.category.article_type === 'PackageType' && group.category.allow_nbr_box)) && group.category.allow_unit_price"
                  @keydown.enter="onFormEnterKey(group.category)"
                ></v-text-field>
              </v-col>

              <v-col cols="12" sm="6" v-if="group.category.allow_package_type && group.category.article_type !== 'PackageType'">
                <v-autocomplete
                  v-model="entryForms[group.category.id].package_type_id"
                  :items="packageTypeOptions"
                  :label="$t('package_type')"
                  chips
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-package-variant-closed"
                  @update:modelValue="recalcForm(group.category)"
                ></v-autocomplete>
              </v-col>

              <v-col cols="12" sm="6" v-if="group.category.allow_nbr_box">
                <v-text-field
                  v-model.number="entryForms[group.category.id].nbr_box"
                  type="number"
                  :label="$t('nbr_boxes')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  min="0"
                  prepend-inner-icon="mdi-archive-outline"
                  :readonly="group.category.article_type !== 'PackageType'"
                  @input="recalcForm(group.category)"
                  :hint="group.category.article_type === 'PackageType' ? getWtHint(group.category) : ''"
                  persistent-hint
                  :error="isWtOver(group.category)"
                  :error-messages="isWtOver(group.category) ? [$t('exceeds_stock', { qty: main.formatDisplayNumber(getSelBalRemain(group.category)) })] : []"
                  @keydown.enter="onFormEnterKey(group.category)"
                ></v-text-field>
              </v-col>
            </template>
          </template>

          <!-- === STANDARD FLOW (no warehouse or stock_in) === -->
          <template v-else>
            <v-col cols="12" :sm="group.category.article_type === 'text' ? 12 : 6">
              <template v-if="group.category.article_type === 'text'">
                <v-textarea
                  v-model="entryForms[group.category.id].article_description"
                  :label="$t('type_article')"
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  rows="2"
                  auto-grow
                  :counter="1000"
                  :maxlength="1000"
                  prepend-inner-icon="mdi-format-text"
                ></v-textarea>
              </template>
              <template v-else>
                <v-autocomplete
                  v-model="entryForms[group.category.id].stockable_id"
                  :items="getStockOpts(group.category)"
                  :label="$t('type_article')"
                  chips
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  prepend-inner-icon="mdi-package-variant"
                  @update:modelValue="onStdArticleChange(group.category)"
                >
                  <template #chip="{ item }">
                    <v-chip color="#4643a0" closable variant="tonal" @click:close="clearStdArticle(group.category)">
                      {{ item.title }}
                    </v-chip>
                  </template>
                </v-autocomplete>
              </template>
            </v-col>

            <v-col cols="12" v-if="group.category.allow_warehouse">
              <div class="chamber-selector-box pa-2 px-3 rounded-lg" :class="{ 'chamber-selector-box--linked': getWhSelectData(group.category.id).linkedChambers.length > 0 }">
                <div v-if="getWhSelectData(group.category.id).linkedChambers.length > 0" class="d-flex align-center flex-wrap ga-1 mb-2">
                  <span class="text-caption font-weight-bold text-shipping d-flex align-center ga-1 mr-1">
                    <v-icon size="15" color="#4643a0">mdi-star-circle</v-icon>
                    {{ $t('chambers_linked_to_partner', { name: getWhSelectData(group.category.id).activePartnerLabel }) }}:
                  </span>
                  <v-chip
                    v-for="lc in getWhSelectData(group.category.id).linkedChambers"
                    :key="'qp-std-' + group.category.id + '-' + lc.value"
                    size="small"
                    rounded="lg"
                    :color="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? '#4643a0' : undefined"
                    :variant="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'elevated' : 'tonal'"
                    class="font-weight-medium cursor-pointer"
                    @click="selectQuickWarehouse(group.category, lc.value)"
                  >
                    <v-icon size="14" class="mr-1" :color="Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'white' : '#4643a0'">
                      {{ Number(entryForms[group.category.id].warehouse_id) === Number(lc.value) ? 'mdi-check-circle' : 'mdi-warehouse' }}
                    </v-icon>
                    {{ lc.name }}
                  </v-chip>
                </div>

                <div class="d-flex align-center justify-space-between flex-wrap ga-1 mb-2">
                  <div class="d-flex align-center flex-wrap ga-1">
                    <v-chip
                      v-for="pill in getWhScopePills(group.category.id)"
                      :key="'scope-std-' + group.category.id + '-' + pill.value"
                      size="x-small"
                      rounded="pill"
                      :color="getWhScope(group.category.id) === pill.value ? '#4643a0' : undefined"
                      :variant="getWhScope(group.category.id) === pill.value ? 'flat' : 'tonal'"
                      class="cursor-pointer font-weight-medium"
                      @click="setWhScope(group.category.id, pill.value)"
                    >
                      <v-icon size="12" class="mr-1">{{ pill.icon }}</v-icon>
                      {{ pill.label }}
                      <span class="ml-1 opacity-75">({{ pill.count }})</span>
                    </v-chip>
                  </div>
                  <div class="d-flex align-center flex-wrap ga-1">
                    <template v-if="isCategoryWhRestricted(group.category)">
                      <span class="text-caption text-medium-emphasis d-inline-flex align-center ga-1 mr-1">
                        <v-icon size="12" color="#4643a0">mdi-filter-variant</v-icon>
                        <span>{{ $t('warehouse_filtered_by_regime_hint') }}:</span>
                      </span>
                      <v-chip
                        v-for="rm in getAllowedRegimeChips(group.category)"
                        :key="'regime-hint-' + group.category.id + '-' + rm.value"
                        size="x-small"
                        :color="rm.color"
                        variant="tonal"
                        class="font-weight-medium"
                      >
                        <v-icon size="11" class="mr-1">{{ rm.icon }}</v-icon>
                        {{ rm.title }}
                      </v-chip>
                    </template>
                    <span
                      v-if="isWhAutoSelected(group.category.id)"
                      class="text-caption text-medium-emphasis d-flex align-center ga-1"
                    >
                      <v-icon size="13" color="#4643a0">mdi-auto-fix</v-icon>
                      {{ $t('auto_selected_linked_chamber') }}
                    </span>
                  </div>
                </div>

                <v-autocomplete
                  v-model="entryForms[group.category.id].warehouse_id"
                  :items="getScopedWarehouses(group.category.id)"
                  :filter-keys="warehouseFilterKeys"
                  :label="$t('warehouse')"
                  chips
                  density="compact"
                  variant="outlined"
                  rounded
                  color="#4643a0"
                  class="text-shipping"
                  hide-details
                  clearable
                  prepend-inner-icon="mdi-warehouse"
                  @update:modelValue="val => onWarehouseChanged(group.category, val)"
                >
                  <template #chip="{ item }">
                    <v-chip
                      :color="getWhChipColor(item.value)"
                      closable
                      variant="tonal"
                      @click:close="clearWarehouseField(group.category)"
                    >
                      <v-icon size="14" class="mr-1">{{ getWhChipIcon(item.value) }}</v-icon>
                      {{ getWhChipText(item) }}
                    </v-chip>
                  </template>

                  <template #subheader="{ props: subProps }">
                    <v-list-subheader
                      class="chamber-dropdown-subheader text-caption font-weight-bold text-uppercase"
                      :class="{ 'border-t mt-1 pt-2': !subProps.isFirst }"
                    >
                      <div class="d-flex align-center justify-space-between w-100 ga-2">
                        <span class="d-flex align-center ga-1" :style="{ color: getSubheaderColor(subProps.group) }">
                          <v-icon size="14" :color="getSubheaderColor(subProps.group)">{{ getSubheaderIcon(subProps.group) }}</v-icon>
                          {{ subProps.title }}
                        </span>
                        <v-chip size="x-small" :color="getSubheaderColor(subProps.group)" variant="tonal" class="font-weight-bold">
                          {{ subProps.count }}
                        </v-chip>
                      </div>
                    </v-list-subheader>
                  </template>

                  <template #item="{ item, props: itemProps }">
                    <v-list-item v-bind="itemProps">
                      <template #prepend>
                        <v-icon size="18" :color="getWhBadge(item.raw).color" class="mr-2">
                          {{ getWhBadge(item.raw).icon }}
                        </v-icon>
                      </template>
                      <template #title>
                        <div class="d-flex align-center ga-1 flex-wrap">
                          <span class="text-body-2 font-weight-medium">{{ item.raw.name }}</span>
                          <v-icon v-if="item.raw.hasSejour" size="13" color="warning" :title="$t('sejour_active')">mdi-clock-outline</v-icon>
                          <v-chip
                            v-if="item.raw._preservedOutsideRegime"
                            size="x-small"
                            color="warning"
                            variant="tonal"
                            class="font-weight-medium"
                          >
                            <v-icon size="11" class="mr-1">mdi-history</v-icon>
                            {{ $t('historical_warehouse_outside_regime') }}
                          </v-chip>
                        </div>
                      </template>
                      <template #append>
                        <v-chip
                          size="x-small"
                          :color="getWhBadge(item.raw).color"
                          variant="tonal"
                          class="font-weight-medium ml-2"
                        >
                          {{ item.raw.ownerBadgeLabel }}
                        </v-chip>
                      </template>
                    </v-list-item>
                  </template>
                </v-autocomplete>

                <div
                  v-if="isSelectedWarehouseOutsideRegime(group.category.id)"
                  class="mt-2 d-flex align-center ga-1 text-caption font-weight-medium text-warning"
                >
                  <v-icon size="14" color="warning">mdi-history</v-icon>
                  <span>{{ $t('historical_warehouse_outside_regime') }}</span>
                </div>

                <div
                  v-if="getSelectedOtherPartnerWarning(group.category.id)"
                  class="mt-2 d-flex align-center ga-1 text-caption font-weight-medium"
                  style="color: #E65100;"
                >
                  <v-icon size="14" color="#E65100">mdi-account-switch-outline</v-icon>
                  <span>{{ getSelectedOtherPartnerWarning(group.category.id) }}</span>
                </div>
              </div>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_weight">
              <v-text-field
                v-model.number="entryForms[group.category.id].weight"
                type="number"
                :label="$t('weight') + ' (Kg)'"
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                min="0"
                prepend-inner-icon="mdi-weight-kilogram"
                @input="onWeightInput(group.category)"
                @keydown.enter="onFormEnterKey(group.category)"
              ></v-text-field>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_weight">
              <v-text-field
                v-model.number="entryForms[group.category.id].weight_invoice"
                type="number"
                :label="$t('total_weight_invoice') + ' (Kg)'"
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                min="0"
                prepend-inner-icon="mdi-file-document-outline"
                @keydown.enter="onFormEnterKey(group.category)"
              ></v-text-field>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_unit_price">
              <v-text-field
                v-model.number="entryForms[group.category.id].unit_price"
                type="number"
                :label="$t('unit_price') + ' (Dh)'"
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                min="0"
                :readonly="isUnitPriceReadonly(group.category)"
                :prepend-inner-icon="isUnitPriceReadonly(group.category) ? 'mdi-lock-outline' : 'mdi-cash'"
                @input="onUnitPriceInput(group.category)"
                @keydown.enter="onFormEnterKey(group.category)"
              ></v-text-field>
              <template v-if="['PackageType', 'FishType', 'GuanoType'].includes(group.category.article_type) && entryForms[group.category.id].stockable_id">
                <template v-for="pInfo in [getEntryFormPriceStatus(group.category)]" :key="'fp-std-' + group.category.id">
                  <div v-if="pInfo && pInfo.expected !== null" class="mt-1 d-flex align-center flex-wrap ga-1">
                    <template v-if="pInfo.is_readonly && !pInfo.mismatch">
                      <v-tooltip location="top">
                        <template #activator="{ props: lockTip }">
                          <v-chip
                            v-bind="lockTip"
                            size="x-small"
                            color="#4643a0"
                            variant="tonal"
                            prepend-icon="mdi-lock-outline"
                            class="font-weight-bold fnm-currency-num"
                          >
                            {{ $t('fish_price_readonly_locked_chip') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}
                          </v-chip>
                        </template>
                        <span>{{ getReadonlyLockedHint(group.category) }}</span>
                      </v-tooltip>
                    </template>
                    <template v-else-if="pInfo.mismatch">
                      <v-tooltip v-if="pInfo.is_readonly" location="top">
                        <template #activator="{ props: lockTip }">
                          <v-chip
                            v-bind="lockTip"
                            size="x-small"
                            color="#4643a0"
                            variant="tonal"
                            prepend-icon="mdi-lock-outline"
                            class="font-weight-bold"
                          >
                            {{ $t('fish_price_readonly_locked_chip') }}
                          </v-chip>
                        </template>
                        <span>{{ getReadonlyLockedHint(group.category) }}</span>
                      </v-tooltip>
                      <v-chip
                        size="x-small"
                        color="#F59E0B"
                        variant="tonal"
                        prepend-icon="mdi-tag-alert-outline"
                        class="font-weight-bold fnm-currency-num"
                      >
                        {{ $t('pkg_price_mismatch') }} · {{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }} (Δ {{ formatSignedDiff(pInfo.diff) }})
                      </v-chip>
                      <v-tooltip location="top">
                        <template #activator="{ props: restoreTip }">
                          <v-btn
                            v-bind="restoreTip"
                            icon
                            size="x-small"
                            variant="tonal"
                            color="#F59E0B"
                            class="ds-restore-price-btn"
                            @click="applyConfiguredUnitPrice(group.category)"
                          >
                            <v-icon size="14">mdi-restore</v-icon>
                          </v-btn>
                        </template>
                        <span>{{ $t('pkg_price_apply_configured') }} ({{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }})</span>
                      </v-tooltip>
                    </template>
                    <template v-else>
                      <v-chip
                        size="x-small"
                        :color="pInfo.hasEntered ? '#10B981' : '#4643a0'"
                        variant="tonal"
                        prepend-icon="mdi-tag-check-outline"
                        class="font-weight-medium fnm-currency-num"
                      >
                        {{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}
                      </v-chip>
                      <v-tooltip v-if="!pInfo.hasEntered" location="top">
                        <template #activator="{ props: applyTip }">
                          <v-btn
                            v-bind="applyTip"
                            icon
                            size="x-small"
                            variant="tonal"
                            color="#4643a0"
                            class="ds-restore-price-btn"
                            @click="applyConfiguredUnitPrice(group.category)"
                          >
                            <v-icon size="14">mdi-restore</v-icon>
                          </v-btn>
                        </template>
                        <span>{{ $t('pkg_price_apply_configured') }}</span>
                      </v-tooltip>
                    </template>
                  </div>
                  <div v-else-if="isPriceStoreLoaded(group.category)" class="mt-1">
                    <v-chip
                      size="x-small"
                      color="grey"
                      variant="tonal"
                      prepend-icon="mdi-tag-off-outline"
                      class="font-weight-medium"
                    >
                      {{ group.category.article_type === 'FishType' ? $t('fish_price_not_configured') : (group.category.article_type === 'GuanoType' ? $t('guano_price_not_configured') : $t('pkg_price_not_configured')) }}
                    </v-chip>
                  </div>
                </template>
              </template>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_price">
              <v-text-field
                v-model.number="entryForms[group.category.id].total_price"
                type="number"
                :label="$t('total_price') + ' (Dh)'"
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                min="0"
                prepend-inner-icon="mdi-currency-usd"
                :readonly="(group.category.allow_weight || (group.category.article_type === 'PackageType' && group.category.allow_nbr_box)) && group.category.allow_unit_price"
                @keydown.enter="onFormEnterKey(group.category)"
              ></v-text-field>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_package_type && group.category.article_type !== 'PackageType'">
              <v-autocomplete
                v-model="entryForms[group.category.id].package_type_id"
                :items="packageTypeOptions"
                :label="$t('package_type')"
                chips
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                clearable
                prepend-inner-icon="mdi-package-variant-closed"
                @update:modelValue="recalcForm(group.category)"
              ></v-autocomplete>
            </v-col>

            <v-col cols="12" sm="6" v-if="group.category.allow_nbr_box">
              <v-text-field
                v-model.number="entryForms[group.category.id].nbr_box"
                type="number"
                :label="$t('nbr_boxes')"
                density="compact"
                variant="outlined"
                rounded
                color="#4643a0"
                class="text-shipping"
                hide-details
                min="0"
                :readonly="group.category.article_type !== 'PackageType'"
                prepend-inner-icon="mdi-archive-outline"
                @input="recalcForm(group.category)"
                @keydown.enter="onFormEnterKey(group.category)"
              ></v-text-field>
            </v-col>
          </template>

          <!-- Add Article Action & Calculation Preview -->
          <v-col cols="12" class="pt-2 d-flex align-center justify-space-between flex-wrap ga-2">
            <div v-if="getFormPricePreview(group.category)" class="live-preview-pill px-3 py-1 rounded-pill d-flex align-center ga-2 text-caption">
              <v-icon size="14" color="success">mdi-calculator</v-icon>
              <span class="text-medium-emphasis">{{ $t('calculated_total') || 'Total' }}:</span>
              <strong class="text-success">{{ getFormPricePreview(group.category) }}</strong>
            </div>
            <div v-else></div>

            <v-btn
              rounded
              color="#4643a0"
              variant="tonal"
              class="font-weight-bold"
              :disabled="!isFormValid(group.category)"
              prepend-icon="mdi-plus-circle-outline"
              @click="addArticle(group.category)"
            >
              {{ $t('add_article') }}
              <span class="ml-1 text-caption opacity-70">(Enter)</span>
            </v-btn>
          </v-col>
        </v-row>
      </div>

      <!-- Articles Table -->
      <div v-if="group.items.length > 0" class="articles-table-wrapper rounded-lg overflow-hidden border">
        <v-data-table
          v-model="selectedItems[group.category.id]"
          :headers="getHeaders(group.category)"
          :items="getFilteredItems(group)"
          item-value="_uid"
          show-select
          density="compact"
          hide-default-footer
          :items-per-page="-1"
        >
          <!-- Column filter menus in headers -->
          <template v-for="col in getFilterableColumns(group.category)" :key="'header-'+col.key" #[`header.${col.key}`]="{ column }">
            <div class="d-flex align-center" style="white-space:nowrap">
              <span>{{ column.title }}</span>
              <v-menu :close-on-content-click="false" location="bottom" offset="4">
                <template #activator="{ props: menuProps }">
                  <v-btn
                    v-bind="menuProps"
                    icon
                    variant="text"
                    size="x-small"
                    class="ml-1"
                    :color="hasFilter(group.category.id, col.key) ? '#4643a0' : 'grey'"
                  >
                    <v-icon size="13">mdi-filter</v-icon>
                  </v-btn>
                </template>
                <v-card min-width="240" class="rounded-lg shadow-lg pa-3" elevation="8">
                  <v-autocomplete
                    :model-value="getColumnFilter(group.category.id, col.key)"
                    @update:modelValue="val => setColumnFilter(group.category.id, col.key, val)"
                    :items="getFilterOptions(group, col.key)"
                    :label="$t('filter')"
                    multiple
                    chips
                    closable-chips
                    density="compact"
                    variant="outlined"
                    rounded
                    color="#4643a0"
                    class="text-shipping"
                    hide-details
                  ></v-autocomplete>
                  <v-btn
                    v-if="hasFilter(group.category.id, col.key)"
                    block
                    variant="text"
                    color="error"
                    size="small"
                    class="mt-2"
                    @click="clearColumnFilter(group.category.id, col.key)"
                  >
                    {{ $t('clear_filter') }}
                  </v-btn>
                </v-card>
              </v-menu>
            </div>
          </template>

          <!-- Table cell slots -->
          <template #item.article="{ item }">
            <v-chip size="small" color="#4643a0" variant="tonal" class="font-weight-medium">
              {{ getArticleName(item, group.category) }}
            </v-chip>
          </template>

          <template #item.package_type="{ item }">
            <v-chip v-if="item.package_type_id" size="small" color="#4643a0" variant="tonal">
              {{ getPackageTypeName(item.package_type_id) }}
            </v-chip>
            <span v-else class="text-grey">—</span>
          </template>

          <template #item.nbr_box="{ item }">
            <v-chip v-if="item.nbr_box != null" size="small" color="#4643a0" variant="tonal" class="font-weight-bold">
              {{ item.nbr_box }} {{ $t('boxes') }}
            </v-chip>
            <span v-else class="text-grey">—</span>
          </template>

          <template #item.weight="{ item }">
            <span class="font-weight-medium fnm-currency-num">{{ main.formatDisplayNumber(item.weight) }}</span>
          </template>

          <template #item.weight_invoice="{ item }">
            <span class="text-medium-emphasis fnm-currency-num">{{ main.formatDisplayNumber(item.weight_invoice) }}</span>
          </template>

          <template #item.unit_price="{ item }">
            <div class="d-inline-flex align-center ga-1 flex-wrap">
              <span class="text-medium-emphasis fnm-currency-num">{{ main.formatDisplayNumber(item.unit_price) }}</span>
              <template v-for="pInfo in [getRowPriceMismatch(item, group.category)]" :key="'rp-' + (item._uid || item.id)">
                <v-tooltip v-if="pInfo && pInfo.mismatch" location="top">
                  <template #activator="{ props: rowTip }">
                    <v-chip
                      v-bind="rowTip"
                      size="x-small"
                      color="#F59E0B"
                      variant="tonal"
                      prepend-icon="mdi-tag-alert-outline"
                      class="font-weight-bold fnm-currency-num"
                    >
                      vs {{ main.formatDisplayNumber(pInfo.expected) }}
                    </v-chip>
                  </template>
                  <div class="text-caption">
                    <div class="font-weight-bold">{{ $t('pkg_price_mismatch') }}</div>
                    <div>{{ $t('pkg_price_entered_label') }}: {{ main.formatDisplayNumber(item.unit_price) }} {{ main.currency }}</div>
                    <div>{{ $t('pkg_price_configured_label') }}: {{ main.formatDisplayNumber(pInfo.expected) }} {{ main.currency }}</div>
                    <div>{{ $t('pkg_price_diff_label') }}: Δ {{ formatSignedDiff(pInfo.diff) }} {{ main.currency }}</div>
                  </div>
                </v-tooltip>
                <v-tooltip v-else-if="pInfo && pInfo.is_readonly && pInfo.expected !== null" location="top">
                  <template #activator="{ props: lockRowTip }">
                    <v-icon v-bind="lockRowTip" size="13" color="#4643a0">mdi-lock-outline</v-icon>
                  </template>
                  <span>{{ getReadonlyLockedHint(group.category, item) }}</span>
                </v-tooltip>
              </template>
            </div>
          </template>

          <template #item.total_price="{ item }">
            <span class="font-weight-bold text-success fnm-currency-num">{{ main.formatDisplayNumber(item.total_price) }} {{ main.currency }}</span>
          </template>

          <template #item.entry_bon="{ item }">
            <v-chip v-if="item.entry_bon || item.selected_balance_id" size="small" color="#4643a0" variant="tonal" class="font-weight-bold">
              <v-icon size="12" class="mr-1">mdi-barcode</v-icon>
              {{ item.entry_bon || `#${item.selected_balance_id}` }}
            </v-chip>
            <span v-else class="text-grey">—</span>
          </template>

          <template #item.warehouse="{ item }">
            <v-chip v-if="item.warehouse_id" size="small" :color="getWhChipColor(item.warehouse_id)" variant="tonal">
              <v-icon size="12" class="mr-1">{{ getWhChipIcon(item.warehouse_id) }}</v-icon>
              {{ getWarehouseDisplay(item.warehouse_id) }}
            </v-chip>
            <span v-else class="text-grey">—</span>
          </template>

          <template #item.actions="{ item }">
            <div class="d-flex align-center justify-end">
              <v-btn icon size="x-small" variant="text" color="warning" class="mr-1" :title="$t('edit')" @click="editArticle(item, group.category)">
                <v-icon size="16">mdi-pencil</v-icon>
              </v-btn>
              <v-btn icon size="x-small" variant="text" color="error" :title="$t('delete')" @click="removeDetailItem(item, group.category)">
                <v-icon size="16">mdi-delete-outline</v-icon>
              </v-btn>
            </div>
          </template>
        </v-data-table>

        <!-- Table Summary Footer Strip -->
        <div class="table-summary-strip pa-2 px-3 d-flex align-center justify-space-between flex-wrap ga-2 border-t">
          <div class="d-flex align-center ga-3 text-caption">
            <span class="text-medium-emphasis">{{ group.items.length }} {{ $t('records_showing') || 'items' }}</span>
            <span v-if="group.category.allow_weight" class="font-weight-bold text-shipping fnm-currency-num">
              {{ $t('total_weight') }}: {{ main.formatDisplayNumber(getGroupTotalWeight(group)) }} Kg
            </span>
            <span v-if="group.category.allow_price || group.category.allow_unit_price" class="font-weight-bold text-success fnm-currency-num">
              {{ $t('total_price') }}: {{ main.formatDisplayNumber(getGroupTotalPrice(group)) }} {{ main.currency }}
            </span>
          </div>

          <v-btn
            v-if="selectedItems[group.category.id] && selectedItems[group.category.id].length > 0"
            size="small"
            rounded
            variant="tonal"
            color="error"
            prepend-icon="mdi-delete-sweep"
            @click="deleteSelected(group.category.id)"
          >
            {{ $t('delete_selected') }} ({{ selectedItems[group.category.id].length }})
          </v-btn>
        </div>
      </div>
    </div>

    <!-- If no active groups but categories exist -->
    <div v-if="groupedDetails.length === 0 && detailCats.length > 0" class="empty-sections-prompt pa-6 rounded-xl border text-center">
      <div class="empty-icon-circle mx-auto mb-3" style="width: 56px; height: 56px; border-radius: 16px; background: rgba(70, 67, 160, 0.1); display: flex; align-items: center; justify-content: center;">
        <v-icon size="28" color="#4643a0">mdi-layers-plus</v-icon>
      </div>
      <div class="text-subtitle-1 font-weight-bold text-shipping mb-1">
        {{ $t('select_detail_category_to_start') || 'Select a detail category to start adding articles' }}
      </div>
      <div class="text-caption text-medium-emphasis mb-4">
        {{ $t('select_detail_category_hint') || 'Click on any available section below to activate its entry form.' }}
      </div>
      <div class="d-flex flex-wrap justify-center ga-2">
        <v-btn
          v-for="dc in detailCats"
          :key="dc.id"
          rounded="lg"
          variant="tonal"
          color="#4643a0"
          prepend-icon="mdi-plus-circle-outline"
          class="font-weight-medium"
          @click="addSection(dc)"
        >
          {{ dc[`name_${lang}`] || dc.name_fr || dc.name_en || `#${dc.id}` }}
        </v-btn>
      </div>
    </div>

    <!-- If shipping category has NO detail categories configured in system -->
    <div v-else-if="groupedDetails.length === 0" class="empty-sections-prompt pa-8 rounded-xl border text-center">
      <div class="empty-icon-circle mx-auto mb-3" style="width: 64px; height: 64px; border-radius: 20px; background: rgba(70, 67, 160, 0.1); display: flex; align-items: center; justify-content: center;">
        <v-icon size="32" color="#4643a0">mdi-layers-off</v-icon>
      </div>
      <div class="text-subtitle-1 font-weight-bold mb-1">
        {{ $t('no_detail_categories_found') || 'No Detail Categories Configured' }}
      </div>
      <div class="text-caption text-medium-emphasis" style="max-width: 360px; margin: 0 auto;">
        {{ $t('no_detail_categories_hint') || 'This category does not have any detail categories configured in Settings.' }}
      </div>
    </div>
  </div>
</template>

<script>
import axios from 'axios';
import { useShipping } from '@/stores/Shipping';
import { useMain } from '@/stores/Main';
import { useDetailShippingCategory } from '@/stores/DetailShippingCategory';
import { useAuth } from '@/stores/Auth';
import { useWarehouse } from '@/stores/Warehouse';
import { usePackageType } from '@/stores/PackageType';
import { useFishType } from '@/stores/FishType';
import { useGuanoType } from '@/stores/GuanoType';
import LotBonSelector from '@/components/warehouses/shared/LotBonSelector.vue';
import {
  buildGroupedWarehouseOptions,
  filterWarehousesByScope,
  filterWarehousesByAllowedStockRegimes,
  isWarehouseAllowedByStockRegimes,
  normalizeAllowedStockRegimes,
  getStockRegimeMeta,
  getScopedWarehouseItems,
  getWarehouseMeta,
  getScopeFilterPills,
  getGroupBadgeStyle,
  resolveAutoWarehouseUpdate,
} from '@/utils/warehouseSelectHelper';

const MODULE_HEX = '#4643a0';

export default {
  name: 'DetailShippings',
  components: { LotBonSelector },
  data() {
    return {
      entryForms: {},
      activeSections: [],
      columnFilters: {},
      selectedItems: {},
      whBalances: {},
      whBalancesWarehouseId: {},
      selectedLots: {},
      balLoading: {},
      localDeductions: {},
      whScope: {},
      autoSelectedWh: {},
      manualWhSelected: {},
      userClearedWh: {},
    };
  },
  mounted() {
    this.warehouseStore.initSync?.();
    this.packageTypeStore.ensurePricesLoaded?.();
    this.fishTypeStore.ensurePricesLoaded?.();
    this.guanoTypeStore.ensurePricesLoaded?.();
    try {
      const raw = sessionStorage.getItem('detail_shippings_draft');
      if (raw) {
        const data = JSON.parse(raw);
        if (data.entryForms) {
          this.entryForms = data.entryForms;
          Object.entries(this.entryForms).forEach(([catId, form]) => {
            if (form?.warehouse_id != null) {
              this.manualWhSelected[catId] = true;
            }
            if (form && typeof form === 'object') {
              form._unit_price_auto = false;
              form._unit_price_manual = form.unit_price !== null && form.unit_price !== undefined && form.unit_price !== '';
            }
          });
        }
        if (data.activeSections) this.activeSections = data.activeSections;
      }
    } catch (e) { /* corrupted */ }
    this._syncActiveSections();
    const validIds = this.detailCats.map(c => c.id);
    this.activeSections = (this.activeSections || []).filter(id => validIds.includes(id));
    if (this.activeSections.length === 0 && this.detailCats.length > 0) {
      this.addSection(this.detailCats[0]);
    }
    this.syncAllDefaultWarehouses({ forcePartnerChanged: false });
    this._refreshAutoUnitPrices(true);
    // Fetch balances for any restored warehouse in whFlow sections not already queued
    this.activeSections.forEach(catId => {
      const cat = this.detailCats.find(c => c.id === catId);
      const whId = this.entryForms[catId]?.warehouse_id;
      if (cat && this.isWhFlow(cat) && whId && !this.balLoading[catId] && Number(this.whBalancesWarehouseId[catId] || 0) !== Number(whId)) {
        this.fetchWhBalances(cat);
      }
    });
  },
  watch: {
    entryForms: { handler() { this._persistLocal(); }, deep: true },
    activeSections: { handler() { this._persistLocal(); }, deep: true },
    'shippingStore.shipping.details': {
      handler() { this._syncActiveSections(); },
      deep: true,
      immediate: true,
    },
    'shippingStore.shipping.client_id': {
      handler() {
        this.syncAllDefaultWarehouses({ forcePartnerChanged: true });
      },
    },
    shippingDate() {
      this._refreshAutoUnitPrices(false);
    },
    'packageTypeStore.priceVersion'() {
      this._refreshAutoUnitPrices(true);
    },
    'fishTypeStore.priceVersion'() {
      this._refreshAutoUnitPrices(true);
    },
    'guanoTypeStore.priceVersion'() {
      this._refreshAutoUnitPrices(true);
    },
    'auth.warehouse.list': {
      handler() {
        this.syncAllDefaultWarehouses({ forcePartnerChanged: false });
      },
      deep: true,
    },
    'shippingStore.shipping.shipping_category_id': {
      handler() {
        const validIds = this.detailCats.map(c => c.id);
        this.activeSections = (this.activeSections || []).filter(id => validIds.includes(id));
        if (this.activeSections.length === 0 && this.detailCats.length > 0) {
          this.addSection(this.detailCats[0]);
        }
        this.$nextTick(() => this._refreshAutoUnitPrices(true));
      },
    },
    detailCats: {
      handler(newCats) {
        const validIds = (newCats || []).map(c => c.id);
        this.activeSections = (this.activeSections || []).filter(id => validIds.includes(id));
        if (this.activeSections.length === 0 && validIds.length > 0) {
          this.addSection(newCats[0]);
        }
        this.syncAllDefaultWarehouses({ forcePartnerChanged: false });
      },
      immediate: true,
      deep: true,
    },
  },
  computed: {
    shippingStore() { return useShipping(); },
    main() { return useMain(); },
    auth() { return useAuth(); },
    warehouseStore() { return useWarehouse(); },
    packageTypeStore() { return usePackageType(); },
    fishTypeStore() { return useFishType(); },
    guanoTypeStore() { return useGuanoType(); },
    shippingCategoryId() { return this.shippingStore.shipping?.shipping_category_id ?? null; },
    shippingDate() {
      const raw = this.shippingStore.shipping?.date;
      if (!raw) return new Date().toISOString().slice(0, 10);
      if (typeof raw === 'string') return raw.slice(0, 10);
      if (raw instanceof Date && !isNaN(raw)) {
        const y = raw.getFullYear();
        const m = String(raw.getMonth() + 1).padStart(2, '0');
        const d = String(raw.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
      }
      return new Date().toISOString().slice(0, 10);
    },
    lang() { return this.main.lang?.code || 'en'; },
    detailCats() {
      return useDetailShippingCategory().list.filter(d => d.shipping_category_id === this.shippingStore.shipping?.shipping_category_id);
    },
    availableCats() {
      return this.detailCats.filter(c => !this.activeSections.includes(c.id));
    },
    groupedDetails() {
      return this.activeSections.map(catId => {
        const category = this.detailCats.find(c => c.id === catId);
        if (!category) return null;
        return {
          category,
          items: (this.shippingStore.shipping?.details || []).filter(d => d.detail_shipping_category_id === catId),
        };
      }).filter(Boolean);
    },
    merchandiseWarehouses() {
      return filterWarehousesByScope(this.auth.warehouse.list || [], 'merchandise');
    },
    allWhSelectData() {
      return buildGroupedWarehouseOptions(this.merchandiseWarehouses, {
        scope: 'merchandise',
        clientId: this.shippingStore.shipping?.client_id ?? null,
        clients: this.auth.client.list || [],
        suppliers: this.auth.supplier.list || [],
        t: (k, p) => this.$t(k, p),
      });
    },
    whSelectDataByCat() {
      const map = {};
      (this.detailCats || []).forEach(cat => {
        const allowedRegimes = cat?.allowed_stock_regimes;
        const preserveWarehouseId = this.manualWhSelected[cat.id]
          ? (this.entryForms[cat.id]?.warehouse_id ?? null)
          : null;
        const filtered = filterWarehousesByAllowedStockRegimes(
          this.merchandiseWarehouses,
          allowedRegimes,
          { preserveWarehouseId }
        );
        map[cat.id] = buildGroupedWarehouseOptions(filtered, {
          scope: 'merchandise',
          clientId: this.shippingStore.shipping?.client_id ?? null,
          clients: this.auth.client.list || [],
          suppliers: this.auth.supplier.list || [],
          t: (k, p) => this.$t(k, p),
          formatItem: (enriched, raw) => ({
            ...enriched,
            _preservedOutsideRegime: Boolean(raw?._preservedOutsideRegime),
          }),
        });
      });
      return map;
    },
    warehouseFilterKeys() {
      return ['title', 'raw.searchText'];
    },
    warehouseOptions() {
      return this.allWhSelectData.items;
    },
    packageTypeOptions() {
      return this.auth.package_type.list.map(p => ({ title: p[`name_${this.lang}`] || p.name_en, value: p.id }));
    },
  },
  methods: {
    isWhFlow(cat) {
      return cat.allow_warehouse && cat.warehouse_operation === 'stock_out' && cat.article_type !== 'text';
    },
    initForm(catId, category) {
      const defaultDesc = category && category.article_type === 'text' ? (category[`name_${this.lang}`] || category.name_fr || category.name_en || '') : '';
      this.entryForms[catId] = {
        article_description: defaultDesc,
        stockable_id: null,
        weight: null,
        unit_price: null,
        _unit_price_auto: false,
        _unit_price_manual: false,
        total_price: null,
        weight_invoice: null,
        warehouse_id: null,
        package_type_id: null,
        nbr_box: null,
        selected_balance_id: null,
        entry_bon: null,
        expected_lock_version: null,
      };
      this.selectedLots[catId] = null;
      this.manualWhSelected[catId] = false;
      this.userClearedWh[catId] = false;
      this.autoSelectedWh[catId] = null;
      if (!this.whScope[catId]) this.whScope[catId] = 'all';
      this.syncDefaultWarehouseForCategory(catId, { forcePartnerChanged: false });
    },
    getWhSelectData(catId) {
      return this.whSelectDataByCat[catId] || this.allWhSelectData;
    },
    getWhScopePills(catId) {
      const data = this.getWhSelectData(catId);
      const pills = getScopeFilterPills(data.counts, {
        hasPartnerContext: data.hasPartnerContext,
        t: (k, p) => this.$t(k, p),
      });
      const cat = this.detailCats.find(c => c.id === catId);
      if (!this.isCategoryWhRestricted(cat)) {
        return pills;
      }
      return pills.filter(pill => pill.value === 'all' || (pill.count || 0) > 0);
    },
    isCategoryWhRestricted(category) {
      return normalizeAllowedStockRegimes(category?.allowed_stock_regimes).length > 0;
    },
    getAllowedRegimeChips(category) {
      return normalizeAllowedStockRegimes(category?.allowed_stock_regimes)
        .map(r => getStockRegimeMeta(r, (k, p) => this.$t(k, p)));
    },
    isSelectedWarehouseOutsideRegime(catId) {
      const cat = this.detailCats.find(c => c.id === catId);
      const whId = this.entryForms[catId]?.warehouse_id;
      if (!cat || !whId || !this.isCategoryWhRestricted(cat)) return false;
      const rawWh = this.merchandiseWarehouses.find(w => Number(w.id) === Number(whId));
      if (!rawWh) return false;
      return !isWarehouseAllowedByStockRegimes(rawWh, cat.allowed_stock_regimes);
    },
    getWhScope(catId) {
      const s = this.whScope[catId] || 'all';
      const pills = this.getWhScopePills(catId);
      if (!pills.some(p => p.value === s)) {
        return 'all';
      }
      return s;
    },
    setWhScope(catId, scope) {
      this.whScope[catId] = scope;
    },
    getScopedWarehouses(catId) {
      return getScopedWarehouseItems(this.getWhSelectData(catId), this.getWhScope(catId), (k, p) => this.$t(k, p));
    },
    getWhMeta(warehouseId) {
      return getWarehouseMeta(warehouseId, this.allWhSelectData.byId);
    },
    getWhBadge(item) {
      return getGroupBadgeStyle(item, MODULE_HEX);
    },
    getWhChipColor(warehouseId) {
      const meta = this.getWhMeta(warehouseId);
      return meta ? getGroupBadgeStyle(meta, MODULE_HEX).color : MODULE_HEX;
    },
    getWhChipIcon(warehouseId) {
      const meta = this.getWhMeta(warehouseId);
      return meta ? getGroupBadgeStyle(meta, MODULE_HEX).icon : 'mdi-warehouse';
    },
    getWhChipText(item) {
      const meta = this.getWhMeta(item?.value);
      return meta ? meta.title : (item?.title || `#${item?.value}`);
    },
    getWarehouseDisplay(warehouseId) {
      const meta = this.getWhMeta(warehouseId);
      if (meta) return meta.title;
      const w = (this.auth.warehouse.list || []).find(x => Number(x.id) === Number(warehouseId));
      return w ? w.name : `#${warehouseId}`;
    },
    getSubheaderColor(group) {
      if (group === 'linked') return MODULE_HEX;
      if (group === 'company') return '#a21ee5';
      return '#00838F';
    },
    getSubheaderIcon(group) {
      if (group === 'linked') return 'mdi-star-circle';
      if (group === 'company') return 'mdi-domain';
      return 'mdi-account-group-outline';
    },
    isWhAutoSelected(catId) {
      const f = this.entryForms[catId];
      return Boolean(
        f?.warehouse_id != null
        && this.autoSelectedWh[catId] != null
        && Number(f.warehouse_id) === Number(this.autoSelectedWh[catId])
        && !this.manualWhSelected[catId]
      );
    },
    getSelectedOtherPartnerWarning(catId) {
      if (!this.getWhSelectData(catId).hasPartnerContext) return '';
      const f = this.entryForms[catId];
      if (!f?.warehouse_id) return '';
      const meta = this.getWhMeta(f.warehouse_id);
      if (meta && meta.group === 'other_partner' && meta.ownerName) {
        return this.$t('other_partner_stock_warning', { owner: meta.ownerName });
      }
      return '';
    },
    selectQuickWarehouse(category, whId) {
      const f = this.entryForms[category.id];
      if (!f) return;
      const changed = Number(f.warehouse_id || 0) !== Number(whId || 0);
      f.warehouse_id = whId;
      this.manualWhSelected[category.id] = true;
      this.userClearedWh[category.id] = false;
      if (this.isWhFlow(category) && (changed || Number(this.whBalancesWarehouseId[category.id] || 0) !== Number(whId || 0))) {
        this.onWhChange(category);
      }
    },
    onWarehouseChanged(category, val) {
      if (val == null || val === '') {
        this.userClearedWh[category.id] = true;
        this.manualWhSelected[category.id] = false;
        this.autoSelectedWh[category.id] = null;
      } else {
        this.userClearedWh[category.id] = false;
        this.manualWhSelected[category.id] = true;
      }
      if (this.isWhFlow(category)) {
        this.onWhChange(category);
      }
    },
    clearWarehouseField(category) {
      this.userClearedWh[category.id] = true;
      this.manualWhSelected[category.id] = false;
      this.autoSelectedWh[category.id] = null;
      if (this.isWhFlow(category)) {
        this.clearWh(category);
      } else if (this.entryForms[category.id]) {
        this.entryForms[category.id].warehouse_id = null;
      }
    },
    syncDefaultWarehouseForCategory(catId, { forcePartnerChanged = false } = {}) {
      const cat = this.detailCats.find(c => c.id === catId);
      const f = this.entryForms[catId];
      if (!cat || !cat.allow_warehouse || !f) return;
      const currentScope = this.whScope[catId] || 'all';
      if (currentScope !== 'all' && !this.getWhScopePills(catId).some(p => p.value === currentScope)) {
        this.whScope[catId] = 'all';
      }
      if (forcePartnerChanged) {
        this.userClearedWh[catId] = false;
      }
      const catData = this.getWhSelectData(catId);
      if (
        !this.manualWhSelected[catId]
        && f.warehouse_id != null
        && this.autoSelectedWh[catId] != null
        && Number(f.warehouse_id) === Number(this.autoSelectedWh[catId])
        && !catData.byId.has(Number(f.warehouse_id))
      ) {
        const nextId = catData.linkedChambers?.[0]?.value ?? null;
        f.warehouse_id = nextId;
        this.autoSelectedWh[catId] = nextId;
        if (this.isWhFlow(cat)) {
          this.onWhChange(cat);
        }
        return;
      }
      const res = resolveAutoWarehouseUpdate({
        currentWarehouseId: f.warehouse_id,
        linkedChambers: catData.linkedChambers,
        autoSelectedId: this.autoSelectedWh[catId] ?? null,
        manualSelected: Boolean(this.manualWhSelected[catId]),
        userCleared: Boolean(this.userClearedWh[catId]),
        forcePartnerChanged,
      });
      if (res.shouldUpdate) {
        const prevId = f.warehouse_id;
        f.warehouse_id = res.nextWarehouseId;
        this.autoSelectedWh[catId] = res.nextAutoSelectedId;
        if (this.isWhFlow(cat)) {
          const whActuallyChanged = Number(prevId || 0) !== Number(res.nextWarehouseId || 0);
          const needLoad = res.nextWarehouseId != null && Number(this.whBalancesWarehouseId[catId] || 0) !== Number(res.nextWarehouseId);
          if (whActuallyChanged && (res.nextWarehouseId == null || needLoad)) {
            this.onWhChange(cat);
          }
        }
      }
    },
    syncAllDefaultWarehouses({ forcePartnerChanged = false } = {}) {
      (this.activeSections || []).forEach(catId => {
        this.syncDefaultWarehouseForCategory(catId, { forcePartnerChanged });
      });
    },
    removeDetailItem(item, category) {
      if (item?.selected_balance_id) {
        const qty = (category?.article_type === 'PackageType' && item.nbr_box > 0) ? item.nbr_box : (item.weight || 0);
        if (qty > 0) this._removeDeduction(item.selected_balance_id, qty);
      }
      this.shippingStore.remove_detail(item._uid);
    },
    toggleSection(cat) {
      if (this.activeSections.includes(cat.id)) {
        if (this.activeSections.length > 1) {
          this.removeGroup(cat.id);
        }
      } else {
        this.addSection(cat);
      }
    },
    addSection(dc) {
      if (!this.activeSections.includes(dc.id)) {
        this.activeSections.push(dc.id);
        this.initForm(dc.id, dc);
      }
    },
    removeGroup(catId) {
      const items = this.shippingStore.shipping.details.filter(d => d.detail_shipping_category_id === catId);
      items.forEach(d => this.shippingStore.remove_detail(d._uid));
      this.activeSections = this.activeSections.filter(id => id !== catId);
      delete this.entryForms[catId];
    },
    getSectionItemCount(catId) {
      return (this.shippingStore.shipping?.details || []).filter(d => d.detail_shipping_category_id === catId).length;
    },
    getGroupTotalWeight(group) {
      return group.items.reduce((sum, item) => sum + (parseFloat(item.weight) || 0), 0);
    },
    getGroupTotalPrice(group) {
      return group.items.reduce((sum, item) => sum + (parseFloat(item.total_price) || 0), 0);
    },
    getFormPricePreview(cat) {
      const f = this.entryForms[cat.id];
      if (!f) return null;
      if (f.total_price && Number(f.total_price) > 0) {
        return `${this.main.formatDisplayNumber(f.total_price)} ${this.main.currency}`;
      }
      return null;
    },
    isFormValid(category) {
      const f = this.entryForms[category.id];
      if (!f) return false;
      if (category.article_type === 'text') {
        if (!f.article_description?.trim()) return false;
      } else {
        if (!f.stockable_id) return false;
      }
      if (category.allow_weight && (!f.weight || f.weight <= 0)) return false;
      if (category.allow_unit_price && (!f.unit_price || f.unit_price <= 0)) return false;
      if (category.allow_price && (!category.allow_weight || !category.allow_unit_price) && (!f.total_price || f.total_price <= 0)) return false;
      if (category.allow_package_type && !f.package_type_id) return false;
      if (category.allow_warehouse && !f.warehouse_id) return false;
      if (this.isWhFlow(category)) {
        if (!f.selected_balance_id) return false;
        if (this.isWtOver(category)) return false;
      }
      return true;
    },
    onFormEnterKey(category) {
      if (this.isFormValid(category)) {
        this.addArticle(category);
      }
    },
    addArticle(cat) {
      const f = this.entryForms[cat.id];
      if (!f) return;
      if (cat.article_type === 'PackageType') {
        f.package_type_id = f.stockable_id;
      }
      this.recalcForm(cat);
      this.shippingStore.add_detail(cat.id);
      const last = this.shippingStore.shipping.details[this.shippingStore.shipping.details.length - 1];
      Object.assign(last, {
        article_description: f.article_description || null,
        stockable_type: cat.article_type !== 'text' ? cat.article_type : null,
        stockable_id: f.stockable_id,
        weight: f.weight,
        unit_price: f.unit_price,
        total_price: f.total_price,
        weight_invoice: f.weight_invoice,
        warehouse_id: f.warehouse_id,
        warehouse_operation: cat.warehouse_operation || (f.warehouse_id ? 'stock_out' : null),
        package_type_id: f.package_type_id || (cat.article_type === 'PackageType' ? f.stockable_id : null),
        nbr_box: f.nbr_box,
        selected_balance_id: f.selected_balance_id,
        entry_bon: f.entry_bon || this.selectedLots[cat.id]?.bonDisplay || this.selectedLots[cat.id]?.entry_bon || null,
        expected_lock_version: f.expected_lock_version ?? this.selectedLots[cat.id]?.lock_version ?? null,
      });

      // Track local deduction for frontend sync
      if (f.selected_balance_id) {
        const qty = (cat.article_type === 'PackageType' && f.nbr_box > 0) ? f.nbr_box : (f.weight || 0);
        if (qty > 0) this._addDeduction(f.selected_balance_id, qty);
      }

      this.shippingStore.recalc_totals();
      this.initForm(cat.id, cat);
      this.$nextTick(() => {
        const c = this.$refs['group_' + cat.id];
        const el = c?.[0] || c;
        if (el) {
          const input = el.querySelector('input');
          if (input) input.focus();
        }
      });
    },
    editArticle(item, cat) {
      if (item.selected_balance_id) {
        const qty = (cat?.article_type === 'PackageType' && item.nbr_box > 0) ? item.nbr_box : (item.weight || 0);
        if (qty > 0) this._removeDeduction(item.selected_balance_id, qty);
      }
      this.manualWhSelected[cat.id] = true;
      this.userClearedWh[cat.id] = item.warehouse_id == null;
      this.autoSelectedWh[cat.id] = null;
      this.whScope[cat.id] = 'all';
      let unitPrice = item.unit_price;
      let isAuto = false;
      let isManual = true;
      if (['FishType', 'GuanoType', 'PackageType'].includes(cat?.article_type) && item?.stockable_id) {
        const ruleInfo = this.resolveConfiguredPriceRule(cat, item.stockable_id);
        if (ruleInfo && ruleInfo.is_readonly && ruleInfo.expected !== null) {
          const hasEntered = unitPrice !== null && unitPrice !== undefined && unitPrice !== '' && Number.isFinite(Number(unitPrice));
          if (!hasEntered) {
            unitPrice = ruleInfo.expected;
            isAuto = true;
            isManual = false;
          } else if (Math.abs(Math.round(Number(unitPrice) * 100) - Math.round(Number(ruleInfo.expected) * 100)) < 1) {
            isAuto = true;
            isManual = false;
          }
        }
      }
      this.entryForms[cat.id] = {
        article_description: item.article_description || '',
        stockable_id: item.stockable_id,
        weight: item.weight,
        unit_price: unitPrice,
        _unit_price_auto: isAuto,
        _unit_price_manual: isManual,
        total_price: item.total_price,
        weight_invoice: item.weight_invoice,
        warehouse_id: item.warehouse_id,
        package_type_id: item.package_type_id,
        nbr_box: item.nbr_box,
        selected_balance_id: item.selected_balance_id || null,
        entry_bon: item.entry_bon || null,
        expected_lock_version: item.expected_lock_version ?? null,
      };
      this.shippingStore.remove_detail(item._uid);
      if (unitPrice !== item.unit_price) {
        this.recalcForm(cat);
      }
      if (item.warehouse_id && this.isWhFlow(cat)) {
        const sameWhLoaded = Number(this.whBalancesWarehouseId[cat.id] || 0) === Number(item.warehouse_id) && this.whBalances[cat.id]?.length > 0;
        if (!sameWhLoaded) {
          this.fetchWhBalances(cat);
        }
      }
    },
    getStockOpts(category) {
      const articleType = category.article_type || category;
      if (articleType === 'FishType') {
        let fishList = this.auth.fish_type.list;
        const filter = category.fish_type_filter;
        if (filter && filter !== 'all') {
          fishList = fishList.filter(f => f.type === filter);
        }
        return fishList.map(f => ({ title: f[`name_${this.lang}`] || f.name_en, value: f.id }));
      }
      if (articleType === 'GuanoType') return this.auth.guano_type.list.map(g => ({ title: g[`name_${this.lang}`] || g.name_en, value: g.id }));
      if (articleType === 'PackageType') return this.auth.package_type.list.map(p => ({ title: p[`name_${this.lang}`] || p.name_en, value: p.id }));
      return [];
    },
    getArticleName(item, cat) {
      if (cat.article_type === 'text') return item.article_description || '-';
      const opts = this.getStockOpts(cat);
      const found = opts.find(o => o.value === item.stockable_id);
      if (found) return found.title;
      const st = item.stockable_type;
      if (st === 'FishType') {
        const f = this.auth.fish_type.list.find(f => f.id === item.stockable_id);
        if (f) return f[`name_${this.lang}`] || f.name_en || f.name_fr || `#${item.stockable_id}`;
      }
      if (st === 'GuanoType') {
        const g = this.auth.guano_type.list.find(g => g.id === item.stockable_id);
        if (g) return g[`name_${this.lang}`] || g.name_en || g.name_fr || `#${item.stockable_id}`;
      }
      if (st === 'PackageType') {
        const p = this.auth.package_type.list.find(p => p.id === item.stockable_id);
        if (p) return p[`name_${this.lang}`] || p.name_en || p.name_fr || `#${item.stockable_id}`;
      }
      return '-';
    },
    getPackageTypeName(id) {
      const p = this.auth.package_type.list.find(p => p.id === id);
      return p ? (p[`name_${this.lang}`] || p.name_en || `#${id}`) : '-';
    },
    getHeaders(cat) {
      const h = [{ title: this.$t('type_article'), key: 'article', sortable: false }];
      if (cat.allow_package_type || cat.allow_nbr_box) {
        h.push({ title: this.$t('package_type'), key: 'package_type', sortable: false });
        h.push({ title: this.$t('nbr_boxes'), key: 'nbr_box', sortable: false });
      }
      if (cat.allow_weight) h.push({ title: this.$t('weight') + ' (Kg)', key: 'weight', sortable: false });
      if (cat.allow_weight) h.push({ title: this.$t('total_weight_invoice'), key: 'weight_invoice', sortable: false });
      if (cat.allow_unit_price) h.push({ title: this.$t('unit_price'), key: 'unit_price', sortable: false });
      if (cat.allow_price) h.push({ title: this.$t('total_price'), key: 'total_price', sortable: false });
      if (cat.allow_warehouse) h.push({ title: this.$t('warehouse'), key: 'warehouse', sortable: false });
      if (this.isWhFlow(cat)) h.push({ title: this.$t('lot_entry_bon'), key: 'entry_bon', sortable: false });
      h.push({ title: this.$t('actions'), key: 'actions', sortable: false, width: 144 });
      return h;
    },
    getFilterableColumns(cat) {
      return this.getHeaders(cat).filter(h => h.key !== 'actions');
    },
    getDisplayValue(item, key, cat) {
      if (key === 'article') return this.getArticleName(item, cat);
      if (key === 'package_type') return item.package_type_id ? this.getPackageTypeName(item.package_type_id) : '';
      if (key === 'nbr_box') return item.nbr_box != null ? String(item.nbr_box) : '';
      if (key === 'warehouse') return item.warehouse_id ? this.getWarehouseDisplay(item.warehouse_id) : '';
      if (key === 'entry_bon') return item.entry_bon || (item.selected_balance_id ? `#${item.selected_balance_id}` : '');
      if (['weight', 'weight_invoice', 'unit_price', 'total_price'].includes(key)) return item[key] != null ? String(item[key]) : '';
      return item[key] != null ? String(item[key]) : '';
    },
    getFilteredItems(group) {
      const filters = this.columnFilters[group.category.id];
      if (!filters) return group.items;
      return group.items.filter(item => Object.entries(filters).every(([key, sel]) => !sel || sel.length === 0 || sel.includes(this.getDisplayValue(item, key, group.category))));
    },
    getFilterOptions(group, colKey) {
      const filters = this.columnFilters[group.category.id] || {};
      let items = group.items;
      Object.entries(filters).forEach(([key, sel]) => {
        if (key !== colKey && sel && sel.length > 0) items = items.filter(i => sel.includes(this.getDisplayValue(i, key, group.category)));
      });
      const vals = [...new Set(items.map(i => this.getDisplayValue(i, colKey, group.category)).filter(v => v !== ''))];
      return vals.sort().map(v => ({ title: v, value: v }));
    },
    hasFilter(catId, colKey) {
      const f = this.columnFilters[catId];
      return f && f[colKey] && f[colKey].length > 0;
    },
    getColumnFilter(catId, colKey) {
      return this.columnFilters[catId]?.[colKey] || [];
    },
    setColumnFilter(catId, colKey, val) {
      if (!this.columnFilters[catId]) this.columnFilters[catId] = {};
      this.columnFilters[catId][colKey] = val;
    },
    clearColumnFilter(catId, colKey) {
      if (this.columnFilters[catId]) this.columnFilters[catId][colKey] = [];
    },
    recalcForm(category) {
      const f = this.entryForms[category.id];
      if (!f) return;
      const w = parseFloat(f.weight) || 0;
      const nbrBox = parseFloat(f.nbr_box) || 0;
      const up = parseFloat(f.unit_price) || 0;

      if (category.article_type === 'PackageType') {
        f.package_type_id = f.stockable_id;
        const qty = nbrBox > 0 ? nbrBox : w;
        if (category.allow_unit_price && qty > 0) {
          f.total_price = Math.round(qty * up * 100) / 100;
        }
      } else {
        if (category.allow_weight && category.allow_unit_price) {
          f.total_price = Math.round(w * up * 100) / 100;
        }
        if (category.allow_package_type && category.allow_nbr_box && f.package_type_id) {
          const pkg = this.auth.package_type.list.find(p => p.id === f.package_type_id);
          if (pkg && pkg.size > 0 && w > 0) {
            f.nbr_box = Math.round((w / pkg.size) * 100) / 100;
          }
        } else if (category.article_type !== 'PackageType') {
          f.nbr_box = null;
        }
      }
    },
    onWeightInput(category) {
      const f = this.entryForms[category.id];
      if (f) f.weight_invoice = f.weight;
      this.recalcForm(category);
    },
    deleteSelected(catId) {
      const uids = this.selectedItems[catId] || [];
      const cat = this.detailCats.find(c => c.id === catId);
      uids.forEach(uid => {
        const item = this.shippingStore.shipping.details.find(d => d._uid === uid);
        this.removeDetailItem(item || { _uid: uid }, cat);
      });
      this.selectedItems[catId] = [];
    },
    // === Warehouse-first flow methods ===
    loadAvailableBalances(category) {
      return this.fetchWhBalances(category);
    },
    async fetchWhBalances(category) {
      const f = this.entryForms[category.id];
      if (!f?.warehouse_id) {
        this.whBalances[category.id] = [];
        this.whBalancesWarehouseId[category.id] = null;
        this.whBalances = { ...this.whBalances };
        return;
      }
      const targetWhId = f.warehouse_id;
      this.balLoading[category.id] = true;
      this.balLoading = { ...this.balLoading };
      try {
        const params = { warehouse_id: targetWhId };
        if (category.article_type && category.article_type !== 'text') params.stockable_type = category.article_type;
        const res = await axios.get('/api/warehouses/available-balances', { params });
        if (Number(this.entryForms[category.id]?.warehouse_id || 0) !== Number(targetWhId)) return;
        this.whBalances[category.id] = res.data.balances || [];
        this.whBalancesWarehouseId[category.id] = targetWhId;
      } catch (e) {
        if (Number(this.entryForms[category.id]?.warehouse_id || 0) !== Number(targetWhId)) return;
        console.error(e);
        this.whBalances[category.id] = [];
        this.whBalancesWarehouseId[category.id] = null;
      }
      this.balLoading[category.id] = false;
      this.whBalances = { ...this.whBalances };
      this.balLoading = { ...this.balLoading };
    },
    getWhArticleOpts(category) {
      const bals = this.whBalances[category.id] || [];
      const map = {};
      bals.forEach(b => {
        const key = `${b.stockable_type}_${b.stockable_id}`;
        if (!map[key]) {
          const name = b.stockable ? (b.stockable[`name_${this.lang}`] || b.stockable.name_en || b.stockable.name_fr || `#${b.stockable_id}`) : `#${b.stockable_id}`;
          map[key] = { id: b.stockable_id, type: b.stockable_type, name, totalW: 0, totalPkg: 0 };
        }
        const ded = this._getDeduction(b.id);
        const remW = Math.max(0, parseFloat(b.remaining_weight || 0) - ded);
        const outPkg = (b.operations || []).reduce((s, op) => s + (parseFloat(op.package_count) || 0), 0);
        const remPkg = Math.max(0, parseFloat(b.package_count || 0) - outPkg - ded);
        map[key].totalW += remW;
        map[key].totalPkg += remPkg;
      });
      return Object.values(map)
        .filter(a => a.type === 'PackageType' ? (a.totalPkg > 0 || a.totalW > 0) : a.totalW > 0)
        .map(a => {
          let remainLabel = `${this.main.formatDisplayNumber(a.totalW)} Kg`;
          if (a.type === 'PackageType' && a.totalPkg > 0) {
            remainLabel = `${this.main.formatDisplayNumber(a.totalPkg)} ${this.$t('boxes')}`;
          }
          return { title: a.name, value: a.id, remainLabel };
        });
    },
    getWhBalanceOpts(category) {
      const f = this.entryForms[category.id];
      if (!f) return [];
      return (this.whBalances[category.id] || []).filter(b => b.stockable_id === f.stockable_id).map(b => {
        const ded = this._getDeduction(b.id);
        const remW = Math.max(0, parseFloat(b.remaining_weight || 0) - ded);
        const outPkg = (b.operations || []).reduce((s, op) => s + (parseFloat(op.package_count) || 0), 0);
        const remPkg = Math.max(0, parseFloat(b.package_count || 0) - outPkg - ded);
        const isPkg = b.stockable_type === 'PackageType';
        const remain = isPkg && remPkg > 0 ? remPkg : remW;
        const unit = isPkg && remPkg > 0 ? this.$t('boxes') : 'Kg';

        return {
          title: `${b.reception_tracking_number || '-'} - (${this.main.formatDisplayNumber(remain)} ${unit})`,
          sub: `${this.$t('date')}: ${b.date ? b.date.substring(0, 10) : '-'} · ${b.supplier_name || ''}`,
          value: b.id,
          _remain: remain,
        };
      }).filter(o => o._remain > 0);
    },
    getRequestedQty(category) {
      const f = this.entryForms[category.id];
      if (!f) return 0;
      return (category.article_type === 'PackageType' && f.nbr_box > 0) ? (parseFloat(f.nbr_box) || 0) : (parseFloat(f.weight) || 0);
    },
    onLotSelected(category, lot) {
      this.selectedLots[category.id] = lot || null;
      const f = this.entryForms[category.id];
      if (!f) return;
      if (lot) {
        f.entry_bon = lot.entry_bon || lot.bonDisplay || lot.reception_tracking_number || null;
        f.expected_lock_version = lot.lock_version ?? null;
        if (lot.warehouse_id && Number(f.warehouse_id || 0) !== Number(lot.warehouse_id)) {
          f.warehouse_id = Number(lot.warehouse_id);
          this.manualWhSelected[category.id] = true;
          this.userClearedWh[category.id] = false;
          if (lot._preservedOutsideRegime) {
            this.whScope[category.id] = 'all';
          }
        }
        if (category.article_type === 'PackageType') {
          f.package_type_id = f.stockable_id;
        }
      } else {
        f.entry_bon = null;
        f.expected_lock_version = null;
      }
    },
    getSelBal(category) {
      if (this.selectedLots[category.id]) return this.selectedLots[category.id];
      const f = this.entryForms[category.id];
      if (!f?.selected_balance_id) return null;
      return (this.whBalances[category.id] || []).find(b => b.id === f.selected_balance_id) || null;
    },
    getSelBalRemain(category) {
      const lot = this.selectedLots[category.id];
      if (lot && lot.effectiveRemaining != null) {
        return Number(lot.effectiveRemaining);
      }
      const bal = this.getSelBal(category);
      if (!bal) return 0;
      const ded = this._getDeduction(bal.id);
      const isPkg = bal.stockable_type === 'PackageType';
      if (isPkg) {
        const outPkg = (bal.operations || []).reduce((s, op) => s + (parseFloat(op.package_count) || 0), 0);
        const remPkg = Math.max(0, parseFloat(bal.package_count || 0) - outPkg - ded);
        if (remPkg > 0) return remPkg;
      }
      return Math.max(0, parseFloat(bal.remaining_weight || 0) - ded);
    },
    getSelBalUnit(category) {
      const lot = this.selectedLots[category.id];
      if (lot?.unitLabel) return lot.unitLabel;
      const bal = this.getSelBal(category);
      if (!bal) return 'Kg';
      if (bal.stockable_type === 'PackageType') return this.$t('boxes');
      return 'Kg';
    },
    onWhChange(category) {
      const f = this.entryForms[category.id];
      if (f) {
        const selLot = this.selectedLots[category.id];
        if (selLot && f.warehouse_id && Number(selLot.warehouse_id) !== Number(f.warehouse_id)) {
          f.selected_balance_id = null;
          f.entry_bon = null;
          f.expected_lock_version = null;
          this.selectedLots[category.id] = null;
        }
      }
    },
    clearWh(category) {
      const f = this.entryForms[category.id];
      if (f) {
        f.warehouse_id = null;
      }
    },
    onWhArticleChange(category) {
      const f = this.entryForms[category.id];
      if (f) {
        f.selected_balance_id = null;
        f.entry_bon = null;
        f.expected_lock_version = null;
        this.selectedLots[category.id] = null;
        if (category.article_type === 'PackageType') {
          f.package_type_id = f.stockable_id;
          this._autoFillUnitPriceForForm(category);
        } else if (['FishType', 'GuanoType'].includes(category.article_type)) {
          this._autoFillUnitPriceForForm(category);
        }
      }
    },
    clearWhArticle(category) {
      const f = this.entryForms[category.id];
      if (f) {
        f.stockable_id = null;
        f.selected_balance_id = null;
        f.entry_bon = null;
        f.expected_lock_version = null;
        this.selectedLots[category.id] = null;
        if (category.article_type === 'PackageType') {
          f.package_type_id = null;
        }
        if (['PackageType', 'FishType', 'GuanoType'].includes(category.article_type)) {
          if (f._unit_price_auto) {
            f.unit_price = null;
            f._unit_price_auto = false;
            f._unit_price_manual = false;
            this.recalcForm(category);
          }
        }
      }
    },
    onStdArticleChange(category) {
      const f = this.entryForms[category.id];
      if (!f) return;
      if (category.article_type === 'PackageType') {
        f.package_type_id = f.stockable_id || null;
        this._autoFillUnitPriceForForm(category);
      } else if (['FishType', 'GuanoType'].includes(category.article_type)) {
        this._autoFillUnitPriceForForm(category);
      }
    },
    clearStdArticle(category) {
      const f = this.entryForms[category.id];
      if (!f) return;
      f.stockable_id = null;
      this.onStdArticleChange(category);
    },
    isPriceStoreLoaded(category) {
      if (category?.article_type === 'FishType') return Boolean(this.fishTypeStore?.pricesLoaded);
      if (category?.article_type === 'GuanoType') return Boolean(this.guanoTypeStore?.pricesLoaded);
      if (category?.article_type === 'PackageType') return Boolean(this.packageTypeStore?.pricesLoaded);
      return false;
    },
    resolveConfiguredSellingPrice(packageTypeId) {
      void this.packageTypeStore.priceVersion;
      if (!packageTypeId) return null;
      const fn = this.packageTypeStore.resolveUnitPrice;
      if (typeof fn !== 'function') return null;
      return fn.call(this.packageTypeStore, packageTypeId, this.shippingDate, 'selling_unit_price');
    },
    resolveConfiguredPriceRule(category, stockableId) {
      if (!category || !stockableId) return null;
      if (category.article_type === 'PackageType') {
        void this.packageTypeStore.priceVersion;
        const ruleFn = this.packageTypeStore.resolvePriceRule;
        const rule = typeof ruleFn === 'function'
          ? ruleFn.call(this.packageTypeStore, stockableId, this.shippingDate, 'selling_unit_price')
          : null;
        const expected = this.resolveConfiguredSellingPrice(stockableId);
        if (expected === null || expected === undefined) return null;
        return { expected: Number(expected), is_readonly: Boolean(rule?.is_readonly), rule };
      }
      if (category.article_type === 'FishType') {
        void this.fishTypeStore.priceVersion;
        const ruleFn = this.fishTypeStore.resolvePriceRule;
        const rule = typeof ruleFn === 'function'
          ? ruleFn.call(this.fishTypeStore, stockableId, 'shipping', this.shippingCategoryId, this.shippingDate)
          : null;
        if (!rule || rule.unit_price === null || rule.unit_price === undefined || rule.unit_price === '') return null;
        const expected = Number(rule.unit_price);
        if (!Number.isFinite(expected)) return null;
        return { expected, is_readonly: Boolean(rule.is_readonly), rule };
      }
      if (category.article_type === 'GuanoType') {
        void this.guanoTypeStore.priceVersion;
        const ruleFn = this.guanoTypeStore.resolvePriceRule;
        const rule = typeof ruleFn === 'function'
          ? ruleFn.call(this.guanoTypeStore, stockableId, 'shipping', this.shippingCategoryId, this.shippingDate)
          : null;
        if (!rule || rule.unit_price === null || rule.unit_price === undefined || rule.unit_price === '') return null;
        const expected = Number(rule.unit_price);
        if (!Number.isFinite(expected)) return null;
        return { expected, is_readonly: Boolean(rule.is_readonly), rule };
      }
      return null;
    },
    getReadonlyLockedHint(category, item = null) {
      const isPkg = category?.article_type === 'PackageType' || String(item?.stockable_type || '').includes('PackageType');
      if (isPkg) return this.$t('pkg_price_readonly_locked_hint');
      const isGuano = category?.article_type === 'GuanoType' || String(item?.stockable_type || '').includes('GuanoType');
      if (isGuano) return this.$t('guano_price_readonly_locked_hint');
      return this.$t('fish_price_readonly_locked_hint');
    },
    isUnitPriceReadonly(category) {
      if (!category || !['FishType', 'GuanoType', 'PackageType'].includes(category.article_type)) return false;
      const f = this.entryForms[category.id];
      if (!f || !f.stockable_id) return false;
      const ruleInfo = this.resolveConfiguredPriceRule(category, f.stockable_id);
      return Boolean(ruleInfo && ruleInfo.is_readonly);
    },
    _autoFillUnitPriceForForm(category) {
      const f = this.entryForms[category.id];
      if (!f || !['PackageType', 'FishType', 'GuanoType'].includes(category.article_type)) return;
      if (!f.stockable_id) {
        if (f._unit_price_auto) {
          f.unit_price = null;
          f._unit_price_auto = false;
          f._unit_price_manual = false;
          this.recalcForm(category);
        }
        return;
      }
      const ruleInfo = this.resolveConfiguredPriceRule(category, f.stockable_id);
      if (ruleInfo && ruleInfo.expected !== null) {
        f.unit_price = ruleInfo.expected;
        f._unit_price_auto = true;
        f._unit_price_manual = false;
        this.recalcForm(category);
      } else {
        if (f._unit_price_auto) {
          f._unit_price_auto = false;
        }
        f._unit_price_manual = false;
      }
    },
    _autoFillSellingPriceForForm(category) {
      this._autoFillUnitPriceForForm(category);
    },
    onUnitPriceInput(category) {
      if (this.isUnitPriceReadonly(category)) return;
      const f = this.entryForms[category.id];
      if (f) {
        f._unit_price_auto = false;
        f._unit_price_manual = true;
      }
      this.recalcForm(category);
    },
    applyConfiguredUnitPrice(category) {
      const f = this.entryForms[category.id];
      if (!f || !f.stockable_id) return;
      const ruleInfo = this.resolveConfiguredPriceRule(category, f.stockable_id);
      if (!ruleInfo || ruleInfo.expected === null) return;
      f.unit_price = ruleInfo.expected;
      f._unit_price_auto = true;
      f._unit_price_manual = false;
      this.recalcForm(category);
    },
    _refreshAutoUnitPrices(allowInitialFill = false) {
      (this.detailCats || []).forEach(category => {
        if (!['PackageType', 'FishType', 'GuanoType'].includes(category.article_type)) return;
        const f = this.entryForms[category.id];
        if (!f || !f.stockable_id) return;
        const isUnset = f.unit_price === null || f.unit_price === undefined || f.unit_price === '';
        const ruleInfo = this.resolveConfiguredPriceRule(category, f.stockable_id);
        if (!ruleInfo || ruleInfo.expected === null) return;
        if (f._unit_price_auto || (allowInitialFill && !f._unit_price_manual && isUnset) || (ruleInfo.is_readonly && isUnset)) {
          f.unit_price = ruleInfo.expected;
          f._unit_price_auto = true;
          f._unit_price_manual = false;
          this.recalcForm(category);
        }
      });
    },
    _refreshAutoSellingPrices(allowInitialFill = false) {
      this._refreshAutoUnitPrices(allowInitialFill);
    },
    getEntryFormPriceStatus(category) {
      if (!category || !['PackageType', 'FishType', 'GuanoType'].includes(category.article_type)) return null;
      const f = this.entryForms[category.id];
      if (!f || !f.stockable_id) return null;
      const hasEntered = f.unit_price !== null && f.unit_price !== undefined && f.unit_price !== '' && Number.isFinite(Number(f.unit_price));
      if (category.article_type === 'PackageType') {
        void this.packageTypeStore.priceVersion;
        if (typeof this.packageTypeStore.checkPriceMismatch === 'function') {
          const res = this.packageTypeStore.checkPriceMismatch(
            f.stockable_id,
            this.shippingDate,
            'selling_unit_price',
            hasEntered ? Number(f.unit_price) : null
          );
          if (!res || res.expected === null || res.expected === undefined) return null;
          return {
            ...res,
            is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly),
            mismatch: hasEntered ? Boolean(res.mismatch) : false,
            hasEntered,
          };
        }
      } else if (category.article_type === 'FishType') {
        void this.fishTypeStore.priceVersion;
        if (typeof this.fishTypeStore.checkPriceMismatch === 'function') {
          const res = this.fishTypeStore.checkPriceMismatch(
            f.stockable_id,
            'shipping',
            this.shippingCategoryId,
            this.shippingDate,
            hasEntered ? Number(f.unit_price) : null
          );
          if (!res || res.expected === null || res.expected === undefined) return null;
          return {
            ...res,
            is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly),
            mismatch: hasEntered ? Boolean(res.mismatch) : false,
            hasEntered,
          };
        }
      } else if (category.article_type === 'GuanoType') {
        void this.guanoTypeStore.priceVersion;
        if (typeof this.guanoTypeStore.checkPriceMismatch === 'function') {
          const res = this.guanoTypeStore.checkPriceMismatch(
            f.stockable_id,
            'shipping',
            this.shippingCategoryId,
            this.shippingDate,
            hasEntered ? Number(f.unit_price) : null
          );
          if (!res || res.expected === null || res.expected === undefined) return null;
          return {
            ...res,
            is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly),
            mismatch: hasEntered ? Boolean(res.mismatch) : false,
            hasEntered,
          };
        }
      }
      const ruleInfo = this.resolveConfiguredPriceRule(category, f.stockable_id);
      if (!ruleInfo || ruleInfo.expected === null) return null;
      const expected = ruleInfo.expected;
      if (!hasEntered) return { expected, is_readonly: Boolean(ruleInfo.is_readonly), mismatch: false, diff: null, direction: null, rule: ruleInfo.rule, hasEntered: false };
      const diff = Math.round((Number(f.unit_price) - expected) * 100) / 100;
      const mismatch = Math.abs(diff) >= 0.01;
      return { expected, is_readonly: Boolean(ruleInfo.is_readonly), mismatch, diff, direction: mismatch ? (diff > 0 ? 'higher' : 'lower') : null, rule: ruleInfo.rule, hasEntered: true };
    },
    getRowPriceMismatch(item, category) {
      void this.packageTypeStore.priceVersion;
      void this.fishTypeStore.priceVersion;
      void this.guanoTypeStore.priceVersion;
      const isPkg = category?.article_type === 'PackageType' || String(item?.stockable_type || '').includes('PackageType');
      const isFish = !isPkg && (category?.article_type === 'FishType' || String(item?.stockable_type || '').includes('FishType'));
      const isGuano = !isPkg && !isFish && (category?.article_type === 'GuanoType' || String(item?.stockable_type || '').includes('GuanoType'));
      if ((!isPkg && !isFish && !isGuano) || !item?.stockable_id) return null;
      const hasEntered = item.unit_price !== null && item.unit_price !== undefined && item.unit_price !== '' && Number.isFinite(Number(item.unit_price));
      if (!hasEntered) return null;
      if (isPkg && typeof this.packageTypeStore.checkPriceMismatch === 'function') {
        const res = this.packageTypeStore.checkPriceMismatch(
          item.stockable_id,
          this.shippingDate,
          'selling_unit_price',
          Number(item.unit_price)
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (isFish && typeof this.fishTypeStore.checkPriceMismatch === 'function') {
        const res = this.fishTypeStore.checkPriceMismatch(
          item.stockable_id,
          'shipping',
          this.shippingCategoryId,
          this.shippingDate,
          Number(item.unit_price)
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      if (isGuano && typeof this.guanoTypeStore.checkPriceMismatch === 'function') {
        const res = this.guanoTypeStore.checkPriceMismatch(
          item.stockable_id,
          'shipping',
          this.shippingCategoryId,
          this.shippingDate,
          Number(item.unit_price)
        );
        return res ? { ...res, is_readonly: Boolean(res.is_readonly ?? res.rule?.is_readonly) } : null;
      }
      return null;
    },
    formatSignedDiff(diff) {
      if (diff === null || diff === undefined || !Number.isFinite(Number(diff))) return '0';
      const n = Number(diff);
      const sign = n > 0 ? '+' : n < 0 ? '-' : '';
      return `${sign}${this.main.formatDisplayNumber(Math.abs(n))}`;
    },
    onBalSelect(category) {
      const f = this.entryForms[category.id];
      if (f && category.article_type === 'PackageType') {
        f.package_type_id = f.stockable_id;
      }
    },
    clearBal(category) {
      const f = this.entryForms[category.id];
      if (f) f.selected_balance_id = null;
    },
    isWtOver(category) {
      const bal = this.getSelBal(category);
      if (!bal) return false;
      const f = this.entryForms[category.id];
      const qty = (category.article_type === 'PackageType' && f?.nbr_box > 0) ? f.nbr_box : f?.weight;
      return qty > 0 && qty > this.getSelBalRemain(category);
    },
    getWtHint(category) {
      const bal = this.getSelBal(category);
      if (!bal) return '';
      const f = this.entryForms[category.id];
      const qty = (category.article_type === 'PackageType' && f?.nbr_box > 0) ? f.nbr_box : f?.weight;
      if (!qty || qty <= 0) return '';
      const r = this.getSelBalRemain(category) - qty;
      const unit = this.getSelBalUnit(category);
      return r >= 0 ? `${this.$t('stock_after_sell')}: ${this.main.formatDisplayNumber(r)} ${unit}` : '';
    },
    // === Local deduction tracking (frontend sync) ===
    _addDeduction(balId, weight) {
      if (!this.localDeductions[balId]) this.localDeductions[balId] = 0;
      this.localDeductions[balId] += parseFloat(weight) || 0;
      this.localDeductions = { ...this.localDeductions };
    },
    _removeDeduction(balId, weight) {
      if (!this.localDeductions[balId]) return;
      this.localDeductions[balId] -= parseFloat(weight) || 0;
      if (this.localDeductions[balId] <= 0) delete this.localDeductions[balId];
      this.localDeductions = { ...this.localDeductions };
    },
    _getDeduction(balId) {
      return this.localDeductions[balId] || 0;
    },
    _persistLocal() {
      try {
        sessionStorage.setItem('detail_shippings_draft', JSON.stringify({
          entryForms: this.entryForms,
          activeSections: this.activeSections,
        }));
      } catch (e) { /* quota */ }
    },
    _syncActiveSections() {
      const details = this.shippingStore.shipping?.details || [];
      if (!details.length) return;
      const catIds = [...new Set(details.map(d => d.detail_shipping_category_id).filter(Boolean))];
      catIds.forEach(catId => {
        if (!this.activeSections.includes(catId)) {
          this.activeSections.push(catId);
          const cat = this.detailCats.find(c => c.id === catId);
          if (cat && !this.entryForms[catId]) this.initForm(catId, cat);
        }
      });
    },
  },
};
</script>

<style scoped>
.detail-shippings {
  font-family: 'Inter', sans-serif;
}
.text-shipping {
  color: #4643a0 !important;
}

.category-quick-bar {
  background: rgba(var(--v-theme-on-surface), .03);
  border: 1px solid rgba(var(--v-theme-on-surface), .08);
}
.detail-section-card {
  border: 1px solid rgba(var(--v-theme-on-surface), .08);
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
}
.live-preview-pill {
  background: rgba(76, 175, 80, .1);
  border: 1px solid rgba(76, 175, 80, .25);
}
.table-summary-strip {
  background: rgba(var(--v-theme-on-surface), .02);
}
.chamber-selector-box {
  background: rgba(var(--v-theme-on-surface), .02);
  border: 1px solid rgba(var(--v-theme-on-surface), .09);
  transition: border-color .2s ease, background .2s ease;
}
.chamber-selector-box--linked {
  border-color: rgba(70, 67, 160, .32);
  background: rgba(70, 67, 160, .04);
}
.chamber-dropdown-subheader {
  min-height: 30px !important;
  height: auto !important;
  padding-top: 4px;
  padding-bottom: 4px;
}
.cursor-pointer {
  cursor: pointer;
}
.ds-restore-price-btn {
  width: 22px !important;
  height: 22px !important;
  min-width: 22px !important;
  min-height: 22px !important;
}
</style>
