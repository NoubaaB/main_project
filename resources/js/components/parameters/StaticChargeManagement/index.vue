<template>
  <v-card class="fm-card" elevation="0">
    <!-- Hero Header -->
    <div class="fm-hero">
      <div class="fm-hero-inner">
        <div class="d-flex align-center ga-4">
          <div class="fm-hero-icon">
            <v-icon size="28" color="white">mdi-cash-lock-open</v-icon>
          </div>
          <div>
            <div class="fm-hero-title">{{ $t('static_charge_management') }}</div>
            <div class="text-white text-caption" style="opacity:.7">{{ $t('static_charge_management_desc') }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Toolbar with SegmentedPillToggle (Fish Management style) -->
    <div class="fm-toolbar-card mx-4 mt-3 mb-2 pa-2 rounded-xl border d-flex flex-wrap align-center justify-space-between ga-3">
      <div class="d-flex flex-wrap align-center ga-3">
        <SegmentedPillToggle
          v-model="activeTab"
          :items="[
            { value: 'charges', label: $t('static_charges'), icon: 'mdi-format-list-bulleted', badge: store.list.length },
            { value: 'info', label: $t('how_it_works'), icon: 'mdi-information-outline' }
          ]"
          color="#00BCD4"
        />
      </div>
    </div>

    <v-card-text class="pa-4">
      <v-window v-model="activeTab">
        <!-- ============= STATIC CHARGES TAB ============= -->
        <v-window-item value="charges">
          <ErpDataTable
            table-key="param_static_charges"
            :headers="headers"
            :items="sortedCharges"
            :loading="store.loading"
            color="#42A5F5"
            :title="$t('static_charge_management')"
            :subtitle="$t('static_charges')"
            icon="mdi-cash-lock-open"
            export-filename="static_charges"
            :actions-width="120"
            :get-column-value="getChargeColumnValue"
            :get-sort-value="getChargeSortValue"
            :search-fields="['name_en', 'name_fr', 'name_es', 'description']"
            empty-icon="mdi-cash-lock-open"
            :empty-title="$t('no_static_charges_found')"
            :can-create="true"
            :create-label="$t('add_static_charge')"
            @create="openAddDialog"
          >
            <template #toolbar-right-extra>
              <v-btn
                color="#42A5F5"
                prepend-icon="mdi-plus"
                rounded="pill"
                variant="flat"
                size="small"
                class="text-white font-weight-bold param-add-btn px-4"
                @click="openAddDialog"
              >
                {{ $t('add_static_charge') }}
              </v-btn>
            </template>

            <template v-slot:[`item.name`]="{ item }">
              <span class="font-weight-medium">{{ getLocalizedName(item) }}</span>
            </template>

            <template v-slot:[`item.amount`]="{ item }">
              <div class="text-center font-weight-bold fnm-currency-num" style="color: #1565C0;">
                {{ formatNumber(item.amount) }} {{ main.currency }}
              </div>
            </template>

            <template v-slot:[`item.date_range_type`]="{ item }">
              <div class="text-center">
                <v-chip
                  size="small"
                  :color="dateRangeChipColor(item.date_range_type)"
                  variant="tonal"
                  label
                >
                  <v-icon start size="14">{{ dateRangeIcon(item.date_range_type) }}</v-icon>
                  {{ $t(item.date_range_type) }}
                </v-chip>
              </div>
            </template>

            <template v-slot:[`item.date_start`]="{ item }">
              <v-chip v-if="item.date_start" size="small" color="#42A5F5" variant="tonal" label>
                <v-icon start size="14">mdi-calendar-start</v-icon>
                {{ formatDate(item.date_start) }}
              </v-chip>
              <span v-else class="text-grey text-caption">—</span>
            </template>

            <template v-slot:[`item.date_end`]="{ item }">
              <v-chip v-if="item.date_end" size="small" color="warning" variant="tonal" label>
                <v-icon start size="14">mdi-calendar-end</v-icon>
                {{ formatDate(item.date_end) }}
              </v-chip>
              <v-chip v-else-if="item.date_range_type === 'ongoing'" size="small" color="success" variant="tonal" label>
                <v-icon start size="14">mdi-infinity</v-icon>
                {{ $t('ongoing') }}
              </v-chip>
              <v-chip v-else-if="item.date_range_type === 'all_time'" size="small" color="#42A5F5" variant="tonal" label>
                <v-icon start size="14">mdi-infinity</v-icon>
                {{ $t('all_time') }}
              </v-chip>
              <span v-else class="text-grey text-caption">—</span>
            </template>

            <template v-slot:[`item.is_active`]="{ item }">
              <div class="text-center">
                <v-icon :color="item.is_active ? 'success' : 'grey'">
                  {{ item.is_active ? 'mdi-check-circle' : 'mdi-close-circle' }}
                </v-icon>
              </div>
            </template>

            <template v-slot:[`item.actions`]="{ item }">
              <div class="param-actions-cell">
                <v-tooltip :text="$t('edit')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="#42A5F5" class="param-action-btn" @click="openEditDialog(item)">
                      <v-icon size="15">mdi-pencil</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
                <v-tooltip :text="$t('delete')" location="top">
                  <template #activator="{ props }">
                    <v-btn v-bind="props" icon size="28" variant="tonal" color="error" class="param-action-btn param-action-delete" @click="confirmDelete(item)">
                      <v-icon size="15">mdi-delete-outline</v-icon>
                    </v-btn>
                  </template>
                </v-tooltip>
              </div>
            </template>
          </ErpDataTable>
        </v-window-item>

        <!-- ============= HOW IT WORKS TAB ============= -->
        <v-window-item value="info">
          <v-card variant="outlined" class="rounded-xl border" color="#00BCD4">
            <v-card-title class="d-flex align-center pa-4 pb-2">
              <v-icon color="#00BCD4" class="mr-2">mdi-information-outline</v-icon>
              <span class="text-subtitle-1 font-weight-bold" style="color: #00838F;">{{ $t('how_it_works') }}</span>
            </v-card-title>
            <v-card-text class="pa-4 pt-2">
              <div class="sc-info-item mb-3">
                <v-icon size="18" color="#00BCD4" class="mr-2">mdi-infinity</v-icon>
                <span class="text-body-2">{{ $t('static_charge_info_all_time') }}</span>
              </div>
              <div class="sc-info-item mb-3">
                <v-icon size="18" color="warning" class="mr-2">mdi-calendar-range</v-icon>
                <span class="text-body-2">{{ $t('static_charge_info_date_range') }}</span>
              </div>
              <div class="sc-info-item mb-3">
                <v-icon size="18" color="success" class="mr-2">mdi-calendar-arrow-right</v-icon>
                <span class="text-body-2">{{ $t('static_charge_info_ongoing') }}</span>
              </div>
              <div class="sc-info-item">
                <v-icon size="18" color="#00BCD4" class="mr-2">mdi-chart-areaspline</v-icon>
                <span class="text-body-2">{{ $t('static_charge_info_charts') }}</span>
              </div>
            </v-card-text>
          </v-card>
        </v-window-item>
      </v-window>
    </v-card-text>

    <!-- Add/Edit Dialog -->
    <v-dialog v-model="dialog.show" max-width="680" persistent scrollable>
      <v-card class="rounded-xl overflow-hidden param-dialog-card" elevation="24">
        <!-- Dialog Header Banner -->
        <div class="param-dialog-header">
          <div class="d-flex align-center justify-space-between w-100">
            <div class="d-flex align-center ga-3">
              <div class="param-dialog-icon-badge" style="background: rgba(66, 165, 245, 0.15); color: #42A5F5;">
                <v-icon size="24">{{ dialog.editId ? 'mdi-pencil-box-outline' : 'mdi-plus-circle-outline' }}</v-icon>
              </div>
              <div>
                <div class="param-dialog-title">
                  {{ dialog.editId ? $t('edit_static_charge') : $t('add_static_charge') }}
                </div>
                <div class="param-dialog-subtitle">
                  {{ $t('static_charge_dialog_subtitle') || 'Paramétrez les charges d\'exploitation avec horizon temporel flexible' }}
                </div>
              </div>
            </div>
            <v-btn icon="mdi-close" variant="text" size="small" class="param-dialog-close" @click="dialog.show = false" />
          </div>
        </div>

        <v-card-text class="pa-5 param-dialog-body" style="max-height: 75vh;">
          <!-- Section 1: Multilingual Name with Tab Switcher -->
          <div class="sc-section-card rounded-xl pa-4 mb-4 border">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="d-flex align-center ga-2">
                <v-icon color="#00BCD4" size="18">mdi-translate</v-icon>
                <span class="text-caption font-weight-bold text-medium-emphasis">
                  {{ $t('charge_name_and_translations') || 'Nom de la charge & Traductions' }}
                </span>
              </div>
              <div class="d-flex align-center ga-1">
                <v-btn-toggle v-model="dialogLangTab" mandatory density="compact" rounded="lg" color="#00BCD4" variant="outlined">
                  <v-btn value="en" size="x-small" class="font-weight-bold">
                    <span class="mr-1">🇬🇧</span> EN
                    <v-icon v-if="dialog.form.name_en" size="10" color="success" class="ml-1">mdi-check</v-icon>
                  </v-btn>
                  <v-btn value="fr" size="x-small" class="font-weight-bold">
                    <span class="mr-1">🇫🇷</span> FR
                    <v-icon v-if="dialog.form.name_fr" size="10" color="success" class="ml-1">mdi-check</v-icon>
                  </v-btn>
                  <v-btn value="es" size="x-small" class="font-weight-bold">
                    <span class="mr-1">🇪🇸</span> ES
                    <v-icon v-if="dialog.form.name_es" size="10" color="success" class="ml-1">mdi-check</v-icon>
                  </v-btn>
                </v-btn-toggle>
                <v-tooltip :text="$t('copy_to_all_languages') || 'Copier vers toutes les langues'" location="top">
                  <template #activator="{ props }">
                    <v-btn
                      v-bind="props"
                      icon="mdi-content-copy"
                      size="x-small"
                      variant="tonal"
                      color="#00BCD4"
                      class="ml-1"
                      @click="copyActiveNameToAll"
                    />
                  </template>
                </v-tooltip>
              </div>
            </div>

            <!-- Active Language Name Input -->
            <v-text-field
              v-if="dialogLangTab === 'en'"
              v-model="dialog.form.name_en"
              :label="$t('name') + ' (EN)'"
              placeholder="e.g. Factory Electricity, Cold Storage Lease..."
              density="compact"
              variant="outlined"
              rounded="lg"
              color="#00BCD4"
              prepend-inner-icon="mdi-format-title"
              hide-details="auto"
            ></v-text-field>
            <v-text-field
              v-else-if="dialogLangTab === 'fr'"
              v-model="dialog.form.name_fr"
              :label="$t('name') + ' (FR)'"
              placeholder="Ex: Électricité Usine, Loyer Entrepôt..."
              density="compact"
              variant="outlined"
              rounded="lg"
              color="#00BCD4"
              prepend-inner-icon="mdi-format-title"
              hide-details="auto"
            ></v-text-field>
            <v-text-field
              v-else-if="dialogLangTab === 'es'"
              v-model="dialog.form.name_es"
              :label="$t('name') + ' (ES)'"
              placeholder="Ej: Electricidad Fábrica, Alquiler Almacén..."
              density="compact"
              variant="outlined"
              rounded="lg"
              color="#00BCD4"
              prepend-inner-icon="mdi-format-title"
              hide-details="auto"
            ></v-text-field>
          </div>

          <!-- Section 2: Amount & Active Status -->
          <v-row dense class="mb-4" align="center">
            <v-col cols="12" sm="7">
              <v-text-field
                v-model.number="dialog.form.amount"
                :label="$t('static_charge_amount')"
                density="compact"
                variant="outlined"
                rounded="lg"
                color="#00BCD4"
                type="number"
                min="0"
                step="0.01"
                :prefix="main.currency"
                prepend-inner-icon="mdi-cash-multiple"
                hide-details="auto"
              ></v-text-field>
            </v-col>
            <v-col cols="12" sm="5">
              <div class="sc-status-toggle-box rounded-lg pa-2 d-flex align-center justify-space-between border">
                <div class="d-flex align-center ga-2">
                  <v-icon :color="dialog.form.is_active ? 'success' : 'grey'" size="18">
                    {{ dialog.form.is_active ? 'mdi-check-circle' : 'mdi-close-circle' }}
                  </v-icon>
                  <span class="text-caption font-weight-bold">
                    {{ dialog.form.is_active ? ($t('active') || 'Actif') : ($t('inactive') || 'Inactif') }}
                  </span>
                </div>
                <v-switch
                  v-model="dialog.form.is_active"
                  color="#00BCD4"
                  density="compact"
                  hide-details
                ></v-switch>
              </div>
            </v-col>
          </v-row>

          <!-- Section 3: Validity Horizon (3 Cards) -->
          <div class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
              {{ $t('date_range_type') }}
            </div>
            <v-row dense>
              <v-col v-for="mode in staticDateModes" :key="mode.value" cols="12" sm="4">
                <div
                  class="sc-mode-card cursor-pointer"
                  :class="{ 'is-selected': dialog.form.date_range_type === mode.value }"
                  @click="dialog.form.date_range_type = mode.value"
                >
                  <div class="d-flex align-center justify-space-between mb-1">
                    <v-icon :color="dialog.form.date_range_type === mode.value ? '#00BCD4' : 'grey'" size="20">
                      {{ mode.icon }}
                    </v-icon>
                    <v-icon v-if="dialog.form.date_range_type === mode.value" color="#00BCD4" size="16">
                      mdi-radiobox-marked
                    </v-icon>
                    <v-icon v-else color="grey" size="16">mdi-radiobox-blank</v-icon>
                  </div>
                  <div class="mode-title font-weight-bold text-caption">{{ mode.title }}</div>
                  <div class="mode-desc text-caption text-medium-emphasis">{{ mode.desc }}</div>
                </div>
              </v-col>
            </v-row>
          </div>

          <!-- Section 4: Calendar / Presets (when not All Time) -->
          <div v-if="dialog.form.date_range_type !== 'all_time'" class="mb-4">
            <!-- Quick Presets Toolbar -->
            <div class="d-flex align-center ga-1 flex-wrap mb-2">
              <span class="text-caption text-medium-emphasis mr-1 font-weight-medium">
                {{ $t('quick_presets') || 'Périodes rapides' }}:
              </span>
              <v-btn
                v-for="p in datePresets"
                :key="p.id"
                size="x-small"
                variant="tonal"
                color="#00838F"
                rounded="lg"
                class="font-weight-medium"
                @click="applyDatePreset(p.id)"
              >
                {{ p.label }}
              </v-btn>
            </div>

            <!-- Date Display Strip with Duration -->
            <div class="d-flex align-center justify-space-between rounded-lg pa-2 mb-2 sc-date-summary-strip border">
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-chip size="small" color="#00BCD4" variant="tonal" class="font-weight-bold">
                  <v-icon start size="14">mdi-calendar-start</v-icon>
                  {{ formatDate(dialog.dateRange.start) }}
                </v-chip>
                <v-icon size="14" color="grey">mdi-arrow-right</v-icon>
                <v-chip
                  size="small"
                  :color="dialog.form.date_range_type === 'ongoing' ? 'success' : '#00BCD4'"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="14">{{ dialog.form.date_range_type === 'ongoing' ? 'mdi-infinity' : 'mdi-calendar-end' }}</v-icon>
                  {{ dialog.form.date_range_type === 'ongoing' ? ($t('ongoing') || 'Indéterminé') : formatDate(dialog.dateRange.end) }}
                </v-chip>
              </div>
              <v-chip size="x-small" variant="outlined" color="#00838F" class="font-weight-medium">
                {{ dialogDurationDays }}
              </v-chip>
            </div>

            <!-- Calendar Picker -->
            <div class="sc-calendar-container rounded-xl overflow-hidden border">
              <DatePicker
                v-if="dialog.form.date_range_type === 'date_range'"
                :is-dark="main.is_dark"
                v-model.range="dialog.dateRange"
                mode="date"
                :locale="main.lang?.short || 'en'"
                expanded
                color="teal"
              />
              <DatePicker
                v-if="dialog.form.date_range_type === 'ongoing'"
                :is-dark="main.is_dark"
                v-model="dialog.dateRange.start"
                mode="date"
                :locale="main.lang?.short || 'en'"
                expanded
                color="teal"
              />
            </div>
          </div>

          <!-- All Time Friendly Alert -->
          <v-alert
            v-if="dialog.form.date_range_type === 'all_time'"
            variant="tonal"
            color="#00BCD4"
            density="compact"
            rounded="lg"
            icon="mdi-infinity"
            class="text-caption mb-4"
          >
            {{ $t('static_charge_all_time_hint') }}
          </v-alert>

          <!-- Section 5: Description Note -->
          <div class="mb-3">
            <v-textarea
              v-model="dialog.form.description"
              :label="$t('description')"
              density="compact"
              variant="outlined"
              rounded="lg"
              color="#00BCD4"
              rows="2"
              auto-grow
              :counter="1000"
              :maxlength="1000"
              placeholder="Notes d'exploitation, modalités de calcul ou contrat..."
              hide-details="auto"
            ></v-textarea>
          </div>

          <!-- Section 6: Live Charge Preview Card -->
          <div class="sc-preview-card rounded-xl pa-3 border">
            <div class="d-flex align-center justify-space-between mb-2">
              <div class="d-flex align-center ga-2">
                <v-avatar size="22" color="rgba(0, 188, 212, 0.15)">
                  <v-icon color="#00838F" size="13">mdi-eye-outline</v-icon>
                </v-avatar>
                <span class="text-caption font-weight-bold text-medium-emphasis">
                  {{ $t('charge_preview') || 'Aperçu dans le tableau' }}
                </span>
              </div>
              <v-chip size="x-small" :color="dialog.form.is_active ? 'success' : 'grey'" variant="tonal" class="font-weight-bold">
                {{ dialog.form.is_active ? ($t('active') || 'Actif') : ($t('inactive') || 'Inactif') }}
              </v-chip>
            </div>
            <div class="d-flex align-center justify-space-between flex-wrap ga-2">
              <div>
                <div class="text-subtitle-2 font-weight-bold text-truncate" style="max-width: 280px;">
                  {{ activeDialogPreviewName }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  <v-icon size="12" class="mr-1" :color="dateRangeChipColor(dialog.form.date_range_type)">
                    {{ dateRangeIcon(dialog.form.date_range_type) }}
                  </v-icon>
                  <span v-if="dialog.form.date_range_type === 'all_time'">{{ $t('all_time') }}</span>
                  <span v-else-if="dialog.form.date_range_type === 'ongoing'">{{ formatDate(dialog.dateRange.start) }} → {{ $t('ongoing') }}</span>
                  <span v-else>{{ formatDate(dialog.dateRange.start) }} — {{ formatDate(dialog.dateRange.end) }}</span>
                </div>
              </div>
              <div class="text-end">
                <div class="text-subtitle-1 font-weight-black" style="color: #00838F;">
                  {{ formatNumber(dialog.form.amount) }} {{ main.currency }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ $t(dialog.form.date_range_type) }}
                </div>
              </div>
            </div>
          </div>
        </v-card-text>

        <!-- Dialog Footer Actions -->
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" color="grey" rounded="lg" class="px-4" @click="dialog.show = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-spacer></v-spacer>
          <v-btn
            variant="flat"
            color="#00BCD4"
            class="text-white font-weight-bold px-5"
            rounded="lg"
            :loading="dialog.saving"
            :disabled="!canSave || dialog.saving"
            prepend-icon="mdi-content-save"
            @click="saveDialog"
          >
            {{ dialog.editId ? $t('update') : $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Delete Confirm Dialog -->
    <v-dialog v-model="deleteDialog.show" max-width="440">
      <v-card class="rounded-xl overflow-hidden param-dialog-card">
        <div class="pa-6 text-center">
          <div class="param-dialog-icon-badge mx-auto mb-4" style="background: rgba(244, 67, 54, 0.12); color: #f44336; width: 56px; height: 56px;">
            <v-icon size="32">mdi-alert-circle-outline</v-icon>
          </div>
          <div class="text-h6 font-weight-bold mb-2">{{ $t('confirm_delete_static_charge') }}</div>
          <div class="text-body-2 text-medium-emphasis mb-4">
            {{ $t('confirm_delete_static_charge_text') }}
          </div>
          <div v-if="deleteDialog.charge" class="pa-3 rounded-lg text-left" style="background: rgba(244,67,54,.06); border: 1px solid rgba(244, 67, 54, 0.15);">
            <div class="font-weight-bold">{{ getLocalizedName(deleteDialog.charge) }}</div>
            <div class="text-caption text-medium-emphasis">
              {{ formatNumber(deleteDialog.charge.amount) }} {{ main.currency }} · {{ $t(deleteDialog.charge.date_range_type) }}
            </div>
          </div>
        </div>
        <v-card-actions class="param-dialog-actions pa-4 border-t bg-surface">
          <v-btn variant="tonal" rounded="lg" color="grey" class="px-4" @click="deleteDialog.show = false">{{ $t('cancel') }}</v-btn>
          <v-spacer></v-spacer>
          <v-btn
            variant="flat"
            color="error"
            rounded="lg"
            class="px-5 font-weight-bold"
            :loading="deleteDialog.deleting"
            prepend-icon="mdi-delete"
            @click="doDelete"
          >
            {{ $t('delete') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar -->
    <v-snackbar v-model="snackbar.show" :timeout="8000" location="top right" color="surface" rounded="lg" elevation="12" min-width="360" max-width="420" @update:modelValue="val => { if (!val) clearInterval(snackbarTimer); }">
      <v-progress-linear :model-value="snackbarProgress" color="#00BCD4" height="3" class="mb-2" rounded></v-progress-linear>
      <div class="d-flex align-center mb-2">
        <v-icon :color="snackbar.success ? 'success' : 'error'" class="mr-2">{{ snackbar.success ? 'mdi-check-circle' : 'mdi-alert-circle' }}</v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ snackbar.text }}</span>
      </div>
      <v-divider class="mb-2"></v-divider>
      <div v-if="snackbar.detail" class="d-flex flex-column ga-1 text-body-2">
        <div v-if="snackbar.detail.name"><v-icon size="14" color="#00BCD4" class="mr-1">mdi-tag</v-icon><span class="text-medium-emphasis">{{ $t('static_charge_name') }}:</span> <strong>{{ snackbar.detail.name }}</strong></div>
        <div v-if="snackbar.detail.amount"><v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon><span class="text-medium-emphasis">{{ $t('static_charge_amount') }}:</span> <strong>{{ snackbar.detail.amount }} {{ main.currency }}</strong></div>
        <div v-if="snackbar.detail.dateType"><v-icon size="14" color="#00BCD4" class="mr-1">mdi-calendar</v-icon><span class="text-medium-emphasis">{{ $t('date_range_type') }}:</span> <strong>{{ snackbar.detail.dateType }}</strong></div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="snackbar.show = false"></v-btn>
      </template>
    </v-snackbar>
  </v-card>
</template>

<script>
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import ErpDataTable from '@/components/common/ErpDataTable.vue';
import { createSegmentedTabMixin } from '@/composables/useSegmentedTabRoute';
import mitt from '@/plugins/mitt';
import { useStaticCharge } from '@/stores/StaticCharge';
import { useMain } from '@/stores/Main';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

const staticChargeTabMixin = createSegmentedTabMixin({
  routeNames: 'static_charge_management',
  prop: 'activeTab',
  defaultTab: 'charges',
  toQuery: (val) => (val === 'info' ? 'info' : null),
  fromQuery: (q) => (q === 'info' ? 'info' : 'charges'),
});

export default {
  name: 'StaticChargeManagement',
  mixins: [staticChargeTabMixin],
  components: { SegmentedPillToggle, ErpDataTable },
  data() {
    return {
      _isActive: true,
      _hasLoaded: false,
      _lastWsSeq: 0,
      activeTab: 'charges',
      dialogLangTab: 'en',
      dialog: {
        show: false,
        editId: null,
        saving: false,
        dateRange: { start: new Date(), end: new Date() },
        form: {
          name_en: '',
          name_fr: '',
          name_es: '',
          amount: 0,
          date_range_type: 'all_time',
          description: '',
          is_active: true,
        },
      },
      deleteDialog: {
        show: false,
        charge: null,
        deleting: false,
      },
      snackbar: { show: false, text: '', success: true, detail: null },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    store() { return useStaticCharge(); },
    main() { return useMain(); },
    lang() { return this.main.lang?.code || 'en'; },
    datePresets() {
      return [
        { id: 'this_month', label: this.$t('this_month') || 'Ce mois' },
        { id: 'this_quarter', label: this.$t('this_quarter') || 'Ce trimestre' },
        { id: 'this_year', label: this.$t('this_year') || 'Cette année' },
        { id: 'next_month', label: this.$t('next_month') || 'Mois prochain' },
      ];
    },
    staticDateModes() {
      return [
        {
          value: 'all_time',
          icon: 'mdi-infinity',
          title: this.$t('all_time') || 'Plein temps',
          desc: this.$t('no_end_date_limit') || 'Appliqué en permanence sans restriction de dates',
        },
        {
          value: 'date_range',
          icon: 'mdi-calendar-range',
          title: this.$t('date_range') || 'Période définie',
          desc: this.$t('step_dates_desc') || 'Limité entre une date de début et de fin',
        },
        {
          value: 'ongoing',
          icon: 'mdi-calendar-arrow-right',
          title: this.$t('ongoing') || 'En cours',
          desc: this.$t('ongoing_from') || 'Prend effet dès la date de début indéfiniment',
        },
      ];
    },
    dialogDurationDays() {
      if (this.dialog.form.date_range_type === 'all_time') {
        return this.$t('no_end_date_limit') || 'Plein temps';
      }
      if (this.dialog.form.date_range_type === 'ongoing') {
        return `${this.$t('ongoing_from') || 'En cours depuis'} ${this.formatDate(this.dialog.dateRange.start)}`;
      }
      if (!this.dialog.dateRange.start || !this.dialog.dateRange.end) return '—';
      const diffTime = Math.abs(new Date(this.dialog.dateRange.end) - new Date(this.dialog.dateRange.start));
      const diffDays = Math.ceil(diffTime / (1000 * 60 * 60 * 24)) + 1;
      return `${diffDays} ${this.$t('duration_days') || 'jours'}`;
    },
    activeDialogPreviewName() {
      const f = this.dialog.form;
      return f[`name_${this.lang}`] || f.name_fr || f.name_en || f.name_es || (this.$t('untitled_charge') || 'Charge sans nom');
    },
    headers() {
      return [
        { title: this.$t('static_charge_name'), key: 'name', align: 'start', minWidth: 210, skeletonType: 'text', skeletonWidth: 145 },
        { title: this.$t('static_charge_amount'), key: 'amount', align: 'center', width: 155, minWidth: 135, skeletonType: 'text', skeletonWidth: 88 },
        { title: this.$t('date_range_type'), key: 'date_range_type', align: 'center', width: 155, minWidth: 140, skeletonType: 'chip', skeletonWidth: 98 },
        { title: this.$t('date_start'), key: 'date_start', align: 'start', width: 145, minWidth: 130, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('date_end'), key: 'date_end', align: 'start', width: 150, minWidth: 135, skeletonType: 'chip', skeletonWidth: 96 },
        { title: this.$t('status'), key: 'is_active', align: 'center', width: 110, minWidth: 95, skeletonType: 'avatar' },
        { title: this.$t('actions'), key: 'actions', align: 'center', sortable: false, filterable: false, width: 120, minWidth: 120, skeletonType: 'actions', skeletonCount: 2 },
      ];
    },
    sortedCharges() {
      return [...this.store.list].sort((a, b) => new Date(b.created_at) - new Date(a.created_at));
    },
    dateRangeTypeOptions() {
      return [
        { title: this.$t('all_time'), value: 'all_time' },
        { title: this.$t('date_range'), value: 'date_range' },
        { title: this.$t('ongoing'), value: 'ongoing' },
      ];
    },
    canSave() {
      const f = this.dialog.form;
      if (!f.name_en && !f.name_fr && !f.name_es) return false;
      if (f.amount == null || f.amount < 0) return false;
      if (f.date_range_type === 'date_range' && (!this.dialog.dateRange.start || !this.dialog.dateRange.end)) return false;
      if (f.date_range_type === 'ongoing' && !this.dialog.dateRange.start) return false;
      return true;
    },
  },
  methods: {
    getLocalizedName(charge) {
      return charge[`name_${this.lang}`] || charge.name_fr || charge.name_en || charge.name_es || `#${charge.id}`;
    },
    copyActiveNameToAll() {
      const activeName = this.dialog.form[`name_${this.dialogLangTab}`];
      if (!activeName) return;
      this.dialog.form.name_en = activeName;
      this.dialog.form.name_fr = activeName;
      this.dialog.form.name_es = activeName;
      this.showSnackbar(this.$t('copied_to_all') || 'Copié vers toutes les langues', true, null);
    },
    applyDatePreset(id) {
      const now = new Date();
      let start = new Date(now.getFullYear(), now.getMonth(), 1);
      let end = new Date(now.getFullYear(), now.getMonth() + 1, 0);

      if (id === 'this_month') {
        start = new Date(now.getFullYear(), now.getMonth(), 1);
        end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
      } else if (id === 'next_month') {
        start = new Date(now.getFullYear(), now.getMonth() + 1, 1);
        end = new Date(now.getFullYear(), now.getMonth() + 2, 0);
      } else if (id === 'this_quarter') {
        const q = Math.floor(now.getMonth() / 3);
        start = new Date(now.getFullYear(), q * 3, 1);
        end = new Date(now.getFullYear(), (q + 1) * 3, 0);
      } else if (id === 'this_year') {
        start = new Date(now.getFullYear(), 0, 1);
        end = new Date(now.getFullYear(), 11, 31);
      }

      this.dialog.dateRange = { start, end };
    },
    formatNumber(n) {
      if (n == null || isNaN(n)) return '0';
      return Number(n).toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    },
    formatDate(d) {
      if (!d) return '-';
      return this.main.formateDate(d);
    },
    formatDateForApi(d) {
      if (!d) return null;
      const dt = d instanceof Date ? d : new Date(d);
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },
    getChargeColumnValue(item, key) {
      if (key === 'name') return this.getLocalizedName(item);
      if (key === 'amount') return `${this.formatNumber(item.amount)} ${this.main.currency}`;
      if (key === 'date_range_type') return item.date_range_type ? this.$t(item.date_range_type) : '';
      if (key === 'date_start') return item.date_start ? this.formatDate(item.date_start) : '';
      if (key === 'date_end') {
        if (item.date_end) return this.formatDate(item.date_end);
        if (item.date_range_type === 'ongoing') return this.$t('ongoing');
        if (item.date_range_type === 'all_time') return this.$t('all_time');
        return '';
      }
      if (key === 'is_active') return item.is_active ? this.$t('active') : this.$t('inactive');
      const val = item[key];
      return val === null || val === undefined ? '' : val;
    },
    getChargeSortValue(item, key) {
      if (key === 'name') return this.getLocalizedName(item);
      if (key === 'amount') return Number(item.amount || 0);
      if (key === 'date_range_type') return item.date_range_type ? this.$t(item.date_range_type) : '';
      if (key === 'date_start') return item.date_start ? new Date(item.date_start).getTime() : 0;
      if (key === 'date_end') {
        if (item.date_end) return new Date(item.date_end).getTime();
        if (item.date_range_type === 'ongoing' || item.date_range_type === 'all_time') return Number.MAX_SAFE_INTEGER;
        return 0;
      }
      if (key === 'is_active') return Boolean(item.is_active);
      return undefined;
    },
    dateRangeChipColor(type) {
      if (type === 'all_time') return '#42A5F5';
      if (type === 'ongoing') return 'success';
      return 'warning';
    },
    dateRangeIcon(type) {
      if (type === 'all_time') return 'mdi-infinity';
      if (type === 'ongoing') return 'mdi-calendar-arrow-right';
      return 'mdi-calendar-range';
    },
    openAddDialog() {
      this.dialog.editId = null;
      this.dialog.dateRange = { start: new Date(), end: new Date() };
      this.dialogLangTab = this.lang || 'en';
      this.dialog.form = {
        name_en: '',
        name_fr: '',
        name_es: '',
        amount: 0,
        date_range_type: 'all_time',
        description: '',
        is_active: true,
      };
      this.dialog.show = true;
    },
    openEditDialog(s) {
      this.dialog.editId = s.id;
      this.dialogLangTab = this.lang || 'en';
      this.dialog.form = {
        name_en: s.name_en || '',
        name_fr: s.name_fr || '',
        name_es: s.name_es || '',
        amount: parseFloat(s.amount) || 0,
        date_range_type: s.date_range_type || 'all_time',
        description: s.description || '',
        is_active: s.is_active ?? true,
      };
      this.dialog.dateRange = {
        start: s.date_start ? new Date(s.date_start) : new Date(),
        end: s.date_end ? new Date(s.date_end) : new Date(),
      };
      this.dialog.show = true;
    },
    async saveDialog() {
      this.dialog.saving = true;
      try {
        const payload = {
          name_en: this.dialog.form.name_en,
          name_fr: this.dialog.form.name_fr,
          name_es: this.dialog.form.name_es,
          amount: this.dialog.form.amount,
          date_range_type: this.dialog.form.date_range_type,
          date_start: this.dialog.form.date_range_type !== 'all_time' ? this.formatDateForApi(this.dialog.dateRange.start) : null,
          date_end: this.dialog.form.date_range_type === 'date_range' ? this.formatDateForApi(this.dialog.dateRange.end) : null,
          description: this.dialog.form.description,
          is_active: this.dialog.form.is_active,
        };

        const snapshot = {
          name: this.getLocalizedName(payload),
          amount: this.formatNumber(payload.amount),
          dateType: this.$t(payload.date_range_type),
        };

        if (this.dialog.editId) {
          await this.store.update(this.dialog.editId, payload);
          this.showSnackbar(this.$t('static_charge_updated'), true, snapshot);
        } else {
          await this.store.store(payload);
          this.showSnackbar(this.$t('static_charge_created'), true, snapshot);
        }
        this.dialog.show = false;
      } catch (e) {
        this.showSnackbar(this.$t('error'), false, null);
      }
      this.dialog.saving = false;
    },
    confirmDelete(s) {
      this.deleteDialog.charge = s;
      this.deleteDialog.show = true;
    },
    async doDelete() {
      if (!this.deleteDialog.charge) return;
      this.deleteDialog.deleting = true;
      try {
        const snapshot = {
          name: this.getLocalizedName(this.deleteDialog.charge),
          amount: this.formatNumber(this.deleteDialog.charge.amount),
          dateType: this.$t(this.deleteDialog.charge.date_range_type),
        };
        await this.store.destroy(this.deleteDialog.charge.id);
        this.deleteDialog.show = false;
        this.showSnackbar(this.$t('static_charge_deleted'), true, snapshot);
      } catch (e) {
        this.showSnackbar(this.$t('error'), false, null);
      }
      this.deleteDialog.deleting = false;
    },
    showSnackbar(text, success, detail) {
      clearInterval(this.snackbarTimer);
      this.snackbar = { show: true, text, success, detail };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress -= 1.25;
        if (this.snackbarProgress <= 0) { clearInterval(this.snackbarTimer); }
      }, 100);
    },
    async fetchData(force = false) {
      if (!force && this._hasLoaded && !hasMissedWsSince(this._lastWsSeq)) return;
      if (force || !this.store.list.length) {
        await this.store.fetch();
      }
      this._hasLoaded = true;
      this._lastWsSeq = getWsReconnectSeq();
    },
    _onMC(d) {
      if (!d) return;
      const { model, action, recordId, recordData, isBulk, isLocal } = extractWsPayload(d);
      if (model !== 'StaticCharge') return;
      if (isBulk || (action !== 'deleted' && !recordData)) {
        this.fetchData(true);
        return;
      }
      this._lastWsSeq = getWsReconnectSeq();
      if (!isLocal && this._isActive && action) {
        const title = action === 'created'
          ? this.$t('static_charge_created')
          : action === 'updated'
            ? this.$t('static_charge_updated')
            : this.$t('static_charge_deleted');
        const snapshot = recordData
          ? {
              name: this.getLocalizedName(recordData),
              amount: this.formatNumber(recordData.amount),
              dateType: recordData.date_range_type ? this.$t(recordData.date_range_type) : '',
            }
          : (recordId ? { name: `#${recordId}` } : null);
        this.showSnackbar(title, action !== 'deleted', snapshot);
      }
    },
  },
  async mounted() {
    this._isActive = true;
    await this.fetchData();
    mitt.on('model-changed', this._onMC);
  },
  activated() {
    this._isActive = true;
    if (!this._hasLoaded || hasMissedWsSince(this._lastWsSeq)) {
      this.fetchData(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this._onMC);
    clearInterval(this.snackbarTimer);
  },
};
</script>

<style scoped>
.fm-card { border-radius: 20px !important; overflow: visible; position: relative; font-family: 'Inter', sans-serif; }
.fm-hero { background: linear-gradient(135deg, #0097A7 0%, #00BCD4 40%, #4DD0E1 100%); border-radius: inherit; border-bottom-left-radius: 0; border-bottom-right-radius: 0; height: 100px; }
.fm-hero-inner { position: relative; z-index: 1; padding: 22px 26px; color: #fff; }
.fm-hero-icon { width: 52px; height: 52px; border-radius: 14px; background: rgba(255,255,255,.18); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; border: 1px solid rgba(255,255,255,.15); }
.fm-hero-title { font-size: 19px; font-weight: 800; letter-spacing: .3px; }
.fm-toolbar-card { background: rgba(var(--v-theme-surface), 0.7); backdrop-filter: blur(8px); }
.sc-info-item {
  display: flex;
  align-items: flex-start;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}

/* Dialog Redesign Styles */
.sc-dialog-hero {
  background: linear-gradient(135deg, #00838F 0%, #00BCD4 60%, #26C6DA 100%);
  position: relative;
  box-shadow: 0 4px 20px -2px rgba(0, 188, 212, 0.25);
}
.sc-dialog-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.2);
  backdrop-filter: blur(8px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.25);
}
.sc-dialog-title {
  font-size: 17px;
  line-height: 1.2;
}
.sc-section-card {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(0, 188, 212, 0.15) !important;
}
.sc-status-toggle-box {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
  height: 40px;
}
.sc-mode-card {
  padding: 12px 14px;
  border-radius: 12px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.08);
  background: rgba(var(--v-theme-on-surface), 0.015);
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
  height: 100%;
}
.sc-mode-card:hover {
  background: rgba(0, 188, 212, 0.04);
  border-color: rgba(0, 188, 212, 0.25);
  transform: translateY(-1px);
}
.sc-mode-card.is-selected {
  background: rgba(0, 188, 212, 0.08);
  border-color: #00BCD4;
  box-shadow: 0 0 0 1px #00BCD4, 0 4px 12px -2px rgba(0, 188, 212, 0.15);
}
.sc-mode-card.is-selected .mode-title {
  color: #00838F;
}
.sc-date-summary-strip {
  background: rgba(0, 188, 212, 0.03);
  border-color: rgba(0, 188, 212, 0.15) !important;
}
.sc-calendar-container {
  border-color: rgba(0, 188, 212, 0.18) !important;
}
.sc-preview-card {
  background: linear-gradient(135deg, rgba(0, 188, 212, 0.04) 0%, rgba(0, 131, 143, 0.04) 100%);
  border-color: rgba(0, 188, 212, 0.2) !important;
}
</style>
