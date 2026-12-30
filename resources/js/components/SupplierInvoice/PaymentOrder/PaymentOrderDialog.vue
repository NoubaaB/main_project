<template>
  <div>
    <v-dialog
      v-model="dialogOpen"
      :max-width="isBatchMode ? 1040 : 1100"
      scrollable
      persistent
    >
      <v-card class="po-dialog-card rounded-xl" elevation="8">
        <!-- Hero Header (#E65100 Supplier Module Theme) -->
        <div class="po-hero">
          <div class="po-hero-inner">
            <div class="d-flex align-center ga-3">
              <div class="po-hero-icon">
                <v-icon size="26" color="white">mdi-bank-transfer-out</v-icon>
              </div>
              <div>
                <div class="po-hero-title">
                  {{
                    isBatchMode
                      ? $t('batch_create_payment_orders')
                      : (isEditMode ? $t('edit_payment_order') : $t('create_payment_order'))
                  }}
                </div>
                <div class="text-white text-caption" style="opacity: 0.85;">
                  {{
                    isBatchMode
                      ? $t('batch_payment_order_subtitle', { count: batchGroups.length })
                      : $t('payment_order_subtitle')
                  }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center ga-2 flex-wrap">
              <v-chip
                v-if="!isBatchMode && form.order_number"
                size="small"
                color="white"
                variant="outlined"
                class="font-weight-bold fnm-currency-num"
                style="border-color: rgba(255,255,255,0.45);"
              >
                <v-icon start size="14">mdi-pound</v-icon>
                {{ form.order_number }}
              </v-chip>
              <v-chip
                v-if="isBatchMode"
                size="small"
                color="white"
                variant="outlined"
                class="font-weight-bold"
                style="border-color: rgba(255,255,255,0.45);"
              >
                <v-icon start size="14">mdi-layers-outline</v-icon>
                {{ activeBatchGroups.length }} {{ $t('payment_orders') }} &bull; {{ main.formatDisplayNumber(batchGrandTotal) }} {{ batchDefaults.currency }}
              </v-chip>
              <v-btn icon variant="text" color="white" size="small" @click="closeDialog">
                <v-icon>mdi-close</v-icon>
              </v-btn>
            </div>
          </div>
        </div>

        <v-card-text class="pa-4 po-dialog-body">
          <!-- Loading State -->
          <div v-if="initializing">
            <!-- Order / Batch Settings Section Card Skeleton -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3 mb-4">
              <div class="d-flex align-center ga-2 mb-3">
                <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px; flex-shrink: 0;"></div>
                <div class="skel-bone" style="width: 148px; height: 12px;"></div>
              </div>
              <v-row dense>
                <v-col v-for="i in 4" :key="'po-dlg-inp-skel-' + i" cols="12" sm="6" md="3">
                  <div class="skel-bone" style="width: 100%; height: 40px; border-radius: 20px;"></div>
                </v-col>
              </v-row>
            </v-card>

            <!-- Linked Invoices Table Card Skeleton -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2">
                  <div class="skel-bone" style="width: 16px; height: 16px; border-radius: 4px; flex-shrink: 0;"></div>
                  <div class="skel-bone" style="width: 175px; height: 12px;"></div>
                </div>
                <div class="skel-bone" style="width: 240px; height: 38px; border-radius: 20px;"></div>
              </div>

              <v-table density="compact" class="po-mini-table rounded-lg border">
                <thead>
                  <tr>
                    <th class="text-left">{{ $t('invoice_n°') }}</th>
                    <th class="text-center">{{ $t('date') }}</th>
                    <th class="text-center">{{ $t('due_date') }}</th>
                    <th class="text-right">{{ $t('total_ttc') }}</th>
                    <th class="text-right" style="width: 170px;">{{ $t('allocated_amount') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="r in 5" :key="'po-dlg-tbl-skel-' + r" class="app-skeleton-table-row">
                    <td class="text-left">
                      <div class="skel-bone" style="width: 112px; height: 13px;"></div>
                    </td>
                    <td class="text-center">
                      <div class="skel-bone mx-auto" style="width: 76px; height: 12px;"></div>
                    </td>
                    <td class="text-center">
                      <div class="skel-bone mx-auto" style="width: 76px; height: 12px;"></div>
                    </td>
                    <td class="text-right">
                      <div class="skel-bone ml-auto" style="width: 88px; height: 13px;"></div>
                    </td>
                    <td class="text-right">
                      <div class="skel-bone ml-auto" style="width: 136px; height: 32px; border-radius: 16px;"></div>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </v-card>
          </div>

          <!-- ═══════════════════════════════════════════════════════════ -->
          <!-- MULTI-SUPPLIER BATCH MODE                                   -->
          <!-- ═══════════════════════════════════════════════════════════ -->
          <template v-else-if="isBatchMode">
            <v-alert
              type="info"
              variant="tonal"
              color="#E65100"
              rounded="xl"
              density="compact"
              class="mb-4"
              icon="mdi-information-outline"
            >
              <div class="text-body-2 font-weight-medium">
                {{ $t('multi_supplier_batch_notice', { suppliers: batchGroups.length, invoices: initialInvoices.length }) }}
              </div>
            </v-alert>

            <!-- Batch Global Settings -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3 mb-4">
              <div class="po-section-label mb-3">
                <v-icon size="16" color="#E65100" class="mr-1">mdi-tune-variant</v-icon>
                {{ $t('batch_order_settings') }}
              </div>
              <v-row dense>
                <v-col cols="12" sm="6" md="3">
                  <v-menu
                    v-model="batchDateMenu"
                    :close-on-content-click="false"
                    location="bottom start"
                    offset="4"
                    :z-index="3000"
                  >
                    <template #activator="{ props: menuProps }">
                      <v-text-field
                        v-bind="menuProps"
                        :model-value="formattedBatchDate"
                        :label="$t('issue_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#E65100"
                        hide-details="auto"
                        readonly
                        prepend-inner-icon="mdi-calendar"
                        class="po-date-field"
                      />
                    </template>
                    <v-card class="po-datepicker-menu-card rounded-xl border" elevation="12">
                      <DatePicker
                        v-model="batchDateModel"
                        :is-dark="main.is_dark"
                        :locale="main.lang?.short || 'en'"
                        mode="date"
                        color="orange"
                        is-required
                        expanded
                        borderless
                        @dayclick="onCalendarDayClick('batchDateMenu', $event)"
                      />
                    </v-card>
                  </v-menu>
                </v-col>
                <v-col cols="12" sm="6" md="3">
                  <v-menu
                    v-model="batchExecDateMenu"
                    :close-on-content-click="false"
                    location="bottom start"
                    offset="4"
                    :z-index="3000"
                  >
                    <template #activator="{ props: menuProps }">
                      <v-text-field
                        v-bind="menuProps"
                        :model-value="formattedBatchExecDate"
                        :label="$t('execution_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        readonly
                        prepend-inner-icon="mdi-calendar-clock"
                        class="po-date-field"
                        @click:clear="e => clearDateField('batchDefaults', 'execution_date', 'batchExecDateMenu', e)"
                      />
                    </template>
                    <v-card class="po-datepicker-menu-card rounded-xl border" elevation="12">
                      <DatePicker
                        v-model="batchExecDateModel"
                        :is-dark="main.is_dark"
                        :locale="main.lang?.short || 'en'"
                        mode="date"
                        color="orange"
                        is-required
                        expanded
                        borderless
                        @dayclick="onCalendarDayClick('batchExecDateMenu', $event)"
                      />
                    </v-card>
                  </v-menu>
                </v-col>
                <v-col cols="12" sm="4" md="2">
                  <v-select
                    v-model="batchDefaults.payment_method"
                    :items="paymentMethodOptions"
                    :label="$t('payment_method')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                  />
                </v-col>
                <v-col cols="12" sm="4" md="2">
                  <v-select
                    v-model="batchDefaults.currency"
                    :items="currencyOptions"
                    :label="$t('currency')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                    @update:model-value="refreshBatchWords"
                  />
                </v-col>
                <v-col cols="12" sm="4" md="2">
                  <v-select
                    v-model="batchDefaults.charge_bearer"
                    :items="chargeBearerOptions"
                    :label="$t('charge_bearer')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                  />
                </v-col>
              </v-row>
            </v-card>

            <!-- Preview Cards Per Supplier -->
            <div class="d-flex flex-column ga-3">
              <v-card
                v-for="(grp, gIdx) in batchGroups"
                :key="grp.supplier_id || gIdx"
                variant="outlined"
                class="po-batch-group-card rounded-xl pa-3"
                :class="{ 'po-batch-group--excluded': !grp.included }"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center ga-2 flex-wrap">
                    <v-checkbox-btn
                      v-model="grp.included"
                      color="#E65100"
                      density="compact"
                      hide-details
                    />
                    <v-avatar size="32" color="rgba(230, 81, 0, 0.12)">
                      <v-icon size="18" color="#E65100">mdi-truck-delivery-outline</v-icon>
                    </v-avatar>
                    <div>
                      <div class="text-subtitle-2 font-weight-bold">{{ grp.beneficiary_name }}</div>
                      <div class="text-caption text-medium-emphasis">
                        <span v-if="grp.beneficiary_ice">ICE: {{ grp.beneficiary_ice }} &bull; </span>
                        <span v-if="grp.beneficiary_bank_name">{{ grp.beneficiary_bank_name }}</span>
                        <span v-if="grp.beneficiary_bank_agency"> ({{ grp.beneficiary_bank_agency }})</span>
                      </div>
                    </div>
                  </div>

                  <div class="d-flex align-center ga-2 flex-wrap">
                    <v-chip
                      v-if="grp.beneficiary_rib"
                      size="x-small"
                      color="success"
                      variant="tonal"
                      class="font-weight-bold fnm-currency-num"
                    >
                      <v-icon start size="12">mdi-bank-check</v-icon>
                      {{ $t('rib') }}: {{ formatRibDisplay(grp.beneficiary_rib) }}
                    </v-chip>
                    <v-chip
                      v-else
                      size="x-small"
                      color="warning"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">mdi-alert-outline</v-icon>
                      {{ $t('supplier_rib_missing') }}
                    </v-chip>
                    <v-chip size="small" color="#E65100" variant="flat" class="text-white font-weight-bold fnm-currency-num">
                      {{ main.formatDisplayNumber(grp.total_amount) }} {{ batchDefaults.currency }}
                    </v-chip>
                  </div>
                </div>

                <v-row dense class="mb-2">
                  <v-col cols="12" md="5">
                    <v-text-field
                      v-model="grp.beneficiary_rib"
                      :label="$t('rib')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      color="#E65100"
                      hide-details="auto"
                      prepend-inner-icon="mdi-credit-card-outline"
                    />
                  </v-col>
                  <v-col cols="12" md="7">
                    <v-text-field
                      v-model="grp.motif"
                      :label="$t('motif')"
                      variant="outlined"
                      density="compact"
                      rounded
                      clearable
                      color="#E65100"
                      hide-details="auto"
                      prepend-inner-icon="mdi-text-box-outline"
                    />
                  </v-col>
                </v-row>

                <v-table density="compact" class="po-mini-table rounded-lg border">
                  <thead>
                    <tr>
                      <th class="text-left">{{ $t('invoice_n°') }}</th>
                      <th class="text-center">{{ $t('date') }}</th>
                      <th class="text-center">{{ $t('due_date') }}</th>
                      <th class="text-right">{{ $t('total_ttc') }}</th>
                      <th class="text-right" style="width: 170px;">{{ $t('allocated_amount') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="inv in grp.invoices" :key="inv.supplier_invoice_id">
                      <td class="font-weight-bold fnm-currency-num">{{ inv.invoice_reference }}</td>
                      <td class="text-center">{{ main.formateDate(inv.invoice_date) }}</td>
                      <td class="text-center">{{ inv.invoice_due_date ? main.formateDate(inv.invoice_due_date) : '-' }}</td>
                      <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(inv.invoice_total_ttc) }}</td>
                      <td class="text-right pa-1">
                        <v-text-field
                          v-model.number="inv.allocated_amount"
                          type="number"
                          min="0"
                          step="0.01"
                          variant="outlined"
                          density="compact"
                          rounded
                          color="#E65100"
                          hide-details
                          class="po-num-input"
                          @update:model-value="recalcBatchGroup(grp)"
                        />
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </v-card>
            </div>
          </template>

          <!-- ═══════════════════════════════════════════════════════════ -->
          <!-- SINGLE PAYMENT ORDER MODE (CREATE / EDIT)                   -->
          <!-- ═══════════════════════════════════════════════════════════ -->
          <template v-else>
            <!-- 1. Order Reference, Dates & Execution Parameters -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3 mb-3">
              <div class="po-section-label mb-3">
                <v-icon size="16" color="#E65100" class="mr-1">mdi-file-document-edit-outline</v-icon>
                {{ $t('order_details') }}
              </div>
              <v-row dense>
                <v-col cols="12" sm="6" md="3">
                  <v-text-field
                    v-model="form.order_number"
                    :label="$t('order_number')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-pound"
                    :rules="[v => !!v || $t('field_required')]"
                  />
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-menu
                    v-model="issueDateMenu"
                    :close-on-content-click="false"
                    location="bottom start"
                    offset="4"
                    :z-index="3000"
                  >
                    <template #activator="{ props: menuProps }">
                      <v-text-field
                        v-bind="menuProps"
                        :model-value="formattedIssueDate"
                        :label="$t('issue_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#E65100"
                        hide-details="auto"
                        readonly
                        prepend-inner-icon="mdi-calendar"
                        class="po-date-field"
                      />
                    </template>
                    <v-card class="po-datepicker-menu-card rounded-xl border" elevation="12">
                      <DatePicker
                        v-model="issueDateModel"
                        :is-dark="main.is_dark"
                        :locale="main.lang?.short || 'en'"
                        mode="date"
                        color="orange"
                        is-required
                        expanded
                        borderless
                        @dayclick="onCalendarDayClick('issueDateMenu', $event)"
                      />
                    </v-card>
                  </v-menu>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-menu
                    v-model="executionDateMenu"
                    :close-on-content-click="false"
                    location="bottom start"
                    offset="4"
                    :z-index="3000"
                  >
                    <template #activator="{ props: menuProps }">
                      <v-text-field
                        v-bind="menuProps"
                        :model-value="formattedExecutionDate"
                        :label="$t('execution_date')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        readonly
                        prepend-inner-icon="mdi-calendar-clock"
                        class="po-date-field"
                        @click:clear="e => clearDateField('form', 'execution_date', 'executionDateMenu', e)"
                      />
                    </template>
                    <v-card class="po-datepicker-menu-card rounded-xl border" elevation="12">
                      <DatePicker
                        v-model="executionDateModel"
                        :is-dark="main.is_dark"
                        :locale="main.lang?.short || 'en'"
                        mode="date"
                        color="orange"
                        is-required
                        expanded
                        borderless
                        @dayclick="onCalendarDayClick('executionDateMenu', $event)"
                      />
                    </v-card>
                  </v-menu>
                </v-col>

                <v-col cols="12" sm="6" md="3">
                  <v-text-field
                    v-model="form.city"
                    :label="$t('city')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-map-marker-outline"
                  />
                </v-col>

                <v-col cols="12" sm="4" md="4">
                  <v-select
                    v-model="form.payment_method"
                    :items="paymentMethodOptions"
                    :label="$t('payment_method')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-credit-card-check-outline"
                  />
                </v-col>

                <v-col cols="12" sm="4" md="4">
                  <v-select
                    v-model="form.currency"
                    :items="currencyOptions"
                    :label="$t('currency')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-currency-usd"
                    @update:model-value="recalcWordsFromAmount"
                  />
                </v-col>

                <v-col cols="12" sm="4" md="4">
                  <v-select
                    v-model="form.charge_bearer"
                    :items="chargeBearerOptions"
                    :label="$t('charge_bearer')"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-scale-balance"
                  />
                </v-col>
              </v-row>
            </v-card>

            <!-- 2. Payer (Donneur d'Ordre) & Beneficiary (Bénéficiaire) Side-by-Side -->
            <v-row dense class="mb-3">
              <!-- Payer (Donneur d'Ordre) -->
              <v-col cols="12" md="6">
                <v-card variant="outlined" class="po-section-card rounded-xl pa-3 h-100">
                  <div class="d-flex align-center justify-space-between mb-3">
                    <div class="po-section-label">
                      <v-icon size="16" color="#E65100" class="mr-1">mdi-domain</v-icon>
                      {{ $t('payer_donneur_ordre') }}
                    </div>
                    <v-chip size="x-small" color="#E65100" variant="tonal" class="font-weight-bold">
                      {{ $t('debit_account') }}
                    </v-chip>
                  </div>
                  <v-row dense>
                    <v-col cols="12">
                      <v-text-field
                        v-model="form.payer_company_name"
                        :label="$t('company_name')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-office-building"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.payer_bank_name"
                        :items="bankNameOptions"
                        :label="$t('bank_name')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-bank"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="form.payer_bank_agency"
                        :label="$t('bank_agency')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-storefront-outline"
                      />
                    </v-col>
                    <v-col cols="12">
                      <v-text-field
                        v-model="form.payer_rib"
                        :label="$t('payer_rib_account')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-credit-card-outline"
                        :hint="ribHint(form.payer_rib)"
                        persistent-hint
                      />
                    </v-col>
                    <v-col cols="12" sm="7">
                      <v-text-field
                        v-model="form.payer_iban"
                        :label="$t('iban')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                      />
                    </v-col>
                    <v-col cols="12" sm="5">
                      <v-text-field
                        v-model="form.payer_swift"
                        :label="$t('swift_code')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                      />
                    </v-col>
                  </v-row>
                </v-card>
              </v-col>

              <!-- Beneficiary (Fournisseur) -->
              <v-col cols="12" md="6">
                <v-card variant="outlined" class="po-section-card rounded-xl pa-3 h-100">
                  <div class="d-flex align-center justify-space-between flex-wrap ga-1 mb-3">
                    <div class="po-section-label">
                      <v-icon size="16" color="#E65100" class="mr-1">mdi-truck-delivery-outline</v-icon>
                      {{ $t('beneficiary_supplier') }}
                    </div>
                    <div class="d-flex align-center ga-1">
                      <v-chip
                        v-if="isBeneficiaryRibMissing"
                        size="x-small"
                        color="warning"
                        variant="tonal"
                        class="font-weight-bold"
                        style="cursor: pointer;"
                        @click="$router.push({ name: 'supplier_management' })"
                        :title="$t('go_to_supplier_management')"
                      >
                        <v-icon start size="12">mdi-alert-outline</v-icon>
                        {{ $t('supplier_rib_missing') }}
                      </v-chip>
                      <v-chip v-else size="x-small" color="success" variant="tonal" class="font-weight-bold">
                        <v-icon start size="12">mdi-bank-check</v-icon>
                        {{ $t('credit_account') }}
                      </v-chip>
                    </div>
                  </div>

                  <!-- Blank RIB Alert Banner -->
                  <v-alert
                    v-if="isBeneficiaryRibMissing && form.supplier_id"
                    type="warning"
                    variant="tonal"
                    density="compact"
                    rounded="lg"
                    class="mb-2 text-caption"
                  >
                    <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                      <span>{{ $t('supplier_rib_missing_warning') }}</span>
                      <v-btn
                        size="x-small"
                        color="#E65100"
                        variant="tonal"
                        rounded
                        prepend-icon="mdi-open-in-new"
                        @click="$router.push({ name: 'supplier_management' })"
                      >
                        {{ $t('supplier_management') }}
                      </v-btn>
                    </div>
                  </v-alert>

                  <v-row dense>
                    <v-col cols="12" v-if="canChangeSupplier">
                      <v-autocomplete
                        v-model="form.supplier_id"
                        :items="supplierOptions"
                        item-title="name"
                        item-value="id"
                        :label="$t('select_supplier')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-account-search-outline"
                        @update:model-value="onSupplierSelected"
                      />
                    </v-col>
                    <v-col cols="12" sm="8">
                      <v-text-field
                        v-model="form.beneficiary_name"
                        :label="$t('beneficiary_name')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-account-tie"
                        :rules="[v => !!v || $t('field_required')]"
                      />
                    </v-col>
                    <v-col cols="12" sm="4">
                      <v-text-field
                        v-model="form.beneficiary_ice"
                        :label="$t('ice')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                      />
                    </v-col>
                    <v-col cols="12">
                      <v-text-field
                        v-model="form.beneficiary_address"
                        :label="$t('address')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-map-marker-outline"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-combobox
                        v-model="form.beneficiary_bank_name"
                        :items="bankNameOptions"
                        :label="$t('bank_name')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-bank"
                      />
                    </v-col>
                    <v-col cols="12" sm="6">
                      <v-text-field
                        v-model="form.beneficiary_bank_agency"
                        :label="$t('bank_agency')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-storefront-outline"
                      />
                    </v-col>
                    <v-col cols="12">
                      <v-text-field
                        v-model="form.beneficiary_rib"
                        :label="$t('beneficiary_rib_24')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                        prepend-inner-icon="mdi-credit-card-outline"
                        :hint="ribHint(form.beneficiary_rib)"
                        persistent-hint
                      />
                    </v-col>
                    <v-col cols="12" sm="7">
                      <v-text-field
                        v-model="form.beneficiary_iban"
                        :label="$t('iban')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                      />
                    </v-col>
                    <v-col cols="12" sm="5">
                      <v-text-field
                        v-model="form.beneficiary_swift"
                        :label="$t('swift_code')"
                        variant="outlined"
                        density="compact"
                        rounded
                        clearable
                        color="#E65100"
                        hide-details="auto"
                      />
                    </v-col>
                  </v-row>
                </v-card>
              </v-col>
            </v-row>

            <!-- 3. Linked Supplier Invoices Table -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3 mb-3">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="po-section-label">
                  <v-icon size="16" color="#E65100" class="mr-1">mdi-file-document-multiple-outline</v-icon>
                  {{ $t('linked_supplier_invoices') }} ({{ form.invoices.length }})
                </div>

                <div class="d-flex align-center ga-2 flex-wrap" style="min-width: 260px;">
                  <v-autocomplete
                    v-model="invoiceToAddId"
                    :items="availableSupplierInvoices"
                    item-title="label"
                    item-value="id"
                    :loading="loadingSupplierInvoices"
                    :label="$t('add_supplier_invoice')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details
                    prepend-inner-icon="mdi-plus-circle-outline"
                    style="min-width: 260px;"
                    @update:model-value="addInvoiceById"
                  >
                    <template #item="{ item, props: p }">
                      <v-list-item v-bind="p">
                        <template #subtitle>
                          <span class="text-caption">
                            {{ main.formateDate(item.raw.date) }} &bull;
                            {{ $t('remaining_amount') }}: {{ main.formatDisplayNumber(item.raw.remaining_amount) }} {{ form.currency }}
                          </span>
                        </template>
                      </v-list-item>
                    </template>
                  </v-autocomplete>
                  <v-btn
                    v-if="form.invoices.length"
                    size="small"
                    variant="tonal"
                    color="#E65100"
                    rounded
                    prepend-icon="mdi-check-all"
                    @click="fillRemainingForAllInvoices"
                  >
                    {{ $t('fill_remaining_amounts') }}
                  </v-btn>
                </div>
              </div>

              <v-table v-if="form.invoices.length" density="compact" class="po-mini-table rounded-lg border">
                <thead>
                  <tr>
                    <th class="text-left">{{ $t('invoice_n°') }}</th>
                    <th class="text-center">{{ $t('date') }}</th>
                    <th class="text-center">{{ $t('due_date') }}</th>
                    <th class="text-center">{{ $t('status') }}</th>
                    <th class="text-right">{{ $t('total_ttc') }}</th>
                    <th class="text-right">{{ $t('remaining_amount') }}</th>
                    <th class="text-right" style="width: 185px;">{{ $t('allocated_amount') }}</th>
                    <th class="text-center" style="width: 50px;"></th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(inv, idx) in form.invoices" :key="inv.supplier_invoice_id || idx">
                    <td class="font-weight-bold fnm-currency-num">{{ inv.invoice_reference || ('#' + inv.supplier_invoice_id) }}</td>
                    <td class="text-center">{{ inv.invoice_date ? main.formateDate(inv.invoice_date) : '-' }}</td>
                    <td class="text-center">{{ inv.invoice_due_date ? main.formateDate(inv.invoice_due_date) : '-' }}</td>
                    <td class="text-center">
                      <v-chip
                        size="x-small"
                        :color="settlementStatusColor(inv.settlement_status)"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ settlementStatusLabel(inv.settlement_status, inv.days_overdue) }}
                      </v-chip>
                    </td>
                    <td class="text-right fnm-currency-num">{{ main.formatDisplayNumber(inv.invoice_total_ttc) }}</td>
                    <td class="text-right fnm-currency-num text-medium-emphasis">{{ main.formatDisplayNumber(inv.remaining_amount ?? inv.invoice_total_ttc) }}</td>
                    <td class="text-right pa-1">
                      <v-text-field
                        v-model.number="inv.allocated_amount"
                        type="number"
                        min="0"
                        step="0.01"
                        variant="outlined"
                        density="compact"
                        rounded
                        color="#E65100"
                        hide-details
                        class="po-num-input"
                        @update:model-value="onInvoiceAllocationChanged"
                      />
                    </td>
                    <td class="text-center">
                      <v-btn
                        icon
                        size="x-small"
                        variant="text"
                        color="error"
                        @click="removeLinkedInvoice(idx)"
                        :title="$t('remove')"
                      >
                        <v-icon size="16">mdi-close-circle-outline</v-icon>
                      </v-btn>
                    </td>
                  </tr>
                </tbody>
              </v-table>
              <div v-else class="text-center pa-4 text-caption text-warning border rounded-lg">
                <v-icon size="16" color="warning" class="mr-1">mdi-alert-outline</v-icon>
                {{ $t('at_least_one_invoice_required') }}
              </div>
            </v-card>

            <!-- 4. Amount, Amount in Words, Motif & Notes -->
            <v-card variant="outlined" class="po-section-card rounded-xl pa-3">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="po-section-label">
                  <v-icon size="16" color="#E65100" class="mr-1">mdi-cash-multiple</v-icon>
                  {{ $t('amount_and_motif') }}
                </div>
                <div class="d-flex align-center ga-1">
                  <span class="text-caption text-medium-emphasis mr-1">{{ $t('amount_in_words_lang') }}:</span>
                  <v-btn-toggle
                    v-model="wordsLang"
                    mandatory
                    density="compact"
                    color="#E65100"
                    variant="outlined"
                    rounded="lg"
                    @update:model-value="recalcWordsFromAmount"
                  >
                    <v-btn value="fr" size="x-small">FR</v-btn>
                    <v-btn value="en" size="x-small">EN</v-btn>
                    <v-btn value="es" size="x-small">ES</v-btn>
                  </v-btn-toggle>
                </div>
              </div>

              <v-row dense>
                <v-col cols="12" md="4">
                  <v-text-field
                    v-model.number="form.total_amount"
                    :label="$t('total_amount')"
                    type="number"
                    min="0"
                    step="0.01"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#E65100"
                    hide-details="auto"
                    :readonly="form.invoices.length > 0"
                    :prefix="currencySymbol(form.currency)"
                    prepend-inner-icon="mdi-cash"
                    :rules="[v => Number(v) > 0 || $t('field_required')]"
                    @update:model-value="recalcWordsFromAmount"
                  />
                </v-col>

                <v-col cols="12" md="8">
                  <v-text-field
                    v-model="form.amount_in_words"
                    :label="$t('amount_in_words')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-format-letter-case"
                  />
                </v-col>

                <v-col cols="12" md="8">
                  <v-text-field
                    v-model="form.motif"
                    :label="$t('motif')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-text-box-outline"
                    @update:model-value="motifManuallyEdited = true"
                  />
                </v-col>

                <v-col cols="12" md="4">
                  <v-text-field
                    v-model="form.approved_by"
                    :label="$t('approved_by')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    prepend-inner-icon="mdi-account-check-outline"
                  />
                </v-col>

                <v-col cols="12">
                  <v-textarea
                    v-model="form.notes"
                    :label="$t('notes')"
                    variant="outlined"
                    density="compact"
                    rounded
                    clearable
                    color="#E65100"
                    hide-details="auto"
                    rows="2"
                    auto-grow
                    prepend-inner-icon="mdi-note-text-outline"
                  />
                </v-col>
              </v-row>
            </v-card>
          </template>
        </v-card-text>

        <v-divider />

        <v-card-actions class="pa-4 ga-2 flex-wrap">
          <div v-if="!isBatchMode" class="d-flex align-center ga-2 text-body-2">
            <span class="text-medium-emphasis">{{ $t('total_amount') }}:</span>
            <v-chip color="#E65100" variant="tonal" size="small" class="font-weight-bold fnm-currency-num">
              {{ main.formatDisplayNumber(form.total_amount || 0) }} {{ form.currency }}
            </v-chip>
          </div>
          <div v-else class="d-flex align-center ga-2 text-body-2">
            <span class="text-medium-emphasis">{{ $t('total') }}:</span>
            <v-chip color="#E65100" variant="tonal" size="small" class="font-weight-bold fnm-currency-num">
              {{ activeBatchGroups.length }} {{ $t('payment_orders') }} &bull; {{ main.formatDisplayNumber(batchGrandTotal) }} {{ batchDefaults.currency }}
            </v-chip>
          </div>

          <v-spacer />

          <v-btn
            color="red-lighten-1"
            variant="text"
            rounded
            prepend-icon="mdi-close"
            @click="closeDialog"
          >
            {{ $t('cancel') }}
          </v-btn>

          <v-btn
            color="#E65100"
            variant="tonal"
            rounded
            :loading="saving && !printAfterSave"
            :disabled="!canSubmit"
            prepend-icon="mdi-content-save"
            @click="submitOrder(false)"
          >
            {{ isEditMode ? $t('update') : $t('save') }}
          </v-btn>

          <v-btn
            color="#E65100"
            variant="flat"
            rounded
            class="text-white font-weight-bold"
            :loading="saving && printAfterSave"
            :disabled="!canSubmit"
            prepend-icon="mdi-printer"
            @click="submitOrder(true)"
          >
            {{ $t('save_and_print') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Summary Snackbar (Rule 5) -->
    <v-snackbar
      v-model="summarySnackbar.show"
      :timeout="8000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="360"
      max-width="440"
      @update:model-value="val => { if (!val && snackbarTimer) clearInterval(snackbarTimer); }"
    >
      <v-progress-linear :model-value="snackbarProgress" color="#E65100" height="3" class="mb-2" rounded />
      <div class="d-flex align-center mb-2">
        <v-icon :color="summarySnackbar.isError ? 'error' : 'success'" class="mr-2">
          {{ summarySnackbar.isError ? 'mdi-alert-circle' : 'mdi-check-circle' }}
        </v-icon>
        <span class="text-subtitle-1 font-weight-bold">{{ summarySnackbar.title }}</span>
      </div>
      <v-divider class="mb-2" />
      <div class="d-flex flex-column ga-1 text-body-2">
        <div v-if="summarySnackbar.orderNumber">
          <v-icon size="14" color="#E65100" class="mr-1">mdi-pound</v-icon>
          <span class="text-medium-emphasis">{{ $t('order_number') }}:</span>
          <strong class="fnm-currency-num">{{ summarySnackbar.orderNumber }}</strong>
        </div>
        <div v-if="summarySnackbar.beneficiary">
          <v-icon size="14" color="#E65100" class="mr-1">mdi-truck-delivery-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('beneficiary') }}:</span>
          <strong>{{ summarySnackbar.beneficiary }}</strong>
        </div>
        <div v-if="summarySnackbar.amount">
          <v-icon size="14" color="success" class="mr-1">mdi-cash</v-icon>
          <span class="text-medium-emphasis">{{ $t('total_amount') }}:</span>
          <strong class="text-success fnm-currency-num">{{ summarySnackbar.amount }}</strong>
        </div>
        <div v-if="summarySnackbar.invoicesCount > 0">
          <v-icon size="14" color="#E65100" class="mr-1">mdi-file-document-multiple-outline</v-icon>
          <span class="text-medium-emphasis">{{ $t('supplier_invoices') }}:</span>
          <strong>{{ summarySnackbar.invoicesCount }}</strong>
        </div>
        <div v-if="summarySnackbar.savedIds && summarySnackbar.savedIds.length" class="mt-2">
          <v-btn
            size="x-small"
            color="#E65100"
            variant="flat"
            rounded
            class="text-white font-weight-bold"
            prepend-icon="mdi-printer"
            @click="openSavedOrdersView(summarySnackbar.savedIds)"
          >
            {{ $t('view_and_print') }}
          </v-btn>
        </div>
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="summarySnackbar.show = false" />
      </template>
    </v-snackbar>
  </div>
</template>

<script>
import axios from 'axios';
import mitt from '@/plugins/mitt.js';
import writtenNumber from 'written-number';
import { DatePicker } from 'v-calendar';
import 'v-calendar/style.css';
import { useMain } from '@/stores/Main';
import { useSupplier } from '@/stores/Supplier';
import { useCompanySettings } from '@/stores/CompanySettings';
import { useBankName } from '@/stores/BankName';
import { useSupplierPaymentOrder } from '@/stores/SupplierPaymentOrder';
import numberToFrenchWords from '@/utils/numberToFrenchWords';

export default {
  name: 'PaymentOrderDialog',
  components: { DatePicker },
  props: {
    modelValue: { type: Boolean, default: false },
    initialInvoices: { type: Array, default: () => [] },
    editOrder: { type: Object, default: null },
    mode: { type: String, default: 'auto' },
  },
  emits: ['update:modelValue', 'saved'],
  data() {
    const todayIso = this.toIsoDate(new Date());
    return {
      initializing: false,
      saving: false,
      printAfterSave: false,
      motifManuallyEdited: false,
      wordsLang: 'fr',
      supplierInvoicesList: [],
      loadingSupplierInvoices: false,
      invoiceToAddId: null,
      issueDateMenu: false,
      executionDateMenu: false,
      batchDateMenu: false,
      batchExecDateMenu: false,
      form: this.createEmptyForm(),
      batchDefaults: {
        date: todayIso,
        execution_date: todayIso,
        payment_method: 'virement_bancaire',
        currency: 'MAD',
        charge_bearer: 'SHA',
        city: '',
      },
      batchGroups: [],
      summarySnackbar: {
        show: false,
        isError: false,
        title: '',
        orderNumber: '',
        beneficiary: '',
        amount: '',
        invoicesCount: 0,
        savedIds: [],
      },
      snackbarProgress: 100,
      snackbarTimer: null,
    };
  },
  computed: {
    main() { return useMain(); },
    supplierStore() { return useSupplier(); },
    companySettings() { return useCompanySettings(); },
    bankNameStore() { return useBankName(); },
    orderStore() { return useSupplierPaymentOrder(); },
    dialogOpen: {
      get() { return this.modelValue; },
      set(val) { this.$emit('update:modelValue', val); },
    },
    isEditMode() {
      return !!(this.editOrder && this.editOrder.id);
    },
    isBatchMode() {
      if (this.isEditMode) return false;
      if (this.mode === 'batch') return true;
      if (this.mode === 'single') return false;
      return this.batchGroups.length > 1;
    },
    bankNameOptions() {
      return (this.bankNameStore.list || []).map(b => b.name).filter(Boolean);
    },
    supplierOptions() {
      return this.supplierStore.list || [];
    },
    canChangeSupplier() {
      return !this.isEditMode && (!this.initialInvoices || this.initialInvoices.length === 0);
    },
    isBeneficiaryRibMissing() {
      return !String(this.form.beneficiary_rib || '').trim();
    },
    paymentMethodOptions() {
      return [
        { title: this.$t('method_virement_bancaire'), value: 'virement_bancaire' },
        { title: this.$t('method_virement_instantane'), value: 'virement_instantane' },
        { title: this.$t('method_cheque'), value: 'cheque' },
        { title: this.$t('method_effet_commerce'), value: 'effet_commerce' },
        { title: this.$t('method_mis_a_disposition'), value: 'mis_a_disposition' },
      ];
    },
    currencyOptions() {
      return [
        { title: 'MAD (DH)', value: 'MAD' },
        { title: 'EUR (€)', value: 'EUR' },
        { title: 'USD ($)', value: 'USD' },
      ];
    },
    chargeBearerOptions() {
      return [
        { title: `SHA — ${this.$t('charge_bearer_sha')}`, value: 'SHA' },
        { title: `OUR — ${this.$t('charge_bearer_our')}`, value: 'OUR' },
        { title: `BEN — ${this.$t('charge_bearer_ben')}`, value: 'BEN' },
      ];
    },
    availableSupplierInvoices() {
      const linkedSet = new Set(this.form.invoices.map(i => i.supplier_invoice_id));
      return (this.supplierInvoicesList || [])
        .filter(inv => !linkedSet.has(inv.id))
        .map(inv => {
          const ref = Array.isArray(inv.tracking_numbers)
            ? inv.tracking_numbers.join(', ')
            : (inv.tracking_numbers || `#${inv.id}`);
          const rem = Number(inv.remaining_amount ?? inv.effective_total_amount ?? inv.total_ttc ?? inv.total_price ?? 0);
          return {
            ...inv,
            id: inv.id,
            label: `${ref} (${this.main.formateDate(inv.date)} — ${this.main.formatDisplayNumber(rem)} ${this.form.currency})`,
          };
        });
    },
    activeBatchGroups() {
      return this.batchGroups.filter(g => g.included && Number(g.total_amount) > 0);
    },
    batchGrandTotal() {
      return this.activeBatchGroups.reduce((s, g) => s + Number(g.total_amount || 0), 0);
    },
    canSubmit() {
      if (this.isBatchMode) {
        return this.activeBatchGroups.length > 0;
      }
      return Boolean(
        this.form.order_number &&
        this.form.date &&
        this.form.beneficiary_name &&
        this.form.invoices.length > 0 &&
        Number(this.form.total_amount) > 0
      );
    },
    issueDateModel: {
      get() { return this.form.date ? new Date(`${this.form.date.slice(0, 10)}T00:00:00`) : null; },
      set(val) {
        const iso = this.toIsoDate(val);
        if (iso) this.form.date = iso;
      },
    },
    executionDateModel: {
      get() { return this.form.execution_date ? new Date(`${this.form.execution_date.slice(0, 10)}T00:00:00`) : null; },
      set(val) { this.form.execution_date = this.toIsoDate(val); },
    },
    batchDateModel: {
      get() { return this.batchDefaults.date ? new Date(`${this.batchDefaults.date.slice(0, 10)}T00:00:00`) : null; },
      set(val) {
        const iso = this.toIsoDate(val);
        if (iso) this.batchDefaults.date = iso;
      },
    },
    batchExecDateModel: {
      get() { return this.batchDefaults.execution_date ? new Date(`${this.batchDefaults.execution_date.slice(0, 10)}T00:00:00`) : null; },
      set(val) { this.batchDefaults.execution_date = this.toIsoDate(val); },
    },
    formattedIssueDate() {
      return this.formatDateDisplay(this.form.date);
    },
    formattedExecutionDate() {
      return this.formatDateDisplay(this.form.execution_date);
    },
    formattedBatchDate() {
      return this.formatDateDisplay(this.batchDefaults.date);
    },
    formattedBatchExecDate() {
      return this.formatDateDisplay(this.batchDefaults.execution_date);
    },
  },
  watch: {
    modelValue(open) {
      if (open) {
        this.initDialog();
      } else {
        this.closeDateMenus();
      }
    },
  },
  beforeUnmount() {
    if (this.snackbarTimer) clearInterval(this.snackbarTimer);
  },
  methods: {
    createEmptyForm() {
      const today = this.toIsoDate(new Date());
      return {
        order_number: '',
        date: today,
        execution_date: today,
        supplier_id: null,
        payment_method: 'virement_bancaire',
        currency: 'MAD',
        total_amount: 0,
        amount_in_words: '',
        charge_bearer: 'SHA',
        city: '',
        payer_company_name: '',
        payer_bank_name: '',
        payer_bank_agency: '',
        payer_rib: '',
        payer_iban: '',
        payer_swift: '',
        beneficiary_name: '',
        beneficiary_ice: '',
        beneficiary_address: '',
        beneficiary_bank_name: '',
        beneficiary_bank_agency: '',
        beneficiary_rib: '',
        beneficiary_iban: '',
        beneficiary_swift: '',
        motif: '',
        notes: '',
        status: 'issued',
        approved_by: '',
        invoices: [],
      };
    },
    toIsoDate(val) {
      if (!val) return '';
      if (typeof val === 'string') return val.slice(0, 10);
      if (val instanceof Date && !isNaN(val)) {
        const y = val.getFullYear();
        const m = String(val.getMonth() + 1).padStart(2, '0');
        const d = String(val.getDate()).padStart(2, '0');
        return `${y}-${m}-${d}`;
      }
      return '';
    },
    formatDateDisplay(iso) {
      if (!iso) return '';
      return this.main?.formateDate ? this.main.formateDate(iso) : String(iso).slice(0, 10);
    },
    closeDateMenus() {
      this.issueDateMenu = false;
      this.executionDateMenu = false;
      this.batchDateMenu = false;
      this.batchExecDateMenu = false;
    },
    onCalendarDayClick(menuKey, day) {
      if (day && day.isDisabled) return;
      this[menuKey] = false;
    },
    clearDateField(targetKey, fieldKey, menuKey, event) {
      if (event && typeof event.stopPropagation === 'function') {
        event.stopPropagation();
      }
      if (this[targetKey]) {
        this[targetKey][fieldKey] = '';
      }
      this[menuKey] = false;
      this.$nextTick(() => {
        this[menuKey] = false;
      });
    },
    currencySymbol(cur) {
      if (cur === 'EUR') return '€';
      if (cur === 'USD') return '$';
      return 'DH';
    },
    formatRibDisplay(rib) {
      const clean = String(rib || '').replace(/\s+/g, '');
      return clean.replace(/(.{3})(.{3})(.{16})(.{2})/, '$1 $2 $3 $4').trim();
    },
    ribHint(rib) {
      const clean = String(rib || '').replace(/\s+/g, '');
      if (!clean) return this.$t('rib_24_digits_hint');
      return `${clean.length}/24 ${clean.length === 24 ? '✓' : ''}`;
    },
    computeAmountWords(amount, currency = 'MAD', lang = this.wordsLang) {
      const num = Number(amount || 0);
      if (!Number.isFinite(num) || num <= 0) return '';
      if (lang === 'fr') {
        return numberToFrenchWords(num, currency);
      }
      const totalSubunit = Math.round(Math.abs(num) * 100);
      const intPart = Math.floor(totalSubunit / 100);
      const decPart = totalSubunit % 100;
      const unitMap = {
        MAD: lang === 'es' ? 'Dírham(s)' : 'Dirham(s)',
        EUR: 'Euro(s)',
        USD: lang === 'es' ? 'Dólar(es)' : 'Dollar(s)',
      };
      const subMap = {
        MAD: lang === 'es' ? 'Céntimo(s)' : 'Centime(s)',
        EUR: lang === 'es' ? 'Céntimo(s)' : 'Centime(s)',
        USD: lang === 'es' ? 'Centavo(s)' : 'Cent(s)',
      };
      const cap = s => (s ? s.charAt(0).toUpperCase() + s.slice(1) : '');
      const intWords = cap(writtenNumber(intPart, { lang }));
      let text = `${intWords} ${unitMap[currency] || unitMap.MAD}`;
      if (decPart > 0) {
        const decWords = cap(writtenNumber(decPart, { lang }));
        const conj = lang === 'es' ? 'y' : 'and';
        text += ` ${conj} ${decWords} ${subMap[currency] || subMap.MAD}`;
      }
      return text;
    },
    recalcWordsFromAmount() {
      this.form.amount_in_words = this.computeAmountWords(this.form.total_amount, this.form.currency, this.wordsLang);
    },
    resolveInvoiceSupplierId(inv) {
      if (!inv) return null;
      if (inv.supplier_id) return Number(inv.supplier_id);
      if (inv.supplier?.id) return Number(inv.supplier.id);
      const cSup = (inv.charges || []).find(c => c.supplier_id || c.supplier?.id);
      if (cSup) return Number(cSup.supplier_id || cSup.supplier?.id);
      const pSup = (inv.productions || []).find(p => p.supplier_id || p.supplier?.id);
      if (pSup) return Number(pSup.supplier_id || pSup.supplier?.id);
      return null;
    },
    resolveSupplierObject(supplierId, fallbackSupplier = null) {
      const fromStore = (this.supplierStore.list || []).find(s => Number(s.id) === Number(supplierId));
      return { ...(fallbackSupplier || {}), ...(fromStore || {}) };
    },
    buildInvoiceRow(inv) {
      const ref = Array.isArray(inv.tracking_numbers)
        ? inv.tracking_numbers.join(', ')
        : (inv.tracking_numbers || inv.invoice_reference || `#${inv.id}`);
      const ttc = Number(inv.effective_total_amount ?? inv.total_ttc ?? inv.total_price ?? 0);
      const rem = inv.remaining_amount !== undefined && inv.remaining_amount !== null
        ? Number(inv.remaining_amount)
        : ttc;
      const alloc = rem > 0 ? rem : ttc;
      return {
        supplier_invoice_id: inv.id,
        invoice_reference: ref,
        invoice_date: (inv.date || '').slice(0, 10),
        invoice_due_date: (inv.effective_due_date || inv.due_date || '').slice(0, 10),
        invoice_total_ttc: Number(ttc.toFixed(2)),
        remaining_amount: Number(rem.toFixed(2)),
        settlement_status: inv.settlement_status || null,
        days_overdue: inv.days_overdue || 0,
        allocated_amount: Number(alloc.toFixed(2)),
      };
    },
    composeMotif(invoices) {
      if (!invoices || !invoices.length) return '';
      const refs = invoices.map(i => i.invoice_reference).filter(Boolean).join(', ');
      return this.$t('default_payment_order_motif', { refs });
    },
    async initDialog() {
      this.initializing = true;
      this.motifManuallyEdited = false;
      this.wordsLang = ['fr', 'en', 'es'].includes(this.main.lang?.code) ? this.main.lang.code : 'fr';

      try {
        const loaders = [];
        if (!this.companySettings.companyName && !this.companySettings.settings?.bank_name) {
          loaders.push(this.companySettings.fetchSettings());
        }
        if (!this.supplierStore.list?.length) {
          loaders.push(this.supplierStore.fetchSuppliers());
        }
        if (!this.bankNameStore.list?.length) {
          loaders.push(this.bankNameStore.fetchAll());
        }
        await Promise.all(loaders);

        const cs = this.companySettings.settings || {};
        const payerPrefill = {
          city: this.companySettings.companyCity || cs.company_city || cs.company_origin || '',
          payer_company_name: cs.company_name || '',
          payer_bank_name: cs.bank_name || '',
          payer_bank_agency: cs.bank_agency || '',
          payer_rib: cs.bank_account_number || cs.rib || '',
          payer_iban: cs.iban || '',
          payer_swift: cs.swift_code || '',
          approved_by: cs.director_name || '',
        };

        if (this.isEditMode) {
          this.batchGroups = [];
          const ord = this.editOrder;
          const rawLinked = (ord.invoice_items && ord.invoice_items.length)
            ? ord.invoice_items
            : (ord.invoices || []);
          const mappedInvs = rawLinked.map(row => {
            const p = row.pivot || row;
            const invObj = row.supplier_invoice || row;
            const invId = row.supplier_invoice_id || invObj.id || p.supplier_invoice_id;
            const ref = p.invoice_reference
              || (Array.isArray(invObj.tracking_numbers) ? invObj.tracking_numbers.join(', ') : invObj.tracking_numbers)
              || `#${invId}`;
            return {
              supplier_invoice_id: invId,
              invoice_reference: ref,
              invoice_date: (p.invoice_date || invObj.date || '').slice(0, 10),
              invoice_due_date: (p.invoice_due_date || invObj.effective_due_date || invObj.due_date || '').slice(0, 10),
              invoice_total_ttc: Number(p.invoice_total_ttc ?? invObj.total_ttc ?? invObj.total_price ?? 0),
              remaining_amount: Number(invObj.remaining_amount ?? p.invoice_total_ttc ?? p.allocated_amount ?? 0),
              settlement_status: invObj.settlement_status || null,
              days_overdue: invObj.days_overdue || 0,
              allocated_amount: Number(p.allocated_amount ?? 0),
            };
          });

          this.form = {
            ...this.createEmptyForm(),
            ...payerPrefill,
            ...ord,
            date: (ord.date || new Date().toISOString().slice(0, 10)).slice(0, 10),
            execution_date: ord.execution_date ? String(ord.execution_date).slice(0, 10) : '',
            total_amount: Number(ord.total_amount || 0),
            invoices: mappedInvs,
          };
          this.motifManuallyEdited = Boolean(ord.motif);
          if (!this.form.amount_in_words) {
            this.recalcWordsFromAmount();
          }
          if (this.form.supplier_id) {
            this.loadSupplierAvailableInvoices(this.form.supplier_id);
          }
          return;
        }

        // CREATE MODE: check how many distinct suppliers are in initialInvoices
        const rawInvs = Array.isArray(this.initialInvoices) ? this.initialInvoices.filter(Boolean) : [];
        const groupsBySupplier = new Map();
        rawInvs.forEach(inv => {
          const sid = this.resolveInvoiceSupplierId(inv) || 0;
          if (!groupsBySupplier.has(sid)) {
            groupsBySupplier.set(sid, {
              supplier_id: sid || null,
              supplier: this.resolveSupplierObject(sid, inv.supplier),
              invoices: [],
            });
          }
          groupsBySupplier.get(sid).invoices.push(inv);
        });

        if (groupsBySupplier.size > 1) {
          // Multi-supplier Batch Mode
          const today = new Date().toISOString().slice(0, 10);
          this.batchDefaults = {
            date: today,
            execution_date: today,
            payment_method: 'virement_bancaire',
            currency: 'MAD',
            charge_bearer: 'SHA',
            city: payerPrefill.city,
            ...payerPrefill,
          };
          this.batchGroups = Array.from(groupsBySupplier.values()).map(g => {
            const sup = g.supplier || {};
            const invRows = g.invoices.map(i => this.buildInvoiceRow(i));
            const total = Number(invRows.reduce((s, r) => s + Number(r.allocated_amount || 0), 0).toFixed(2));
            return {
              included: true,
              supplier_id: g.supplier_id,
              beneficiary_name: sup.name || this.$t('supplier'),
              beneficiary_ice: sup.ice || '',
              beneficiary_address: [sup.address, sup.city].filter(Boolean).join(', '),
              beneficiary_bank_name: sup.bank_name || '',
              beneficiary_bank_agency: sup.bank_agency || '',
              beneficiary_rib: sup.rib || '',
              beneficiary_iban: sup.iban || '',
              beneficiary_swift: sup.swift_code || '',
              invoices: invRows,
              total_amount: total,
              amount_in_words: this.computeAmountWords(total, this.batchDefaults.currency, this.wordsLang),
              motif: this.composeMotif(invRows),
            };
          });
          return;
        }

        // Single Supplier Mode
        this.batchGroups = [];
        const nextNum = await this.orderStore.fetchNextNumber();
        const form = {
          ...this.createEmptyForm(),
          ...payerPrefill,
          order_number: nextNum || '',
        };

        if (groupsBySupplier.size === 1) {
          const [onlyGroup] = Array.from(groupsBySupplier.values());
          const sup = onlyGroup.supplier || {};
          form.supplier_id = onlyGroup.supplier_id;
          this.applySupplierToForm(form, sup);
          form.invoices = onlyGroup.invoices.map(i => this.buildInvoiceRow(i));
          form.total_amount = Number(
            form.invoices.reduce((s, r) => s + Number(r.allocated_amount || 0), 0).toFixed(2)
          );
          form.motif = this.composeMotif(form.invoices);
        }

        form.amount_in_words = this.computeAmountWords(form.total_amount, form.currency, this.wordsLang);
        this.form = form;

        if (form.supplier_id) {
          this.loadSupplierAvailableInvoices(form.supplier_id);
        }
      } finally {
        this.initializing = false;
      }
    },
    applySupplierToForm(targetForm, sup) {
      if (!sup) return;
      targetForm.beneficiary_name = sup.name || targetForm.beneficiary_name || '';
      targetForm.beneficiary_ice = sup.ice || '';
      targetForm.beneficiary_address = [sup.address, sup.city].filter(Boolean).join(', ');
      targetForm.beneficiary_bank_name = sup.bank_name || '';
      targetForm.beneficiary_bank_agency = sup.bank_agency || '';
      targetForm.beneficiary_rib = sup.rib || '';
      targetForm.beneficiary_iban = sup.iban || '';
      targetForm.beneficiary_swift = sup.swift_code || '';
    },
    onSupplierSelected(supplierId) {
      if (!supplierId) {
        this.supplierInvoicesList = [];
        return;
      }
      const sup = this.resolveSupplierObject(supplierId);
      this.applySupplierToForm(this.form, sup);
      this.loadSupplierAvailableInvoices(supplierId);
    },
    async loadSupplierAvailableInvoices(supplierId) {
      if (!supplierId) return;
      this.loadingSupplierInvoices = true;
      try {
        const res = await axios.get('/api/supplier_invoice');
        const all = res.data?.supplier_invoices || [];
        this.supplierInvoicesList = all.filter(inv => {
          const sid = this.resolveInvoiceSupplierId(inv);
          return Number(sid) === Number(supplierId);
        });
      } catch (e) {
        console.error('[PaymentOrderDialog] loadSupplierAvailableInvoices error:', e);
      } finally {
        this.loadingSupplierInvoices = false;
      }
    },
    addInvoiceById(id) {
      if (!id) return;
      const inv = this.supplierInvoicesList.find(i => i.id === id);
      if (!inv) return;
      if (!this.form.invoices.some(i => i.supplier_invoice_id === id)) {
        this.form.invoices.push(this.buildInvoiceRow(inv));
        this.onInvoiceAllocationChanged();
      }
      this.invoiceToAddId = null;
    },
    removeLinkedInvoice(idx) {
      this.form.invoices.splice(idx, 1);
      this.onInvoiceAllocationChanged();
    },
    fillRemainingForAllInvoices() {
      this.form.invoices.forEach(inv => {
        const rem = Number(inv.remaining_amount ?? inv.invoice_total_ttc ?? 0);
        inv.allocated_amount = Number((rem > 0 ? rem : inv.invoice_total_ttc).toFixed(2));
      });
      this.onInvoiceAllocationChanged();
    },
    onInvoiceAllocationChanged() {
      if (this.form.invoices.length > 0) {
        const sum = this.form.invoices.reduce((s, inv) => s + Number(inv.allocated_amount || 0), 0);
        this.form.total_amount = Number(sum.toFixed(2));
      }
      this.recalcWordsFromAmount();
      if (!this.motifManuallyEdited && this.form.invoices.length > 0) {
        this.form.motif = this.composeMotif(this.form.invoices);
      }
    },
    recalcBatchGroup(grp) {
      const sum = grp.invoices.reduce((s, inv) => s + Number(inv.allocated_amount || 0), 0);
      grp.total_amount = Number(sum.toFixed(2));
      grp.amount_in_words = this.computeAmountWords(grp.total_amount, this.batchDefaults.currency, this.wordsLang);
    },
    refreshBatchWords() {
      this.batchGroups.forEach(grp => {
        grp.amount_in_words = this.computeAmountWords(grp.total_amount, this.batchDefaults.currency, this.wordsLang);
      });
    },
    settlementStatusColor(status) {
      switch (status) {
        case 'settled': return 'success';
        case 'overdue': return 'error';
        case 'due_today': return 'warning';
        case 'partial': return '#F57C00';
        case 'upcoming': return '#E65100';
        default: return 'grey';
      }
    },
    settlementStatusLabel(status, daysOverdue = 0) {
      if (!status) return '-';
      if (status === 'overdue' && daysOverdue > 0) {
        return `${this.$t('overdue')} +${daysOverdue}${this.$t('days_short')}`;
      }
      return this.$t(status);
    },
    closeDialog() {
      this.closeDateMenus();
      this.dialogOpen = false;
    },
    openSavedOrdersView(ids) {
      if (!ids || !ids.length) return;
      this.$router.push({
        name: 'view_supplier_payment_order',
        query: { ids },
      });
    },
    triggerSummarySnackbar({ isError = false, title = '', orderNumber = '', beneficiary = '', amount = '', invoicesCount = 0, savedIds = [] }) {
      if (this.snackbarTimer) clearInterval(this.snackbarTimer);
      this.summarySnackbar = {
        show: true,
        isError,
        title,
        orderNumber,
        beneficiary,
        amount,
        invoicesCount,
        savedIds,
      };
      this.snackbarProgress = 100;
      this.snackbarTimer = setInterval(() => {
        this.snackbarProgress = Math.max(0, this.snackbarProgress - 1.25);
        if (this.snackbarProgress <= 0) clearInterval(this.snackbarTimer);
      }, 100);
    },
    async submitOrder(andPrint = false) {
      if (!this.canSubmit) return;
      this.saving = true;
      this.printAfterSave = andPrint;

      try {
        if (this.isBatchMode) {
          const invoices = [];
          const per_supplier = {};
          this.activeBatchGroups.forEach(g => {
            g.invoices.forEach(i => {
              invoices.push({
                supplier_invoice_id: i.supplier_invoice_id,
                allocated_amount: Number(i.allocated_amount || 0),
              });
            });
            per_supplier[g.supplier_id] = {
              beneficiary_name: g.beneficiary_name,
              beneficiary_ice: g.beneficiary_ice,
              beneficiary_address: g.beneficiary_address,
              beneficiary_bank_name: g.beneficiary_bank_name,
              beneficiary_bank_agency: g.beneficiary_bank_agency,
              beneficiary_rib: g.beneficiary_rib,
              beneficiary_iban: g.beneficiary_iban,
              beneficiary_swift: g.beneficiary_swift,
              total_amount: Number(g.total_amount),
              amount_in_words: g.amount_in_words || this.computeAmountWords(g.total_amount, this.batchDefaults.currency, this.wordsLang),
              motif: g.motif,
            };
          });

          const payload = {
            date: this.batchDefaults.date,
            execution_date: this.batchDefaults.execution_date || null,
            payment_method: this.batchDefaults.payment_method,
            currency: this.batchDefaults.currency,
            charge_bearer: this.batchDefaults.charge_bearer,
            city: this.batchDefaults.city,
            payer_company_name: this.batchDefaults.payer_company_name,
            payer_bank_name: this.batchDefaults.payer_bank_name,
            payer_bank_agency: this.batchDefaults.payer_bank_agency,
            payer_rib: this.batchDefaults.payer_rib,
            payer_iban: this.batchDefaults.payer_iban,
            payer_swift: this.batchDefaults.payer_swift,
            approved_by: this.batchDefaults.approved_by,
            invoices,
            per_supplier,
          };

          const created = await this.orderStore.batchCreateOrders(payload);
          const ids = created.map(o => o.id).filter(Boolean);
          created.forEach(order => {
            if (order && order.id) {
              mitt.emit('model-changed', {
                model: 'SupplierPaymentOrder',
                action: 'created',
                record_id: Number(order.id),
                record_data: order,
                _local: true,
              });
            }
          });

          this.triggerSummarySnackbar({
            title: this.$t('payment_orders_batch_created', { count: created.length }),
            orderNumber: created.map(o => o.order_number).filter(Boolean).join(', '),
            beneficiary: `${created.length} ${this.$t('suppliers')}`,
            amount: `${this.main.formatDisplayNumber(this.batchGrandTotal)} ${this.batchDefaults.currency}`,
            invoicesCount: this.activeBatchGroups.reduce((s, g) => s + g.invoices.length, 0),
            savedIds: ids,
          });

          this.$emit('saved', { mode: 'batch', orders: created });
          this.closeDialog();

          if (andPrint && ids.length) {
            this.$router.push({
              name: 'view_supplier_payment_order',
              query: { ids, autoPrint: 1 },
            });
          }
          return;
        }

        // Single Order Create or Update
        const payload = {
          order_number: this.form.order_number,
          date: this.form.date,
          execution_date: this.form.execution_date || null,
          supplier_id: this.form.supplier_id || null,
          payment_method: this.form.payment_method,
          currency: this.form.currency,
          total_amount: Number(this.form.total_amount || 0),
          amount_in_words: this.form.amount_in_words || this.computeAmountWords(this.form.total_amount, this.form.currency, this.wordsLang),
          charge_bearer: this.form.charge_bearer,
          city: this.form.city,
          payer_company_name: this.form.payer_company_name,
          payer_bank_name: this.form.payer_bank_name,
          payer_bank_agency: this.form.payer_bank_agency,
          payer_rib: this.form.payer_rib,
          payer_iban: this.form.payer_iban,
          payer_swift: this.form.payer_swift,
          beneficiary_name: this.form.beneficiary_name,
          beneficiary_ice: this.form.beneficiary_ice,
          beneficiary_address: this.form.beneficiary_address,
          beneficiary_bank_name: this.form.beneficiary_bank_name,
          beneficiary_bank_agency: this.form.beneficiary_bank_agency,
          beneficiary_rib: this.form.beneficiary_rib,
          beneficiary_iban: this.form.beneficiary_iban,
          beneficiary_swift: this.form.beneficiary_swift,
          motif: this.form.motif,
          notes: this.form.notes,
          status: this.form.status || 'issued',
          approved_by: this.form.approved_by,
          invoices: this.form.invoices.map(i => ({
            supplier_invoice_id: i.supplier_invoice_id,
            allocated_amount: Number(i.allocated_amount || 0),
            invoice_reference: i.invoice_reference,
            invoice_date: i.invoice_date || null,
            invoice_due_date: i.invoice_due_date || null,
            invoice_total_ttc: Number(i.invoice_total_ttc || 0),
          })),
        };

        const saved = this.isEditMode
          ? await this.orderStore.updateOrder(this.editOrder.id, payload)
          : await this.orderStore.createOrder(payload);

        if (saved && saved.id) {
          mitt.emit('model-changed', {
            model: 'SupplierPaymentOrder',
            action: this.isEditMode ? 'updated' : 'created',
            record_id: Number(saved.id),
            record_data: saved,
            _local: true,
          });
        }

        this.triggerSummarySnackbar({
          title: this.isEditMode ? this.$t('payment_order_updated_success') : this.$t('payment_order_created_success'),
          orderNumber: saved.order_number || this.form.order_number,
          beneficiary: saved.beneficiary_name || this.form.beneficiary_name,
          amount: `${this.main.formatDisplayNumber(saved.total_amount ?? this.form.total_amount)} ${saved.currency || this.form.currency}`,
          invoicesCount: this.form.invoices.length,
          savedIds: saved.id ? [saved.id] : [],
        });

        this.$emit('saved', { mode: this.isEditMode ? 'edit' : 'create', orders: [saved] });
        this.closeDialog();

        if (andPrint && saved?.id) {
          this.$router.push({
            name: 'view_supplier_payment_order',
            query: { ids: [saved.id], autoPrint: 1 },
          });
        }
      } catch (err) {
        console.error('[PaymentOrderDialog] submitOrder error:', err);
        this.triggerSummarySnackbar({
          isError: true,
          title: err.response?.data?.message || this.$t('error_occurred'),
        });
      } finally {
        this.saving = false;
        this.printAfterSave = false;
      }
    },
  },
};
</script>

<style scoped>
.po-dialog-card {
  overflow: hidden;
  font-family: 'Inter', sans-serif;
}
.po-hero {
  background: linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%);
  color: #ffffff;
  padding: 16px 22px;
}
.po-hero-inner {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 12px;
}
.po-hero-icon {
  width: 44px;
  height: 44px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
}
.po-hero-title {
  font-size: 18px;
  font-weight: 800;
  letter-spacing: -0.2px;
}
.po-dialog-body {
  max-height: 75vh;
  overflow-y: auto;
}
.po-section-card {
  border-color: rgba(230, 81, 0, 0.2) !important;
  background: rgba(var(--v-theme-surface), 1);
  overflow: visible;
}
.po-date-field :deep(input),
.po-date-field :deep(.v-field) {
  cursor: pointer;
}
.po-datepicker-menu-card {
  min-width: 296px;
  max-width: 340px;
  border-color: rgba(230, 81, 0, 0.22) !important;
  background: rgb(var(--v-theme-surface));
  overflow: visible !important;
}
.po-datepicker-menu-card :deep(.vc-container) {
  width: 100%;
  background: transparent;
  border: none;
}
.po-section-label {
  display: flex;
  align-items: center;
  font-size: 12px;
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  color: #E65100;
}
.po-batch-group-card {
  border-color: rgba(230, 81, 0, 0.25) !important;
  transition: opacity 0.2s ease, border-color 0.2s ease;
}
.po-batch-group--excluded {
  opacity: 0.52;
}
.po-mini-table th {
  font-size: 11px !important;
  font-weight: 700 !important;
  text-transform: uppercase;
  color: rgba(var(--v-theme-on-surface), 0.7) !important;
}
.po-num-input :deep(input) {
  text-align: right;
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace;
  font-variant-numeric: tabular-nums;
}
.fnm-currency-num {
  font-family: 'JetBrains Mono', 'Roboto Mono', monospace !important;
  font-variant-numeric: tabular-nums !important;
  font-feature-settings: "tnum" 1 !important;
}
</style>
