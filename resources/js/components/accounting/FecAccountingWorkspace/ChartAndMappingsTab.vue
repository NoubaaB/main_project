<template>
  <div class="fec-accounts-tab">
    <!-- Loading Skeleton -->
    <div v-if="isInitialLoading">
      <!-- Section 1 Skeleton: Versioned Per-Fiscal-Year CGNC Mappings -->
      <v-card class="fec-panel-card pa-4 mb-4 rounded-xl" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px; flex-shrink: 0;"></div>
              <div class="skel-bone" style="width: 240px; height: 18px;"></div>
              <div class="skel-bone skel-pill" style="width: 112px; height: 20px;"></div>
            </div>
            <div class="skel-bone mt-2" style="width: 310px; height: 12px;"></div>
          </div>
          <div v-if="canManageMappings" class="d-flex align-center flex-wrap ga-2">
            <div class="skel-bone" style="width: 132px; height: 28px; border-radius: 8px;"></div>
            <div class="skel-bone" style="width: 168px; height: 28px; border-radius: 8px;"></div>
          </div>
        </div>

        <div v-if="canManageMappings" class="fec-confirm-box rounded-xl pa-3 mb-3 d-flex align-center ga-3">
          <div class="skel-bone" style="width: 18px; height: 18px; border-radius: 4px; flex-shrink: 0;"></div>
          <div class="skel-bone" style="width: 62%; height: 14px;"></div>
        </div>

        <div class="fec-table-wrap">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('fec_mapping_key') }}</th>
                <th class="text-left" style="min-width: 260px;">{{ $t('fec_cgnc_account') }}</th>
                <th class="text-center">{{ $t('version') }}</th>
                <th class="text-center">{{ $t('status') }}</th>
                <th class="text-left" style="min-width: 180px;">{{ $t('notes') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in 5" :key="'fec-map-skel-' + r" class="app-skeleton-table-row">
                <td>
                  <div class="d-flex align-center ga-1 mb-1">
                    <div class="skel-bone" style="width: 135px; height: 13px;"></div>
                    <div class="skel-bone skel-pill" style="width: 52px; height: 18px;"></div>
                  </div>
                  <div class="skel-bone" style="width: 92px; height: 10px;"></div>
                </td>
                <td>
                  <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
                </td>
                <td class="text-center">
                  <div class="skel-bone skel-pill mx-auto" style="width: 36px; height: 20px;"></div>
                </td>
                <td class="text-center">
                  <div class="skel-bone skel-pill mx-auto" style="width: 84px; height: 20px;"></div>
                </td>
                <td>
                  <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>

      <!-- Section 2 Skeleton: Editable CGNC Chart of Accounts -->
      <v-card class="fec-panel-card pa-4 mb-4 rounded-xl" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px; flex-shrink: 0;"></div>
              <div class="skel-bone" style="width: 210px; height: 18px;"></div>
              <div class="skel-bone skel-pill" style="width: 54px; height: 20px;"></div>
            </div>
            <div class="skel-bone mt-2" style="width: 270px; height: 12px;"></div>
          </div>
          <div v-if="canManageMappings" class="skel-bone" style="width: 128px; height: 28px; border-radius: 8px;"></div>
        </div>

        <v-row dense class="mb-3" align="center">
          <v-col cols="12" sm="6" md="5">
            <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
          </v-col>
          <v-col cols="12" sm="4" md="3">
            <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
          </v-col>
          <v-col cols="12" sm="2" md="4" class="d-flex align-center justify-end ga-2">
            <div class="skel-bone skel-pill" style="width: 38px; height: 20px;"></div>
            <div class="skel-bone" style="width: 96px; height: 12px;"></div>
          </v-col>
        </v-row>

        <div class="fec-table-wrap">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('code') }}</th>
                <th class="text-left">{{ $t('fec_account_label') }}</th>
                <th class="text-center">{{ $t('fec_account_class') }}</th>
                <th class="text-center">{{ $t('type') }}</th>
                <th class="text-center">{{ $t('status') }}</th>
                <th v-if="canManageMappings" class="text-center">{{ $t('actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in 5" :key="'fec-acc-skel-' + r" class="app-skeleton-table-row">
                <td><div class="skel-bone" style="width: 58px; height: 20px; border-radius: 6px;"></div></td>
                <td><div class="skel-bone" :style="{ width: (54 + ((r * 11) % 30)) + '%', height: '13px', minWidth: '140px' }"></div></td>
                <td class="text-center"><div class="skel-bone skel-pill mx-auto" style="width: 66px; height: 20px;"></div></td>
                <td class="text-center"><div class="skel-bone skel-pill mx-auto" style="width: 72px; height: 20px;"></div></td>
                <td class="text-center"><div class="skel-bone skel-pill mx-auto" style="width: 58px; height: 20px;"></div></td>
                <td v-if="canManageMappings" class="text-center"><div class="skel-bone skel-circle mx-auto" style="width: 24px; height: 24px;"></div></td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>

      <!-- Section 3 Skeleton: Configurable FEC Export Format Settings -->
      <v-card class="fec-panel-card pa-4 rounded-xl" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <div class="skel-bone" style="width: 20px; height: 20px; border-radius: 6px; flex-shrink: 0;"></div>
              <div class="skel-bone" style="width: 220px; height: 18px;"></div>
              <div class="skel-bone skel-pill" style="width: 116px; height: 20px;"></div>
            </div>
            <div class="skel-bone mt-2" style="width: 320px; height: 12px;"></div>
          </div>
          <div v-if="canManageMappings" class="skel-bone" style="width: 88px; height: 28px; border-radius: 8px;"></div>
        </div>

        <v-row dense>
          <v-col v-for="f in 4" :key="'fec-set-sel-skel-' + f" cols="12" sm="6" md="3">
            <div class="skel-bone mb-2" style="width: 100%; height: 40px; border-radius: 20px;"></div>
          </v-col>
          <v-col cols="12" md="6">
            <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
            <div class="skel-bone mt-1" style="width: 55%; height: 10px;"></div>
          </v-col>
          <v-col cols="12" md="6" class="d-flex align-center">
            <div class="fec-partial-toggle-box rounded-xl pa-3 w-100">
              <div class="d-flex align-center ga-2">
                <div class="skel-bone skel-pill" style="width: 38px; height: 20px; flex-shrink: 0;"></div>
                <div class="skel-bone" style="width: 168px; height: 13px;"></div>
              </div>
              <div class="skel-bone mt-2" style="width: 78%; height: 11px;"></div>
            </div>
          </v-col>
        </v-row>
      </v-card>
    </div>

    <template v-else>
      <!-- Permission Read-Only Notice -->
      <v-alert
        v-if="!canManageMappings"
        type="warning"
        variant="tonal"
        density="compact"
        rounded="lg"
        icon="mdi-shield-lock-outline"
        class="mb-4"
      >
        {{ $t('fec_no_mappings_permission_notice') }}
      </v-alert>

      <!-- ================================================================
           SECTION 1: VERSIONED PER-FISCAL-YEAR CGNC MAPPINGS
           ================================================================ -->
      <v-card class="fec-panel-card pa-4 mb-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="20" color="#7B1FA2">mdi-map-marker-path</v-icon>
              <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_mappings_title', { year }) }}</span>
              <v-chip
                size="x-small"
                :color="fecStore.allRequiredConfirmed ? 'success' : 'warning'"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ fecStore.allRequiredConfirmed ? $t('fec_mappings_all_confirmed') : $t('fec_mappings_confirmation_required') }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('fec_mappings_desc') }}
            </div>
          </div>

          <div v-if="canManageMappings" class="d-flex align-center flex-wrap ga-2">
            <v-btn
              variant="tonal"
              color="#7B1FA2"
              rounded="lg"
              size="small"
              prepend-icon="mdi-content-save-outline"
              :loading="fecStore.savingMappings"
              :disabled="mappingDrafts.length === 0"
              @click="saveMappings(false)"
            >
              {{ $t('fec_save_mappings_btn') }}
            </v-btn>

            <v-btn
              color="#7B1FA2"
              variant="flat"
              rounded="lg"
              size="small"
              class="text-white font-weight-bold"
              prepend-icon="mdi-check-decagram-outline"
              :loading="fecStore.confirmingMappings || fecStore.savingMappings"
              :disabled="!accountantConfirmChecked || mappingDrafts.length === 0"
              @click="confirmAllMappings"
            >
              {{ $t('fec_confirm_mappings_btn', { year }) }}
            </v-btn>
          </div>
        </div>

        <!-- Explicit Accountant Confirmation Checkbox (Safeguard #2) -->
        <div v-if="canManageMappings" class="fec-confirm-box rounded-xl pa-3 mb-3">
          <v-checkbox
            v-model="accountantConfirmChecked"
            color="#7B1FA2"
            density="compact"
            hide-details
          >
            <template #label>
              <span class="text-body-2 font-weight-medium">
                {{ $t('fec_accountant_confirm_checkbox', { year }) }}
              </span>
            </template>
          </v-checkbox>
        </div>

        <div class="fec-table-wrap">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('fec_mapping_key') }}</th>
                <th class="text-left" style="min-width: 260px;">{{ $t('fec_cgnc_account') }}</th>
                <th class="text-center">{{ $t('version') }}</th>
                <th class="text-center">{{ $t('status') }}</th>
                <th class="text-left" style="min-width: 180px;">{{ $t('notes') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in mappingDrafts" :key="row.mapping_key">
                <td>
                  <div class="d-flex align-center ga-1 flex-wrap">
                    <span class="font-weight-bold text-body-2">{{ row.label_fr || row.mapping_key }}</span>
                    <v-chip
                      v-if="row.required !== false"
                      size="x-small"
                      color="#7B1FA2"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ $t('required') }}
                    </v-chip>
                  </div>
                  <code class="text-caption text-medium-emphasis">{{ row.mapping_key }}</code>
                </td>
                <td>
                  <v-autocomplete
                    v-model="row.account_code"
                    :items="generalAccountOptions"
                    item-title="title"
                    item-value="code"
                    :disabled="!canManageMappings"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#7B1FA2"
                    prepend-inner-icon="mdi-file-tree-outline"
                    hide-details="auto"
                  />
                </td>
                <td class="text-center">
                  <v-chip size="x-small" color="#7B1FA2" variant="outlined" class="font-weight-bold">
                    v{{ row.version || 1 }}
                  </v-chip>
                </td>
                <td class="text-center">
                  <div class="d-inline-flex flex-column align-center ga-0-5">
                    <v-chip
                      size="x-small"
                      :color="row.is_confirmed ? 'success' : 'error'"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">{{ row.is_confirmed ? 'mdi-check-circle-outline' : 'mdi-alert-circle-outline' }}</v-icon>
                      {{ row.is_confirmed ? $t('fec_mapping_confirmed') : $t('fec_mapping_unconfirmed') }}
                    </v-chip>
                    <span v-if="row.is_confirmed && row.confirmed_by_name" class="text-caption text-medium-emphasis" style="font-size: 10.5px;">
                      {{ row.confirmed_by_name }}
                    </span>
                  </div>
                </td>
                <td>
                  <v-text-field
                    v-model="row.notes"
                    :disabled="!canManageMappings"
                    :placeholder="$t('notes')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#7B1FA2"
                    prepend-inner-icon="mdi-note-text-outline"
                    hide-details="auto"
                  />
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>

      <!-- ================================================================
           SECTION 2: EDITABLE CGNC CHART OF ACCOUNTS
           ================================================================ -->
      <v-card class="fec-panel-card pa-4 mb-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="20" color="#7B1FA2">mdi-file-tree-outline</v-icon>
              <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_chart_of_accounts_title') }}</span>
              <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
                {{ filteredAccounts.length }} / {{ fecStore.accounts.length }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('fec_chart_of_accounts_desc') }}
            </div>
          </div>

          <v-btn
            v-if="canManageMappings"
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            size="small"
            class="text-white font-weight-bold"
            prepend-icon="mdi-plus"
            @click="openCreateAccountDialog"
          >
            {{ $t('fec_add_account_btn') }}
          </v-btn>
        </div>

        <!-- Account Filters (AddCharge Style) -->
        <v-row dense class="mb-3" align="center">
          <v-col cols="12" sm="6" md="5">
            <v-text-field
              v-model="accountSearch"
              :label="$t('fec_search_accounts')"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-magnify"
              clearable
              hide-details="auto"
            />
          </v-col>
          <v-col cols="12" sm="4" md="3">
            <v-select
              v-model="accountClassFilter"
              :items="cgncClassOptions"
              item-title="title"
              item-value="value"
              :label="$t('fec_account_class')"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-layers-outline"
              clearable
              hide-details="auto"
            />
          </v-col>
          <v-col cols="12" sm="2" md="4" class="d-flex align-center justify-end ga-2">
            <v-switch
              v-model="showAuxiliaryAccounts"
              :label="$t('fec_show_auxiliary')"
              color="#7B1FA2"
              density="compact"
              inset
              hide-details
            />
          </v-col>
        </v-row>

        <div class="fec-table-wrap" style="max-height: 360px;">
          <table class="fec-table">
            <thead>
              <tr>
                <th class="text-left">{{ $t('code') }}</th>
                <th class="text-left">{{ $t('fec_account_label') }}</th>
                <th class="text-center">{{ $t('fec_account_class') }}</th>
                <th class="text-center">{{ $t('type') }}</th>
                <th class="text-center">{{ $t('status') }}</th>
                <th v-if="canManageMappings" class="text-center">{{ $t('actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="acc in filteredAccounts" :key="acc.id">
                <td>
                  <code class="fec-acct-code">{{ acc.code }}</code>
                </td>
                <td class="font-weight-medium">{{ acc.label }}</td>
                <td class="text-center">
                  <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
                    {{ $t('fec_class_short', { n: acc.class }) }}
                  </v-chip>
                </td>
                <td class="text-center text-caption">
                  <v-chip
                    size="x-small"
                    :color="acc.is_auxiliary ? 'warning' : '#7B1FA2'"
                    variant="outlined"
                  >
                    {{ acc.is_auxiliary ? `${$t('fec_auxiliary')} (${acc.parent_code || '—'})` : $t('fec_general') }}
                  </v-chip>
                </td>
                <td class="text-center">
                  <v-chip size="x-small" :color="acc.is_active !== false ? 'success' : 'error'" variant="tonal" class="font-weight-bold">
                    {{ acc.is_active !== false ? $t('active') : $t('inactive') }}
                  </v-chip>
                </td>
                <td v-if="canManageMappings" class="text-center">
                  <v-btn
                    icon
                    size="x-small"
                    variant="text"
                    color="#7B1FA2"
                    :title="$t('edit')"
                    @click="openEditAccountDialog(acc)"
                  >
                    <v-icon size="16">mdi-pencil-outline</v-icon>
                  </v-btn>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </v-card>

      <!-- ================================================================
           SECTION 3: CONFIGURABLE FEC EXPORT FORMAT SETTINGS (DEFAULTS)
           ================================================================ -->
      <v-card class="fec-panel-card pa-4" elevation="0" rounded="xl">
        <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
          <div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-icon size="20" color="#7B1FA2">mdi-tune-variant</v-icon>
              <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_settings_title') }}</span>
              <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
                {{ $t('fec_configurable_defaults_badge') }}
              </v-chip>
            </div>
            <div class="text-caption text-medium-emphasis mt-1">
              {{ $t('fec_settings_honest_desc') }}
            </div>
          </div>

          <v-btn
            v-if="canManageMappings"
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            size="small"
            class="text-white font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="fecStore.savingSettings"
            @click="saveSettings"
          >
            {{ $t('save') }}
          </v-btn>
        </div>

        <v-row dense>
          <v-col cols="12" sm="6" md="3">
            <v-select
              v-model="settingsForm.separator"
              :items="separatorOptions"
              item-title="title"
              item-value="value"
              :label="$t('fec_setting_separator')"
              :disabled="!canManageMappings"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-code-brackets"
              hide-details="auto"
              class="mb-2"
            />
          </v-col>

          <v-col cols="12" sm="6" md="3">
            <v-select
              v-model="settingsForm.encoding"
              :items="encodingOptions"
              item-title="title"
              item-value="value"
              :label="$t('fec_setting_encoding')"
              :disabled="!canManageMappings"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-format-letter-case"
              hide-details="auto"
              class="mb-2"
            />
          </v-col>

          <v-col cols="12" sm="6" md="3">
            <v-select
              v-model="settingsForm.decimal_separator"
              :items="decimalOptions"
              item-title="title"
              item-value="value"
              :label="$t('fec_setting_decimal')"
              :disabled="!canManageMappings"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-decimal"
              hide-details="auto"
              class="mb-2"
            />
          </v-col>

          <v-col cols="12" sm="6" md="3">
            <v-select
              v-model="settingsForm.date_format"
              :items="dateFormatOptions"
              item-title="title"
              item-value="value"
              :label="$t('fec_setting_date_format')"
              :disabled="!canManageMappings"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-calendar-edit"
              hide-details="auto"
              class="mb-2"
            />
          </v-col>

          <v-col cols="12" md="6">
            <v-text-field
              v-model="settingsForm.filename_pattern"
              :label="$t('fec_setting_filename_pattern')"
              :hint="$t('fec_filename_preview_hint', { preview: filenamePreview })"
              persistent-hint
              :disabled="!canManageMappings"
              variant="outlined"
              density="compact"
              rounded
              color="#7B1FA2"
              prepend-inner-icon="mdi-file-delimited-outline"
              hide-details="auto"
            />
          </v-col>

          <v-col cols="12" md="6" class="d-flex align-center">
            <div class="fec-partial-toggle-box rounded-xl pa-3 w-100">
              <v-switch
                v-model="settingsForm.allow_partial_export"
                :label="$t('fec_setting_allow_partial')"
                :disabled="!canManageMappings"
                color="#7B1FA2"
                density="compact"
                inset
                hide-details
              />
              <div class="text-caption text-medium-emphasis mt-1">
                {{ $t('fec_setting_allow_partial_hint') }}
              </div>
            </div>
          </v-col>
        </v-row>
      </v-card>
    </template>

    <!-- Add / Edit CGNC Account Dialog -->
    <v-dialog v-model="accountDialog" max-width="540" persistent>
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center justify-space-between text-white" style="background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 100%);">
          <div class="d-flex align-center ga-2">
            <v-icon color="white">mdi-file-tree-outline</v-icon>
            <span class="text-subtitle-1 font-weight-bold">
              {{ accountForm.id ? $t('fec_edit_account_title') : $t('fec_add_account_title') }}
            </span>
          </div>
          <v-btn icon size="small" variant="text" color="white" @click="accountDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>
        <v-card-text class="pa-5">
          <v-row dense>
            <v-col cols="12" sm="5">
              <v-text-field
                v-model="accountForm.code"
                :label="$t('code')"
                :disabled="Boolean(accountForm.id)"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-pound"
                hide-details="auto"
                class="mb-3"
              />
            </v-col>
            <v-col cols="12" sm="7">
              <v-select
                v-model="accountForm.class"
                :items="cgncClassOptions"
                item-title="title"
                item-value="value"
                :label="$t('fec_account_class')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-layers-outline"
                hide-details="auto"
                class="mb-3"
              />
            </v-col>
            <v-col cols="12">
              <v-text-field
                v-model="accountForm.label"
                :label="$t('fec_account_label')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-label-outline"
                hide-details="auto"
                class="mb-3"
              />
            </v-col>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="accountForm.parent_code"
                :label="$t('fec_parent_code')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-source-branch"
                clearable
                hide-details="auto"
                class="mb-3"
              />
            </v-col>
            <v-col cols="6" sm="3" class="d-flex align-center">
              <v-switch
                v-model="accountForm.is_auxiliary"
                :disabled="Boolean(accountForm.id)"
                :label="$t('fec_auxiliary')"
                color="#7B1FA2"
                density="compact"
                inset
                hide-details
              />
            </v-col>
            <v-col cols="6" sm="3" class="d-flex align-center">
              <v-switch
                v-model="accountForm.is_active"
                :label="$t('active')"
                color="#7B1FA2"
                density="compact"
                inset
                hide-details
              />
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="accountDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="fecStore.savingAccount"
            :disabled="!accountForm.code.trim() || !accountForm.label.trim()"
            @click="saveAccount"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script>
import { useAccountingFec } from '@/stores/AccountingFec';

export default {
  name: 'ChartAndMappingsTab',
  props: {
    year: { type: Number, required: true },
    canManageMappings: { type: Boolean, default: false },
  },
  emits: ['refresh-overview', 'notify'],
  data() {
    return {
      mappingDrafts: [],
      accountantConfirmChecked: false,
      accountSearch: '',
      accountClassFilter: null,
      showAuxiliaryAccounts: false,
      accountDialog: false,
      accountForm: {
        id: null,
        code: '',
        label: '',
        class: 6,
        is_auxiliary: false,
        parent_code: '',
        is_active: true,
      },
      settingsForm: {
        separator: ';',
        encoding: 'UTF-8',
        decimal_separator: ',',
        date_format: 'YYYYMMDD',
        filename_pattern: 'FEC-{ice}-{year}.csv',
        allow_partial_export: false,
      },
    };
  },
  computed: {
    fecStore() { return useAccountingFec(); },
    isInitialLoading() {
      return (this.fecStore.accountsLoading || this.fecStore.mappingsLoading) && this.mappingDrafts.length === 0 && this.fecStore.accounts.length === 0;
    },
    generalAccountOptions() {
      return (this.fecStore.activeGeneralAccounts || []).map((a) => ({
        code: a.code,
        title: `${a.code} — ${a.label}`,
      }));
    },
    cgncClassOptions() {
      return [1, 2, 3, 4, 5, 6, 7].map((c) => ({
        value: c,
        title: this.$t(`fec_cgnc_class_${c}`),
      }));
    },
    separatorOptions() {
      return [
        { value: ';', title: this.$t('fec_sep_semicolon') },
        { value: '|', title: this.$t('fec_sep_pipe') },
        { value: 'tab', title: this.$t('fec_sep_tab') },
        { value: ',', title: this.$t('fec_sep_comma') },
      ];
    },
    encodingOptions() {
      return [
        { value: 'UTF-8', title: this.$t('fec_enc_utf8') },
        { value: 'UTF-8-BOM', title: this.$t('fec_enc_utf8_bom') },
        { value: 'ISO-8859-1', title: this.$t('fec_enc_iso88591') },
      ];
    },
    decimalOptions() {
      return [
        { value: ',', title: this.$t('fec_dec_comma') },
        { value: '.', title: this.$t('fec_dec_dot') },
      ];
    },
    dateFormatOptions() {
      return [
        { value: 'YYYYMMDD', title: this.$t('fec_datefmt_yyyymmdd') },
        { value: 'YYYY-MM-DD', title: this.$t('fec_datefmt_iso') },
      ];
    },
    filenamePreview() {
      const ice = this.fecStore.companyInfo?.ice || 'ICE';
      const pat = this.settingsForm.filename_pattern || 'FEC-{ice}-{year}.csv';
      return pat.replace(/\{ice\}/gi, ice).replace(/\{year\}/gi, String(this.year));
    },
    filteredAccounts() {
      const q = (this.accountSearch || '').trim().toLowerCase();
      return (this.fecStore.accounts || []).filter((acc) => {
        if (!this.showAuxiliaryAccounts && acc.is_auxiliary) return false;
        if (this.accountClassFilter !== null && this.accountClassFilter !== undefined && Number(acc.class) !== Number(this.accountClassFilter)) {
          return false;
        }
        if (q) {
          const hay = `${acc.code || ''} ${acc.label || ''} ${acc.parent_code || ''}`.toLowerCase();
          if (!hay.includes(q)) return false;
        }
        return true;
      });
    },
  },
  watch: {
    year() {
      this.accountantConfirmChecked = false;
      this.loadMappings(false);
    },
  },
  mounted() {
    this.loadAll(false);
  },
  methods: {
    async loadAll(force = false) {
      await Promise.all([
        this.fecStore.fetchAccounts({ force }).catch(() => {}),
        this.loadMappings(force),
        this.loadSettings(force),
      ]);
    },
    async loadMappings(force = false) {
      try {
        const list = await this.fecStore.fetchMappings(this.year, { force });
        this.syncMappingDrafts(list);
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },
    syncMappingDrafts(list) {
      this.mappingDrafts = (list || []).map((m) => ({ ...m, notes: m.notes || '' }));
    },
    async loadSettings(force = false) {
      try {
        const s = await this.fecStore.fetchSettings({ force });
        if (s) {
          const rawSep = String(s.separator || ';');
          const normalizedSep = (rawSep === '\t' || rawSep === '\\t' || rawSep.toLowerCase() === 'tab')
            ? 'tab'
            : rawSep;
          this.settingsForm = {
            separator: normalizedSep,
            encoding: s.encoding || 'UTF-8',
            decimal_separator: s.decimal_separator || ',',
            date_format: s.date_format || 'YYYYMMDD',
            filename_pattern: s.filename_pattern || 'FEC-{ice}-{year}.csv',
            allow_partial_export: Boolean(s.allow_partial_export),
          };
        }
      } catch {
        // fallback to overview settings if present
      }
    },

    async saveMappings(confirm = false) {
      try {
        const payload = {
          fiscal_year: Number(this.year),
          mappings: this.mappingDrafts.map((m) => ({
            mapping_key: m.mapping_key,
            account_code: m.account_code,
            notes: (m.notes || '').trim() || null,
          })),
          confirm: Boolean(confirm),
        };
        const res = await this.fecStore.saveMappings(payload);
        this.syncMappingDrafts(res?.mappings || this.fecStore.mappings);
        this.$emit('refresh-overview');
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_mappings_saved_success'),
          type: 'success',
          icon: 'mdi-check-decagram-outline',
          details: [
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-counter', label: this.$t('fec_mappings_count_label'), value: String(this.mappingDrafts.length), color: '#7B1FA2' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },

    async confirmAllMappings() {
      if (!this.accountantConfirmChecked) return;
      try {
        await this.fecStore.saveMappings({
          fiscal_year: Number(this.year),
          mappings: this.mappingDrafts.map((m) => ({
            mapping_key: m.mapping_key,
            account_code: m.account_code,
            notes: (m.notes || '').trim() || null,
          })),
          confirm: false,
        });
        const res = await this.fecStore.confirmMappings({
          fiscal_year: Number(this.year),
          confirm_all: true,
        });
        this.syncMappingDrafts(res?.mappings || this.fecStore.mappings);
        this.accountantConfirmChecked = false;
        this.$emit('refresh-overview');
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_mappings_confirmed_success', { year: this.year }),
          type: 'success',
          icon: 'mdi-check-decagram',
          details: [
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-shield-check-outline', label: this.$t('status'), value: this.$t('fec_mapping_confirmed'), color: 'success' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },

    openCreateAccountDialog() {
      this.accountForm = {
        id: null,
        code: '',
        label: '',
        class: 6,
        is_auxiliary: false,
        parent_code: '',
        is_active: true,
      };
      this.accountDialog = true;
    },
    openEditAccountDialog(acc) {
      this.accountForm = {
        id: acc.id,
        code: acc.code || '',
        label: acc.label || '',
        class: Number(acc.class || 6),
        is_auxiliary: Boolean(acc.is_auxiliary),
        parent_code: acc.parent_code || '',
        is_active: acc.is_active !== false,
      };
      this.accountDialog = true;
    },
    async saveAccount() {
      try {
        let res;
        if (this.accountForm.id) {
          res = await this.fecStore.updateAccount(this.accountForm.id, {
            label: this.accountForm.label.trim(),
            class: Number(this.accountForm.class),
            is_active: Boolean(this.accountForm.is_active),
            parent_code: (this.accountForm.parent_code || '').trim() || null,
          });
        } else {
          res = await this.fecStore.createAccount({
            code: this.accountForm.code.trim(),
            label: this.accountForm.label.trim(),
            class: Number(this.accountForm.class),
            is_auxiliary: Boolean(this.accountForm.is_auxiliary),
            parent_code: (this.accountForm.parent_code || '').trim() || null,
            is_active: Boolean(this.accountForm.is_active),
          });
        }
        this.accountDialog = false;
        this.$emit('notify', {
          title: res?.snackbar?.title || (this.accountForm.id ? this.$t('fec_account_updated_success') : this.$t('fec_account_created_success')),
          type: 'success',
          icon: 'mdi-file-tree-outline',
          details: [
            { icon: 'mdi-pound', label: this.$t('code'), value: this.accountForm.code.trim(), color: '#7B1FA2' },
            { icon: 'mdi-label-outline', label: this.$t('fec_account_label'), value: this.accountForm.label.trim(), color: '#7B1FA2' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },

    async saveSettings() {
      try {
        const res = await this.fecStore.saveSettings({
          separator: this.settingsForm.separator,
          encoding: this.settingsForm.encoding,
          decimal_separator: this.settingsForm.decimal_separator,
          date_format: this.settingsForm.date_format,
          filename_pattern: (this.settingsForm.filename_pattern || 'FEC-{ice}-{year}.csv').trim(),
          allow_partial_export: Boolean(this.settingsForm.allow_partial_export),
        });
        const sepDisplay = (this.settingsForm.separator === 'tab' || this.settingsForm.separator === '\t' || this.settingsForm.separator === '\\t')
          ? 'TAB (\\t)'
          : this.settingsForm.separator;
        this.$emit('refresh-overview');
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_settings_saved_success'),
          type: 'success',
          icon: 'mdi-tune-variant',
          details: [
            { icon: 'mdi-code-brackets', label: this.$t('fec_setting_separator'), value: sepDisplay, color: '#7B1FA2' },
            { icon: 'mdi-format-letter-case', label: this.$t('fec_setting_encoding'), value: this.settingsForm.encoding, color: '#7B1FA2' },
            { icon: 'mdi-file-delimited-outline', label: this.$t('fec_setting_filename_pattern'), value: this.settingsForm.filename_pattern, color: '#7B1FA2' },
          ],
        });
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },
  },
};
</script>

<style scoped>
.fec-panel-card {
  border: 1.5px solid rgba(var(--v-border-color), 0.14);
  background: rgb(var(--v-theme-surface));
}

.fec-confirm-box,
.fec-partial-toggle-box {
  border: 1.5px solid rgba(123, 31, 162, 0.24);
  background: rgba(123, 31, 162, 0.04);
}

.fec-table-wrap {
  overflow: auto;
}

.fec-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.fec-table thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: rgb(var(--v-theme-surface));
  padding: 10px 12px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  white-space: nowrap;
}

.fec-table tbody td {
  padding: 10px 12px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
  vertical-align: middle;
}

.fec-acct-code {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 12px;
  font-weight: 700;
  padding: 2px 6px;
  border-radius: 6px;
  background: rgba(123, 31, 162, 0.1);
  color: #7B1FA2;
}

:deep(.v-theme--dark) .fec-acct-code,
.v-theme--dark .fec-acct-code {
  color: #CE93D8;
}
</style>
