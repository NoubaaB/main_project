<template>
  <div class="fec-entries-tab">
    <!-- Filter & Action Toolbar (AddCharge Input Style) -->
    <v-card class="fec-panel-card pa-3 mb-4" elevation="0" rounded="xl">
      <v-row dense align="center">
        <v-col cols="12" sm="6" md="3">
          <v-select
            v-model="filters.journal"
            :items="journalOptions"
            item-title="title"
            item-value="value"
            :label="$t('fec_journal')"
            variant="outlined"
            density="compact"
            rounded
            color="#7B1FA2"
            prepend-inner-icon="mdi-book-outline"
            clearable
            hide-details="auto"
            @update:model-value="onFilterChange"
          />
        </v-col>

        <v-col cols="12" sm="6" md="2">
          <v-select
            v-model="filters.status"
            :items="statusOptions"
            item-title="title"
            item-value="value"
            :label="$t('status')"
            variant="outlined"
            density="compact"
            rounded
            color="#7B1FA2"
            prepend-inner-icon="mdi-shield-check-outline"
            clearable
            hide-details="auto"
            @update:model-value="onFilterChange"
          />
        </v-col>

        <v-col cols="12" sm="12" md="4">
          <v-text-field
            v-model="filters.search"
            :label="$t('fec_search_entries')"
            variant="outlined"
            density="compact"
            rounded
            color="#7B1FA2"
            prepend-inner-icon="mdi-magnify"
            clearable
            hide-details="auto"
            @update:model-value="onSearchInput"
          />
        </v-col>

        <v-col cols="12" md="3" class="d-flex align-center justify-end flex-wrap ga-2">
          <v-btn
            v-if="hasActiveFilters"
            variant="tonal"
            color="warning"
            size="small"
            rounded="lg"
            prepend-icon="mdi-filter-off-outline"
            @click="clearFilters"
          >
            {{ $t('clear') }}
          </v-btn>

          <v-btn
            v-if="canValidate"
            color="#7B1FA2"
            variant="flat"
            size="small"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-plus"
            @click="openManualOdDialog"
          >
            {{ $t('fec_new_manual_od') }}
          </v-btn>
        </v-col>
      </v-row>
    </v-card>

    <!-- Loading Skeleton -->
    <v-card v-if="fecStore.entriesLoading && entriesList.length === 0" class="fec-panel-card" elevation="0" rounded="xl">
      <div class="fec-table-wrap">
        <table class="fec-table">
          <thead>
            <tr>
              <th style="width: 36px;"></th>
              <th class="text-left">{{ $t('fec_entry_number') }}</th>
              <th class="text-center">{{ $t('fec_journal') }}</th>
              <th class="text-left">{{ $t('date') }}</th>
              <th class="text-left">{{ $t('fec_document_ref') }}</th>
              <th class="text-left">{{ $t('fec_entry_label') }}</th>
              <th class="text-right">{{ $t('fec_debit') }}</th>
              <th class="text-right">{{ $t('fec_credit') }}</th>
              <th class="text-center">{{ $t('status') }}</th>
              <th class="text-center" style="min-width: 170px;">{{ $t('actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in 6" :key="'fec-entry-skel-' + r" class="app-skeleton-table-row">
              <td class="text-center">
                <div class="skel-bone skel-circle mx-auto" style="width: 22px; height: 22px;"></div>
              </td>
              <td class="text-left">
                <div class="skel-bone" style="width: 54px; height: 14px;"></div>
              </td>
              <td class="text-center">
                <div class="skel-bone skel-pill mx-auto" style="width: 42px; height: 20px;"></div>
              </td>
              <td class="text-left">
                <div class="skel-bone" style="width: 78px; height: 12px;"></div>
              </td>
              <td class="text-left">
                <div class="d-flex flex-column ga-1">
                  <div class="skel-bone" style="width: 96px; height: 12px;"></div>
                  <div class="skel-bone" style="width: 72px; height: 10px;"></div>
                </div>
              </td>
              <td class="text-left">
                <div class="skel-bone" :style="{ width: (62 + ((r * 13) % 28)) + '%', height: '13px', minWidth: '120px' }"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 82px; height: 13px;"></div>
              </td>
              <td class="text-right">
                <div class="skel-bone ml-auto" style="width: 82px; height: 13px;"></div>
              </td>
              <td class="text-center">
                <div class="skel-bone skel-pill mx-auto" style="width: 88px; height: 20px;"></div>
              </td>
              <td class="text-center">
                <div class="skel-bone skel-pill mx-auto" style="width: 112px; height: 24px;"></div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </v-card>

    <!-- Entries Data Table -->
    <v-card v-else class="fec-panel-card" elevation="0" rounded="xl">
      <v-progress-linear v-if="fecStore.entriesLoading" indeterminate color="#7B1FA2" height="3" />

      <div v-if="entriesList.length === 0 && !fecStore.entriesLoading" class="text-center py-10 pa-4">
        <v-icon size="46" color="#7B1FA2" style="opacity: 0.45;" class="mb-2">mdi-book-off-outline</v-icon>
        <div class="text-subtitle-2 font-weight-bold mb-1">{{ $t('fec_no_entries_found') }}</div>
        <div class="text-caption text-medium-emphasis">{{ $t('fec_no_entries_hint', { year }) }}</div>
      </div>

      <div v-else class="fec-table-wrap">
        <table class="fec-table">
          <thead>
            <tr>
              <th style="width: 36px;"></th>
              <th class="text-left">{{ $t('fec_entry_number') }}</th>
              <th class="text-center">{{ $t('fec_journal') }}</th>
              <th class="text-left">{{ $t('date') }}</th>
              <th class="text-left">{{ $t('fec_document_ref') }}</th>
              <th class="text-left">{{ $t('fec_entry_label') }}</th>
              <th class="text-right">{{ $t('fec_debit') }}</th>
              <th class="text-right">{{ $t('fec_credit') }}</th>
              <th class="text-center">{{ $t('status') }}</th>
              <th class="text-center" style="min-width: 170px;">{{ $t('actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <template v-for="entry in entriesList" :key="entryKey(entry)">
              <tr
                class="fec-entry-row cursor-pointer"
                :class="{ 'fec-entry-row--expanded': isExpanded(entry) }"
                @click="toggleExpand(entry)"
              >
                <td class="text-center">
                  <v-btn icon size="x-small" variant="text" color="#7B1FA2" @click.stop="toggleExpand(entry)">
                    <v-icon size="16">{{ isExpanded(entry) ? 'mdi-chevron-up' : 'mdi-chevron-down' }}</v-icon>
                  </v-btn>
                </td>
                <td class="font-weight-bold tabular-nums text-fec">
                  #{{ entry.entry_number }}
                </td>
                <td class="text-center">
                  <v-chip size="x-small" color="#7B1FA2" variant="tonal" class="font-weight-bold">
                    {{ entry.journal_code }}
                  </v-chip>
                </td>
                <td class="tabular-nums text-caption">{{ entry.entry_date }}</td>
                <td class="text-caption">
                  <div class="font-weight-medium">{{ entry.document_ref || '—' }}</div>
                  <div v-if="entry.source_type" class="text-medium-emphasis" style="font-size: 11px;">
                    {{ entry.source_type }}{{ entry.source_id ? ` #${entry.source_id}` : '' }}
                  </div>
                </td>
                <td>
                  <div class="font-weight-medium">{{ entry.label }}</div>
                  <div v-if="entry.reversed_entry_number" class="text-caption text-warning">
                    <v-icon size="12" color="warning" class="mr-1">mdi-undo-variant</v-icon>
                    {{ $t('fec_reverses_entry', { num: entry.reversed_entry_number, year: entry.reversed_fiscal_year || entry.fiscal_year }) }}
                  </div>
                  <div v-if="entry.justification" class="text-caption text-medium-emphasis font-italic">
                    {{ entry.justification }}
                  </div>
                </td>
                <td class="text-right tabular-nums font-weight-bold">
                  {{ main.formatDisplayNumber(entry.total_debit || 0) }}
                </td>
                <td class="text-right tabular-nums font-weight-bold">
                  {{ main.formatDisplayNumber(entry.total_credit || 0) }}
                </td>
                <td class="text-center">
                  <div class="d-inline-flex flex-column align-center ga-1">
                    <!-- Validated entries: immutable lock badge (Safeguard #5) -->
                    <v-chip
                      v-if="entry.status === 'validated'"
                      size="x-small"
                      color="success"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">mdi-lock</v-icon>
                      {{ $t('fec_status_validated_immutable') }}
                    </v-chip>
                    <v-chip
                      v-else
                      size="x-small"
                      color="warning"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      <v-icon start size="12">mdi-file-edit-outline</v-icon>
                      {{ $t('fec_status_draft') }}
                    </v-chip>
                    <v-chip
                      v-if="entry.is_balanced === false"
                      size="x-small"
                      color="error"
                      variant="flat"
                      class="font-weight-bold"
                    >
                      {{ $t('fec_unbalanced') }}
                    </v-chip>
                  </div>
                </td>
                <!-- Actions: ZERO edit/delete buttons on validated entries (Safeguard #5) -->
                <td class="text-center" @click.stop>
                  <div class="d-inline-flex align-center ga-1">
                    <v-btn
                      v-if="entry.status === 'draft' && canValidate"
                      size="x-small"
                      color="#7B1FA2"
                      variant="flat"
                      rounded="pill"
                      class="text-white font-weight-bold"
                      prepend-icon="mdi-check-decagram-outline"
                      :disabled="entry.is_balanced === false"
                      :loading="fecStore.validatingEntryKey === entryKey(entry)"
                      @click="openValidateDialog(entry)"
                    >
                      {{ $t('fec_validate_entry') }}
                    </v-btn>

                    <v-btn
                      v-if="entry.status === 'validated' && canValidate"
                      size="x-small"
                      color="#7B1FA2"
                      variant="tonal"
                      rounded="pill"
                      prepend-icon="mdi-undo-variant"
                      :loading="fecStore.reversingEntryKey === entryKey(entry)"
                      @click="openReverseDialog(entry)"
                    >
                      {{ $t('fec_reverse_od_btn') }}
                    </v-btn>

                    <span v-if="!canValidate" class="text-caption text-medium-emphasis">—</span>
                  </div>
                </td>
              </tr>

              <!-- Expanded Entry Lines Sub-Table -->
              <tr v-if="isExpanded(entry)" class="fec-lines-row">
                <td colspan="10" class="pa-3">
                  <div class="fec-lines-card rounded-xl pa-3">
                    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2 text-caption">
                      <div class="d-flex align-center ga-2 flex-wrap">
                        <strong class="text-fec">
                          {{ entry.journal_code }} — {{ entry.journal_label || '' }}
                        </strong>
                        <span v-if="entry.document_date" class="text-medium-emphasis">
                          • {{ $t('fec_document_date') }}: {{ entry.document_date }}
                        </span>
                        <span v-if="entry.validated_at" class="text-success">
                          • {{ $t('fec_validated_at') }}: {{ formatDateTime(entry.validated_at) }}
                        </span>
                      </div>
                      <v-chip
                        size="x-small"
                        :color="entry.is_balanced !== false ? 'success' : 'error'"
                        variant="tonal"
                        class="font-weight-bold"
                      >
                        {{ entry.is_balanced !== false ? $t('fec_balanced') : $t('fec_unbalanced') }}
                      </v-chip>
                    </div>

                    <div class="fec-table-wrap">
                      <table class="fec-subtable">
                        <thead>
                          <tr>
                            <th class="text-center">#</th>
                            <th class="text-left">{{ $t('fec_general_account') }}</th>
                            <th class="text-left">{{ $t('fec_auxiliary_account') }}</th>
                            <th class="text-left">{{ $t('fec_line_label') }}</th>
                            <th class="text-right">{{ $t('fec_debit') }}</th>
                            <th class="text-right">{{ $t('fec_credit') }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr v-for="line in (entry.lines || [])" :key="line.id || line.line_number">
                            <td class="text-center text-caption text-medium-emphasis">{{ line.line_number }}</td>
                            <td>
                              <code class="fec-acct-code">{{ line.general_account_code }}</code>
                              <span class="ml-2 text-caption">{{ line.general_account_label }}</span>
                            </td>
                            <td>
                              <template v-if="line.auxiliary_account_code">
                                <code class="fec-acct-code">{{ line.auxiliary_account_code }}</code>
                                <span class="ml-2 text-caption text-medium-emphasis">{{ line.auxiliary_account_label }}</span>
                              </template>
                              <span v-else class="text-caption text-medium-emphasis">—</span>
                            </td>
                            <td class="text-caption">{{ line.label }}</td>
                            <td class="text-right tabular-nums font-weight-medium">
                              {{ Number(line.debit || 0) > 0 ? main.formatDisplayNumber(line.debit) : '—' }}
                            </td>
                            <td class="text-right tabular-nums font-weight-medium">
                              {{ Number(line.credit || 0) > 0 ? main.formatDisplayNumber(line.credit) : '—' }}
                            </td>
                          </tr>
                        </tbody>
                        <tfoot>
                          <tr>
                            <td colspan="4" class="text-right font-weight-bold text-caption text-uppercase">
                              {{ $t('total') }} ({{ main.currency }})
                            </td>
                            <td class="text-right tabular-nums font-weight-bold text-fec">
                              {{ main.formatDisplayNumber(entry.total_debit || 0) }}
                            </td>
                            <td class="text-right tabular-nums font-weight-bold text-fec">
                              {{ main.formatDisplayNumber(entry.total_credit || 0) }}
                            </td>
                          </tr>
                        </tfoot>
                      </table>
                    </div>
                  </div>
                </td>
              </tr>
            </template>
          </tbody>
        </table>
      </div>

      <!-- Pagination -->
      <div v-if="pagination.last_page > 1" class="d-flex align-center justify-space-between flex-wrap ga-2 pa-3 border-t">
        <span class="text-caption text-medium-emphasis">
          {{ $t('total') }}: <strong>{{ pagination.total }}</strong>
        </span>
        <v-pagination
          v-model="page"
          :length="pagination.last_page"
          :total-visible="7"
          density="compact"
          active-color="#7B1FA2"
          @update:model-value="loadEntries(true)"
        />
      </div>
    </v-card>

    <!-- Validate Draft Entry Confirmation Dialog -->
    <v-dialog v-model="validateDialog" max-width="480">
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center ga-2 text-white" style="background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 100%);">
          <v-icon color="white">mdi-lock-check-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_confirm_validate_title') }}</span>
        </v-card-title>
        <v-card-text class="pa-5">
          <v-alert type="warning" variant="tonal" density="compact" rounded="lg" icon="mdi-lock-alert-outline" class="mb-3">
            {{ $t('fec_immutable_warning') }}
          </v-alert>
          <div v-if="validateTarget" class="text-body-2">
            {{ $t('fec_confirm_validate_body', {
              num: validateTarget.entry_number,
              journal: validateTarget.journal_code,
              amount: `${main.formatDisplayNumber(validateTarget.total_debit || 0)} ${main.currency}`,
            }) }}
          </div>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="validateDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-check"
            :loading="Boolean(fecStore.validatingEntryKey)"
            @click="execValidateEntry"
          >
            {{ $t('fec_validate_entry') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Reversal / Extourne (OD) Modal -->
    <v-dialog v-model="reverseDialog" max-width="560" persistent>
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center justify-space-between text-white" style="background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 100%);">
          <div class="d-flex align-center ga-2">
            <v-icon color="white">mdi-undo-variant</v-icon>
            <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_reverse_modal_title') }}</span>
          </div>
          <v-btn icon size="small" variant="text" color="white" @click="reverseDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>
        <v-card-text class="pa-5">
          <div v-if="reverseTarget" class="fec-meta-box rounded-lg pa-3 mb-4 text-caption">
            <div><strong>{{ $t('fec_entry_number') }}:</strong> #{{ reverseTarget.entry_number }} ({{ reverseTarget.journal_code }})</div>
            <div><strong>{{ $t('fec_entry_label') }}:</strong> {{ reverseTarget.label }}</div>
            <div><strong>{{ $t('total') }}:</strong> {{ main.formatDisplayNumber(reverseTarget.total_debit || 0) }} {{ main.currency }}</div>
          </div>

          <v-row dense>
            <v-col cols="12" sm="6">
              <v-text-field
                v-model="reverseForm.entry_date"
                type="date"
                :label="$t('fec_reversal_date')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-calendar"
                hide-details="auto"
                class="mb-3"
              />
            </v-col>
            <v-col cols="12">
              <v-textarea
                v-model="reverseForm.justification"
                :label="$t('fec_justification_required')"
                :placeholder="$t('fec_reversal_justification_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-text-box-check-outline"
                rows="3"
                auto-grow
                hide-details="auto"
              />
            </v-col>
          </v-row>
        </v-card-text>
        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="reverseDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-undo-variant"
            :loading="Boolean(fecStore.reversingEntryKey)"
            :disabled="!reverseForm.justification.trim()"
            @click="execReverseEntry"
          >
            {{ $t('fec_create_reversal_btn') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>

    <!-- Manual OD Entry Modal -->
    <v-dialog v-model="manualOdDialog" max-width="880" persistent scrollable>
      <v-card class="rounded-xl">
        <v-card-title class="pa-4 d-flex align-center justify-space-between text-white" style="background: linear-gradient(135deg, #4A148C 0%, #6A1B9A 45%, #8E24AA 100%);">
          <div class="d-flex align-center ga-2">
            <v-icon color="white">mdi-notebook-plus-outline</v-icon>
            <span class="text-subtitle-1 font-weight-bold">{{ $t('fec_manual_od_modal_title') }}</span>
          </div>
          <v-btn icon size="small" variant="text" color="white" @click="manualOdDialog = false">
            <v-icon>mdi-close</v-icon>
          </v-btn>
        </v-card-title>

        <v-card-text class="pa-5">
          <v-row dense class="mb-3">
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="odForm.entry_date"
                type="date"
                :label="$t('date')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-calendar"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="odForm.document_ref"
                :label="$t('fec_document_ref')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-file-document-outline"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="odForm.document_date"
                type="date"
                :label="$t('fec_document_date')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-calendar-clock"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" class="mt-2">
              <v-text-field
                v-model="odForm.label"
                :label="$t('fec_entry_label')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-label-outline"
                hide-details="auto"
              />
            </v-col>
            <v-col cols="12" class="mt-2">
              <v-textarea
                v-model="odForm.justification"
                :label="$t('fec_justification_required')"
                :placeholder="$t('fec_manual_od_justification_placeholder')"
                variant="outlined"
                density="compact"
                rounded
                color="#7B1FA2"
                prepend-inner-icon="mdi-text-box-check-outline"
                rows="2"
                auto-grow
                hide-details="auto"
              />
            </v-col>
          </v-row>

          <v-divider class="my-3" color="#7B1FA2" style="opacity: 0.25;" />

          <!-- Lines Builder -->
          <div class="d-flex align-center justify-space-between mb-2">
            <span class="text-subtitle-2 font-weight-bold text-fec">{{ $t('fec_entry_lines') }}</span>
            <v-btn size="x-small" variant="tonal" color="#7B1FA2" rounded="pill" prepend-icon="mdi-plus" @click="addOdLine">
              {{ $t('fec_add_line') }}
            </v-btn>
          </div>

          <div v-for="(line, idx) in odForm.lines" :key="'od-line-' + idx" class="fec-od-line-row rounded-lg pa-2 mb-2">
            <v-row dense align="center">
              <v-col cols="12" md="4">
                <v-autocomplete
                  v-model="line.general_account_code"
                  :items="accountAutocompleteItems"
                  item-title="title"
                  item-value="code"
                  :label="$t('fec_general_account')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#7B1FA2"
                  prepend-inner-icon="mdi-file-tree-outline"
                  hide-details="auto"
                />
              </v-col>
              <v-col cols="12" md="3">
                <v-text-field
                  v-model="line.label"
                  :label="$t('fec_line_label')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#7B1FA2"
                  prepend-inner-icon="mdi-format-title"
                  hide-details="auto"
                />
              </v-col>
              <v-col cols="5" md="2">
                <v-text-field
                  v-model.number="line.debit"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('fec_debit')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#7B1FA2"
                  prepend-inner-icon="mdi-plus-circle-outline"
                  hide-details="auto"
                  @update:model-value="v => { if (Number(v) > 0) line.credit = 0; }"
                />
              </v-col>
              <v-col cols="5" md="2">
                <v-text-field
                  v-model.number="line.credit"
                  type="number"
                  min="0"
                  step="0.01"
                  :label="$t('fec_credit')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#7B1FA2"
                  prepend-inner-icon="mdi-minus-circle-outline"
                  hide-details="auto"
                  @update:model-value="v => { if (Number(v) > 0) line.debit = 0; }"
                />
              </v-col>
              <v-col cols="2" md="1" class="text-center">
                <v-btn
                  icon
                  size="x-small"
                  variant="text"
                  color="error"
                  :disabled="odForm.lines.length <= 2"
                  @click="removeOdLine(idx)"
                >
                  <v-icon size="16">mdi-delete-outline</v-icon>
                </v-btn>
              </v-col>
            </v-row>
          </div>

          <!-- Live Balance Strip -->
          <div class="fec-balance-strip rounded-xl pa-3 mt-3 d-flex align-center justify-space-between flex-wrap ga-3">
            <div class="d-flex align-center ga-4 flex-wrap text-body-2 tabular-nums">
              <div>
                <span class="text-medium-emphasis">{{ $t('fec_total_debit') }}:</span>
                <strong class="ml-1">{{ main.formatDisplayNumber(odTotalDebit) }} {{ main.currency }}</strong>
              </div>
              <div>
                <span class="text-medium-emphasis">{{ $t('fec_total_credit') }}:</span>
                <strong class="ml-1">{{ main.formatDisplayNumber(odTotalCredit) }} {{ main.currency }}</strong>
              </div>
              <div>
                <span class="text-medium-emphasis">{{ $t('fec_balance_delta') }}:</span>
                <strong class="ml-1" :class="odIsBalanced ? 'text-success' : 'text-error'">
                  {{ main.formatDisplayNumber(odBalanceDelta) }} {{ main.currency }}
                </strong>
              </div>
            </div>
            <v-chip
              size="small"
              :color="odIsBalanced && odTotalDebit > 0 ? 'success' : 'error'"
              variant="tonal"
              class="font-weight-bold"
            >
              <v-icon start size="14">{{ odIsBalanced && odTotalDebit > 0 ? 'mdi-scale-balance' : 'mdi-scale-unbalanced' }}</v-icon>
              {{ odIsBalanced && odTotalDebit > 0 ? $t('fec_balanced') : $t('fec_unbalanced') }}
            </v-chip>
          </div>
        </v-card-text>

        <v-card-actions class="pa-4 pt-0">
          <v-spacer />
          <v-btn color="red-lighten-1" variant="text" rounded="lg" @click="manualOdDialog = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            color="#7B1FA2"
            variant="flat"
            rounded="lg"
            class="text-white font-weight-bold"
            prepend-icon="mdi-content-save"
            :loading="fecStore.creatingManualOd"
            :disabled="!canSubmitManualOd"
            @click="submitManualOd"
          >
            {{ $t('save') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script>
import { useMain } from '@/stores/Main';
import { useAccountingFec } from '@/stores/AccountingFec';

export default {
  name: 'AccountingEntriesTab',
  props: {
    year: { type: Number, required: true },
    canValidate: { type: Boolean, default: false },
  },
  emits: ['refresh-overview', 'notify'],
  data() {
    return {
      filters: {
        journal: null,
        status: null,
        search: '',
      },
      page: 1,
      perPage: 25,
      expandedKeys: {},
      _searchTimer: null,

      // Validate draft modal
      validateDialog: false,
      validateTarget: null,

      // Reverse (Extourne) modal
      reverseDialog: false,
      reverseTarget: null,
      reverseForm: {
        entry_date: '',
        justification: '',
      },

      // Manual OD modal
      manualOdDialog: false,
      odForm: {
        entry_date: '',
        label: '',
        justification: '',
        document_ref: '',
        document_date: '',
        lines: [],
      },
    };
  },
  computed: {
    main() { return useMain(); },
    fecStore() { return useAccountingFec(); },
    entriesList() { return Array.isArray(this.fecStore.entries?.data) ? this.fecStore.entries.data : []; },
    pagination() {
      return {
        current_page: Number(this.fecStore.entries?.current_page || 1),
        last_page: Number(this.fecStore.entries?.last_page || 1),
        total: Number(this.fecStore.entries?.total || 0),
      };
    },
    hasActiveFilters() {
      return Boolean(this.filters.journal || this.filters.status || (this.filters.search || '').trim());
    },
    journalOptions() {
      const defaults = [
        { code: 'VT', label: 'Ventes' },
        { code: 'AC', label: 'Achats' },
        { code: 'BQ', label: 'Banque' },
        { code: 'CA', label: 'Caisse' },
        { code: 'OD', label: 'Opérations diverses' },
        { code: 'AN', label: 'À-Nouveaux' },
      ];
      const list = (this.fecStore.journals && this.fecStore.journals.length) ? this.fecStore.journals : defaults;
      return list.map((j) => ({ title: `${j.code} — ${j.label}`, value: j.code }));
    },
    statusOptions() {
      return [
        { title: this.$t('fec_status_draft'), value: 'draft' },
        { title: this.$t('fec_status_validated'), value: 'validated' },
      ];
    },
    accountAutocompleteItems() {
      return (this.fecStore.activeGeneralAccounts || []).map((a) => ({
        code: a.code,
        title: `${a.code} — ${a.label}`,
      }));
    },
    odTotalDebit() {
      return Math.round(this.odForm.lines.reduce((s, l) => s + (Number(l.debit) || 0), 0) * 100) / 100;
    },
    odTotalCredit() {
      return Math.round(this.odForm.lines.reduce((s, l) => s + (Number(l.credit) || 0), 0) * 100) / 100;
    },
    odBalanceDelta() {
      return Math.round((this.odTotalDebit - this.odTotalCredit) * 100) / 100;
    },
    odIsBalanced() {
      return Math.abs(this.odBalanceDelta) < 0.005;
    },
    canSubmitManualOd() {
      if (!this.odForm.entry_date || !this.odForm.label.trim() || !this.odForm.justification.trim()) return false;
      if (!Array.isArray(this.odForm.lines) || this.odForm.lines.length < 2) return false;
      if (this.odTotalDebit <= 0 || !this.odIsBalanced) return false;
      return this.odForm.lines.every((l) => {
        const d = Number(l.debit) || 0;
        const c = Number(l.credit) || 0;
        return Boolean(l.general_account_code) && ((d > 0 && c === 0) || (c > 0 && d === 0));
      });
    },
  },
  watch: {
    year() {
      this.page = 1;
      this.expandedKeys = {};
      this.loadEntries(false);
    },
  },
  mounted() {
    this.loadEntries(false);
  },
  beforeUnmount() {
    if (this._searchTimer) {
      clearTimeout(this._searchTimer);
      this._searchTimer = null;
    }
  },
  methods: {
    entryKey(entry) {
      return `${entry.fiscal_year}:${entry.entry_number}`;
    },
    isExpanded(entry) {
      return Boolean(this.expandedKeys[this.entryKey(entry)]);
    },
    toggleExpand(entry) {
      const k = this.entryKey(entry);
      this.expandedKeys = { ...this.expandedKeys, [k]: !this.expandedKeys[k] };
    },
    formatDateTime(val) {
      if (!val) return '';
      try {
        return new Date(val).toLocaleString();
      } catch {
        return String(val);
      }
    },
    async loadEntries(force = false) {
      try {
        await this.fecStore.fetchEntries(
          {
            year: this.year,
            journal: this.filters.journal || '',
            status: this.filters.status || '',
            search: (this.filters.search || '').trim(),
            per_page: this.perPage,
            page: this.page,
          },
          { force }
        );
      } catch (err) {
        this.$emit('notify', {
          title: this.$t('error'),
          message: err?.response?.data?.message || this.$t('error_occurred'),
          type: 'error',
          icon: 'mdi-alert-circle',
        });
      }
    },
    onFilterChange() {
      this.page = 1;
      this.loadEntries(true);
    },
    onSearchInput() {
      if (this._searchTimer) clearTimeout(this._searchTimer);
      this._searchTimer = setTimeout(() => {
        this.page = 1;
        this.loadEntries(true);
      }, 300);
    },
    clearFilters() {
      this.filters = { journal: null, status: null, search: '' };
      this.page = 1;
      this.loadEntries(true);
    },

    openValidateDialog(entry) {
      this.validateTarget = entry;
      this.validateDialog = true;
    },
    async execValidateEntry() {
      if (!this.validateTarget) return;
      const target = this.validateTarget;
      try {
        const res = await this.fecStore.validateEntry(target.fiscal_year, target.entry_number);
        this.validateDialog = false;
        this.validateTarget = null;
        this.$emit('refresh-overview');
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_entry_validated_success'),
          type: 'success',
          icon: 'mdi-lock-check-outline',
          details: [
            { icon: 'mdi-pound', label: this.$t('fec_entry_number'), value: `#${target.entry_number}`, color: '#7B1FA2' },
            { icon: 'mdi-book-outline', label: this.$t('fec_journal'), value: target.journal_code, color: '#7B1FA2' },
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(target.fiscal_year), color: '#7B1FA2' },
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

    openReverseDialog(entry) {
      this.reverseTarget = entry;
      const today = new Date().toISOString().slice(0, 10);
      const defaultDate = today.startsWith(String(this.year)) ? today : `${this.year}-12-31`;
      this.reverseForm = {
        entry_date: defaultDate,
        justification: '',
      };
      this.reverseDialog = true;
    },
    async execReverseEntry() {
      if (!this.reverseTarget || !this.reverseForm.justification.trim()) return;
      const target = this.reverseTarget;
      try {
        const res = await this.fecStore.reverseEntry(target.fiscal_year, target.entry_number, {
          justification: this.reverseForm.justification.trim(),
          entry_date: this.reverseForm.entry_date || undefined,
        });
        this.reverseDialog = false;
        this.reverseTarget = null;
        await this.loadEntries(true);
        this.$emit('refresh-overview');
        const revNum = res?.reversal_entry?.entry_number;
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_reversal_created_success'),
          type: 'success',
          icon: 'mdi-undo-variant',
          details: [
            { icon: 'mdi-pound', label: this.$t('fec_original_entry'), value: `#${target.entry_number}`, color: '#7B1FA2' },
            ...(revNum ? [{ icon: 'mdi-new-box', label: this.$t('fec_reversal_entry'), value: `OD #${revNum}`, color: 'success' }] : []),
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

    async openManualOdDialog() {
      if (!this.fecStore.accountsLoaded) {
        await this.fecStore.fetchAccounts().catch(() => {});
      }
      const today = new Date().toISOString().slice(0, 10);
      const defaultDate = today.startsWith(String(this.year)) ? today : `${this.year}-12-31`;
      this.odForm = {
        entry_date: defaultDate,
        label: '',
        justification: '',
        document_ref: '',
        document_date: defaultDate,
        lines: [
          { general_account_code: null, label: '', debit: 0, credit: 0 },
          { general_account_code: null, label: '', debit: 0, credit: 0 },
        ],
      };
      this.manualOdDialog = true;
    },
    addOdLine() {
      this.odForm.lines.push({ general_account_code: null, label: '', debit: 0, credit: 0 });
    },
    removeOdLine(idx) {
      if (this.odForm.lines.length <= 2) return;
      this.odForm.lines.splice(idx, 1);
    },
    async submitManualOd() {
      if (!this.canSubmitManualOd) return;
      try {
        const payload = {
          fiscal_year: Number(this.year),
          entry_date: this.odForm.entry_date,
          label: this.odForm.label.trim(),
          justification: this.odForm.justification.trim(),
          document_ref: this.odForm.document_ref.trim() || undefined,
          document_date: this.odForm.document_date || undefined,
          lines: this.odForm.lines.map((l) => ({
            general_account_code: l.general_account_code,
            label: (l.label || '').trim() || this.odForm.label.trim(),
            debit: Number(l.debit) || 0,
            credit: Number(l.credit) || 0,
          })),
        };
        const res = await this.fecStore.createManualOd(payload);
        this.manualOdDialog = false;
        await this.loadEntries(true);
        this.$emit('refresh-overview');
        this.$emit('notify', {
          title: res?.snackbar?.title || this.$t('fec_manual_od_created_success'),
          type: 'success',
          icon: 'mdi-notebook-check-outline',
          details: [
            { icon: 'mdi-pound', label: this.$t('fec_entry_number'), value: res?.entry?.entry_number ? `OD #${res.entry.entry_number}` : 'OD', color: '#7B1FA2' },
            { icon: 'mdi-calendar', label: this.$t('fiscal_year'), value: String(this.year), color: '#7B1FA2' },
            { icon: 'mdi-scale-balance', label: this.$t('total'), value: `${this.main.formatDisplayNumber(this.odTotalDebit)} ${this.main.currency}`, color: 'success' },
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

.fec-table-wrap {
  overflow-x: auto;
}

.fec-table,
.fec-subtable {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.fec-table thead th,
.fec-subtable thead th {
  padding: 10px 12px;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.14);
  white-space: nowrap;
}

.fec-table tbody td,
.fec-subtable tbody td,
.fec-subtable tfoot td {
  padding: 10px 12px;
  border-bottom: 1px solid rgba(var(--v-border-color), 0.08);
  vertical-align: middle;
}

.fec-entry-row:hover {
  background: rgba(123, 31, 162, 0.04);
}

.fec-entry-row--expanded {
  background: rgba(123, 31, 162, 0.06);
}

.fec-lines-card {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border: 1px solid rgba(123, 31, 162, 0.18);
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

.fec-meta-box,
.fec-od-line-row,
.fec-balance-strip {
  border: 1px solid rgba(var(--v-border-color), 0.14);
  background: rgba(var(--v-theme-on-surface), 0.025);
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}

.text-fec {
  color: #7B1FA2;
}

:deep(.v-theme--dark) .text-fec,
.v-theme--dark .text-fec,
:deep(.v-theme--dark) .fec-acct-code,
.v-theme--dark .fec-acct-code {
  color: #CE93D8;
}
</style>
