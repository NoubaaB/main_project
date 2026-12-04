<template>
  <div class="ran-panel">
    <!-- Top Control Bar -->
    <v-card class="ran-toolbar-card mb-3 pa-3" elevation="0" rounded="xl">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <!-- Left: Title + Year Stepper + Lock Status -->
        <div class="d-flex align-center flex-wrap ga-3">
          <div class="ran-badge-icon" :style="{ background: hexToRgba(moduleColor, 0.12), color: moduleColor }">
            <v-icon size="22" :color="moduleColor">mdi-book-open-page-variant-outline</v-icon>
          </div>
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="text-subtitle-1 font-weight-bold">{{ $t('rapport_a_nouveau') }}</span>
              <v-chip
                size="x-small"
                :color="summary.is_year_closed ? 'error' : 'success'"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">{{ summary.is_year_closed ? 'mdi-lock' : 'mdi-lock-open-variant-outline' }}</v-icon>
                {{ summary.is_year_closed ? $t('fiscal_year_closed_label') : $t('fiscal_year_open_label') }}
              </v-chip>
              <v-chip
                size="x-small"
                color="#7B1FA2"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="12">mdi-bell-ring-outline</v-icon>
                {{ $t('chef_accounting_auto_notified') }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ partnerType === 'client' ? $t('rapport_a_nouveau_client_desc') : $t('rapport_a_nouveau_supplier_desc') }}
            </div>
          </div>
        </div>

        <!-- Right: Year Stepper + Action Buttons -->
        <div class="d-flex align-center flex-wrap ga-2">
          <div class="ran-year-stepper d-inline-flex align-center pa-1 rounded-pill" :style="{ borderColor: hexToRgba(moduleColor, 0.25) }">
            <v-btn icon size="x-small" variant="text" :color="moduleColor" @click="changeYear(-1)">
              <v-icon size="18">mdi-chevron-left</v-icon>
            </v-btn>
            <v-chip size="small" :color="moduleColor" variant="tonal" class="font-weight-bold mx-1 px-3">
              {{ selectedYear }}
            </v-chip>
            <v-btn icon size="x-small" variant="text" :color="moduleColor" @click="changeYear(1)">
              <v-icon size="18">mdi-chevron-right</v-icon>
            </v-btn>
          </div>

          <v-btn
            variant="tonal"
            :color="moduleColor"
            rounded="pill"
            size="small"
            prepend-icon="mdi-refresh"
            :loading="loading"
            @click="fetchIndex(true)"
          >
            {{ $t('refresh') }}
          </v-btn>

          <v-btn
            v-if="canEdit"
            variant="tonal"
            :color="moduleColor"
            rounded="pill"
            size="small"
            prepend-icon="mdi-calculator-variant-outline"
            :loading="recalculating"
            :disabled="summary.is_year_closed"
            @click="recalculateAutomatic"
          >
            {{ $t('recalculate_automatic') }}
          </v-btn>

          <v-btn
            v-if="canEdit"
            variant="flat"
            :color="moduleColor"
            rounded="pill"
            size="small"
            class="text-white font-weight-bold"
            prepend-icon="mdi-plus"
            :disabled="summary.is_year_closed"
            @click="openCreateDialog"
          >
            {{ $t('add_rapport_a_nouveau') }}
          </v-btn>
        </div>
      </div>
    </v-card>

    <!-- KPI Cards Row -->
    <v-row dense class="mb-3">
      <v-col cols="12" sm="6" md="3">
        <v-card class="ran-kpi-card pa-3" elevation="0" rounded="xl" :style="{ borderColor: hexToRgba(moduleColor, 0.2) }">
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('configured_partners') }}</span>
            <v-icon size="18" :color="moduleColor">mdi-account-check-outline</v-icon>
          </div>
          <div class="d-flex align-baseline ga-2">
            <span class="text-h6 font-weight-bold">{{ summary.configured_count }}</span>
            <span class="text-caption text-medium-emphasis">/ {{ summary.total_partners }}</span>
          </div>
          <div class="d-flex align-center ga-2 mt-1 flex-wrap">
            <v-chip size="x-small" color="#2E7D32" variant="flat" class="text-white font-weight-bold">
              <v-icon start size="11">mdi-autorenew</v-icon>
              {{ summary.automatic_count }} {{ $t('rapport_mode_automatic') }}
            </v-chip>
            <v-chip size="x-small" color="#7B1FA2" variant="flat" class="text-white font-weight-bold">
              <v-icon start size="11">mdi-hand-pointing-right</v-icon>
              {{ summary.manual_count }} {{ $t('rapport_mode_manual') }}
            </v-chip>
          </div>
        </v-card>
      </v-col>

      <v-col cols="12" sm="6" md="3">
        <v-card class="ran-kpi-card pa-3" elevation="0" rounded="xl" style="border-color: rgba(46, 125, 50, 0.25);">
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('auto_carry_forward_total') }}</span>
            <v-icon size="18" color="#2E7D32">mdi-autorenew</v-icon>
          </div>
          <div class="text-h6 font-weight-bold tabular-nums" style="color: #2E7D32;">
            {{ main.formatDisplayNumber(summary.total_auto_amount) }}
            <span class="text-caption font-weight-normal">{{ main.currency }}</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            {{ summary.prev_year_closed ? $t('from_closed_fiscal_year', { year: selectedYear - 1 }) : $t('from_historical_ledger', { year: selectedYear - 1 }) }}
          </div>
        </v-card>
      </v-col>

      <v-col cols="12" sm="6" md="3">
        <v-card class="ran-kpi-card pa-3" elevation="0" rounded="xl" :style="{ borderColor: hexToRgba(moduleColor, 0.25) }">
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('effective_carry_forward_total') }}</span>
            <v-icon size="18" :color="moduleColor">mdi-scale-balance</v-icon>
          </div>
          <div class="text-h6 font-weight-bold tabular-nums" :style="{ color: moduleColor }">
            {{ main.formatDisplayNumber(summary.total_effective_amount) }}
            <span class="text-caption font-weight-normal">{{ main.currency }}</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            {{ $t('active_opening_balance_for_year', { year: selectedYear }) }}
          </div>
        </v-card>
      </v-col>

      <v-col cols="12" sm="6" md="3">
        <v-card class="ran-kpi-card pa-3" elevation="0" rounded="xl" style="border-color: rgba(123, 31, 162, 0.25);">
          <div class="d-flex align-center justify-space-between mb-1">
            <span class="text-caption font-weight-bold text-medium-emphasis text-uppercase">{{ $t('manual_variance_total') }}</span>
            <v-icon size="18" color="#7B1FA2">mdi-delta</v-icon>
          </div>
          <div
            class="text-h6 font-weight-bold tabular-nums"
            :style="{ color: Number(summary.total_variance) === 0 ? '#7B1FA2' : (Number(summary.total_variance) > 0 ? '#E65100' : '#00897B') }"
          >
            {{ Number(summary.total_variance) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(summary.total_variance) }}
            <span class="text-caption font-weight-normal">{{ main.currency }}</span>
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            {{ $t('effective_minus_auto') }}
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Search & Mode Filter Toolbar -->
    <v-card class="ran-filter-card pa-3 mb-3" elevation="0" rounded="xl">
      <v-row dense align="center">
        <v-col cols="12" md="5">
          <v-text-field
            v-model="search"
            :placeholder="partnerType === 'client' ? $t('search_client_or_label') : $t('search_supplier_or_label')"
            prepend-inner-icon="mdi-magnify"
            variant="outlined"
            density="compact"
            rounded
            :color="moduleColor"
            clearable
            hide-details
          />
        </v-col>
        <v-col cols="12" md="7">
          <div class="d-flex align-center justify-end flex-wrap ga-2">
            <SegmentedPillToggle
              v-model="modeFilter"
              :items="modeFilterItems"
              :color="moduleColor"
              size="x-small"
            />
            <v-switch
              v-model="onlyNonZero"
              :label="$t('non_zero_only')"
              :color="moduleColor"
              density="compact"
              hide-details
              inset
              class="ml-2"
            />
          </div>
        </v-col>
      </v-row>
    </v-card>

    <!-- Data Table -->
    <v-card class="ran-table-card" elevation="0" rounded="xl">
      <v-progress-linear v-if="loading" indeterminate :color="moduleColor" height="3" />

      <div v-if="filteredItems.length === 0 && !loading" class="text-center py-10">
        <v-icon size="46" :color="moduleColor" class="mb-2" style="opacity: 0.5;">mdi-book-off-outline</v-icon>
        <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('no_rapport_a_nouveau_records') }}</div>
        <div class="text-caption text-medium-emphasis mb-3">{{ $t('no_rapport_a_nouveau_hint') }}</div>
        <v-btn
          v-if="canEdit && !summary.is_year_closed"
          size="small"
          rounded="pill"
          variant="tonal"
          :color="moduleColor"
          prepend-icon="mdi-plus"
          @click="openCreateDialog"
        >
          {{ $t('add_rapport_a_nouveau') }}
        </v-btn>
      </div>

      <div v-else class="ran-table-wrap">
        <table class="ran-table">
          <thead>
            <tr>
              <th class="text-left">{{ partnerType === 'client' ? $t('client') : $t('supplier') }}</th>
              <th class="text-center">{{ $t('mode_and_label') }}</th>
              <th class="text-right">{{ $t('auto_amount') }}</th>
              <th class="text-right">{{ $t('manual_amount') }}</th>
              <th class="text-right">{{ $t('effective_carry_forward') }}</th>
              <th class="text-right">{{ $t('year_invoices_col', { year: selectedYear }) }}</th>
              <th class="text-right">{{ $t('year_payments_col', { year: selectedYear }) }}</th>
              <th class="text-right">{{ $t('current_year_balance') }}</th>
              <th class="text-left">{{ $t('configured_by') }}</th>
              <th v-if="canEdit" class="text-center" style="min-width: 245px;">{{ $t('actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="item in filteredItems"
              :key="`${item.partner_type}-${item.partner_id}-${item.year}`"
              class="ran-row"
              :class="{ 'ran-row--manual': item.mode === 'manual' }"
            >
              <!-- Partner -->
              <td class="text-left">
                <div class="font-weight-bold">{{ item.partner_name }}</div>
                <div class="text-caption text-medium-emphasis" v-if="item.partner_ice || item.partner_city">
                  <span v-if="item.partner_ice">ICE: {{ item.partner_ice }}</span>
                  <span v-if="item.partner_ice && item.partner_city"> • </span>
                  <span v-if="item.partner_city">{{ item.partner_city }}</span>
                </div>
                <div v-if="item.notes" class="text-caption text-medium-emphasis font-italic mt-1">
                  <v-icon size="12" class="mr-1">mdi-note-text-outline</v-icon>{{ item.notes }}
                </div>
              </td>

              <!-- Explicit Color + Label Chip -->
              <td class="text-center">
                <div class="d-inline-flex flex-column align-center ga-1">
                  <v-chip
                    size="small"
                    variant="flat"
                    class="font-weight-bold text-white px-3"
                    :style="{ backgroundColor: item.color || defaultColorForMode(item.mode) }"
                  >
                    <v-icon start size="14">
                      {{ item.mode === 'manual' ? 'mdi-hand-pointing-right' : 'mdi-autorenew' }}
                    </v-icon>
                    {{ item.label || defaultLabelForMode(item.mode) }}
                  </v-chip>
                  <span class="text-caption" :style="{ color: item.is_configured ? (item.color || moduleColor) : undefined, opacity: item.is_configured ? 1 : 0.65 }">
                    {{ item.is_configured ? $t('configured') : $t('default_auto_not_saved') }}
                  </span>
                </div>
              </td>

              <!-- Auto Amount -->
              <td class="text-right tabular-nums text-medium-emphasis">
                {{ main.formatDisplayNumber(item.auto_amount) }}
              </td>

              <!-- Manual Amount -->
              <td class="text-right tabular-nums">
                <span v-if="item.mode === 'manual' && item.manual_amount !== null" class="font-weight-bold" style="color: #7B1FA2;">
                  {{ main.formatDisplayNumber(item.manual_amount) }}
                </span>
                <span v-else class="text-medium-emphasis">—</span>
              </td>

              <!-- Effective Carry-Forward -->
              <td class="text-right tabular-nums">
                <div class="font-weight-bold" :style="{ color: item.mode === 'manual' ? '#7B1FA2' : moduleColor }">
                  {{ main.formatDisplayNumber(item.effective_amount) }} {{ main.currency }}
                </div>
                <div v-if="Number(item.variance || 0) !== 0" class="text-caption" style="color: #7B1FA2;">
                  {{ Number(item.variance) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(item.variance) }}
                </div>
              </td>

              <!-- Year Activity -->
              <td class="text-right tabular-nums">{{ main.formatDisplayNumber(item.year_invoices) }}</td>
              <td class="text-right tabular-nums text-teal">{{ main.formatDisplayNumber(item.year_payments) }}</td>
              <td class="text-right tabular-nums font-weight-bold" :class="{ 'text-success': Number(item.current_year_balance) <= 0, 'text-error': Number(item.current_year_balance) > 0 }">
                {{ main.formatDisplayNumber(item.current_year_balance) }} {{ main.currency }}
              </td>

              <!-- Configured By -->
              <td class="text-left">
                <template v-if="item.configured_by_name">
                  <div class="text-caption font-weight-bold">{{ item.configured_by_name }}</div>
                  <div class="text-caption text-medium-emphasis">{{ formatDateTime(item.configured_at) }}</div>
                </template>
                <span v-else class="text-caption text-medium-emphasis">—</span>
              </td>

              <!-- Actions -->
              <td v-if="canEdit" class="text-center">
                <div class="d-inline-flex align-center ga-1 flex-nowrap">
                  <!-- Quick Toggle Buttons: Automatic vs Manual -->
                  <v-btn
                    size="x-small"
                    rounded="pill"
                    :variant="item.mode === 'automatic' && item.is_configured ? 'flat' : 'tonal'"
                    color="#2E7D32"
                    :class="{ 'text-white': item.mode === 'automatic' && item.is_configured }"
                    :loading="togglingKey === `${item.partner_id}-automatic`"
                    :disabled="summary.is_year_closed"
                    @click="quickSwitchMode(item, 'automatic')"
                  >
                    <v-icon start size="12">mdi-autorenew</v-icon>
                    {{ $t('rapport_mode_automatic') }}
                  </v-btn>

                  <v-btn
                    size="x-small"
                    rounded="pill"
                    :variant="item.mode === 'manual' ? 'flat' : 'tonal'"
                    color="#7B1FA2"
                    :class="{ 'text-white': item.mode === 'manual' }"
                    :loading="togglingKey === `${item.partner_id}-manual`"
                    :disabled="summary.is_year_closed"
                    @click="quickSwitchMode(item, 'manual')"
                  >
                    <v-icon start size="12">mdi-hand-pointing-right</v-icon>
                    {{ $t('rapport_mode_manual') }}
                  </v-btn>

                  <v-btn
                    icon
                    size="x-small"
                    variant="text"
                    :color="moduleColor"
                    :title="$t('edit')"
                    :disabled="summary.is_year_closed"
                    @click="openEditDialog(item)"
                  >
                    <v-icon size="16">mdi-pencil-outline</v-icon>
                  </v-btn>

                  <v-btn
                    v-if="item.is_configured && item.id"
                    icon
                    size="x-small"
                    variant="text"
                    color="error"
                    :title="$t('reset_to_default')"
                    :disabled="summary.is_year_closed"
                    @click="confirmDelete(item)"
                  >
                    <v-icon size="16">mdi-restore</v-icon>
                  </v-btn>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </v-card>

    <!-- Add / Edit Rapport à Nouveau Modal -->
    <v-dialog v-model="dialogOpen" max-width="640" persistent>
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center justify-space-between text-white" :style="{ background: dialogHeaderGradient }">
          <div class="d-flex align-center ga-2">
            <v-icon size="22" color="white">mdi-book-open-page-variant-outline</v-icon>
            <span class="text-subtitle-1 font-weight-bold">
              {{ form.isEditing ? $t('edit_rapport_a_nouveau') : $t('add_rapport_a_nouveau') }}
            </span>
          </div>
          <v-btn icon size="small" variant="text" color="white" @click="dialogOpen = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>

        <v-card-text class="pa-5">
          <!-- Chef Accounting Notification Notice -->
          <v-alert
            type="info"
            variant="tonal"
            density="compact"
            rounded="lg"
            color="#7B1FA2"
            icon="mdi-bell-ring-outline"
            class="mb-4"
          >
            {{ $t('chef_accounting_will_be_notified') }}
          </v-alert>

          <v-row dense>
            <v-col cols="12" sm="8">
              <v-autocomplete
                v-model="form.partner_id"
                :items="items"
                item-title="partner_name"
                item-value="partner_id"
                :label="partnerType === 'client' ? $t('client') : $t('supplier')"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleColor"
                :disabled="form.isEditing"
                prepend-inner-icon="mdi-domain"
                hide-details="auto"
                @update:model-value="onDialogPartnerChange"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-text-field
                v-model.number="form.year"
                :label="$t('fiscal_year')"
                type="number"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleColor"
                disabled
                prepend-inner-icon="mdi-calendar"
                hide-details="auto"
              />
            </v-col>
          </v-row>

          <v-divider :color="moduleColor" class="my-4" />

          <!-- Mode Selector: Automatique vs Manuel -->
          <div class="text-caption font-weight-bold text-uppercase mb-2" :style="{ color: moduleColor }">
            {{ $t('select_rapport_mode') }}
          </div>

          <v-row dense class="mb-4">
            <v-col cols="12" sm="6">
              <div
                class="ran-mode-option pa-3 rounded-lg cursor-pointer"
                :class="{ 'ran-mode-option--active': form.mode === 'automatic' }"
                :style="{
                  borderColor: form.mode === 'automatic' ? '#2E7D32' : 'rgba(var(--v-border-color), 0.2)',
                  background: form.mode === 'automatic' ? 'rgba(46, 125, 50, 0.08)' : undefined,
                }"
                @click="onFormModeChange('automatic')"
              >
                <div class="d-flex align-center justify-space-between mb-1">
                  <v-chip size="small" color="#2E7D32" variant="flat" class="text-white font-weight-bold">
                    <v-icon start size="14">mdi-autorenew</v-icon>
                    {{ $t('rapport_mode_automatic') }}
                  </v-chip>
                  <v-icon :color="form.mode === 'automatic' ? '#2E7D32' : 'grey'">
                    {{ form.mode === 'automatic' ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}
                  </v-icon>
                </div>
                <div class="text-caption text-medium-emphasis">{{ $t('rapport_automatic_explain') }}</div>
                <div class="text-subtitle-2 font-weight-bold mt-1 tabular-nums" style="color: #2E7D32;">
                  {{ main.formatDisplayNumber(selectedPartnerAutoAmount) }} {{ main.currency }}
                </div>
              </div>
            </v-col>

            <v-col cols="12" sm="6">
              <div
                class="ran-mode-option pa-3 rounded-lg cursor-pointer"
                :class="{ 'ran-mode-option--active': form.mode === 'manual' }"
                :style="{
                  borderColor: form.mode === 'manual' ? '#7B1FA2' : 'rgba(var(--v-border-color), 0.2)',
                  background: form.mode === 'manual' ? 'rgba(123, 31, 162, 0.08)' : undefined,
                }"
                @click="onFormModeChange('manual')"
              >
                <div class="d-flex align-center justify-space-between mb-1">
                  <v-chip size="small" color="#7B1FA2" variant="flat" class="text-white font-weight-bold">
                    <v-icon start size="14">mdi-hand-pointing-right</v-icon>
                    {{ $t('rapport_mode_manual') }}
                  </v-chip>
                  <v-icon :color="form.mode === 'manual' ? '#7B1FA2' : 'grey'">
                    {{ form.mode === 'manual' ? 'mdi-radiobox-marked' : 'mdi-radiobox-blank' }}
                  </v-icon>
                </div>
                <div class="text-caption text-medium-emphasis">{{ $t('rapport_manual_explain') }}</div>
                <div class="text-subtitle-2 font-weight-bold mt-1 tabular-nums" style="color: #7B1FA2;">
                  {{ main.formatDisplayNumber(form.mode === 'manual' ? (form.manual_amount || 0) : selectedPartnerAutoAmount) }} {{ main.currency }}
                </div>
              </div>
            </v-col>
          </v-row>

          <!-- Manual Amount -->
          <v-expand-transition>
            <div v-if="form.mode === 'manual'" class="mb-4">
              <v-text-field
                v-model.number="form.manual_amount"
                :label="$t('manual_carry_forward_amount')"
                type="number"
                step="0.01"
                :suffix="main.currency"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleColor"
                prepend-inner-icon="mdi-cash-edit"
                hide-details="auto"
              />
              <div class="d-flex align-center justify-space-between text-caption mt-1 px-2">
                <span class="text-medium-emphasis">
                  {{ $t('auto_reference') }}: <strong>{{ main.formatDisplayNumber(selectedPartnerAutoAmount) }} {{ main.currency }}</strong>
                </span>
                <span
                  v-if="Number(form.manual_amount || 0) !== Number(selectedPartnerAutoAmount || 0)"
                  style="color: #7B1FA2;"
                  class="font-weight-bold"
                >
                  {{ $t('variance') }}:
                  {{ (Number(form.manual_amount || 0) - Number(selectedPartnerAutoAmount || 0)) > 0 ? '+' : '' }}{{ main.formatDisplayNumber(Number(form.manual_amount || 0) - Number(selectedPartnerAutoAmount || 0)) }} {{ main.currency }}
                </span>
              </div>
            </div>
          </v-expand-transition>

          <!-- Label & Color Customization + Live Badge Preview -->
          <v-row dense class="mb-3">
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.label"
                :label="$t('rapport_status_label')"
                variant="outlined"
                density="compact"
                rounded
                :color="moduleColor"
                prepend-inner-icon="mdi-tag-outline"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" sm="6">
              <div class="d-flex align-center ga-2 h-100 px-1 flex-wrap">
                <span class="text-caption font-weight-bold text-medium-emphasis">{{ $t('badge_color') }}:</span>
                <button
                  v-for="swatch in colorSwatches"
                  :key="swatch"
                  type="button"
                  class="ran-swatch"
                  :class="{ 'ran-swatch--active': form.color === swatch }"
                  :style="{ backgroundColor: swatch }"
                  @click="form.color = swatch"
                />
                <v-chip
                  size="small"
                  variant="flat"
                  class="text-white font-weight-bold ml-auto"
                  :style="{ backgroundColor: form.color || defaultColorForMode(form.mode) }"
                >
                  <v-icon start size="13">{{ form.mode === 'manual' ? 'mdi-hand-pointing-right' : 'mdi-autorenew' }}</v-icon>
                  {{ form.label || defaultLabelForMode(form.mode) }}
                </v-chip>
              </div>
            </v-col>
          </v-row>

          <v-textarea
            v-model="form.notes"
            :label="$t('notes')"
            rows="2"
            variant="outlined"
            density="compact"
            rounded
            :color="moduleColor"
            prepend-inner-icon="mdi-note-text-outline"
            hide-details="auto"
          />
        </v-card-text>

        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn variant="text" color="red-lighten-1" @click="dialogOpen = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            :color="moduleColor"
            rounded="pill"
            class="text-white font-weight-bold px-5"
            :loading="saving"
            :disabled="!form.partner_id"
            prepend-icon="mdi-content-save"
            @click="saveEntry"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Reset / Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog" max-width="440">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 pb-2 d-flex align-center">
          <v-icon color="error" class="mr-2">mdi-restore</v-icon>
          <span>{{ $t('reset_rapport_a_nouveau_title') }}</span>
        </v-card-title>
        <v-card-text class="pa-4 pt-2">
          {{ $t('reset_rapport_a_nouveau_msg', { partner: deleteTarget?.partner_name || '', year: selectedYear }) }}
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn variant="text" color="red-lighten-1" @click="deleteDialog = false">{{ $t('cancel') }}</v-btn>
          <v-btn color="error" variant="flat" rounded="pill" :loading="deleting" @click="execDelete">
            {{ $t('reset_to_default') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar -->
    <v-snackbar
      v-model="localSnackbar.show"
      :timeout="5000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="10"
      min-width="300"
      max-width="420"
    >
      <v-progress-linear model-value="100" :color="moduleColor" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-1">
        <v-icon :color="localSnackbar.isError ? 'error' : moduleColor" class="mr-2">
          {{ localSnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold">{{ localSnackbar.title }}</span>
      </div>
      <div v-if="localSnackbar.detail" class="text-caption text-medium-emphasis ms-7">
        {{ localSnackbar.detail }}
      </div>
    </v-snackbar>
  </div>
</template>

<script>
import axios from 'axios';
import { useMain } from '@/stores/Main';
import { useAuth } from '@/stores/Auth';
import { useSupplierPayment } from '@/stores/SupplierPayment';
import { useClientPayment } from '@/stores/ClientPayment';
import mitt from '@/plugins/mitt.js';
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';
import { isChefAccountingUser } from '@/utils/chefAccounting.js';
import { extractWsPayload, getWsReconnectSeq, hasMissedWsSince } from '@/utils/wsTablePatch.js';

const DEFAULT_AUTOMATIC_COLOR = '#2E7D32';
const DEFAULT_MANUAL_COLOR = '#7B1FA2';
const DEFAULT_AUTOMATIC_LABEL = 'Automatique';
const DEFAULT_MANUAL_LABEL = 'Manuel';

export default {
  name: 'RapportANouveauPanel',
  components: { SegmentedPillToggle },
  props: {
    partnerType: {
      type: String,
      required: true,
      validator: (v) => ['supplier', 'client'].includes(v),
    },
    moduleColor: {
      type: String,
      default: '#E65100',
    },
    initialYear: {
      type: [Number, String],
      default: null,
    },
    suppressLocalSnackbar: {
      type: Boolean,
      default: false,
    },
  },
  emits: ['notify-summary'],
  data() {
    const startYear = Number(this.initialYear || this.$route?.query?.year || new Date().getFullYear());
    return {
      selectedYear: startYear,
      loading: false,
      recalculating: false,
      saving: false,
      deleting: false,
      togglingKey: null,
      items: [],
      summary: {
        partner_type: this.partnerType,
        year: startYear,
        total_partners: 0,
        configured_count: 0,
        automatic_count: 0,
        manual_count: 0,
        total_auto_amount: 0,
        total_effective_amount: 0,
        total_variance: 0,
        is_year_closed: false,
        prev_year_closed: false,
      },
      yearCache: {},
      wsSeqByYear: {},
      search: '',
      modeFilter: 'all',
      onlyNonZero: false,
      dialogOpen: false,
      deleteDialog: false,
      deleteTarget: null,
      _isActive: true,
      form: {
        isEditing: false,
        partner_id: null,
        year: startYear,
        mode: 'automatic',
        manual_amount: 0,
        label: DEFAULT_AUTOMATIC_LABEL,
        color: DEFAULT_AUTOMATIC_COLOR,
        notes: '',
      },
      localSnackbar: {
        show: false,
        isError: false,
        title: '',
        detail: '',
      },
    };
  },
  computed: {
    main() { return useMain(); },
    auth() { return useAuth(); },
    canEdit() {
      if (isChefAccountingUser(this.auth)) return true;
      const prefix = this.partnerType === 'client' ? 'client_invoices' : 'supplier_invoices';
      return (
        this.auth.hasPermission(`${prefix}.create`) ||
        this.auth.hasPermission(`${prefix}.edit`) ||
        this.auth.hasPermission(`${prefix}.manage`) ||
        this.auth.hasPermission(`${prefix}.settlement`)
      );
    },
    dialogHeaderGradient() {
      return this.partnerType === 'client'
        ? 'linear-gradient(135deg, #006064 0%, #00838F 45%, #26C6DA 100%)'
        : 'linear-gradient(135deg, #E65100 0%, #F57C00 45%, #FFB74D 100%)';
    },
    colorSwatches() {
      return this.form.mode === 'manual'
        ? ['#7B1FA2', '#D84315', '#AD1457', '#E65100', '#3949AB']
        : ['#2E7D32', '#00897B', '#1565C0', '#00838F', '#558B2F'];
    },
    modeFilterItems() {
      return [
        { value: 'all', label: this.$t('all'), icon: 'mdi-view-list' },
        { value: 'automatic', label: this.$t('rapport_mode_automatic'), icon: 'mdi-autorenew' },
        { value: 'manual', label: this.$t('rapport_mode_manual'), icon: 'mdi-hand-pointing-right' },
        { value: 'unconfigured', label: this.$t('unconfigured'), icon: 'mdi-circle-outline' },
      ];
    },
    selectedPartnerAutoAmount() {
      const row = this.items.find(i => Number(i.partner_id) === Number(this.form.partner_id));
      return Number(row?.auto_amount ?? 0);
    },
    filteredItems() {
      const q = (this.search || '').trim().toLowerCase();
      return (this.items || []).filter((item) => {
        if (this.modeFilter === 'automatic' && item.mode !== 'automatic') return false;
        if (this.modeFilter === 'manual' && item.mode !== 'manual') return false;
        if (this.modeFilter === 'unconfigured' && item.is_configured) return false;
        if (
          this.onlyNonZero &&
          Number(item.effective_amount || 0) === 0 &&
          Number(item.auto_amount || 0) === 0
        ) {
          return false;
        }
        if (q) {
          const hay = [
            item.partner_name,
            item.partner_ice,
            item.partner_city,
            item.label,
            item.notes,
            item.configured_by_name,
          ]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();
          if (!hay.includes(q)) return false;
        }
        return true;
      });
    },
  },
  watch: {
    '$route.query.year'(val) {
      const y = Number(val);
      if (y >= 2000 && y <= 2100 && y !== Number(this.selectedYear)) {
        this.selectedYear = y;
        this.fetchIndex(false);
      }
    },
  },
  mounted() {
    this._isActive = true;
    this.fetchIndex(false);
    mitt.on('model-changed', this.onMC);
  },
  activated() {
    this._isActive = true;
    const yr = Number(this.selectedYear);
    if (!this.yearCache[yr] || hasMissedWsSince(this.wsSeqByYear[yr] || 0)) {
      this.fetchIndex(true);
    }
  },
  deactivated() {
    this._isActive = false;
  },
  beforeUnmount() {
    mitt.off('model-changed', this.onMC);
  },
  methods: {
    defaultColorForMode(mode) {
      return mode === 'manual' ? DEFAULT_MANUAL_COLOR : DEFAULT_AUTOMATIC_COLOR;
    },
    defaultLabelForMode(mode) {
      return mode === 'manual' ? DEFAULT_MANUAL_LABEL : DEFAULT_AUTOMATIC_LABEL;
    },
    hexToRgba(hex, alpha = 0.1) {
      if (!hex || !hex.startsWith('#')) return `rgba(230, 81, 0, ${alpha})`;
      const r = parseInt(hex.slice(1, 3), 16);
      const g = parseInt(hex.slice(3, 5), 16);
      const b = parseInt(hex.slice(5, 7), 16);
      return `rgba(${r}, ${g}, ${b}, ${alpha})`;
    },
    formatDateTime(val) {
      if (!val) return '';
      try {
        return new Date(val).toLocaleString();
      } catch (e) {
        return String(val);
      }
    },
    emitSummary(isError, title, detail = '') {
      this.$emit('notify-summary', { isError, title, detail });
      if (!this.suppressLocalSnackbar) {
        this.localSnackbar = { show: true, isError: Boolean(isError), title, detail };
      }
    },
    _invalidateSettlementStore(year) {
      try {
        const payStore = this.partnerType === 'client' ? useClientPayment() : useSupplierPayment();
        if (typeof payStore.invalidateYearCache === 'function') {
          payStore.invalidateYearCache(year);
        } else {
          delete payStore.loadedYears?.[year];
        }
      } catch (e) { /* ignore */ }
    },
    _recomputeLocalSummary() {
      const list = this.items || [];
      let configuredCount = 0;
      let automaticCount = 0;
      let manualCount = 0;
      let totalAuto = 0;
      let totalEff = 0;
      list.forEach((item) => {
        if (item.is_configured) configuredCount++;
        if (item.mode === 'manual') manualCount++;
        else automaticCount++;
        totalAuto += Number(item.auto_amount || 0);
        totalEff += Number(item.effective_amount || 0);
      });
      this.summary = {
        ...this.summary,
        total_partners: list.length,
        configured_count: configuredCount,
        automatic_count: automaticCount,
        manual_count: manualCount,
        total_auto_amount: Math.round(totalAuto * 100) / 100,
        total_effective_amount: Math.round(totalEff * 100) / 100,
        total_variance: Math.round((totalEff - totalAuto) * 100) / 100,
      };
    },
    async fetchIndex(force = false) {
      const year = Number(this.selectedYear);
      const cached = this.yearCache[year];
      if (!force && cached && !hasMissedWsSince(this.wsSeqByYear[year] || 0)) {
        this.items = cached.items;
        this.summary = cached.summary;
        return;
      }
      this.loading = true;
      try {
        const { data } = await axios.get('/api/rapport-a-nouveau', {
          params: { partner_type: this.partnerType, year },
        });
        this.items = data.items || [];
        this.summary = data.summary || this.summary;
        this.yearCache[year] = { items: this.items, summary: this.summary };
        this.wsSeqByYear[year] = getWsReconnectSeq();
      } catch (err) {
        console.error('[RapportANouveauPanel] fetchIndex failed:', err);
        this.emitSummary(true, this.$t('error'), err.response?.data?.message || '');
      } finally {
        this.loading = false;
      }
    },
    changeYear(delta) {
      this.selectedYear = Number(this.selectedYear) + delta;
      this.fetchIndex(false);
    },
    openCreateDialog() {
      const firstCandidate = this.filteredItems[0] || this.items[0] || null;
      this.form = {
        isEditing: false,
        partner_id: firstCandidate ? firstCandidate.partner_id : null,
        year: Number(this.selectedYear),
        mode: 'automatic',
        manual_amount: firstCandidate ? Number(firstCandidate.auto_amount || 0) : 0,
        label: DEFAULT_AUTOMATIC_LABEL,
        color: DEFAULT_AUTOMATIC_COLOR,
        notes: '',
      };
      this.dialogOpen = true;
    },
    openEditDialog(item, forcedMode = null) {
      const targetMode = forcedMode || item.mode || 'automatic';
      const defaultLabel = this.defaultLabelForMode(targetMode);
      const defaultColor = this.defaultColorForMode(targetMode);
      const modeSwitched = forcedMode && forcedMode !== item.mode;
      this.form = {
        isEditing: true,
        partner_id: item.partner_id,
        year: Number(item.year || this.selectedYear),
        mode: targetMode,
        manual_amount: item.manual_amount !== null && item.manual_amount !== undefined
          ? Number(item.manual_amount)
          : Number(item.auto_amount || 0),
        label: modeSwitched ? defaultLabel : (item.label || defaultLabel),
        color: modeSwitched ? defaultColor : (item.color || defaultColor),
        notes: item.notes || '',
      };
      this.dialogOpen = true;
    },
    onDialogPartnerChange(partnerId) {
      const existing = this.items.find(i => Number(i.partner_id) === Number(partnerId));
      if (!existing) return;
      if (this.form.mode === 'manual') {
        this.form.manual_amount = existing.manual_amount !== null && existing.manual_amount !== undefined
          ? Number(existing.manual_amount)
          : Number(existing.auto_amount || 0);
      }
    },
    onFormModeChange(nextMode) {
      const prevMode = this.form.mode;
      this.form.mode = nextMode;
      const prevDefLabel = this.defaultLabelForMode(prevMode);
      const prevDefColor = this.defaultColorForMode(prevMode);
      if (!this.form.label || this.form.label === prevDefLabel) {
        this.form.label = this.defaultLabelForMode(nextMode);
      }
      if (!this.form.color || this.form.color === prevDefColor) {
        this.form.color = this.defaultColorForMode(nextMode);
      }
      if (nextMode === 'manual' && (this.form.manual_amount === null || this.form.manual_amount === undefined)) {
        this.form.manual_amount = this.selectedPartnerAutoAmount;
      }
    },
    async saveEntry() {
      if (!this.form.partner_id) return;
      this.saving = true;
      try {
        const payload = {
          partner_type: this.partnerType,
          partner_id: Number(this.form.partner_id),
          year: Number(this.form.year),
          mode: this.form.mode,
          manual_amount: this.form.mode === 'manual' ? Number(this.form.manual_amount ?? 0) : null,
          label: this.form.label,
          color: this.form.color,
          notes: this.form.notes,
        };
        const { data } = await axios.post('/api/rapport-a-nouveau', payload);
        if (data.rapport) {
          this._patchRow(data.rapport);
        }
        if (data.summary) {
          this.summary = data.summary;
        } else {
          this._recomputeLocalSummary();
        }
        this.yearCache[Number(this.form.year)] = { items: this.items, summary: this.summary };
        this.wsSeqByYear[Number(this.form.year)] = getWsReconnectSeq();
        this._invalidateSettlementStore(Number(this.form.year));
        this.dialogOpen = false;

        const r = data.rapport || payload;
        const chefSuffix = Number(data.notified_chef_count || 0) > 0
          ? ` • ${this.$t('chef_accounting_notified_count', { count: data.notified_chef_count })}`
          : '';
        this.emitSummary(
          false,
          `${this.$t('rapport_a_nouveau')} • ${r.label || this.defaultLabelForMode(r.mode)}`,
          `${r.partner_name || ''} (${this.form.year}) • ${this.main.formatDisplayNumber(r.effective_amount)} ${this.main.currency}${chefSuffix}`
        );
      } catch (err) {
        console.error('[RapportANouveauPanel] saveEntry failed:', err);
        this.emitSummary(true, this.$t('error'), err.response?.data?.message || '');
      } finally {
        this.saving = false;
      }
    },
    async quickSwitchMode(item, targetMode) {
      if (this.summary.is_year_closed) return;
      if (item.mode === targetMode && item.is_configured) {
        this.openEditDialog(item);
        return;
      }
      if (targetMode === 'manual' && (item.manual_amount === null || item.manual_amount === undefined)) {
        this.openEditDialog(item, 'manual');
        return;
      }

      const key = `${item.partner_id}-${targetMode}`;
      this.togglingKey = key;
      try {
        const payload = {
          partner_type: this.partnerType,
          partner_id: Number(item.partner_id),
          year: Number(item.year || this.selectedYear),
          mode: targetMode,
          manual_amount: targetMode === 'manual' ? Number(item.manual_amount ?? item.auto_amount ?? 0) : item.manual_amount,
          label: this.defaultLabelForMode(targetMode),
          color: this.defaultColorForMode(targetMode),
          notes: item.notes,
        };
        const { data } = await axios.post('/api/rapport-a-nouveau/set-mode', payload);
        if (data.rapport) {
          this._patchRow(data.rapport);
        }
        if (data.summary) {
          this.summary = data.summary;
        } else {
          this._recomputeLocalSummary();
        }
        const yr = Number(payload.year);
        this.yearCache[yr] = { items: this.items, summary: this.summary };
        this.wsSeqByYear[yr] = getWsReconnectSeq();
        this._invalidateSettlementStore(yr);

        const r = data.rapport || payload;
        const chefSuffix = Number(data.notified_chef_count || 0) > 0
          ? ` • ${this.$t('chef_accounting_notified_count', { count: data.notified_chef_count })}`
          : '';
        this.emitSummary(
          false,
          `${this.$t('rapport_a_nouveau')} • ${r.label}`,
          `${r.partner_name || item.partner_name} (${yr}) • ${this.main.formatDisplayNumber(r.effective_amount)} ${this.main.currency}${chefSuffix}`
        );
      } catch (err) {
        console.error('[RapportANouveauPanel] quickSwitchMode failed:', err);
        this.emitSummary(true, this.$t('error'), err.response?.data?.message || '');
      } finally {
        this.togglingKey = null;
      }
    },
    async recalculateAutomatic() {
      if (this.summary.is_year_closed) return;
      this.recalculating = true;
      const yr = Number(this.selectedYear);
      try {
        const { data } = await axios.post('/api/rapport-a-nouveau/recalculate', {
          partner_type: this.partnerType,
          year: yr,
        });
        if (data.data) {
          this.items = data.data.items || [];
          this.summary = data.data.summary || this.summary;
          this.yearCache[yr] = { items: this.items, summary: this.summary };
          this.wsSeqByYear[yr] = getWsReconnectSeq();
        }
        this._invalidateSettlementStore(yr);
        this.emitSummary(
          false,
          this.$t('recalculate_automatic_done'),
          this.$t('recalculate_automatic_detail', { count: data.updated_count || 0, year: yr })
        );
      } catch (err) {
        console.error('[RapportANouveauPanel] recalculateAutomatic failed:', err);
        this.emitSummary(true, this.$t('error'), err.response?.data?.message || '');
      } finally {
        this.recalculating = false;
      }
    },
    confirmDelete(item) {
      this.deleteTarget = item;
      this.deleteDialog = true;
    },
    async execDelete() {
      if (!this.deleteTarget?.id) return;
      this.deleting = true;
      const yr = Number(this.selectedYear);
      try {
        const { data } = await axios.delete(`/api/rapport-a-nouveau/${this.deleteTarget.id}`);
        if (data.data) {
          this.items = data.data.items || [];
          this.summary = data.data.summary || this.summary;
          this.yearCache[yr] = { items: this.items, summary: this.summary };
          this.wsSeqByYear[yr] = getWsReconnectSeq();
        }
        this._invalidateSettlementStore(yr);
        this.emitSummary(
          false,
          this.$t('rapport_a_nouveau_reset_done'),
          this.deleteTarget.partner_name
        );
        this.deleteDialog = false;
        this.deleteTarget = null;
      } catch (err) {
        console.error('[RapportANouveauPanel] execDelete failed:', err);
        this.emitSummary(true, this.$t('error'), err.response?.data?.message || '');
      } finally {
        this.deleting = false;
      }
    },
    _patchRow(row) {
      if (!row || !row.partner_id) return;
      const idx = this.items.findIndex(i => Number(i.partner_id) === Number(row.partner_id));
      if (idx !== -1) {
        const prev = this.items[idx];
        this.items.splice(idx, 1, { ...prev, ...row });
      }
    },
    async onMC(d) {
      if (!d) return;
      const { model, action, recordData, isBulk, isLocal } = extractWsPayload(d);
      if (isLocal) return;

      if (model === 'RapportANouveau') {
        if (recordData?.partner_type && recordData.partner_type !== this.partnerType) return;
        const yr = Number(recordData?.year || this.selectedYear);

        if (isBulk || action === 'deleted' || yr !== Number(this.selectedYear)) {
          delete this.yearCache[yr];
          if (yr === Number(this.selectedYear) && this._isActive) {
            await this.fetchIndex(true);
          }
          return;
        }

        if (recordData?.partner_id) {
          this._patchRow(recordData);
          this._recomputeLocalSummary();
          this.yearCache[yr] = { items: this.items, summary: this.summary };
          this.wsSeqByYear[yr] = getWsReconnectSeq();
        } else if (this._isActive) {
          await this.fetchIndex(true);
        }
        return;
      }

      // Refresh cached carry-forward / activity totals if underlying invoices, payments, or closings change
      const relevantModels = this.partnerType === 'client'
        ? ['ClientInvoice', 'ClientPayment', 'ClientFiscalYearClosing']
        : ['SupplierInvoice', 'SupplierPayment', 'FiscalYearClosing'];

      if (relevantModels.includes(model)) {
        this.yearCache = {};
        if (this._isActive) {
          await this.fetchIndex(true);
        }
      }
    },
  },
};
</script>

<style scoped>
.ran-toolbar-card,
.ran-kpi-card,
.ran-filter-card,
.ran-table-card {
  border: 1.5px solid rgba(var(--v-border-color), 0.14);
  background: rgba(var(--v-theme-surface), 1);
}

.ran-badge-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}

.ran-year-stepper {
  border: 1.5px solid rgba(var(--v-border-color), 0.2);
}

.ran-table-wrap {
  overflow: auto;
  max-height: calc(100vh - 380px);
}

.ran-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.ran-table thead th {
  position: sticky;
  top: 0;
  z-index: 2;
  background: rgba(var(--v-theme-surface), 0.98);
  padding: 12px 14px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  white-space: nowrap;
}

.ran-table tbody td {
  padding: 10px 14px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
  vertical-align: middle;
}

.ran-row:hover {
  background: rgba(var(--v-theme-on-surface), 0.025);
}

.ran-row--manual {
  background: rgba(123, 31, 162, 0.03);
}

.ran-mode-option {
  border: 1.5px solid rgba(var(--v-border-color), 0.2);
  transition: all 0.2s ease;
}

.ran-mode-option:hover {
  transform: translateY(-1px);
}

.ran-swatch {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  border: 2px solid transparent;
  cursor: pointer;
  transition: transform 0.15s ease;
}

.ran-swatch:hover {
  transform: scale(1.12);
}

.ran-swatch--active {
  border-color: rgb(var(--v-theme-on-surface));
  transform: scale(1.15);
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
