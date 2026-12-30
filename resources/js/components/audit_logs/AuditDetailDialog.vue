<template>
  <v-dialog
    :model-value="open"
    max-width="940"
    scrollable
    @update:model-value="onDialogToggle"
  >
    <v-card class="rounded-xl border bg-surface" elevation="12">
      <!-- Hero Header (#7B1FA2 Purple Gradient) -->
      <div class="audit-detail-hero pa-4 px-5 text-white d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="audit-detail-icon flex-shrink-0">
            <v-icon size="24" color="white">mdi-shield-search</v-icon>
          </div>
          <div class="min-w-0">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="text-subtitle-1 font-weight-bold text-white text-truncate">
                {{ $t('audit_detail_title') }}
              </span>
              <v-chip
                v-if="effectiveSource"
                size="x-small"
                color="white"
                variant="outlined"
                class="font-weight-bold"
                style="border-color: rgba(255,255,255,0.45);"
              >
                {{ $t(`audit_source_${effectiveSource}`) }}
              </v-chip>
              <v-chip
                v-if="log?.id"
                size="x-small"
                color="white"
                variant="tonal"
                class="font-weight-bold"
              >
                #{{ log.id }}
              </v-chip>
            </div>
            <div class="text-caption text-white mt-0-5" style="opacity: 0.88;">
              {{ $t('audit_readonly_badge') }}
              <span v-if="log?.created_at" class="ml-2">• {{ formatDateTime(log.created_at) }}</span>
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            icon="mdi-close"
            variant="text"
            color="white"
            size="small"
            :aria-label="$t('close')"
            @click="$emit('close')"
          />
        </div>
      </div>

      <v-progress-linear v-if="loading" indeterminate color="#7B1FA2" height="3" />

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Error Alert -->
        <v-alert
          v-if="error"
          variant="tonal"
          color="error"
          rounded="xl"
          icon="mdi-alert-circle-outline"
          class="mb-4"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <span class="text-body-2">{{ translateError(error) }}</span>
            <v-btn
              size="small"
              variant="flat"
              color="error"
              rounded="pill"
              prepend-icon="mdi-refresh"
              @click="$emit('retry')"
            >
              {{ $t('retry') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- Loading Skeleton (mirrors 3 metadata tiles + record metadata card + diff card) -->
        <div v-else-if="loading && !log" role="status" aria-busy="true">
          <!-- 1. Primary Header Metadata Grid (3 cols md="4") -->
          <v-row dense class="mb-4">
            <v-col cols="12" sm="6" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <v-skeleton-loader type="text" width="64" height="11" class="app-skel-cell mb-2" />
                <div class="d-flex align-center ga-2 mb-2">
                  <v-skeleton-loader type="avatar" width="16" height="16" class="app-skel-cell rounded-circle flex-shrink-0" />
                  <v-skeleton-loader type="text" width="112" height="14" class="app-skel-cell" />
                  <v-skeleton-loader type="chip" width="40" height="18" class="app-skel-cell rounded-pill" />
                </div>
                <v-skeleton-loader type="text" width="96" height="11" class="app-skel-cell" />
              </div>
            </v-col>

            <v-col cols="12" sm="6" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <v-skeleton-loader type="text" width="76" height="11" class="app-skel-cell mb-2" />
                <div class="d-flex align-center ga-2 mb-2">
                  <v-skeleton-loader type="avatar" width="16" height="16" class="app-skel-cell rounded-circle flex-shrink-0" />
                  <v-skeleton-loader type="text" width="136" height="14" class="app-skel-cell" />
                </div>
                <v-skeleton-loader type="text" width="108" height="11" class="app-skel-cell" />
              </div>
            </v-col>

            <v-col cols="12" sm="12" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <v-skeleton-loader type="text" width="88" height="11" class="app-skel-cell mb-2" />
                <div class="d-flex align-center ga-2 flex-wrap">
                  <v-skeleton-loader type="chip" width="84" height="24" class="app-skel-cell rounded-pill" />
                  <v-skeleton-loader type="chip" width="78" height="20" class="app-skel-cell rounded-pill" />
                </div>
              </div>
            </v-col>
          </v-row>

          <!-- 2. Record Metadata Card Skeleton -->
          <v-card variant="outlined" class="rounded-xl mb-4" elevation="0">
            <v-card-text class="pa-4">
              <div class="d-flex align-center ga-2 mb-3">
                <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell rounded flex-shrink-0" />
                <v-skeleton-loader type="heading" width="168" height="16" class="app-skel-cell rounded-lg" />
              </div>
              <v-row dense>
                <v-col v-for="f in 3" :key="'audit-det-f-' + f" cols="12" sm="4">
                  <v-skeleton-loader type="text" width="72" height="11" class="app-skel-cell mb-1" />
                  <v-skeleton-loader type="text" :width="f === 3 ? '86%' : '62%'" height="14" class="app-skel-cell" />
                </v-col>
              </v-row>
              <div class="mt-3 pt-3 border-t">
                <v-skeleton-loader type="text" width="96" height="11" class="app-skel-cell mb-2" />
                <div class="d-flex flex-wrap ga-1">
                  <v-skeleton-loader v-for="ck in 4" :key="'audit-det-ck-' + ck" type="chip" :width="58 + ck * 12" height="20" class="app-skel-cell rounded-pill" />
                </div>
              </div>
            </v-card-text>
          </v-card>

          <!-- 3. Old vs New Diff Card Skeleton -->
          <v-card variant="outlined" class="rounded-xl mb-2" elevation="0">
            <v-card-text class="pa-4">
              <div class="d-flex align-center ga-2 mb-3">
                <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell rounded flex-shrink-0" />
                <v-skeleton-loader type="heading" width="144" height="16" class="app-skel-cell rounded-lg" />
              </div>
              <div class="d-flex flex-column ga-2">
                <div v-for="d in 2" :key="'audit-det-diff-' + d" class="audit-diff-row pa-3 rounded-lg border">
                  <v-skeleton-loader type="text" width="110" height="12" class="app-skel-cell mb-2" />
                  <v-row dense>
                    <v-col cols="12" md="6">
                      <div class="audit-diff-box audit-diff-old pa-2 rounded">
                        <v-skeleton-loader type="text" width="64" height="10" class="app-skel-cell mb-2" />
                        <v-skeleton-loader type="text" width="76%" height="14" class="app-skel-cell" />
                      </div>
                    </v-col>
                    <v-col cols="12" md="6">
                      <div class="audit-diff-box audit-diff-new pa-2 rounded">
                        <v-skeleton-loader type="text" width="64" height="10" class="app-skel-cell mb-2" />
                        <v-skeleton-loader type="text" width="82%" height="14" class="app-skel-cell" />
                      </div>
                    </v-col>
                  </v-row>
                </div>
              </div>
            </v-card-text>
          </v-card>
        </div>

        <!-- Detail Body -->
        <template v-else-if="log">
          <!-- Primary Header Metadata Grid -->
          <v-row dense class="mb-4">
            <v-col cols="12" sm="6" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis mb-1">{{ $t('audit_col_actor') }}</div>
                <div class="text-body-2 font-weight-bold text-high-emphasis d-flex align-center ga-1 flex-wrap">
                  <v-icon size="15" color="#7B1FA2">mdi-account-outline</v-icon>
                  <span>{{ actorDisplay }}</span>
                  <v-chip v-if="log.actor_id" size="x-small" variant="tonal" color="#7B1FA2" class="ml-1">
                    #{{ log.actor_id }}
                  </v-chip>
                </div>
                <div v-if="log.actor_role" class="text-caption text-medium-emphasis mt-1">
                  {{ $t('audit_field_actor_role') }}: {{ log.actor_role }}
                </div>
              </div>
            </v-col>

            <v-col cols="12" sm="6" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis mb-1">{{ $t('audit_col_timestamp') }}</div>
                <div class="text-body-2 font-weight-bold text-high-emphasis d-flex align-center ga-1">
                  <v-icon size="15" color="#7B1FA2">mdi-clock-outline</v-icon>
                  <span>{{ formatDateTime(log.created_at) }}</span>
                </div>
                <div v-if="log.validated_at" class="text-caption text-medium-emphasis mt-1">
                  {{ $t('audit_field_validated_at') }}: {{ formatDateTime(log.validated_at) }}
                </div>
              </div>
            </v-col>

            <v-col cols="12" sm="12" md="4">
              <div class="audit-meta-tile pa-3 rounded-xl border h-100">
                <div class="text-caption text-medium-emphasis mb-1">{{ $t('audit_col_status_action') }}</div>
                <div class="d-flex align-center ga-2 flex-wrap">
                  <v-chip
                    size="small"
                    variant="tonal"
                    :color="statusBadgeColor"
                    class="font-weight-bold"
                  >
                    {{ primaryStatusLabel }}
                  </v-chip>
                  <v-chip
                    v-if="log.is_immutable"
                    size="x-small"
                    variant="tonal"
                    color="success"
                    prepend-icon="mdi-lock-check-outline"
                    class="font-weight-bold"
                  >
                    {{ $t('audit_immutable_badge') }}
                  </v-chip>
                  <v-chip
                    v-if="log.incognito"
                    size="x-small"
                    variant="tonal"
                    color="#7B1FA2"
                    prepend-icon="mdi-incognito"
                    class="font-weight-bold"
                  >
                    {{ $t('audit_incognito_badge') }}
                  </v-chip>
                </div>
              </div>
            </v-col>
          </v-row>

          <!-- Source-Specific Metadata Sections -->
          <!-- A. GENERAL AUDIT -->
          <template v-if="effectiveSource === 'general_audit'">
            <v-card variant="outlined" class="rounded-xl mb-4" elevation="0">
              <v-card-text class="pa-4">
                <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center ga-2">
                  <v-icon size="18" color="#7B1FA2">mdi-file-document-outline</v-icon>
                  <span>{{ $t('audit_section_record_metadata') }}</span>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_entity_type') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ log.entity_type || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_entity_id') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ log.entity_id ?? '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_col_summary') }}</div>
                    <div class="text-body-2 font-weight-medium">
                      <audit-safe-value
                        v-if="typeof log.summary === 'string'"
                        :value="log.summary"
                        :locale="intlLocale"
                        :redacted-label="$t('audit_redacted_value')"
                      />
                      <span v-else>{{ generalAuditSummaryText }}</span>
                    </div>
                  </v-col>
                </v-row>
                <div v-if="Array.isArray(log.changed_keys) && log.changed_keys.length > 0" class="mt-3 pt-3 border-t">
                  <div class="text-caption text-medium-emphasis mb-1">{{ $t('audit_field_changed_keys') }}</div>
                  <div class="d-flex flex-wrap ga-1">
                    <v-chip
                      v-for="k in log.changed_keys"
                      :key="'ck-' + k"
                      size="x-small"
                      variant="tonal"
                      color="#7B1FA2"
                    >
                      {{ k }}
                    </v-chip>
                  </div>
                </div>
              </v-card-text>
            </v-card>

            <!-- Old vs New Values Diff -->
            <v-card v-if="hasDiffPairs || hasValuesPayload" variant="outlined" class="rounded-xl mb-2" elevation="0">
              <v-card-text class="pa-4">
                <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center ga-2">
                  <v-icon size="18" color="#7B1FA2">mdi-compare</v-icon>
                  <span>{{ $t('audit_section_changes') }}</span>
                </div>

                <div v-if="diffEntries.length > 0" class="d-flex flex-column ga-2">
                  <div
                    v-for="entry in diffEntries"
                    :key="'diff-' + entry.key"
                    class="audit-diff-row pa-3 rounded-lg border"
                  >
                    <div class="text-caption font-weight-bold text-high-emphasis mb-2">{{ entry.key }}</div>
                    <v-row dense>
                      <v-col cols="12" md="6">
                        <div class="audit-diff-box audit-diff-old pa-2 rounded">
                          <div class="text-caption text-error font-weight-bold mb-1">{{ $t('audit_old_value') }}</div>
                          <div class="text-body-2 audit-break-word">
                            <audit-safe-value :value="entry.oldVal" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                          </div>
                        </div>
                      </v-col>
                      <v-col cols="12" md="6">
                        <div class="audit-diff-box audit-diff-new pa-2 rounded">
                          <div class="text-caption text-success font-weight-bold mb-1">{{ $t('audit_new_value') }}</div>
                          <div class="text-body-2 audit-break-word">
                            <audit-safe-value :value="entry.newVal" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                          </div>
                        </div>
                      </v-col>
                    </v-row>
                  </div>
                </div>

                <div v-else class="text-caption text-medium-emphasis">
                  {{ $t('audit_no_payload_diff') }}
                </div>
              </v-card-text>
            </v-card>
          </template>

          <!-- B. AI MUTATIONS -->
          <template v-else-if="effectiveSource === 'ai_mutations'">
            <v-card variant="outlined" class="rounded-xl mb-4" elevation="0">
              <v-card-text class="pa-4">
                <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center ga-2">
                  <v-icon size="18" color="#7B1FA2">mdi-robot-outline</v-icon>
                  <span>{{ $t('audit_section_mutation_metadata') }}</span>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_audit_ref') }}</div>
                    <div class="text-body-2 font-weight-medium audit-break-word">{{ log.audit_ref || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_module_action') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ [log.module_key, log.action_name].filter(Boolean).join(' • ') || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_target') }}</div>
                    <div class="text-body-2 font-weight-medium">
                      {{ log.target_type || '—' }}
                      <span v-if="log.target_id !== null && log.target_id !== undefined"> #{{ log.target_id }}</span>
                      <span v-if="log.target_count !== null && log.target_count !== undefined"> ({{ log.target_count }})</span>
                    </div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_proposal_uuid') }}</div>
                    <div class="text-caption font-weight-medium audit-mono audit-break-word">{{ log.proposal_uuid || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_agent_run_id') }}</div>
                    <div class="text-caption font-weight-medium audit-mono audit-break-word">{{ log.agent_run_id || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_domain_service') }}</div>
                    <div class="text-caption font-weight-medium audit-break-word">{{ log.domain_service || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_permissions_checked') }}</div>
                    <div class="text-body-2">
                      <audit-safe-value :value="log.permissions_checked" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                    </div>
                  </v-col>
                  <v-col cols="12" sm="6">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_retention_until') }}</div>
                    <div class="text-body-2">{{ log.retention_until ? formatDateTime(log.retention_until) : '—' }}</div>
                  </v-col>
                </v-row>

                <!-- Hash Chain -->
                <div class="mt-3 pt-3 border-t">
                  <div class="text-caption font-weight-bold text-high-emphasis mb-2 d-flex align-center ga-1">
                    <v-icon size="15" color="success">mdi-link-lock</v-icon>
                    <span>{{ $t('audit_tamper_evident_chain') }}</span>
                  </div>
                  <v-row dense>
                    <v-col cols="12" md="6">
                      <div class="text-caption text-medium-emphasis">{{ $t('audit_field_prev_hash') }}</div>
                      <div class="text-caption audit-mono audit-break-word">{{ log.prev_hash || '—' }}</div>
                    </v-col>
                    <v-col cols="12" md="6">
                      <div class="text-caption text-medium-emphasis">{{ $t('audit_field_entry_hash') }}</div>
                      <div class="text-caption audit-mono audit-break-word">{{ log.entry_hash || '—' }}</div>
                    </v-col>
                  </v-row>
                </div>
              </v-card-text>
            </v-card>

            <!-- Snapshots & Result / Error -->
            <v-card variant="outlined" class="rounded-xl mb-2" elevation="0">
              <v-card-text class="pa-4 d-flex flex-column ga-3">
                <div v-if="log.before_snapshot !== undefined && log.before_snapshot !== null">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">{{ $t('audit_field_before_snapshot') }}</div>
                  <div class="pa-3 rounded-lg border audit-payload-box">
                    <audit-safe-value :value="log.before_snapshot" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
                <div v-if="log.after_snapshot !== undefined && log.after_snapshot !== null">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">{{ $t('audit_field_after_snapshot') }}</div>
                  <div class="pa-3 rounded-lg border audit-payload-box">
                    <audit-safe-value :value="log.after_snapshot" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
                <div v-if="log.result_summary !== undefined && log.result_summary !== null">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">{{ $t('audit_field_result_summary') }}</div>
                  <div class="pa-3 rounded-lg border audit-payload-box">
                    <audit-safe-value :value="log.result_summary" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
                <div v-if="log.error_message">
                  <div class="text-caption font-weight-bold text-error mb-1">{{ $t('audit_field_error_message') }}</div>
                  <div class="pa-3 rounded-lg border audit-error-box">
                    <audit-safe-value :value="log.error_message" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
              </v-card-text>
            </v-card>
          </template>

          <!-- C. ACCOUNTING JOURNAL -->
          <template v-else-if="effectiveSource === 'accounting_journal'">
            <v-card variant="outlined" class="rounded-xl mb-4" elevation="0">
              <v-card-text class="pa-4">
                <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center ga-2">
                  <v-icon size="18" color="#7B1FA2">mdi-book-open-page-variant-outline</v-icon>
                  <span>{{ $t('audit_section_accounting_entry') }}</span>
                </div>
                <v-row dense>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('fiscal_year') }}</div>
                    <div class="text-body-2 font-weight-bold">{{ log.fiscal_year ?? '—' }}</div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_entry_line') }}</div>
                    <div class="text-body-2 font-weight-bold">#{{ log.entry_number ?? '—' }} / {{ log.line_number ?? '—' }}</div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_journal') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ [log.journal_code, log.journal_label].filter(Boolean).join(' — ') || '—' }}</div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_entry_date') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ log.entry_date || '—' }}</div>
                  </v-col>

                  <v-col cols="12" sm="6">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_general_account') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ [log.general_account_code, log.general_account_label].filter(Boolean).join(' — ') || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_auxiliary_account') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ [log.auxiliary_account_code, log.auxiliary_account_label].filter(Boolean).join(' — ') || '—' }}</div>
                  </v-col>

                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_debit') }}</div>
                    <div class="text-body-2 font-weight-bold text-high-emphasis">{{ formatNumber(log.debit) }}</div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_credit') }}</div>
                    <div class="text-body-2 font-weight-bold text-high-emphasis">{{ formatNumber(log.credit) }}</div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_document_ref') }}</div>
                    <div class="text-body-2 font-weight-medium">
                      <audit-safe-value :value="log.document_ref" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                    </div>
                  </v-col>
                  <v-col cols="6" sm="3">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_document_date') }}</div>
                    <div class="text-body-2 font-weight-medium">{{ log.document_date || '—' }}</div>
                  </v-col>

                  <v-col cols="12">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_label') }}</div>
                    <div class="text-body-2">
                      <audit-safe-value :value="log.label" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                    </div>
                  </v-col>

                  <v-col v-if="log.justification" cols="12">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_justification') }}</div>
                    <div class="text-body-2">
                      <audit-safe-value :value="log.justification" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                    </div>
                  </v-col>

                  <v-col v-if="log.lettrage_code || log.reversed_entry_number || log.currency_code" cols="12" class="pt-2 border-t mt-2">
                    <div class="d-flex flex-wrap ga-4 text-caption">
                      <div v-if="log.lettrage_code">
                        <span class="text-medium-emphasis">{{ $t('audit_field_lettrage') }}:</span>
                        <strong class="ml-1">{{ log.lettrage_code }} ({{ log.lettrage_date || '—' }})</strong>
                      </div>
                      <div v-if="log.reversed_entry_number">
                        <span class="text-medium-emphasis">{{ $t('audit_field_reversed_entry') }}:</span>
                        <strong class="ml-1">{{ log.reversed_fiscal_year }} / #{{ log.reversed_entry_number }}</strong>
                      </div>
                      <div v-if="log.currency_code">
                        <span class="text-medium-emphasis">{{ $t('audit_field_currency') }}:</span>
                        <strong class="ml-1">{{ log.currency_code }} {{ formatNumber(log.currency_amount) }}</strong>
                      </div>
                    </div>
                  </v-col>
                </v-row>
              </v-card-text>
            </v-card>
          </template>

          <!-- D. AI TOOL CALLS -->
          <template v-else-if="effectiveSource === 'ai_tool_calls'">
            <v-card variant="outlined" class="rounded-xl mb-4" elevation="0">
              <v-card-text class="pa-4">
                <div class="text-subtitle-2 font-weight-bold mb-3 d-flex align-center ga-2">
                  <v-icon size="18" color="#7B1FA2">mdi-console-line</v-icon>
                  <span>{{ $t('audit_section_tool_metadata') }}</span>
                </div>
                <v-row dense>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_tool_name') }}</div>
                    <div class="text-body-2 font-weight-bold">{{ log.tool_name || '—' }}</div>
                  </v-col>
                  <v-col cols="6" sm="3" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_model_id') }}</div>
                    <div class="text-body-2">{{ log.model_id || '—' }}</div>
                  </v-col>
                  <v-col cols="6" sm="3" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_duration_rows') }}</div>
                    <div class="text-body-2">
                      {{ log.duration_ms !== null && log.duration_ms !== undefined ? `${formatInteger(log.duration_ms)} ms` : '—' }}
                      <span v-if="log.row_count !== null && log.row_count !== undefined"> • {{ formatInteger(log.row_count) }}</span>
                    </div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_agent_run_id') }}</div>
                    <div class="text-caption audit-mono audit-break-word">{{ log.agent_run_id || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_tool_call_id') }}</div>
                    <div class="text-caption audit-mono audit-break-word">{{ log.tool_call_id || '—' }}</div>
                  </v-col>
                  <v-col cols="12" sm="6" md="4">
                    <div class="text-caption text-medium-emphasis">{{ $t('audit_field_required_permissions') }}</div>
                    <div class="text-body-2">
                      <audit-safe-value :value="log.required_permissions" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                    </div>
                  </v-col>
                </v-row>
              </v-card-text>
            </v-card>

            <v-card variant="outlined" class="rounded-xl mb-2" elevation="0">
              <v-card-text class="pa-4 d-flex flex-column ga-3">
                <div v-if="log.arguments !== undefined && log.arguments !== null">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">{{ $t('audit_field_arguments') }}</div>
                  <div class="pa-3 rounded-lg border audit-payload-box">
                    <audit-safe-value :value="log.arguments" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
                <div v-if="log.result_summary !== undefined && log.result_summary !== null">
                  <div class="text-caption font-weight-bold text-medium-emphasis mb-1">{{ $t('audit_field_result_summary') }}</div>
                  <div class="pa-3 rounded-lg border audit-payload-box">
                    <audit-safe-value :value="log.result_summary" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
                <div v-if="log.error_message">
                  <div class="text-caption font-weight-bold text-error mb-1">{{ $t('audit_field_error_message') }}</div>
                  <div class="pa-3 rounded-lg border audit-error-box">
                    <audit-safe-value :value="log.error_message" :locale="intlLocale" :redacted-label="$t('audit_redacted_value')" />
                  </div>
                </div>
              </v-card-text>
            </v-card>
          </template>
        </template>
      </v-card-text>

      <!-- Strictly Read-Only Footer (Close only — zero edit/delete/export controls) -->
      <v-divider />
      <v-card-actions class="pa-4 d-flex align-center justify-space-between">
        <v-chip size="x-small" variant="tonal" color="#7B1FA2" prepend-icon="mdi-eye-outline" class="font-weight-bold">
          {{ $t('audit_readonly_badge') }}
        </v-chip>
        <v-btn
          variant="tonal"
          color="#7B1FA2"
          rounded="pill"
          size="small"
          class="text-none font-weight-bold px-5"
          @click="$emit('close')"
        >
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import { h, resolveComponent } from 'vue';
import { REDACTED_SENTINEL } from '@/stores/AuditLogs';

/**
 * XSS-safe recursive renderer for audit metadata, JSON objects, arrays, and [REDACTED] sentinels.
 * All strings are rendered as plain Vue text nodes (never raw HTML).
 */
const AuditSafeValue = {
  name: 'AuditSafeValue',
  props: {
    value: { default: null },
    locale: { type: String, default: 'en-US' },
    redactedLabel: { type: String, default: 'Redacted' },
    depth: { type: Number, default: 0 },
  },
  render() {
    const val = this.value;

    if (val === null || val === undefined || val === '') {
      return h('span', { class: 'text-medium-emphasis' }, '—');
    }

    if (val === REDACTED_SENTINEL) {
      return h(
        resolveComponent('v-chip'),
        {
          size: 'x-small',
          color: '#7B1FA2',
          variant: 'tonal',
          'prepend-icon': 'mdi-shield-lock-outline',
          class: 'font-weight-bold audit-redacted-chip',
        },
        { default: () => this.redactedLabel }
      );
    }

    if (typeof val === 'boolean') {
      return h(
        resolveComponent('v-chip'),
        {
          size: 'x-small',
          color: val ? 'success' : 'error',
          variant: 'tonal',
          class: 'font-weight-bold',
        },
        { default: () => (val ? 'true' : 'false') }
      );
    }

    if (typeof val === 'number') {
      const formatted = Number.isFinite(val)
        ? new Intl.NumberFormat(this.locale, { maximumFractionDigits: 4 }).format(val)
        : String(val);
      return h('span', { class: 'font-weight-medium' }, formatted);
    }

    if (Array.isArray(val)) {
      if (val.length === 0) {
        return h('span', { class: 'text-medium-emphasis' }, '[]');
      }
      if (this.depth >= 6) {
        return h('span', { class: 'text-medium-emphasis' }, `[${val.length}]`);
      }
      return h(
        'div',
        { class: 'd-flex flex-column ga-1' },
        val.map((item, idx) =>
          h('div', { key: idx, class: 'd-flex align-start ga-2' }, [
            h('span', { class: 'text-caption text-medium-emphasis audit-mono' }, `[${idx}]`),
            h('div', { class: 'flex-grow-1 audit-break-word' }, [
              h(AuditSafeValue, {
                value: item,
                locale: this.locale,
                redactedLabel: this.redactedLabel,
                depth: this.depth + 1,
              }),
            ]),
          ])
        )
      );
    }

    if (typeof val === 'object') {
      const entries = Object.entries(val);
      if (entries.length === 0) {
        return h('span', { class: 'text-medium-emphasis' }, '{}');
      }
      if (this.depth >= 6) {
        return h('span', { class: 'text-medium-emphasis' }, `{${entries.length}}`);
      }
      return h(
        'div',
        { class: 'd-flex flex-column ga-1' },
        entries.map(([k, v]) =>
          h('div', { key: k, class: 'd-flex align-start ga-2 flex-wrap' }, [
            h('span', { class: 'text-caption font-weight-bold text-medium-emphasis audit-mono' }, `${k}:`),
            h('div', { class: 'flex-grow-1 audit-break-word' }, [
              h(AuditSafeValue, {
                value: v,
                locale: this.locale,
                redactedLabel: this.redactedLabel,
                depth: this.depth + 1,
              }),
            ]),
          ])
        )
      );
    }

    return h('span', { class: 'audit-break-word' }, String(val));
  },
};

export default {
  name: 'AuditDetailDialog',
  components: {
    AuditSafeValue,
  },
  props: {
    open: {
      type: Boolean,
      default: false,
    },
    source: {
      type: String,
      default: '',
    },
    log: {
      type: Object,
      default: null,
    },
    loading: {
      type: Boolean,
      default: false,
    },
    error: {
      type: String,
      default: null,
    },
    locale: {
      type: String,
      default: 'en',
    },
  },
  emits: ['close', 'retry'],
  computed: {
    effectiveSource() {
      return this.log?.source || this.source || '';
    },
    intlLocale() {
      const code = String(this.locale || this.$i18n?.locale || 'en').slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },
    actorDisplay() {
      if (!this.log) return '—';
      if (this.log.actor_name === REDACTED_SENTINEL) return this.$t('audit_redacted_value');
      return this.log.actor_name || this.$t('audit_system_actor');
    },
    generalAuditSummaryText() {
      const summary = this.log?.summary;
      if (!summary) return '—';
      if (typeof summary === 'string') return summary || '—';
      if (typeof summary === 'object') {
        const count = Number(summary.changed_count ?? 0);
        if (!Number.isFinite(count) || count <= 0) return '—';
        const keys = Array.isArray(summary.changed_keys)
          ? summary.changed_keys
              .filter((k) => k !== null && k !== undefined && String(k).trim() !== '')
              .map(String)
          : [];
        if (keys.length > 0) {
          return this.$t('audit_changed_fields_summary', {
            count,
            keys: keys.join(', '),
          });
        }
        if (this.$te && this.$te('audit_changed_fields_count')) {
          return this.$t('audit_changed_fields_count', { count });
        }
        return this.$t('audit_changed_fields_summary', {
          count,
          keys: '—',
        });
      }
      return '—';
    },
    primaryStatusLabel() {
      const log = this.log;
      if (!log) return '—';
      return log.action || log.result_status || log.event_type || log.status || '—';
    },
    statusBadgeColor() {
      const raw = String(this.primaryStatusLabel || '').toLowerCase();
      if (['created', 'executed', 'succeeded', 'success', 'validated', 'completed'].includes(raw)) {
        return 'success';
      }
      if (['updated', 'draft', 'pending', 'proposed'].includes(raw)) {
        return 'warning';
      }
      if (['deleted', 'failed', 'error', 'rejected', 'denied', 'reversed'].includes(raw)) {
        return 'error';
      }
      return '#7B1FA2';
    },
    hasValuesPayload() {
      return Boolean(this.log?.old_values || this.log?.new_values);
    },
    diffEntries() {
      const oldVals = (this.log?.old_values && typeof this.log.old_values === 'object') ? this.log.old_values : {};
      const newVals = (this.log?.new_values && typeof this.log.new_values === 'object') ? this.log.new_values : {};
      const keys = Array.from(new Set([...Object.keys(oldVals), ...Object.keys(newVals)]));
      return keys.map((key) => ({
        key,
        oldVal: Object.prototype.hasOwnProperty.call(oldVals, key) ? oldVals[key] : null,
        newVal: Object.prototype.hasOwnProperty.call(newVals, key) ? newVals[key] : null,
      }));
    },
    hasDiffPairs() {
      return this.diffEntries.length > 0;
    },
  },
  methods: {
    onDialogToggle(val) {
      if (!val) {
        this.$emit('close');
      }
    },
    translateError(err) {
      if (this.$te && this.$te(err)) return this.$t(err);
      return String(err || this.$t('audit_error_generic'));
    },
    formatDateTime(val) {
      if (!val) return '—';
      const d = new Date(val);
      if (Number.isNaN(d.getTime())) return String(val);
      return new Intl.DateTimeFormat(this.intlLocale, {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      }).format(d);
    },
    formatNumber(val) {
      if (val === null || val === undefined || val === '') return '—';
      const num = Number(val);
      if (!Number.isFinite(num)) return String(val);
      return new Intl.NumberFormat(this.intlLocale, {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
      }).format(num);
    },
    formatInteger(val) {
      if (val === null || val === undefined || val === '') return '—';
      const num = Number(val);
      if (!Number.isFinite(num)) return String(val);
      return new Intl.NumberFormat(this.intlLocale, {
        maximumFractionDigits: 0,
      }).format(num);
    },
  },
};
</script>

<style scoped>
.audit-detail-hero {
  background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 45%, #AB47BC 100%);
}

.audit-detail-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.audit-meta-tile {
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
}

.audit-diff-row {
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}

.audit-diff-old {
  background: rgba(244, 67, 54, 0.07);
  border: 1px dashed rgba(244, 67, 54, 0.25);
}

.audit-diff-new {
  background: rgba(76, 175, 80, 0.07);
  border: 1px solid rgba(76, 175, 80, 0.25);
}

.audit-payload-box {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-color: rgba(var(--v-theme-on-surface), 0.08) !important;
}

.audit-error-box {
  background: rgba(244, 67, 54, 0.06);
  border-color: rgba(244, 67, 54, 0.24) !important;
}

.audit-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.audit-break-word {
  word-break: break-word;
  overflow-wrap: anywhere;
}
</style>
