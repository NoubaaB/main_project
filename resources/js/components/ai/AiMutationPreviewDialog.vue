<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 940"
    :width="isCompactViewport ? '100%' : '95vw'"
    scrollable
    persistent
    :z-index="2660"
    content-class="ai-mutation-preview-dialog-content"
    @update:model-value="handleDialogToggle"
  >
    <v-card
      class="ai-dialog-surface ai-mut-modal d-flex flex-column overflow-hidden elevation-10"
      :class="[
        isDark ? 'v-theme--dark ai-mut-modal--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0 ai-mut-modal--fullscreen' : 'rounded-xl',
        {
          'ai-mut-modal--charges': isChargesProposal,
          'ai-mut-modal--production': isProductionProposal,
          'ai-mut-modal--shippings': isShippingProposal,
          'ai-mut-modal--data-entry': isDataEntryProposal,
          'ai-mut-modal--soft-delete': isSoftDeleteProposal,
          'ai-mut-modal--restore': isRestoreProposal,
        },
      ]"
      :dir="isRtl ? 'rtl' : 'auto'"
    >
      <!-- Sticky Header Hero (Charge #0D47A1..#42A5F5, Production #00695C..#26A69A, Shipping #372e7d..#6c66bb, Soft Delete Amber/Rose, Restore Emerald, or AI #1565C0..#42A5F5) -->
      <div
        class="ai-dialog-header ai-mut-hero flex-shrink-0"
        :class="{
          'ai-mut-hero--charges': isChargesProposal,
          'ai-mut-hero--production': isProductionProposal,
          'ai-mut-hero--shippings': isShippingProposal,
          'ai-mut-hero--data-entry': isDataEntryProposal,
          'ai-mut-hero--soft-delete': isSoftDeleteProposal,
          'ai-mut-hero--restore': isRestoreProposal,
        }"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="ai-mut-hero-icon flex-shrink-0">
              <v-icon size="24" color="white">
                {{ isSoftDeleteProposal
                  ? 'mdi-trash-can-outline'
                  : (isRestoreProposal
                      ? 'mdi-restore'
                      : (isDataEntryProposal
                          ? 'mdi-database-import-outline'
                          : (isProductionProposal ? 'mdi-factory' : (isShippingProposal ? 'mdi-truck-fast-outline' : (isChargesProposal ? 'mdi-truck-check-outline' : 'mdi-shield-check-outline'))))) }}
              </v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <span class="ai-mut-hero-title text-truncate">
                  {{ isSoftDeleteProposal
                    ? $t('ai_mutation_trash_soft_delete_title')
                    : (isRestoreProposal
                        ? $t('ai_mutation_trash_restore_title')
                        : (isDataEntryProposal ? $t('ai_mutation_data_entry_title') : $t('ai_mutation_preview_title'))) }}
                </span>

                <!-- Recoverable Reassurance Chip for Soft Delete -->
                <v-chip
                  v-if="isSoftDeleteProposal"
                  size="x-small"
                  color="white"
                  variant="flat"
                  class="font-weight-bold"
                  style="color: #B45309;"
                >
                  <v-icon start size="12" color="#B45309">mdi-restore-alert</v-icon>
                  {{ $t('ai_mutation_trash_recoverable_badge') }}
                </v-chip>

                <!-- Module Chip -->
                <v-chip
                  v-if="proposal?.module_key"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">mdi-view-grid-outline</v-icon>
                  {{ proposal.module_key }}
                </v-chip>

                <!-- Data Entry Header Chips: Target Table, Operation, Source Type, Duplicate Policy, Synthetic, Rolled Back -->
                <template v-if="isDataEntryProposal && dataEntryBatch">
                  <v-chip
                    v-if="dataEntryBatch.target_table"
                    size="x-small"
                    color="white"
                    variant="flat"
                    class="font-weight-bold ai-mut-mono"
                    style="color: #0D47A1;"
                    dir="ltr"
                  >
                    <v-icon start size="12">mdi-table</v-icon>
                    {{ dataEntryBatch.target_table }}
                  </v-chip>

                  <v-chip
                    v-if="dataEntryBatch.operation_type"
                    size="x-small"
                    color="white"
                    variant="outlined"
                    class="font-weight-bold text-white"
                    style="border-color: rgba(255, 255, 255, 0.45);"
                  >
                    {{ dataEntryOperationLabel }}
                  </v-chip>

                  <v-chip
                    v-if="dataEntryBatch.source_type"
                    size="x-small"
                    color="white"
                    variant="tonal"
                    class="font-weight-bold text-white"
                  >
                    <v-icon start size="12">mdi-file-delimited-outline</v-icon>
                    {{ dataEntrySourceLabel }}
                  </v-chip>

                  <v-chip
                    v-if="dataEntryBatch.duplicate_policy"
                    size="x-small"
                    color="white"
                    variant="outlined"
                    class="font-weight-bold text-white"
                    style="border-color: rgba(255, 255, 255, 0.45);"
                  >
                    <v-icon start size="12">mdi-content-duplicate</v-icon>
                    {{ dataEntryDuplicateLabel }}
                  </v-chip>

                  <v-chip
                    v-if="dataEntryBatch.is_synthetic"
                    size="x-small"
                    color="#f59e0b"
                    variant="flat"
                    class="font-weight-bold text-white"
                  >
                    <v-icon start size="12">mdi-flask-outline</v-icon>
                    {{ $t('ai_mutation_data_entry_synthetic_badge') }}
                  </v-chip>

                  <v-chip
                    v-if="dataEntryBatchStatus === 'rolled_back'"
                    size="x-small"
                    color="#ef4444"
                    variant="flat"
                    class="font-weight-bold text-white"
                  >
                    <v-icon start size="12">mdi-undo-variant</v-icon>
                    {{ $t('ai_mutation_data_entry_rolled_back_badge') }}
                  </v-chip>
                </template>

                <!-- Action / Operation Chip -->
                <v-chip
                  v-else-if="proposal?.action_name || proposal?.operation_type"
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold text-white"
                  style="border-color: rgba(255, 255, 255, 0.45);"
                >
                  {{ proposal?.action_name || proposal?.operation_type }}
                </v-chip>

                <!-- Risk Level Chip -->
                <v-chip
                  v-if="proposal?.risk_level"
                  size="x-small"
                  :color="riskColor"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">{{ riskIcon }}</v-icon>
                  {{ riskLabel }}
                </v-chip>

                <!-- Bulk Badge -->
                <v-chip
                  v-if="proposal?.is_bulk"
                  size="x-small"
                  color="amber-darken-2"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">mdi-layers-triple-outline</v-icon>
                  {{ $t('ai_mutation_bulk_badge', { count: proposal?.target_count ?? 0 }) }}
                </v-chip>
              </div>

              <div class="d-flex align-center ga-2 flex-wrap mt-1">
                <span class="text-caption text-white" style="opacity: 0.88;">
                  {{ isDataEntryProposal ? $t('ai_mutation_data_entry_subtitle') : $t('ai_mutation_preview_subtitle') }}
                </span>

                <!-- Lifecycle Status Chip -->
                <v-chip
                  v-if="proposal?.status"
                  size="x-small"
                  :color="statusChipColor"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  {{ statusLabel }}
                </v-chip>

                <!-- Audit Ref Chip (if present) -->
                <v-chip
                  v-if="resolvedAuditRef"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white ai-mut-mono"
                >
                  <v-icon start size="12">mdi-file-document-check-outline</v-icon>
                  {{ resolvedAuditRef }}
                </v-chip>

                <!-- Live Expiry Countdown Timer -->
                <v-chip
                  v-if="proposal?.expires_at && !isTerminalResultStatus"
                  size="x-small"
                  :color="isExpired ? 'error' : 'white'"
                  :variant="isExpired ? 'flat' : 'tonal'"
                  class="font-weight-bold text-white ai-mut-timer-chip"
                >
                  <v-icon start size="12">{{ isExpired ? 'mdi-timer-off-outline' : 'mdi-timer-sand' }}</v-icon>
                  {{ expiryDisplay }}
                </v-chip>
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-1 flex-shrink-0">
            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              color="white"
              class="ai-mut-btn"
              :disabled="isBusy"
              :title="$t('close')"
              :aria-label="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>
      </div>

      <!-- Scrollable Body -->
      <v-card-text class="ai-dialog-body ai-scroll-pane ai-mut-body pa-4 pa-sm-5">
        <!-- Dynamic Safety Banner: Soft Delete / Restore / Data Entry Engine / Stage 4F / 4E / 4D / 4B / 4A -->
        <v-alert
          v-if="proposal?.executable && isSoftDeleteProposal"
          color="#D97706"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-trash-can-outline"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--soft-delete"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_trash_soft_delete_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_trash_soft_delete_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable && isRestoreProposal"
          color="#10B981"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-restore"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--restore"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_trash_restore_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_trash_restore_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable && isDataEntryProposal"
          color="#42A5F5"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-database-import-outline"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--data-entry"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_data_entry_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_data_entry_subtitle') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable && isShippingProposal"
          color="#4643a0"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-truck-fast-outline"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--shippings"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_shipping_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_shipping_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable && isProductionProposal"
          color="#00897B"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-factory"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--production"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_production_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_production_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable && isChargesProposal"
          color="#42A5F5"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-truck-check-outline"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--charges"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_charges_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_charges_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else-if="proposal?.executable"
          color="#2563EB"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-shield-check-outline"
          class="mb-3 ai-mut-stage-banner ai-mut-stage-banner--4b"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_stage_4b_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_stage_4b_banner_desc') }}
          </div>
        </v-alert>

        <v-alert
          v-else
          color="#42A5F5"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-shield-lock-outline"
          class="mb-3 ai-mut-stage-banner"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_stage_4a_banner_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_stage_4a_banner_desc') }}
          </div>
        </v-alert>

        <!-- Kill Switch Warning Alert when AI_MUTATIONS_ENABLED=false -->
        <v-alert
          v-if="!mutationEnabled"
          color="warning"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-power-plug-off-outline"
          class="mb-3"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_kill_switch_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_kill_switch_desc') }}
          </div>
        </v-alert>

        <!-- Execution Not Allowed Alert (confirmed executable proposal, but user/server lacks execution permission) -->
        <v-alert
          v-else-if="proposal?.executable && statusValue === 'confirmed' && !executionAllowed"
          color="warning"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-shield-account-outline"
          class="mb-3"
        >
          <div class="font-weight-bold text-body-2">
            {{ $t('ai_mutation_execution_not_allowed_title') }}
          </div>
          <div class="text-caption mt-1">
            {{ $t('ai_mutation_execution_not_allowed_desc') }}
          </div>
        </v-alert>

        <!-- Server / Validation Error Alert -->
        <v-alert
          v-if="errorMessage"
          color="error"
          variant="tonal"
          rounded="lg"
          density="comfortable"
          icon="mdi-alert-circle-outline"
          class="mb-3"
        >
          <span class="text-body-2 font-weight-medium">{{ errorMessage }}</span>
        </v-alert>

        <template v-if="proposal">
          <!-- Authoritative Result Panel (executed / queued / conflict / failed) -->
          <div
            v-if="showResultPanel"
            class="ai-mut-result-panel rounded-xl border pa-4 mb-4"
            :class="`ai-mut-result-panel--${resultPanelVariant}`"
          >
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="d-flex align-center ga-2 min-w-0">
                <v-avatar size="30" rounded="lg" :color="resultPanelColor" variant="tonal">
                  <v-icon size="18" :color="resultPanelColor">{{ resultPanelIcon }}</v-icon>
                </v-avatar>
                <div class="min-w-0">
                  <div class="text-body-2 font-weight-bold">
                    {{ resultPanelTitle }}
                  </div>
                  <div v-if="resolvedAuditRef" class="text-caption text-medium-emphasis ai-mut-mono">
                    {{ $t('ai_mutation_audit_ref') }}: <strong>{{ resolvedAuditRef }}</strong>
                  </div>
                </div>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <template v-if="statusValue === 'executed' && isTrashProposal">
                  <v-btn
                    v-if="canRollbackTrashProposal"
                    :color="isSoftDeleteProposal ? '#10B981' : '#D97706'"
                    variant="tonal"
                    size="small"
                    rounded="pill"
                    prepend-icon="mdi-undo-variant"
                    class="text-none font-weight-bold px-3"
                    :loading="rollingBackTrash"
                    :disabled="isBusy || rollingBackTrash"
                    @click="handleRollbackTrashProposal"
                  >
                    {{ $t('ai_mutation_trash_rollback_btn') }}
                  </v-btn>
                  <v-btn
                    v-if="trashModuleRoute"
                    :color="proposalAccentColor"
                    variant="flat"
                    size="small"
                    rounded="pill"
                    prepend-icon="mdi-open-in-new"
                    class="text-none text-white font-weight-bold px-4"
                    @click="emit('navigate', trashModuleRoute)"
                  >
                    {{ $t('ai_mutation_trash_open_module_btn') }}
                  </v-btn>
                </template>
                <v-btn
                  v-else-if="statusValue === 'executed' && isShippingProposal"
                  color="#4643a0"
                  variant="flat"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-truck-fast-outline"
                  class="text-none text-white font-weight-bold px-4"
                  @click="emit('navigate', '/shippings')"
                >
                  {{ $t('ai_mutation_shipping_open_btn') }}
                </v-btn>
                <v-btn
                  v-else-if="statusValue === 'executed' && isProductionProposal"
                  color="#00897B"
                  variant="flat"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-factory"
                  class="text-none text-white font-weight-bold px-4"
                  @click="emit('navigate', '/production')"
                >
                  {{ $t('ai_mutation_production_open_btn') }}
                </v-btn>
                <v-btn
                  v-else-if="statusValue === 'executed' && isChargesProposal"
                  color="#42A5F5"
                  variant="flat"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-truck-outline"
                  class="text-none text-white font-weight-bold px-4"
                  @click="emit('navigate', '/charges')"
                >
                  {{ $t('ai_mutation_charges_open_btn') }}
                </v-btn>
                <v-btn
                  v-else-if="statusValue === 'executed' && isDataEntryProposal"
                  color="#42A5F5"
                  variant="tonal"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-refresh"
                  class="text-none font-weight-bold px-3"
                  :loading="dataEntryRefreshLoading"
                  @click="handleRefreshDataEntryBatch"
                >
                  {{ $t('ai_mutation_refresh_status_btn') }}
                </v-btn>
                <v-btn
                  v-else-if="statusValue === 'executed'"
                  color="#2563EB"
                  variant="flat"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-cog-outline"
                  class="text-none text-white font-weight-bold px-4"
                  @click="emit('navigate', '/spare-parts')"
                >
                  {{ $t('ai_mutation_open_spare_parts_btn') }}
                </v-btn>
                <v-btn
                  v-else-if="statusValue === 'queued' || statusValue === 'conflict'"
                  :color="proposalAccentColor"
                  variant="tonal"
                  size="small"
                  rounded="pill"
                  prepend-icon="mdi-refresh"
                  class="text-none font-weight-bold px-3"
                  :loading="isBusy"
                  @click="emit('refresh', proposal.uuid)"
                >
                  {{ $t('ai_mutation_refresh_status_btn') }}
                </v-btn>
              </div>
            </div>

            <div v-if="resultSummaryMessage" class="text-body-2 mb-2">
              {{ resultSummaryMessage }}
            </div>

            <!-- Timestamps & Verified Outcome Chips -->
            <div class="d-flex flex-wrap ga-2 mt-2">
              <v-chip
                v-if="proposal.confirmed_at"
                size="x-small"
                :color="dialogControlColor"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="12">mdi-check-circle-outline</v-icon>
                {{ $t('ai_mutation_confirmed_at_label') }}: {{ formatDateTime(proposal.confirmed_at) }}
              </v-chip>
              <v-chip
                v-if="resolvedExecutedAt"
                size="x-small"
                color="success"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="12">mdi-clock-check-outline</v-icon>
                {{ $t('ai_mutation_executed_at_label') }}: {{ formatDateTime(resolvedExecutedAt) }}
              </v-chip>
              <v-chip
                v-if="resolvedQueuedAt"
                size="x-small"
                :color="proposalAccentColor"
                variant="tonal"
                class="font-weight-medium"
              >
                <v-icon start size="12">mdi-clock-fast</v-icon>
                {{ $t('ai_mutation_queued_at_label') }}: {{ formatDateTime(resolvedQueuedAt) }}
              </v-chip>
              <v-chip
                v-if="resolvedMovementRef"
                size="x-small"
                :color="proposalAccentColor"
                variant="outlined"
                class="font-weight-bold ai-mut-mono"
                dir="ltr"
              >
                <v-icon start size="12">mdi-swap-horizontal</v-icon>
                {{ resolvedMovementRef }}
              </v-chip>
              <v-chip
                v-if="resolvedAffectedCount !== null"
                size="x-small"
                :color="dialogControlColor"
                variant="tonal"
                class="font-weight-bold"
              >
                {{ $t('ai_mutation_affected_count') }}: {{ formatNum(resolvedAffectedCount) }}
              </v-chip>
            </div>
          </div>

          <!-- preview_summary.validation_errors Alert -->
          <v-alert
            v-if="previewValidationErrors.length > 0"
            color="error"
            variant="tonal"
            rounded="lg"
            density="compact"
            icon="mdi-alert-circle-outline"
            class="mb-4"
          >
            <div class="text-caption font-weight-bold mb-1">
              {{ $t('ai_mutation_validation_errors_title') }}
            </div>
            <ul class="pl-4 ma-0 text-caption">
              <li v-for="(errTxt, eIdx) in previewValidationErrors" :key="'mut-val-err-' + eIdx">
                {{ errTxt }}
              </li>
            </ul>
          </v-alert>

          <!-- Proposal Integrity & Domain Metadata Grid -->
          <div class="ai-mut-meta-grid mb-4">
            <!-- Proposal Hash Chip with Full Tooltip -->
            <div class="ai-mut-meta-card rounded-lg border pa-3">
              <div class="text-caption text-medium-emphasis mb-1 d-flex align-center ga-1">
                <v-icon size="14" :color="dialogControlColor">mdi-pound-box-outline</v-icon>
                <span>{{ $t('ai_mutation_proposal_hash') }}</span>
              </div>
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-tooltip location="top" max-width="460">
                  <template #activator="{ props: tooltipProps }">
                    <v-chip
                      v-bind="tooltipProps"
                      size="small"
                      :color="dialogControlColor"
                      variant="tonal"
                      class="font-weight-bold ai-mut-mono"
                    >
                      <v-icon start size="13">mdi-fingerprint</v-icon>
                      {{ truncatedHash }}
                    </v-chip>
                  </template>
                  <span class="ai-mut-mono text-caption">{{ proposal.proposal_hash || '—' }}</span>
                </v-tooltip>

                <v-btn
                  v-if="proposal.proposal_hash"
                  size="x-small"
                  variant="text"
                  :color="dialogControlColor"
                  :icon="hashCopied ? 'mdi-check' : 'mdi-content-copy'"
                  :title="$t('ai_mutation_copy_hash')"
                  @click="copyProposalHash"
                />
              </div>
            </div>

            <!-- Domain Service Metadata -->
            <div class="ai-mut-meta-card rounded-lg border pa-3">
              <div class="text-caption text-medium-emphasis mb-1 d-flex align-center ga-1">
                <v-icon size="14" :color="dialogControlColor">mdi-cog-outline</v-icon>
                <span>{{ $t('ai_mutation_domain_service') }}</span>
              </div>
              <div class="text-body-2 font-weight-bold text-truncate" :title="proposal.domain_service">
                {{ proposal.domain_service || '—' }}
              </div>
              <div class="text-caption text-medium-emphasis ai-mut-mono text-truncate" :title="proposal.uuid">
                {{ $t('ai_mutation_proposal_uuid') }}: {{ proposal.uuid }}
              </div>
            </div>

            <!-- Target Count & Operation Type -->
            <div class="ai-mut-meta-card rounded-lg border pa-3">
              <div class="text-caption text-medium-emphasis mb-1 d-flex align-center ga-1">
                <v-icon size="14" :color="dialogControlColor">mdi-bullseye-arrow</v-icon>
                <span>{{ $t('ai_mutation_target_count') }}</span>
              </div>
              <div class="d-flex align-center ga-2">
                <span class="text-h6 font-weight-bold" :style="{ color: dialogControlColor }">
                  {{ formatNum(proposal.target_count ?? 0) }}
                </span>
                <v-chip
                  v-if="proposal.operation_type"
                  size="x-small"
                  :color="dialogControlColor"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  {{ proposal.operation_type }}
                </v-chip>
              </div>
            </div>
          </div>

          <!-- Confirmation Requirements Chips -->
          <div class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" :color="dialogControlColor">mdi-shield-key-outline</v-icon>
              <span>{{ $t('ai_mutation_requirements_title') }}</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <v-chip size="x-small" :color="dialogControlColor" variant="tonal" class="font-weight-bold">
                <v-icon start size="12">mdi-account-lock-outline</v-icon>
                {{ $t('ai_mutation_req_owner_only') }}
              </v-chip>
              <v-chip size="x-small" :color="dialogControlColor" variant="tonal" class="font-weight-bold">
                <v-icon start size="12">mdi-checkbox-marked-outline</v-icon>
                {{ $t('ai_mutation_req_checkbox') }}
              </v-chip>
              <v-chip
                v-if="proposal.requires_challenge"
                size="x-small"
                color="warning"
                variant="tonal"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-shield-key-outline</v-icon>
                {{ $t('ai_mutation_req_challenge') }}
              </v-chip>
              <v-chip
                v-if="proposal.duplicate_policy"
                size="x-small"
                :color="proposalAccentColor"
                variant="outlined"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-content-duplicate</v-icon>
                {{ $t('ai_mutation_req_duplicate_policy', { policy: proposal.duplicate_policy }) }}
              </v-chip>
              <v-chip
                v-if="proposal.atomicity_mode"
                size="x-small"
                :color="proposalAccentColor"
                variant="outlined"
                class="font-weight-bold"
              >
                <v-icon start size="12">mdi-atom</v-icon>
                {{ $t('ai_mutation_req_atomicity_mode', { mode: proposal.atomicity_mode }) }}
              </v-chip>
            </div>
          </div>

          <!-- Governed Soft Delete / Trash Restore Preview Card (Summary Chips + Responsive Desktop Table / Mobile Cards) -->
          <div v-if="isTrashProposal" class="mb-4">
            <div
              class="ai-mut-trash-card rounded-xl border pa-3 pa-sm-4"
              :class="isRestoreProposal ? 'ai-mut-trash-card--restore' : 'ai-mut-trash-card--soft-delete'"
            >
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="text-caption font-weight-bold d-flex align-center ga-2">
                  <v-icon size="17" :color="proposalAccentColor">
                    {{ isRestoreProposal ? 'mdi-restore' : 'mdi-trash-can-outline' }}
                  </v-icon>
                  <span>{{ $t('ai_mutation_trash_preview_rows_title') }}</span>
                </div>
                <v-chip
                  v-if="isSoftDeleteProposal"
                  size="x-small"
                  color="#D97706"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-restore-alert</v-icon>
                  {{ $t('ai_mutation_trash_recoverable_badge') }}
                </v-chip>
              </div>

              <!-- Summary Chips: Entity, Count, Affected Dates, Total Amount -->
              <div class="d-flex align-center flex-wrap ga-2 mb-3">
                <v-chip
                  v-if="trashEntityLabel"
                  size="small"
                  :color="proposalAccentColor"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="14">mdi-table</v-icon>
                  {{ $t('ai_mutation_trash_entity_label') }}: {{ trashEntityLabel }}
                </v-chip>
                <v-chip
                  size="small"
                  :color="proposalAccentColor"
                  variant="tonal"
                  class="font-weight-bold ai-mut-mono"
                >
                  <v-icon start size="14">mdi-layers-triple-outline</v-icon>
                  {{ $t('ai_mutation_target_count') }}: {{ trashTargetCount }}
                </v-chip>
                <v-chip
                  v-if="trashAffectedDatesLabel"
                  size="small"
                  :color="proposalAccentColor"
                  variant="outlined"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="14">mdi-calendar-range</v-icon>
                  {{ $t('ai_mutation_trash_dates_label') }}: {{ trashAffectedDatesLabel }}
                </v-chip>
                <v-chip
                  v-if="trashTotalAmount !== null"
                  size="small"
                  :color="proposalAccentColor"
                  variant="tonal"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="14">mdi-cash-multiple</v-icon>
                  {{ $t('ai_mutation_trash_total_amount') }}: {{ formatTrashAmount(trashTotalAmount) }} {{ trashCurrency }}
                </v-chip>
              </div>

              <div v-if="trashSummaryText" class="text-body-2 mb-3">
                {{ trashSummaryText }}
              </div>

              <!-- Mobile Stacked Cards (< 640px) -->
              <div v-if="trashPreviewRows.length > 0 && isCompactViewport" class="d-flex flex-column ga-2">
                <div
                  v-for="(row, rIdx) in trashPreviewRows"
                  :key="'trash-m-' + (row.id ?? rIdx)"
                  class="ai-mut-trash-mobile-card rounded-lg border pa-3"
                >
                  <div class="d-flex align-center justify-space-between ga-2 mb-1">
                    <span class="text-caption font-weight-bold ai-mut-mono" dir="ltr">#{{ row.id ?? '—' }}</span>
                    <span v-if="row.date" class="text-caption text-medium-emphasis ai-mut-mono" dir="ltr">{{ row.date }}</span>
                  </div>
                  <div class="text-body-2 font-weight-semibold text-truncate mb-1">
                    {{ row.label || '—' }}
                  </div>
                  <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption">
                    <span v-if="row.amount !== null" class="font-weight-bold ai-mut-mono" dir="ltr">
                      {{ formatTrashAmount(row.amount) }} {{ row.currency || trashCurrency }}
                    </span>
                    <span v-if="isRestoreProposal && row.deleted_at" class="text-medium-emphasis ai-mut-mono" dir="ltr">
                      {{ $t('ai_mutation_trash_deleted_at') }}: {{ formatDateTime(row.deleted_at) }}
                    </span>
                  </div>
                </div>
              </div>

              <!-- Desktop Sticky-Header Table -->
              <div v-else-if="trashPreviewRows.length > 0" class="ai-table-scroll rounded-lg border overflow-hidden">
                <v-table density="compact" fixed-header max-height="260" class="ai-mut-trash-table">
                  <thead>
                    <tr>
                      <th class="text-caption font-weight-bold">ID</th>
                      <th class="text-caption font-weight-bold">{{ $t('date') }}</th>
                      <th class="text-caption font-weight-bold">{{ $t('ai_mutation_trash_record_label') }}</th>
                      <th v-if="trashHasAmounts" class="text-caption font-weight-bold text-end">{{ $t('amount') }}</th>
                      <th v-if="isRestoreProposal" class="text-caption font-weight-bold">{{ $t('ai_mutation_trash_deleted_at') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, rIdx) in trashPreviewRows" :key="'trash-r-' + (row.id ?? rIdx)">
                      <td class="text-caption font-weight-bold ai-mut-mono" dir="ltr">#{{ row.id ?? '—' }}</td>
                      <td class="text-caption ai-mut-mono" dir="ltr">{{ row.date || '—' }}</td>
                      <td class="text-caption font-weight-medium">{{ row.label || '—' }}</td>
                      <td v-if="trashHasAmounts" class="text-caption font-weight-bold text-end ai-mut-mono" dir="ltr">
                        {{ row.amount !== null ? `${formatTrashAmount(row.amount)} ${row.currency || trashCurrency}` : '—' }}
                      </td>
                      <td v-if="isRestoreProposal" class="text-caption text-medium-emphasis ai-mut-mono" dir="ltr">
                        {{ row.deleted_at ? formatDateTime(row.deleted_at) : '—' }}
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>
            </div>
          </div>

          <!-- Synthetic / Test Data Explicit Warning Banner -->
          <v-alert
            v-if="isDataEntryProposal && dataEntryBatch?.is_synthetic"
            color="#f59e0b"
            variant="tonal"
            rounded="lg"
            density="comfortable"
            icon="mdi-flask-outline"
            class="mb-4"
          >
            <div class="font-weight-bold text-body-2">
              {{ $t('ai_mutation_data_entry_synthetic_badge') }}
              <span v-if="dataEntryBatch.synthetic_label" class="ms-1 ai-mut-mono" dir="ltr">
                ({{ dataEntryBatch.synthetic_label }})
              </span>
            </div>
            <div class="text-caption mt-1">
              {{ $t('ai_mutation_data_entry_synthetic_warning') }}
            </div>
          </v-alert>

          <!-- AI Data Entry Engine: Metrics, Chunk Plan, Live Progress, Resume/Rollback, Sample Preview (<= 20 rows), Validation Errors & Warnings -->
          <div v-if="isDataEntryProposal && dataEntryBatch" class="mb-4">
            <div class="ai-mut-data-entry-card rounded-xl border pa-3 pa-sm-4 mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                  <v-icon size="16" color="#42A5F5">mdi-database-check-outline</v-icon>
                  <span>{{ $t('ai_mutation_data_entry_chunk_plan') }}</span>
                </div>
                <div class="d-flex align-center flex-wrap ga-2">
                  <v-chip
                    size="x-small"
                    :color="dataEntryStatusColor"
                    variant="flat"
                    class="font-weight-bold text-white"
                  >
                    {{ $t('ai_mutation_data_entry_status_label') }}: {{ dataEntryStatusLabel }}
                  </v-chip>
                  <v-chip
                    v-if="dataEntryBatchStatus === 'rolled_back'"
                    size="x-small"
                    color="#ef4444"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    <v-icon start size="12">mdi-undo-variant</v-icon>
                    {{ $t('ai_mutation_data_entry_rolled_back_badge') }}
                  </v-chip>
                </div>
              </div>

              <!-- KPI Summary Grid -->
              <div class="ai-mut-data-entry-kpi-grid mb-3">
                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_target_table') }}</div>
                  <div class="text-body-2 font-weight-bold ai-mut-mono text-truncate" dir="ltr">
                    {{ dataEntryBatch.target_table || '—' }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_operation') }} · {{ $t('ai_mutation_data_entry_source_type') }}</div>
                  <div class="text-body-2 font-weight-bold">
                    {{ dataEntryOperationLabel }} · {{ dataEntrySourceLabel }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_total_rows') }}</div>
                  <div class="text-subtitle-1 font-weight-bold ai-mut-mono" dir="ltr" style="color: #42A5F5;">
                    {{ formatNum(dataEntryBatch.total_rows) }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_valid_rows') }}</div>
                  <div class="text-subtitle-1 font-weight-bold ai-mut-mono" dir="ltr" style="color: #22c55e;">
                    {{ formatNum(dataEntryBatch.valid_rows) }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_invalid_rows') }}</div>
                  <div
                    class="text-subtitle-1 font-weight-bold ai-mut-mono"
                    dir="ltr"
                    :style="{ color: Number(dataEntryBatch.invalid_rows) > 0 ? '#ef4444' : undefined }"
                  >
                    {{ formatNum(dataEntryBatch.invalid_rows) }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_chunk_size') }} / {{ $t('ai_mutation_data_entry_estimated_chunks') }}</div>
                  <div class="text-body-2 font-weight-bold ai-mut-mono" dir="ltr">
                    {{ formatNum(dataEntryChunkSize) }} × {{ formatNum(dataEntryEstimatedChunks) }}
                  </div>
                </div>

                <div class="ai-mut-data-entry-kpi rounded-lg border pa-2">
                  <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_duplicate_policy') }}</div>
                  <div class="text-body-2 font-weight-bold">
                    {{ dataEntryDuplicateLabel }}
                  </div>
                </div>
              </div>

              <!-- Full Immutable Canonical Batch Hash -->
              <div
                v-if="dataEntryBatch.canonical_hash"
                class="ai-mut-data-entry-hash-row rounded-lg border px-3 py-2 d-flex align-center justify-space-between flex-wrap ga-2 mb-3"
              >
                <div class="min-w-0 flex-grow-1">
                  <div class="text-caption text-medium-emphasis d-flex align-center ga-1">
                    <v-icon size="13" color="#42A5F5">mdi-fingerprint</v-icon>
                    <span>{{ $t('ai_mutation_data_entry_hash_label') }}</span>
                  </div>
                  <div class="text-caption font-weight-bold ai-mut-mono text-break" dir="ltr">
                    {{ dataEntryBatch.canonical_hash }}
                  </div>
                </div>
                <v-btn
                  size="x-small"
                  variant="text"
                  color="#42A5F5"
                  :icon="batchHashCopied ? 'mdi-check' : 'mdi-content-copy'"
                  :title="$t('ai_mutation_copy_hash')"
                  @click="copyBatchHash"
                />
              </div>

              <!-- Live Chunk Execution Progress & Counters -->
              <div
                v-if="showDataEntryProgressPanel"
                class="ai-mut-data-entry-progress rounded-xl border pa-3 mb-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="18" :color="dataEntryStatusColor">
                      {{ dataEntryStatusIcon }}
                    </v-icon>
                    <span class="text-body-2 font-weight-bold">
                      {{ $t('ai_mutation_data_entry_progress_title') }}
                    </span>
                  </div>

                  <div class="d-flex align-center ga-2">
                    <span class="text-caption font-weight-bold ai-mut-mono" dir="ltr">
                      {{ $t('ai_mutation_data_entry_progress_chunks') }}:
                      {{ formatNum(dataEntryBatch.processed_chunks) }} / {{ formatNum(dataEntryBatch.total_chunks) }}
                      ({{ dataEntryProgressPct }}%)
                    </span>
                    <v-btn
                      v-if="dataEntryBatchKey"
                      size="x-small"
                      color="#42A5F5"
                      variant="tonal"
                      rounded="pill"
                      prepend-icon="mdi-refresh"
                      class="text-none font-weight-bold"
                      :loading="dataEntryRefreshLoading"
                      @click="handleRefreshDataEntryBatch"
                    >
                      {{ $t('ai_mutation_refresh_status_btn') }}
                    </v-btn>
                  </div>
                </div>

                <v-progress-linear
                  :model-value="dataEntryProgressPct"
                  :color="dataEntryStatusColor"
                  :indeterminate="dataEntryBatchStatus === 'queued' && Number(dataEntryBatch.processed_chunks) === 0"
                  height="9"
                  rounded
                  class="mb-3"
                />

                <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                  {{ $t('ai_mutation_data_entry_progress_counts') }}
                </div>
                <div class="ai-mut-data-entry-counters-grid mb-3">
                  <div class="rounded-lg border pa-2 text-center ai-mut-de-counter">
                    <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_inserted') }}</div>
                    <div class="text-subtitle-2 font-weight-bold ai-mut-mono" dir="ltr" style="color: #22c55e;">
                      {{ formatNum(dataEntryBatch.inserted_count) }}
                    </div>
                  </div>
                  <div class="rounded-lg border pa-2 text-center ai-mut-de-counter">
                    <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_updated') }}</div>
                    <div class="text-subtitle-2 font-weight-bold ai-mut-mono" dir="ltr" style="color: #42A5F5;">
                      {{ formatNum(dataEntryBatch.updated_count) }}
                    </div>
                  </div>
                  <div class="rounded-lg border pa-2 text-center ai-mut-de-counter">
                    <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_skipped') }}</div>
                    <div class="text-subtitle-2 font-weight-bold ai-mut-mono" dir="ltr">
                      {{ formatNum(dataEntryBatch.skipped_count) }}
                    </div>
                  </div>
                  <div class="rounded-lg border pa-2 text-center ai-mut-de-counter">
                    <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_failed') }}</div>
                    <div
                      class="text-subtitle-2 font-weight-bold ai-mut-mono"
                      dir="ltr"
                      :style="{ color: Number(dataEntryBatch.failed_count) > 0 ? '#ef4444' : undefined }"
                    >
                      {{ formatNum(dataEntryBatch.failed_count) }}
                    </div>
                  </div>
                  <div
                    v-if="Number(dataEntryBatch.rolled_back_count) > 0 || dataEntryBatchStatus === 'rolled_back'"
                    class="rounded-lg border pa-2 text-center ai-mut-de-counter"
                  >
                    <div class="text-caption text-medium-emphasis">{{ $t('ai_mutation_data_entry_rolled_back_count') }}</div>
                    <div class="text-subtitle-2 font-weight-bold ai-mut-mono" dir="ltr" style="color: #ef4444;">
                      {{ formatNum(dataEntryBatch.rolled_back_count) }}
                    </div>
                  </div>
                </div>

                <!-- Honest Partial Completion Banner -->
                <v-alert
                  v-if="dataEntryBatchStatus === 'partial_completed'"
                  color="#f59e0b"
                  variant="tonal"
                  rounded="lg"
                  density="compact"
                  icon="mdi-alert-outline"
                  class="mb-3 text-caption"
                >
                  {{ $t('ai_mutation_data_entry_partial_warning') }}
                </v-alert>

                <v-alert
                  v-if="dataEntryBatch.error_summary"
                  color="#ef4444"
                  variant="tonal"
                  rounded="lg"
                  density="compact"
                  icon="mdi-alert-circle-outline"
                  class="mb-3 text-caption"
                >
                  <strong>{{ $t('ai_mutation_data_entry_error_summary') }}:</strong> {{ dataEntryBatch.error_summary }}
                </v-alert>

                <!-- Resume & Confirmed Rollback / Compensation Controls -->
                <div v-if="canResumeDataEntryBatch || canRollbackDataEntryBatch" class="d-flex align-center flex-wrap ga-2">
                  <v-btn
                    v-if="canResumeDataEntryBatch"
                    color="#42A5F5"
                    variant="flat"
                    size="small"
                    rounded="pill"
                    prepend-icon="mdi-play-pause"
                    class="text-none text-white font-weight-bold px-4"
                    :loading="isResumingDataEntryBatch"
                    :disabled="isDataEntryBusy"
                    @click="handleResumeDataEntryBatch"
                  >
                    {{ $t('ai_mutation_data_entry_resume_action') }}
                  </v-btn>

                  <v-btn
                    v-if="canRollbackDataEntryBatch && !rollbackConfirmOpen"
                    color="#ef4444"
                    variant="tonal"
                    size="small"
                    rounded="pill"
                    prepend-icon="mdi-undo-variant"
                    class="text-none font-weight-bold px-4"
                    :disabled="isDataEntryBusy"
                    @click="rollbackConfirmOpen = true"
                  >
                    {{ $t('ai_mutation_data_entry_rollback_action') }}
                  </v-btn>
                </div>

                <!-- Inline Rollback Confirmation Prompt -->
                <v-alert
                  v-if="rollbackConfirmOpen && canRollbackDataEntryBatch"
                  color="#ef4444"
                  variant="tonal"
                  rounded="lg"
                  density="comfortable"
                  icon="mdi-shield-alert-outline"
                  class="mt-3"
                >
                  <div class="text-body-2 font-weight-medium mb-2">
                    {{ $t('ai_mutation_data_entry_rollback_confirm') }}
                  </div>
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-btn
                      color="#ef4444"
                      variant="flat"
                      size="small"
                      rounded="pill"
                      prepend-icon="mdi-undo-variant"
                      class="text-none text-white font-weight-bold px-4"
                      :loading="isRollingBackDataEntryBatch"
                      :disabled="isDataEntryBusy"
                      @click="handleConfirmRollbackDataEntryBatch"
                    >
                      {{ $t('ai_mutation_data_entry_rollback_action') }}
                    </v-btn>
                    <v-btn
                      variant="text"
                      size="small"
                      rounded="pill"
                      class="text-none"
                      :disabled="isRollingBackDataEntryBatch"
                      @click="rollbackConfirmOpen = false"
                    >
                      {{ $t('cancel') }}
                    </v-btn>
                  </div>
                </v-alert>
              </div>
            </div>

            <!-- Bounded Sample Preview Table (<= 20 rows) -->
            <div class="mb-4">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                  <v-icon size="15" color="#42A5F5">mdi-table-eye</v-icon>
                  <span>{{ $t('ai_mutation_data_entry_preview_heading') }}</span>
                </div>
                <span
                  v-if="dataEntrySampleRows.length > 0 && Number(dataEntryBatch.total_rows) > dataEntrySampleRows.length"
                  class="text-caption text-medium-emphasis"
                >
                  {{ $t('ai_mutation_data_entry_sample_truncated', { shown: dataEntrySampleRows.length, total: dataEntryBatch.total_rows }) }}
                </span>
              </div>

              <div v-if="dataEntrySampleRows.length > 0" class="rounded-xl border ai-table-scroll ai-mut-diff-wrap">
                <v-table density="compact" fixed-header class="ai-mut-data-entry-sample-table bg-transparent">
                  <thead>
                    <tr>
                      <th class="text-start font-weight-bold" dir="ltr">#</th>
                      <th
                        v-for="col in dataEntrySampleColumns"
                        :key="'de-col-' + col"
                        class="text-start font-weight-bold ai-mut-mono"
                        dir="ltr"
                      >
                        {{ col }}
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(rowObj, idx) in dataEntrySampleRows" :key="'de-row-' + idx">
                      <td class="text-caption ai-mut-mono text-medium-emphasis" dir="ltr">
                        {{ rowObj.__rowNumber ?? (idx + 1) }}
                      </td>
                      <td
                        v-for="col in dataEntrySampleColumns"
                        :key="'de-cell-' + idx + '-' + col"
                        class="text-caption"
                        :class="{ 'ai-mut-mono': isNumericOrCodeValue(rowObj.fields[col]) }"
                        :dir="isNumericOrCodeValue(rowObj.fields[col]) ? 'ltr' : 'auto'"
                      >
                        {{ formatPreviewValue(rowObj.fields[col]) }}
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>
              <div v-else class="rounded-xl border pa-3 text-center text-caption text-medium-emphasis">
                {{ $t('ai_mutation_data_entry_no_sample') }}
              </div>
            </div>

            <!-- Collapsible / Scrollable Validation Errors, Chunk Errors & Warnings -->
            <v-expansion-panels
              v-if="dataEntryValidationErrors.length > 0 || dataEntryChunkErrors.length > 0 || dataEntryWarnings.length > 0"
              variant="accordion"
              multiple
              class="mb-4 ai-mut-de-panels"
            >
              <v-expansion-panel v-if="dataEntryValidationErrors.length > 0" rounded="lg">
                <v-expansion-panel-title class="text-caption font-weight-bold">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" color="#ef4444">mdi-alert-circle-outline</v-icon>
                    <span>{{ $t('ai_mutation_data_entry_validation_errors') }}</span>
                    <v-chip size="x-small" color="#ef4444" variant="tonal" class="font-weight-bold" dir="ltr">
                      {{ formatNum(dataEntryValidationErrors.length) }}
                    </v-chip>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="ai-mut-de-scroll-list">
                    <div
                      v-for="(errTxt, eIdx) in dataEntryValidationErrors"
                      :key="'de-val-err-' + eIdx"
                      class="text-caption py-1 border-b"
                    >
                      {{ errTxt }}
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <v-expansion-panel v-if="dataEntryChunkErrors.length > 0" rounded="lg">
                <v-expansion-panel-title class="text-caption font-weight-bold">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" color="#ef4444">mdi-view-grid-remove-outline</v-icon>
                    <span>{{ $t('ai_mutation_data_entry_chunk_errors') }}</span>
                    <v-chip size="x-small" color="#ef4444" variant="tonal" class="font-weight-bold" dir="ltr">
                      {{ formatNum(dataEntryChunkErrors.length) }}
                    </v-chip>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="ai-mut-de-scroll-list">
                    <div
                      v-for="(cErr, cIdx) in dataEntryChunkErrors"
                      :key="'de-chunk-err-' + cIdx"
                      class="text-caption py-1 border-b"
                    >
                      {{ cErr }}
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>

              <v-expansion-panel v-if="dataEntryWarnings.length > 0" rounded="lg">
                <v-expansion-panel-title class="text-caption font-weight-bold">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="16" color="#f59e0b">mdi-alert-outline</v-icon>
                    <span>{{ $t('ai_mutation_data_entry_warnings') }}</span>
                    <v-chip size="x-small" color="#f59e0b" variant="tonal" class="font-weight-bold" dir="ltr">
                      {{ formatNum(dataEntryWarnings.length) }}
                    </v-chip>
                  </div>
                </v-expansion-panel-title>
                <v-expansion-panel-text>
                  <div class="ai-mut-de-scroll-list">
                    <div
                      v-for="(wTxt, wIdx) in dataEntryWarnings"
                      :key="'de-warn-' + wIdx"
                      class="text-caption py-1 border-b"
                    >
                      {{ wTxt }}
                    </div>
                  </div>
                </v-expansion-panel-text>
              </v-expansion-panel>
            </v-expansion-panels>
          </div>

          <!-- Production Stage Summary & Equilibrium Section (preview_summary.production_summary) -->
          <div v-if="isProductionProposal && productionSummary" class="mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="15" color="#00897B">mdi-factory</v-icon>
                <span>{{ $t('ai_mutation_production_summary_title') }}</span>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  color="#00897B"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">mdi-check-decagram-outline</v-icon>
                  {{ $t('ai_mutation_production_server_recomputed_badge') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="productionDraftStateColor"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                  {{ productionDraftStateLabel }}
                </v-chip>
                <v-chip
                  v-if="productionSummary.production_type"
                  size="x-small"
                  color="#00897B"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-tag-outline</v-icon>
                  {{ productionSummary.production_type }}
                </v-chip>
                <v-chip
                  v-if="productionChargeId !== null"
                  size="x-small"
                  color="#00897B"
                  variant="tonal"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="12">mdi-link-variant</v-icon>
                  {{ $t('ai_mutation_production_linked_charge', { id: productionChargeId }) }}
                </v-chip>
              </div>
            </div>

            <div class="ai-mut-production-card rounded-xl border pa-3 pa-sm-4">
              <!-- Lot / Tracking Traceability Chips -->
              <div
                v-if="productionReceptionTracking.length > 0 || productionOutputTracking.length > 0"
                class="d-flex align-center flex-wrap ga-2 mb-3"
              >
                <span class="text-caption font-weight-bold text-medium-emphasis d-inline-flex align-center ga-1">
                  <v-icon size="14" color="#00897B">mdi-barcode-scan</v-icon>
                  <span>{{ $t('ai_mutation_production_lot_traceability') }}:</span>
                </span>
                <v-chip
                  v-for="(lot, lIdx) in productionReceptionTracking"
                  :key="'prod-rec-lot-' + lIdx"
                  size="x-small"
                  color="#00897B"
                  variant="outlined"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="11">mdi-inbox-arrow-down</v-icon>
                  {{ lot }}
                </v-chip>
                <v-chip
                  v-for="(lot, lIdx) in productionOutputTracking"
                  :key="'prod-out-lot-' + lIdx"
                  size="x-small"
                  color="#00897B"
                  variant="tonal"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="11">mdi-package-variant</v-icon>
                  {{ lot }}
                </v-chip>
              </div>

              <!-- Production KPI Grid -->
              <div class="ai-mut-production-kpi-grid">
                <div class="ai-mut-production-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_production_total_weight') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatNum(productionTotalWeight ?? 0) }} Kg
                  </div>
                </div>

                <div class="ai-mut-production-kpi ai-mut-production-kpi--total rounded-lg border pa-3">
                  <div class="text-caption font-weight-medium" style="color: #00897B;">
                    {{ $t('ai_mutation_production_total_value') }}
                  </div>
                  <div class="text-subtitle-1 font-weight-bold ai-mut-mono mt-1" style="color: #00897B;" dir="ltr">
                    {{ formatMoney(productionTotalPrice ?? 0) }} {{ productionSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-production-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_production_secondary_pkg_cost') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatMoney(productionSecondaryPkgCost ?? 0) }} {{ productionSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-production-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis d-flex align-center justify-space-between ga-1 flex-wrap">
                    <span>{{ $t('ai_mutation_production_equilibrium_label') }}</span>
                    <v-chip
                      v-if="productionEquilibriumStatus"
                      size="x-small"
                      :color="productionEquilibriumColor"
                      variant="flat"
                      class="font-weight-bold text-white"
                    >
                      {{ productionEquilibriumLabel }}
                    </v-chip>
                  </div>
                  <div
                    class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1"
                    :style="{
                      color: productionEquilibriumStatus === 'shortage'
                        ? '#EF5350'
                        : (productionEquilibriumStatus === 'surplus' ? '#F59E0B' : '#00897B'),
                    }"
                    dir="ltr"
                  >
                    {{ productionEquilibriumKg !== null
                      ? (productionEquilibriumKg > 0 ? `+${formatNum(productionEquilibriumKg)}` : formatNum(productionEquilibriumKg))
                      : '0' }} Kg
                  </div>
                </div>
              </div>

              <!-- Fresh / Frozen / Guano Equilibrium Breakdown Strip -->
              <div class="d-flex flex-wrap align-center ga-2 mt-3">
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-fish</v-icon>
                  <span>{{ $t('ai_mutation_production_fresh_weight') }}:</span>
                  <span class="ms-1 ai-mut-mono" dir="ltr">{{ formatNum(productionFreshWeight ?? 0) }} Kg</span>
                </v-chip>
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-snowflake</v-icon>
                  <span>{{ $t('ai_mutation_production_frozen_weight') }}:</span>
                  <span class="ms-1 ai-mut-mono" dir="ltr">{{ formatNum(productionFrozenWeight ?? 0) }} Kg</span>
                </v-chip>
                <v-chip size="x-small" color="#00897B" variant="tonal" class="font-weight-bold">
                  <v-icon start size="12">mdi-sprout-outline</v-icon>
                  <span>{{ $t('ai_mutation_production_guano_weight') }}:</span>
                  <span class="ms-1 ai-mut-mono" dir="ltr">{{ formatNum(productionGuanoWeight ?? 0) }} Kg</span>
                </v-chip>
              </div>

              <!-- No Auto-Ledger / Invoice Notice -->
              <v-alert
                color="#00897B"
                variant="tonal"
                rounded="lg"
                density="compact"
                icon="mdi-shield-check-outline"
                class="mt-3 mb-0"
              >
                <span class="text-caption font-weight-medium">
                  {{ $t('ai_mutation_production_no_ledger_notice') }}
                </span>
              </v-alert>
            </div>
          </div>

          <!-- Detail Production Lines Preview Table (preview_summary.production_lines) -->
          <div v-if="isProductionProposal && productionLines.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" color="#00897B">mdi-format-list-bulleted-square</v-icon>
              <span>{{ $t('ai_mutation_production_lines_title', { count: productionLines.length }) }}</span>
            </div>

            <div class="rounded-xl border ai-table-scroll ai-mut-diff-wrap">
              <v-table density="compact" fixed-header class="ai-mut-diff-table ai-mut-production-lines-table">
                <thead>
                  <tr>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_production_line_article') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_production_line_weight') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_production_line_boxes') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_unit_price') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_total') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_production_line_operation') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, lIdx) in productionLines" :key="'mut-prod-line-' + lIdx">
                    <td class="text-caption font-weight-medium text-start">
                      <div class="d-flex align-center ga-1 flex-wrap">
                        <span>{{ line.article }}</span>
                        <v-chip
                          v-if="line.batch_index !== null"
                          size="x-small"
                          color="#00897B"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          #{{ line.batch_index + 1 }}
                        </v-chip>
                      </div>
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatNum(line.weight) }}
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatNum(line.nbr_box) }}
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatMoney(line.unit_price) }}
                    </td>
                    <td class="text-caption font-weight-bold ai-mut-mono text-end" style="color: #00897B;" dir="ltr">
                      {{ formatMoney(line.total_price) }}
                    </td>
                    <td class="text-caption text-start">
                      <div v-if="line.warehouse_name || line.warehouse_operation" class="d-flex align-center ga-1 flex-wrap">
                        <span v-if="line.warehouse_name" class="font-weight-medium">{{ line.warehouse_name }}</span>
                        <v-chip
                          v-if="line.warehouse_operation"
                          size="x-small"
                          :color="line.warehouse_operation === 'stock_out' ? 'warning' : '#00897B'"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ line.warehouse_operation }}
                        </v-chip>
                      </div>
                      <span v-else class="text-medium-emphasis">—</span>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </div>
          </div>

          <!-- Shipping Stage Summary & Financial Breakdown Section (preview_summary.shipping_summary) -->
          <div v-if="proposal?.module_key === 'shippings' && shippingSummary" class="mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="15" color="#4643a0">mdi-truck-fast-outline</v-icon>
                <span>{{ $t('ai_mutation_shipping_summary_title') }}</span>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  color="#4643a0"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="12">mdi-check-decagram-outline</v-icon>
                  {{ $t('ai_mutation_shipping_server_recomputed_badge') }}
                </v-chip>
                <v-chip
                  v-if="shippingDirection"
                  size="x-small"
                  color="#4643a0"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">{{ shippingDirection === 'export' ? 'mdi-earth' : 'mdi-map-marker-path' }}</v-icon>
                  {{ shippingDirection === 'export' ? $t('ai_mutation_shipping_direction_export') : $t('ai_mutation_shipping_direction_local') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="shippingDraftStateColor"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                  {{ shippingDraftStateLabel }}
                </v-chip>
                <v-chip
                  v-if="shippingClientLabel"
                  size="x-small"
                  color="#4643a0"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-account-tie-outline</v-icon>
                  {{ $t('ai_mutation_shipping_client_label') }}: {{ shippingClientLabel }}
                </v-chip>
                <v-chip
                  v-if="shippingCarrierLabel"
                  size="x-small"
                  color="#4643a0"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-ferry</v-icon>
                  {{ $t('ai_mutation_shipping_carrier_label') }}: {{ shippingCarrierLabel }}
                </v-chip>
                <v-chip
                  v-if="shippingPlafondWarning"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-gauge</v-icon>
                  {{ $t('ai_mutation_shipping_plafond_warning') }}
                </v-chip>
              </div>
            </div>

            <div class="ai-mut-shipping-card rounded-xl border pa-3 pa-sm-4">
              <!-- Lot / Tracking Traceability Chips -->
              <div
                v-if="shippingTrackingChips.length > 0"
                class="d-flex align-center flex-wrap ga-2 mb-3"
              >
                <span class="text-caption font-weight-bold text-medium-emphasis d-inline-flex align-center ga-1">
                  <v-icon size="14" color="#4643a0">mdi-barcode-scan</v-icon>
                  <span>{{ $t('ai_mutation_shipping_lot_traceability') }}:</span>
                </span>
                <v-chip
                  v-for="(trk, tIdx) in shippingTrackingChips"
                  :key="'ship-trk-' + tIdx"
                  size="x-small"
                  color="#4643a0"
                  variant="outlined"
                  class="font-weight-bold ai-mut-mono"
                  dir="ltr"
                >
                  <v-icon start size="11">mdi-barcode</v-icon>
                  {{ trk }}
                </v-chip>
              </div>

              <!-- 4-Card KPI Grid: Subtotal HT, TVA, Total TTC, Total Weight -->
              <div class="ai-mut-shipping-kpi-grid">
                <div class="ai-mut-shipping-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_shipping_subtotal_ht') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatMoney(shippingSubtotalHt ?? 0) }} {{ shippingSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-shipping-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_shipping_tva_label', { rate: shippingTvaRateLabel }) }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatMoney(shippingTvaAmount ?? 0) }} {{ shippingSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-shipping-kpi ai-mut-shipping-kpi--ttc rounded-lg border pa-3">
                  <div class="text-caption font-weight-medium" style="color: #4643a0;">
                    {{ $t('ai_mutation_shipping_total_ttc') }}
                  </div>
                  <div class="text-subtitle-1 font-weight-bold ai-mut-mono mt-1" style="color: #4643a0;" dir="ltr">
                    {{ formatMoney(shippingTotalTtc ?? 0) }} {{ shippingSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-shipping-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_shipping_total_weight') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatNum(shippingTotalWeight ?? 0) }} Kg
                  </div>
                </div>
              </div>

              <!-- No Auto-Ledger / Invoice Notice -->
              <v-alert
                color="#4643a0"
                variant="tonal"
                rounded="lg"
                density="compact"
                icon="mdi-shield-check-outline"
                class="mt-3 mb-0"
              >
                <span class="text-caption font-weight-medium">
                  {{ $t('ai_mutation_shipping_no_ledger_notice') }}
                </span>
              </v-alert>
            </div>
          </div>

          <!-- Detail Shipping Lines Preview Table (preview_summary.shipping_lines) -->
          <div v-if="proposal?.module_key === 'shippings' && shippingLines.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" color="#4643a0">mdi-format-list-bulleted-square</v-icon>
              <span>{{ $t('ai_mutation_shipping_lines_title', { count: shippingLines.length }) }}</span>
            </div>

            <div class="rounded-xl border ai-table-scroll ai-mut-diff-wrap">
              <v-table density="compact" fixed-header class="ai-mut-diff-table ai-mut-shipping-lines-table">
                <thead>
                  <tr>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_shipping_line_article') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_shipping_line_weight') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_shipping_line_boxes') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_unit_price') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_shipping_line_total') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_shipping_line_warehouse') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, lIdx) in shippingLines" :key="'mut-ship-line-' + lIdx">
                    <td class="text-caption font-weight-medium text-start">
                      <div class="d-flex align-center ga-1 flex-wrap">
                        <span>{{ line.article }}</span>
                        <v-chip
                          v-if="line.batch_index !== null"
                          size="x-small"
                          color="#4643a0"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          #{{ line.batch_index + 1 }}
                        </v-chip>
                      </div>
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatNum(line.weight) }}
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatNum(line.nbr_box) }}
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatMoney(line.unit_price) }}
                    </td>
                    <td class="text-caption font-weight-bold ai-mut-mono text-end" style="color: #4643a0;" dir="ltr">
                      {{ formatMoney(line.total_price) }}
                    </td>
                    <td class="text-caption text-start">
                      <div v-if="line.warehouse_name || line.warehouse_operation || line.lot_ref" class="d-flex align-center ga-1 flex-wrap">
                        <span v-if="line.warehouse_name" class="font-weight-medium">{{ line.warehouse_name }}</span>
                        <v-chip
                          v-if="line.warehouse_operation"
                          size="x-small"
                          :color="line.warehouse_operation === 'stock_out' ? '#4643a0' : 'success'"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ line.warehouse_operation }}
                        </v-chip>
                        <v-chip
                          v-if="line.lot_ref"
                          size="x-small"
                          color="#4643a0"
                          variant="outlined"
                          class="font-weight-bold ai-mut-mono"
                          dir="ltr"
                        >
                          {{ line.lot_ref }}
                        </v-chip>
                      </div>
                      <span v-else class="text-medium-emphasis">—</span>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </div>
          </div>

          <!-- Charges Pilot Financial Breakdown Section (preview_summary.financial_summary) -->
          <div v-if="proposal?.module_key === 'charges' && financialSummary" class="mb-4">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
              <div class="text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="15" color="#42A5F5">mdi-calculator-variant-outline</v-icon>
                <span>{{ $t('ai_mutation_charges_financial_title') }}</span>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <v-chip
                  size="x-small"
                  color="#42A5F5"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  {{ $t('ai_mutation_charges_currency_badge', { currency: financialSummary.currency || 'MAD' }) }}
                </v-chip>
                <v-chip
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-check-decagram-outline</v-icon>
                  {{ $t('ai_mutation_charges_server_recomputed_badge') }}
                </v-chip>
                <v-chip
                  size="x-small"
                  :color="chargesDraftStateColor"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-file-document-edit-outline</v-icon>
                  {{ chargesDraftStateLabel }}
                </v-chip>
              </div>
            </div>

            <div class="ai-mut-charges-card rounded-xl border pa-3 pa-sm-4">
              <!-- Supplier, Category & Financial Guardrail Tags -->
              <div
                v-if="chargeSupplierTag || chargeCategoryTag || chargesHighValueExceeded || chargesPlafondWarning"
                class="d-flex flex-wrap ga-2 mb-3"
              >
                <v-chip
                  v-if="chargeSupplierTag"
                  size="x-small"
                  color="#42A5F5"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-account-tie-outline</v-icon>
                  {{ $t('supplier') }}: {{ chargeSupplierTag }}
                </v-chip>
                <v-chip
                  v-if="chargeCategoryTag"
                  size="x-small"
                  color="#42A5F5"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-tag-outline</v-icon>
                  {{ $t('charge_category') }}: {{ chargeCategoryTag }}
                </v-chip>
                <v-chip
                  v-if="chargesHighValueExceeded"
                  size="x-small"
                  color="error"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-alert-decagram-outline</v-icon>
                  {{ $t('ai_mutation_charges_high_value_badge') }}
                </v-chip>
                <v-chip
                  v-if="chargesPlafondWarning"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="12">mdi-gauge</v-icon>
                  {{ $t('ai_mutation_charges_plafond_warning') }}
                </v-chip>
              </div>

              <!-- Server-Recomputed MAD KPI Grid -->
              <div class="ai-mut-charges-kpi-grid">
                <div class="ai-mut-charges-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_charges_subtotal_ht') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatMoney(financialSummary.subtotal_ht ?? 0) }} {{ financialSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-charges-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_charges_tva_label', { rate: chargesTvaRateLabel }) }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatMoney(financialSummary.tva_amount ?? 0) }} {{ financialSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-charges-kpi ai-mut-charges-kpi--ttc rounded-lg border pa-3">
                  <div class="text-caption font-weight-medium" style="color: #42A5F5;">
                    {{ $t('ai_mutation_charges_total_ttc') }}
                  </div>
                  <div class="text-subtitle-1 font-weight-bold ai-mut-mono mt-1" style="color: #42A5F5;" dir="ltr">
                    {{ formatMoney(financialSummary.total_ttc ?? 0) }} {{ financialSummary.currency || 'MAD' }}
                  </div>
                </div>

                <div class="ai-mut-charges-kpi rounded-lg border pa-3">
                  <div class="text-caption text-medium-emphasis">
                    {{ $t('ai_mutation_charges_total_weight') }}
                  </div>
                  <div class="text-subtitle-2 font-weight-bold ai-mut-mono mt-1" dir="ltr">
                    {{ formatNum(chargesTotalWeight ?? 0) }} Kg
                  </div>
                </div>
              </div>

              <!-- No Auto-Ledger / Invoice Notice -->
              <v-alert
                color="#42A5F5"
                variant="tonal"
                rounded="lg"
                density="compact"
                icon="mdi-shield-check-outline"
                class="mt-3 mb-0"
              >
                <span class="text-caption font-weight-medium">
                  {{ $t('ai_mutation_charges_no_ledger_notice') }}
                </span>
              </v-alert>
            </div>
          </div>

          <!-- Detail Charge Lines Preview Table (preview_summary.charge_lines) -->
          <div v-if="isChargesProposal && chargeLines.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" color="#42A5F5">mdi-format-list-bulleted-square</v-icon>
              <span>{{ $t('ai_mutation_charges_lines_title', { count: chargeLines.length }) }}</span>
            </div>

            <div class="rounded-xl border ai-table-scroll ai-mut-diff-wrap">
              <v-table density="compact" fixed-header class="ai-mut-diff-table ai-mut-charges-lines-table">
                <thead>
                  <tr>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_charges_line_article') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_weight') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_unit_price') }}</th>
                    <th class="text-end font-weight-bold">{{ $t('ai_mutation_charges_line_total') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_charges_line_warehouse') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(line, lIdx) in chargeLines" :key="'mut-charge-line-' + lIdx">
                    <td class="text-caption font-weight-medium text-start">
                      <div class="d-flex align-center ga-1 flex-wrap">
                        <span>{{ line.article }}</span>
                        <v-chip
                          v-if="line.batch_index !== null"
                          size="x-small"
                          color="#42A5F5"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          #{{ line.batch_index + 1 }}
                        </v-chip>
                      </div>
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatNum(line.weight) }}
                    </td>
                    <td class="text-caption ai-mut-mono text-end" dir="ltr">
                      {{ formatMoney(line.unit_price) }}
                    </td>
                    <td class="text-caption font-weight-bold ai-mut-mono text-end" style="color: #42A5F5;" dir="ltr">
                      {{ formatMoney(line.total_price) }}
                    </td>
                    <td class="text-caption text-start">
                      <div v-if="line.warehouse_name || line.warehouse_operation" class="d-flex align-center ga-1 flex-wrap">
                        <span v-if="line.warehouse_name" class="font-weight-medium">{{ line.warehouse_name }}</span>
                        <v-chip
                          v-if="line.warehouse_operation"
                          size="x-small"
                          color="#42A5F5"
                          variant="tonal"
                          class="font-weight-bold"
                        >
                          {{ line.warehouse_operation }}
                        </v-chip>
                      </div>
                      <span v-else class="text-medium-emphasis">—</span>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </div>
          </div>

          <!-- Stock Impact Section (preview_summary.stock_impact) -->
          <div v-if="stockImpactItems.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" :color="stockImpactAccentColor">mdi-package-variant-closed-check</v-icon>
              <span>{{ $t('ai_mutation_stock_impact_title') }}</span>
            </div>
            <div class="d-flex flex-column ga-2">
              <div
                v-for="(item, sIdx) in stockImpactItems"
                :key="'mut-stock-' + sIdx"
                class="ai-mut-stock-card rounded-xl border pa-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center flex-wrap ga-2 min-w-0">
                    <v-chip
                      v-if="item.reference"
                      size="x-small"
                      :color="stockImpactAccentColor"
                      variant="flat"
                      class="font-weight-bold text-white ai-mut-mono"
                      dir="ltr"
                    >
                      {{ item.reference }}
                    </v-chip>
                    <span class="text-body-2 font-weight-bold text-truncate">
                      {{ item.name || '—' }}
                    </span>
                  </div>
                  <div class="d-flex align-center flex-wrap ga-2">
                    <v-chip
                      v-if="item.movement_type"
                      size="x-small"
                      :color="movementBadgeColor(item.movement_type)"
                      variant="tonal"
                      class="font-weight-bold"
                    >
                      {{ formatMovementLabel(item.movement_type) }}
                    </v-chip>
                    <v-chip
                      v-if="item.will_trigger_low_stock"
                      size="x-small"
                      color="warning"
                      variant="flat"
                      class="font-weight-bold text-white"
                    >
                      <v-icon start size="12">mdi-alert-outline</v-icon>
                      {{ $t('ai_mutation_low_stock_alert') }}
                    </v-chip>
                  </div>
                </div>

                <div class="ai-mut-stock-metrics d-flex flex-wrap align-center ga-3">
                  <div v-if="item.stock_before !== null" class="ai-mut-stock-pill rounded-lg px-3 py-1">
                    <span class="text-caption text-medium-emphasis me-1">{{ $t('ai_mutation_stock_before') }}:</span>
                    <strong class="text-caption ai-mut-mono" dir="ltr">{{ formatNum(item.stock_before) }}{{ item.unit ? ` ${item.unit}` : '' }}</strong>
                  </div>

                  <v-icon v-if="item.stock_before !== null && item.stock_after !== null" size="16" :color="stockImpactAccentColor">
                    mdi-arrow-right
                  </v-icon>

                  <div v-if="item.delta !== null" class="ai-mut-stock-pill rounded-lg px-3 py-1">
                    <span class="text-caption text-medium-emphasis me-1">{{ $t('ai_mutation_stock_delta') }}:</span>
                    <strong
                      class="text-caption ai-mut-mono"
                      dir="ltr"
                      :style="{ color: Number(item.delta) < 0 ? '#EF5350' : '#2E7D32' }"
                    >
                      {{ Number(item.delta) > 0 ? `+${formatNum(item.delta)}` : formatNum(item.delta) }}{{ item.unit ? ` ${item.unit}` : '' }}
                    </strong>
                  </div>

                  <v-icon v-if="item.delta !== null && item.stock_after !== null" size="16" :color="stockImpactAccentColor">
                    mdi-arrow-right
                  </v-icon>

                  <div v-if="item.stock_after !== null" class="ai-mut-stock-pill rounded-lg px-3 py-1">
                    <span class="text-caption text-medium-emphasis me-1">{{ $t('ai_mutation_stock_after') }}:</span>
                    <strong class="text-caption ai-mut-mono" dir="ltr" :style="{ color: stockImpactAccentColor }">
                      {{ formatNum(item.stock_after) }}{{ item.unit ? ` ${item.unit}` : '' }}
                    </strong>
                  </div>

                  <div v-if="item.unit_cost !== null" class="ai-mut-stock-pill rounded-lg px-3 py-1">
                    <span class="text-caption text-medium-emphasis me-1">{{ $t('ai_mutation_unit_cost') }}:</span>
                    <strong class="text-caption ai-mut-mono" dir="ltr">{{ formatMoney(item.unit_cost) }} MAD</strong>
                  </div>

                  <div v-if="item.total_cost !== null" class="ai-mut-stock-pill rounded-lg px-3 py-1">
                    <span class="text-caption text-medium-emphasis me-1">{{ $t('ai_mutation_total_cost') }}:</span>
                    <strong class="text-caption ai-mut-mono" dir="ltr" :style="{ color: stockImpactAccentColor }">{{ formatMoney(item.total_cost) }} MAD</strong>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Safety Warnings from preview_summary -->
          <v-alert
            v-if="previewWarnings.length > 0"
            color="warning"
            variant="tonal"
            rounded="lg"
            density="compact"
            icon="mdi-alert-outline"
            class="mb-4"
          >
            <div class="text-caption font-weight-bold mb-1">
              {{ $t('ai_mutation_warnings_title') }}
            </div>
            <ul class="pl-4 ma-0 text-caption">
              <li v-for="(warn, wIdx) in previewWarnings" :key="'mut-warn-' + wIdx">
                {{ warn }}
              </li>
            </ul>
          </v-alert>

          <!-- Aggregate Totals -->
          <div v-if="aggregateItems.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" :color="dialogControlColor">mdi-sigma</v-icon>
              <span>{{ $t('ai_mutation_aggregates_title') }}</span>
            </div>
            <div class="d-flex flex-wrap ga-2">
              <div
                v-for="(agg, aIdx) in aggregateItems"
                :key="'mut-agg-' + aIdx"
                class="ai-mut-agg-pill rounded-lg border px-3 py-2"
              >
                <div class="text-caption text-medium-emphasis">{{ agg.label }}</div>
                <div class="text-body-2 font-weight-bold">{{ agg.value }}</div>
              </div>
            </div>
          </div>

            <!-- Deterministic Before / After Diff Cards (Mobile) or Table (Desktop) or JSON Fallback -->
          <div v-if="!isDataEntryProposal || diffRows.length > 0" class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" :color="dialogControlColor">mdi-file-compare</v-icon>
              <span>
                {{ diffRows.length > 0 ? $t('ai_mutation_diff_title') : $t('ai_mutation_json_preview') }}
              </span>
            </div>

            <!-- Mobile / Narrow Scannable Before/After Diff Cards -->
            <div v-if="diffRows.length > 0 && isCompactViewport" class="ai-mut-diff-cards d-flex flex-column ga-2">
              <div
                v-for="(row, rIdx) in diffRows"
                :key="'mut-diff-card-' + rIdx"
                class="ai-mut-diff-card rounded-xl border pa-3"
              >
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <span class="text-caption font-weight-bold">{{ row.target }}</span>
                  <v-chip size="x-small" :color="dialogControlColor" variant="tonal" class="font-weight-bold ai-mut-mono">
                    {{ row.field }}
                  </v-chip>
                </div>
                <div class="d-flex flex-column ga-1">
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="text-caption text-medium-emphasis">{{ $t('ai_mutation_diff_before') }}</span>
                    <span class="ai-mut-diff-before px-2 py-1 rounded text-caption ai-mut-mono text-break">
                      {{ row.before }}
                    </span>
                  </div>
                  <div class="d-flex align-center justify-space-between ga-2">
                    <span class="text-caption text-medium-emphasis">{{ $t('ai_mutation_diff_after') }}</span>
                    <span class="ai-mut-diff-after px-2 py-1 rounded text-caption ai-mut-mono text-break">
                      {{ row.after }}
                    </span>
                  </div>
                </div>
              </div>
            </div>

            <!-- Desktop Sticky-Header Scrollable Diff Table -->
            <div v-else-if="diffRows.length > 0" class="rounded-xl border ai-table-scroll ai-mut-diff-wrap">
              <v-table density="compact" fixed-header class="ai-mut-diff-table">
                <thead>
                  <tr>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_diff_target') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_diff_field') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_diff_before') }}</th>
                    <th class="text-start font-weight-bold">{{ $t('ai_mutation_diff_after') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="(row, rIdx) in diffRows" :key="'mut-diff-' + rIdx">
                    <td class="text-caption font-weight-medium">{{ row.target }}</td>
                    <td class="text-caption ai-mut-mono">{{ row.field }}</td>
                    <td>
                      <span class="ai-mut-diff-before px-2 py-1 rounded text-caption ai-mut-mono">
                        {{ row.before }}
                      </span>
                    </td>
                    <td>
                      <span class="ai-mut-diff-after px-2 py-1 rounded text-caption ai-mut-mono">
                        {{ row.after }}
                      </span>
                    </td>
                  </tr>
                </tbody>
              </v-table>
            </div>

            <div v-else-if="formattedPreviewJson" class="ai-mut-json-box ai-scroll-pane rounded-xl border pa-3">
              <pre class="ai-mut-json-pre" dir="ltr">{{ formattedPreviewJson }}</pre>
            </div>

            <div v-else class="rounded-xl border pa-4 text-center text-caption text-medium-emphasis">
              {{ $t('ai_mutation_no_preview_data') }}
            </div>
          </div>

          <v-divider :color="dialogControlColor" class="mb-4" />

          <!-- Explicit Confirmation & Challenge Controls -->
          <div
            v-if="statusValue === 'awaiting_confirmation' || canCancelProposal"
            class="ai-mut-confirm-panel rounded-xl border pa-3 pa-sm-4"
          >
            <template v-if="statusValue === 'awaiting_confirmation'">
              <v-checkbox
                v-model="acknowledged"
                :color="dialogControlColor"
                density="compact"
                hide-details="auto"
                :disabled="!canInteractWithProposal"
                class="mb-2"
              >
                <template #label>
                  <span class="text-body-2 font-weight-medium">
                    {{ $t('ai_mutation_acknowledge_label') }}
                  </span>
                </template>
              </v-checkbox>

              <!-- High-Impact / Bulk Server-Issued Challenge Phrase -->
              <div v-if="proposal.requires_challenge" class="mt-3 pt-3 ai-mut-challenge-section">
                <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                  <div class="d-flex align-center ga-2">
                    <v-icon size="18" color="warning">mdi-shield-key-outline</v-icon>
                    <span class="text-body-2 font-weight-bold">
                      {{ $t('ai_mutation_challenge_required_title') }}
                    </span>
                  </div>

                  <div v-if="proposal.challenge_phrase" class="d-flex align-center ga-2">
                    <span class="text-caption text-medium-emphasis">
                      {{ $t('ai_mutation_challenge_phrase_label') }}:
                    </span>
                    <v-chip
                      size="small"
                      :color="dialogControlColor"
                      variant="tonal"
                      class="font-weight-bold ai-mut-mono ai-mut-challenge-badge"
                    >
                      {{ proposal.challenge_phrase }}
                    </v-chip>
                  </div>
                  <span v-else class="text-caption text-medium-emphasis font-italic">
                    {{ $t('ai_mutation_challenge_scrubbed') }}
                  </span>
                </div>

                <v-text-field
                  v-if="proposal.challenge_phrase"
                  v-model="typedChallenge"
                  :label="$t('ai_mutation_challenge_input_label')"
                  :placeholder="$t('ai_mutation_challenge_input_placeholder')"
                  variant="outlined"
                  density="compact"
                  rounded
                  clearable
                  prepend-inner-icon="mdi-key-variant"
                  :color="dialogControlColor"
                  :disabled="!canInteractWithProposal"
                  :error="Boolean(typedChallenge) && !challengeMatches"
                  :error-messages="Boolean(typedChallenge) && !challengeMatches ? $t('ai_mutation_challenge_mismatch') : ''"
                  autocomplete="off"
                  spellcheck="false"
                  class="ai-input-outlined mt-2"
                />
              </div>
            </template>

            <!-- Optional Cancellation Reason (AddCharge outlined/compact/rounded style) -->
            <v-text-field
              v-if="canCancelProposal"
              v-model="cancelReason"
              :label="$t('ai_mutation_cancel_reason_label')"
              :placeholder="$t('ai_mutation_cancel_reason_placeholder')"
              variant="outlined"
              density="compact"
              rounded
              clearable
              hide-details
              prepend-inner-icon="mdi-comment-text-outline"
              :color="dialogControlColor"
              :disabled="isBusy"
              class="ai-input-outlined"
              :class="{ 'mt-3': statusValue === 'awaiting_confirmation' }"
            />
          </div>
        </template>
      </v-card-text>

      <!-- Sticky Actions Footer -->
      <v-divider />
      <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex align-center flex-wrap ga-2 flex-shrink-0">
        <!-- Stage 4A Locked Indicator Pill when non-executable -->
        <v-chip
          v-if="!proposal?.executable"
          size="small"
          color="warning"
          variant="tonal"
          class="font-weight-bold ai-mut-locked-pill"
          aria-disabled="true"
        >
          <v-icon start size="14">mdi-lock-outline</v-icon>
          {{ $t('ai_mutation_execute_blocked_pill') }}
        </v-chip>

        <!-- Governed Soft Delete / Restore Pill -->
        <v-chip
          v-else-if="isSoftDeleteProposal"
          size="small"
          color="#D97706"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-trash-can-outline</v-icon>
          {{ $t('ai_mutation_trash_recoverable_badge') }}
        </v-chip>

        <v-chip
          v-else-if="isRestoreProposal"
          size="small"
          color="#10B981"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-restore</v-icon>
          {{ $t('ai_mutation_trash_restore_title') }}
        </v-chip>

        <!-- Data Entry Engine Pill when executable Data Entry -->
        <v-chip
          v-else-if="isDataEntryProposal"
          size="small"
          color="#42A5F5"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-database-import-outline</v-icon>
          {{ $t('ai_mutation_data_entry_title') }}
        </v-chip>

        <!-- Stage 4F Shipping Pilot Pill when executable Shipping -->
        <v-chip
          v-else-if="isShippingProposal"
          size="small"
          color="#4643a0"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-truck-fast-outline</v-icon>
          {{ $t('ai_mutation_shipping_banner_title') }}
        </v-chip>

        <!-- Stage 4E Production Pilot Pill when executable Production -->
        <v-chip
          v-else-if="isProductionProposal"
          size="small"
          color="#00897B"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-factory</v-icon>
          {{ $t('ai_mutation_production_banner_title') }}
        </v-chip>

        <!-- Stage 4D Charges Pilot Pill when executable Charges -->
        <v-chip
          v-else-if="isChargesProposal"
          size="small"
          color="#42A5F5"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-truck-check-outline</v-icon>
          {{ $t('ai_mutation_charges_banner_title') }}
        </v-chip>

        <!-- Stage 4B Domain-Service Pill when executable Spare Parts -->
        <v-chip
          v-else
          size="small"
          color="#2563EB"
          variant="tonal"
          class="font-weight-bold"
        >
          <v-icon start size="14">mdi-cog-sync-outline</v-icon>
          {{ $t('ai_mutation_stage_4b_pill') }}
        </v-chip>

        <v-spacer />

        <!-- Cancel Proposal -->
        <v-btn
          v-if="canCancelProposal"
          color="red-lighten-1"
          variant="tonal"
          rounded="pill"
          size="small"
          prepend-icon="mdi-cancel"
          class="ai-mut-btn text-none font-weight-bold"
          :disabled="isBusy"
          @click="handleCancel"
        >
          {{ $t('ai_mutation_cancel_btn') }}
        </v-btn>

        <!-- Close -->
        <v-btn
          variant="tonal"
          rounded="pill"
          size="small"
          class="ai-mut-btn text-none font-weight-semibold"
          :disabled="isBusy"
          @click="emit('update:modelValue', false)"
        >
          {{ $t('close') }}
        </v-btn>

        <!-- Confirm Proposal (awaiting_confirmation) -->
        <v-btn
          v-if="statusValue === 'awaiting_confirmation'"
          :color="dialogControlColor"
          variant="flat"
          rounded="pill"
          size="small"
          prepend-icon="mdi-shield-check-outline"
          class="ai-mut-btn text-none text-white font-weight-bold px-4"
          :loading="loading"
          :disabled="!canSubmitConfirm"
          @click="handleConfirm"
        >
          {{ isDataEntryProposal ? $t('ai_mutation_data_entry_confirm_action') : $t('ai_mutation_confirm_proposal_btn') }}
        </v-btn>

        <!-- Execute Action (confirmed & executable & allowed) -->
        <v-btn
          v-else-if="canShowExecuteButton"
          :color="proposalAccentColor"
          variant="flat"
          rounded="pill"
          size="small"
          :prepend-icon="isSoftDeleteProposal ? 'mdi-trash-can-outline' : (isRestoreProposal ? 'mdi-restore' : 'mdi-play-circle-outline')"
          class="ai-mut-btn text-none text-white font-weight-bold px-4"
          :loading="executing"
          :disabled="isBusy || previewValidationErrors.length > 0"
          @click="handleExecute"
        >
          {{ isSoftDeleteProposal
            ? $t('ai_mutation_trash_execute_delete_btn')
            : (isRestoreProposal
                ? $t('ai_mutation_trash_execute_restore_btn')
                : (isDataEntryProposal
                    ? `${$t('submit')} · ${$t('ai_mutation_data_entry_title')}`
                    : (isProductionProposal
                        ? `${$t('submit')} · ${$t('production')}`
                        : (isShippingProposal
                            ? `${$t('submit')} · ${$t('shippings')}`
                            : (isChargesProposal ? `${$t('submit')} · ${$t('charges')}` : $t('ai_mutation_execute_spare_parts_btn')))))) }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAiChat } from '@/stores/aiChat';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  proposal: { type: Object, default: null },
  mutationEnabled: { type: Boolean, default: false },
  executionAllowed: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  executing: { type: Boolean, default: false },
  executionResult: { type: Object, default: null },
  errorMessage: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'confirm', 'cancel', 'execute', 'navigate', 'refresh']);

const { t, locale } = useI18n();
const store = useAiChat();

let theme = null;
let display = null;
try {
  theme = useTheme();
} catch {
  theme = null;
}
try {
  display = useDisplay();
} catch {
  display = null;
}
const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));
const isCompactViewport = computed(() => Boolean(display?.width?.value && display.width.value < 640));
const isRtl = computed(() => {
  const code = String(locale.value || '').toLowerCase().split(/[-_]/)[0];
  if (['ar', 'he', 'fa', 'ur'].includes(code)) return true;
  if (typeof document !== 'undefined') {
    return document.documentElement?.dir === 'rtl';
  }
  return false;
});

const isChargesProposal = computed(() =>
  String(props.proposal?.module_key || '').toLowerCase() === 'charges'
);

const isProductionProposal = computed(() =>
  String(props.proposal?.module_key || '').toLowerCase() === 'production'
);

const isShippingProposal = computed(() =>
  String(props.proposal?.module_key || '').toLowerCase() === 'shippings'
);

const isTrashProposal = computed(() => {
  const mod = String(props.proposal?.module_key || '').toLowerCase();
  const op = String(props.proposal?.operation_type || '').toLowerCase();
  const act = String(props.proposal?.action_name || '').toLowerCase();
  return mod === 'trash' || ['soft_delete', 'restore'].includes(op) || act.startsWith('trash.');
});

const isRestoreProposal = computed(() => {
  if (!isTrashProposal.value) return false;
  const op = String(props.proposal?.operation_type || props.proposal?.preview_summary?.operation_type || '').toLowerCase();
  const act = String(props.proposal?.action_name || '').toLowerCase();
  return op === 'restore' || act.includes('restore');
});

const isSoftDeleteProposal = computed(() => isTrashProposal.value && !isRestoreProposal.value);

const trashEntityKey = computed(() =>
  String(
    props.proposal?.preview_summary?.entity
    || props.proposal?.normalized_payload?.entity
    || effectiveExecutionResult.value?.realtime_sync?.entity
    || ''
  ).trim().toLowerCase()
);

const trashEntityLabel = computed(() =>
  String(
    props.proposal?.preview_summary?.entity_label
    || props.proposal?.preview_summary?.model_name
    || trashEntityKey.value
    || ''
  ).trim()
);

const trashCurrency = computed(() =>
  String(props.proposal?.preview_summary?.currency || 'MAD')
);

const trashPreviewRows = computed(() => {
  if (!isTrashProposal.value) return [];
  const ps = props.proposal?.preview_summary || {};
  const raw = Array.isArray(ps.rows)
    ? ps.rows
    : (Array.isArray(ps.records)
        ? ps.records
        : (Array.isArray(ps.before_snapshot) ? ps.before_snapshot : []));
  return raw.slice(0, 50).map((r) => {
    if (!r || typeof r !== 'object') return { id: null, date: '', label: String(r ?? ''), amount: null, currency: trashCurrency.value, deleted_at: null };
    const amtRaw = r.amount ?? r.price ?? r.total_ttc ?? r.total_price ?? null;
    const amt = amtRaw !== null && amtRaw !== undefined && amtRaw !== '' && Number.isFinite(Number(amtRaw))
      ? Number(amtRaw)
      : null;
    return {
      id: r.id ?? null,
      date: r.date ? String(r.date).slice(0, 10) : '',
      label: String(r.label || r.workforce_name || r.name || r.reference || r.title || '').trim() || `#${r.id ?? ''}`,
      amount: amt,
      currency: r.currency || trashCurrency.value,
      deleted_at: r.deleted_at || null,
    };
  });
});

const trashTargetCount = computed(() =>
  Number(props.proposal?.preview_summary?.target_count ?? props.proposal?.target_count ?? trashPreviewRows.value.length)
);

const trashHasAmounts = computed(() => trashPreviewRows.value.some((r) => r.amount !== null));

const trashTotalAmount = computed(() => {
  if (!isTrashProposal.value) return null;
  const explicit = props.proposal?.preview_summary?.total_amount ?? props.proposal?.preview_summary?.total_price;
  if (explicit !== undefined && explicit !== null && Number.isFinite(Number(explicit))) {
    return Number(explicit);
  }
  if (!trashHasAmounts.value) return null;
  return trashPreviewRows.value.reduce((acc, r) => acc + (r.amount ?? 0), 0);
});

const trashAffectedDatesLabel = computed(() => {
  const ps = props.proposal?.preview_summary || {};
  const list = Array.isArray(ps.affected_dates) && ps.affected_dates.length
    ? ps.affected_dates
    : [...new Set(trashPreviewRows.value.map((r) => r.date).filter(Boolean))].sort();
  if (!list.length) return '';
  return list.length <= 3 ? list.join(', ') : `${list[0]} → ${list[list.length - 1]} (${list.length})`;
});

const trashSummaryText = computed(() =>
  String(props.proposal?.preview_summary?.summary || props.proposal?.summary || '').trim()
);

const trashModuleRoute = computed(() => {
  const map = {
    fortnight_activities: '/workforce/fortnight',
    workforces: '/workforce/management',
    teams: '/workforce/teams',
    corporals: '/workforce/corporals',
    sections: '/workforce/sections',
    workforce_movements: '/workforce/absence-movement',
    charges: '/charges',
    production: '/production',
    productions: '/production',
    shippings: '/shippings',
    spare_parts: '/spare-parts',
    spare_part_categories: '/spare-parts/categories',
    clients: '/parameters/client-management',
    suppliers: '/parameters/supplier-management',
    warehouses: '/warehouses',
    warehouse_transfers: '/warehouse-transfers/list',
    detail_inventories: '/inventory/list',
    banks: '/parameters/bank-name-management',
    bank_names: '/parameters/bank-name-management',
    static_charges: '/parameters/static-charge-management',
    fish_types: '/parameters/fish-management',
    package_types: '/parameters/package-management',
    guano_types: '/parameters/guano-management',
  };
  return map[trashEntityKey.value] || '';
});

const rollingBackTrash = ref(false);

const canRollbackTrashProposal = computed(() => {
  if (!isTrashProposal.value || statusValue.value !== 'executed' || !props.proposal?.uuid) return false;
  if (effectiveExecutionResult.value?.rolled_back === true) return false;
  return Boolean(props.executionAllowed);
});

async function handleRollbackTrashProposal() {
  if (!canRollbackTrashProposal.value || rollingBackTrash.value) return;
  rollingBackTrash.value = true;
  try {
    await store.rollbackMutationProposal(props.proposal.uuid);
  } finally {
    rollingBackTrash.value = false;
  }
}

function formatTrashAmount(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return '0.00';
  return n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

const rawDataEntryBatch = computed(() => {
  const p = props.proposal;
  if (!p || typeof p !== 'object') return null;
  return p.data_entry_batch
    || p.preview_summary?.data_entry_batch
    || p.execution_result?.data_entry_batch
    || null;
});

const isDataEntryProposal = computed(() =>
  String(props.proposal?.module_key || '').toLowerCase() === 'data_entry'
  || Boolean(rawDataEntryBatch.value)
);

const dataEntryBatchKey = computed(() => {
  const raw = rawDataEntryBatch.value;
  if (!raw) return '';
  return raw.uuid ? String(raw.uuid) : (raw.id !== undefined && raw.id !== null ? String(raw.id) : '');
});

const dataEntryBatch = computed(() => {
  const raw = rawDataEntryBatch.value;
  if (!raw) return null;
  const cached = store.getDataEntryBatch?.(dataEntryBatchKey.value);
  return cached ? { ...raw, ...cached } : raw;
});

const dataEntryBatchStatus = computed(() =>
  String(dataEntryBatch.value?.status || '').toLowerCase()
);

const dataEntryStatusColor = computed(() => {
  switch (dataEntryBatchStatus.value) {
    case 'completed':
      return '#22c55e';
    case 'partial_completed':
      return '#f59e0b';
    case 'failed':
    case 'rolled_back':
      return '#ef4444';
    default:
      return '#42A5F5';
  }
});

const dataEntryStatusIcon = computed(() => {
  switch (dataEntryBatchStatus.value) {
    case 'completed':
      return 'mdi-check-decagram-outline';
    case 'partial_completed':
      return 'mdi-alert-outline';
    case 'rolled_back':
      return 'mdi-undo-variant';
    case 'failed':
      return 'mdi-alert-circle-outline';
    case 'queued':
    case 'running':
      return 'mdi-progress-clock';
    default:
      return 'mdi-database-import-outline';
  }
});

const dataEntryStatusLabel = computed(() => {
  const st = dataEntryBatchStatus.value;
  if (!st) return '—';
  const key = `ai_mutation_data_entry_status_${st}`;
  const translated = t(key);
  return translated && translated !== key ? translated : st;
});

const dataEntryOperationLabel = computed(() => {
  const op = String(dataEntryBatch.value?.operation_type || props.proposal?.operation_type || '').toLowerCase();
  if (!op) return '—';
  const key = `ai_mutation_data_entry_operation_${op}`;
  const translated = t(key);
  return translated && translated !== key ? translated : op;
});

const dataEntrySourceLabel = computed(() => {
  const src = String(dataEntryBatch.value?.source_type || '').toLowerCase();
  if (!src) return '—';
  const key = `ai_mutation_data_entry_source_${src}`;
  const translated = t(key);
  return translated && translated !== key ? translated : src;
});

const dataEntryDuplicateLabel = computed(() => {
  const pol = String(dataEntryBatch.value?.duplicate_policy || props.proposal?.duplicate_policy || '').toLowerCase();
  if (!pol) return '—';
  const key = `ai_mutation_data_entry_duplicate_${pol}`;
  const translated = t(key);
  return translated && translated !== key ? translated : pol;
});

const dataEntryChunkSize = computed(() =>
  Number(
    dataEntryBatch.value?.chunk_size
    ?? props.proposal?.preview_summary?.chunk_size
    ?? 100
  )
);

const dataEntryEstimatedChunks = computed(() => {
  const b = dataEntryBatch.value;
  if (!b) return 0;
  if (Number(b.total_chunks) > 0) return Number(b.total_chunks);
  if (Number(b.estimated_chunks) > 0) return Number(b.estimated_chunks);
  const sz = Math.max(1, dataEntryChunkSize.value || 100);
  return Math.max(0, Math.ceil(Number(b.valid_rows || b.total_rows || 0) / sz));
});

const dataEntryProgressPct = computed(() => {
  const b = dataEntryBatch.value;
  if (!b) return 0;
  const explicit = Number(b.progress_percentage);
  if (Number.isFinite(explicit)) return Math.min(100, Math.max(0, explicit));
  const total = Number(b.total_chunks || 0);
  const done = Number(b.processed_chunks || 0);
  if (total <= 0) return 0;
  return Math.min(100, Math.round((done / total) * 10000) / 100);
});

const showDataEntryProgressPanel = computed(() => {
  const b = dataEntryBatch.value;
  if (!b) return false;
  if (['queued', 'running', 'completed', 'partial_completed', 'failed', 'rolled_back'].includes(dataEntryBatchStatus.value)) {
    return true;
  }
  return Number(b.processed_chunks || 0) > 0 || Number(b.rolled_back_count || 0) > 0;
});

const canResumeDataEntryBatch = computed(() => {
  const b = dataEntryBatch.value;
  if (!b || !dataEntryBatchKey.value) return false;
  if (['completed', 'rolled_back', 'cancelled'].includes(dataEntryBatchStatus.value)) return false;
  if (b.is_resumable !== undefined) return Boolean(b.is_resumable);
  return ['partial_completed', 'failed'].includes(dataEntryBatchStatus.value);
});

const canRollbackDataEntryBatch = computed(() => {
  const b = dataEntryBatch.value;
  if (!b || !dataEntryBatchKey.value) return false;
  if (dataEntryBatchStatus.value === 'rolled_back') return false;
  if (b.can_rollback !== undefined) return Boolean(b.can_rollback);
  return Number(b.inserted_count || 0) > 0 || Number(b.updated_count || 0) > 0;
});

const dataEntryRefreshLoading = computed(() =>
  Boolean(dataEntryBatchKey.value && store.dataEntryBatchLoading?.[dataEntryBatchKey.value])
);

const isResumingDataEntryBatch = computed(() =>
  Boolean(store.dataEntryActionLoading && store.dataEntryActionKind === 'resume')
);

const isRollingBackDataEntryBatch = computed(() =>
  Boolean(store.dataEntryActionLoading && store.dataEntryActionKind === 'rollback')
);

const isDataEntryBusy = computed(() =>
  Boolean(isBusy.value || store.dataEntryActionLoading)
);

function flattenMessageList(raw) {
  if (!raw) return [];
  if (Array.isArray(raw)) {
    return raw.flatMap((item) => {
      if (typeof item === 'string') return [item];
      if (item && typeof item === 'object') {
        if (item.message || item.error || item.detail) {
          const prefix = item.row_number !== undefined
            ? `${t('ai_mutation_data_entry_row_number')} ${item.row_number}: `
            : (item.chunk_index !== undefined
                ? `${t('ai_mutation_data_entry_chunk_label', { index: item.chunk_index })}: `
                : '');
          return [`${prefix}${item.message || item.error || item.detail}`];
        }
        return Object.entries(item).flatMap(([k, v]) => {
          if (Array.isArray(v)) return v.map((msg) => `${k}: ${String(msg)}`);
          return [`${k}: ${formatPreviewValue(v)}`];
        });
      }
      return [String(item)];
    }).filter(Boolean);
  }
  if (typeof raw === 'object') {
    const nested = raw.errors || raw.messages || raw.items;
    if (Array.isArray(nested)) return flattenMessageList(nested);
    return Object.entries(raw).flatMap(([k, v]) => {
      if (Array.isArray(v)) return v.map((msg) => `${k}: ${String(msg)}`);
      if (v && typeof v === 'object') return flattenMessageList(v);
      if (v === null || v === undefined || v === '') return [];
      return [`${k}: ${formatPreviewValue(v)}`];
    });
  }
  return [String(raw)];
}

const dataEntryValidationErrors = computed(() => {
  const b = dataEntryBatch.value;
  const raw = b?.validation_summary ?? b?.validation_summary_json ?? props.proposal?.preview_summary?.validation_summary;
  return flattenMessageList(raw);
});

const dataEntryChunkErrors = computed(() => {
  const b = dataEntryBatch.value;
  const raw = b?.chunk_errors ?? props.proposal?.preview_summary?.chunk_errors;
  return flattenMessageList(raw);
});

const dataEntryWarnings = computed(() => {
  const b = dataEntryBatch.value;
  const raw = b?.warnings ?? b?.warnings_json;
  return flattenMessageList(raw);
});

const dataEntrySampleRows = computed(() => {
  const b = dataEntryBatch.value;
  const raw = b?.preview_sample
    ?? b?.preview_sample_json
    ?? props.proposal?.preview_summary?.preview_sample
    ?? props.proposal?.preview_summary?.sample_rows
    ?? [];
  if (!Array.isArray(raw)) return [];
  // Strictly bounded to <= 20 rows so huge imports never freeze the DOM.
  return raw.slice(0, 20).map((entry, idx) => {
    if (!entry || typeof entry !== 'object') {
      return { __rowNumber: idx + 1, fields: { value: entry } };
    }
    const inner = (entry.values && typeof entry.values === 'object')
      ? entry.values
      : ((entry.data && typeof entry.data === 'object') ? entry.data : entry);
    const fields = { ...inner };
    delete fields.__rowNumber;
    return {
      __rowNumber: entry.row_number ?? entry.row ?? (idx + 1),
      fields,
    };
  });
});

const dataEntrySampleColumns = computed(() => {
  const cols = [];
  const seen = new Set();
  for (const row of dataEntrySampleRows.value) {
    for (const k of Object.keys(row.fields || {})) {
      if (k.startsWith('__') || k === 'row_number' || k === 'errors') continue;
      if (!seen.has(k)) {
        seen.add(k);
        cols.push(k);
      }
    }
  }
  return cols;
});

function isNumericOrCodeValue(val) {
  if (typeof val === 'number' || typeof val === 'boolean') return true;
  if (typeof val === 'string' && /^[0-9.,\-/:+]+$/.test(val.trim())) return true;
  return false;
}

const proposalAccentColor = computed(() => {
  if (isSoftDeleteProposal.value) return '#D97706';
  if (isRestoreProposal.value) return '#10B981';
  if (isDataEntryProposal.value) return '#42A5F5';
  if (isProductionProposal.value) return '#00897B';
  if (isShippingProposal.value) return '#4643a0';
  if (isChargesProposal.value) return '#42A5F5';
  return '#2563EB';
});

const dialogControlColor = computed(() =>
  isSoftDeleteProposal.value
    ? '#D97706'
    : (isRestoreProposal.value
        ? '#10B981'
        : (isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : '#42A5F5')))
);

const stockImpactAccentColor = computed(() =>
  isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : '#2563EB')
);

const acknowledged = ref(false);
const typedChallenge = ref('');
const cancelReason = ref('');
const hashCopied = ref(false);
const batchHashCopied = ref(false);
const rollbackConfirmOpen = ref(false);
const nowMs = ref(Date.now());

let countdownTimer = null;
let copyResetTimer = null;

const isBusy = computed(() => Boolean(props.loading || props.executing));

function startCountdown() {
  stopCountdown();
  nowMs.value = Date.now();
  if (!props.modelValue || !props.proposal?.expires_at) return;
  countdownTimer = setInterval(() => {
    nowMs.value = Date.now();
  }, 1000);
}

function stopCountdown() {
  if (countdownTimer) {
    clearInterval(countdownTimer);
    countdownTimer = null;
  }
}

watch(
  () => [props.modelValue, props.proposal?.uuid, props.proposal?.expires_at],
  ([open]) => {
    if (open) {
      startCountdown();
    } else {
      stopCountdown();
    }
  },
  { immediate: true }
);

watch(
  () => [props.modelValue, props.proposal?.uuid],
  ([open]) => {
    if (open) {
      acknowledged.value = Boolean(props.proposal?.acknowledged_at);
      typedChallenge.value = '';
      cancelReason.value = '';
      hashCopied.value = false;
      batchHashCopied.value = false;
      rollbackConfirmOpen.value = false;
    }
  }
);

onBeforeUnmount(() => {
  stopCountdown();
  if (copyResetTimer) {
    clearTimeout(copyResetTimer);
    copyResetTimer = null;
  }
});

const expiresAtMs = computed(() => {
  if (!props.proposal?.expires_at) return null;
  const parsed = Date.parse(props.proposal.expires_at);
  return Number.isFinite(parsed) ? parsed : null;
});

const remainingSeconds = computed(() => {
  if (expiresAtMs.value === null) return null;
  return Math.max(0, Math.floor((expiresAtMs.value - nowMs.value) / 1000));
});

const isExpired = computed(() => {
  if (props.proposal?.status === 'expired') return true;
  if (remainingSeconds.value === null) return false;
  return remainingSeconds.value <= 0;
});

const expiryDisplay = computed(() => {
  if (isExpired.value) return t('ai_mutation_expired_label');
  if (remainingSeconds.value === null) return '—';
  const total = remainingSeconds.value;
  const hrs = Math.floor(total / 3600);
  const mins = Math.floor((total % 3600) / 60);
  const secs = total % 60;
  const pad = (n) => String(n).padStart(2, '0');
  const formatted = hrs > 0 ? `${pad(hrs)}:${pad(mins)}:${pad(secs)}` : `${pad(mins)}:${pad(secs)}`;
  return t('ai_mutation_expires_in', { time: formatted });
});

const riskLevel = computed(() => String(props.proposal?.risk_level || 'medium').toLowerCase());

const riskColor = computed(() => {
  if (riskLevel.value === 'high') return 'error';
  if (riskLevel.value === 'low') return 'success';
  return 'warning';
});

const riskIcon = computed(() => {
  if (riskLevel.value === 'high') return 'mdi-alert-octagon-outline';
  if (riskLevel.value === 'low') return 'mdi-shield-check';
  return 'mdi-alert-outline';
});

const riskLabel = computed(() => {
  if (riskLevel.value === 'high') return t('ai_mutation_risk_high');
  if (riskLevel.value === 'low') return t('ai_mutation_risk_low');
  return t('ai_mutation_risk_medium');
});

const statusValue = computed(() => String(props.proposal?.status || 'draft').toLowerCase());

const isTerminalResultStatus = computed(() =>
  ['executed', 'queued', 'conflict', 'failed', 'cancelled', 'expired'].includes(statusValue.value)
);

const statusChipColor = computed(() => {
  switch (statusValue.value) {
    case 'executed':
    case 'confirmed':
      return 'success';
    case 'queued':
      return isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : (isChargesProposal.value ? '#42A5F5' : '#2563EB'));
    case 'conflict':
      return 'warning';
    case 'cancelled':
      return 'grey-darken-1';
    case 'expired':
    case 'failed':
      return 'error';
    case 'awaiting_confirmation':
      return 'amber-darken-2';
    default:
      return '#42A5F5';
  }
});

const statusLabel = computed(() => {
  const key = `ai_mutation_status_${statusValue.value}`;
  const translated = t(key);
  return translated && translated !== key ? translated : statusValue.value;
});

const truncatedHash = computed(() => {
  const h = String(props.proposal?.proposal_hash || '');
  if (!h) return '—';
  if (h.length <= 18) return h;
  return `${h.slice(0, 10)}…${h.slice(-8)}`;
});

const previewSummary = computed(() => {
  const ps = props.proposal?.preview_summary;
  return ps && typeof ps === 'object' ? ps : null;
});

const effectiveExecutionResult = computed(() => {
  if (props.executionResult && typeof props.executionResult === 'object') {
    return props.executionResult;
  }
  if (props.proposal?.execution_result && typeof props.proposal.execution_result === 'object') {
    return props.proposal.execution_result;
  }
  if (previewSummary.value?.execution_result && typeof previewSummary.value.execution_result === 'object') {
    return previewSummary.value.execution_result;
  }
  if (props.proposal?.result_summary && typeof props.proposal.result_summary === 'object') {
    return props.proposal.result_summary;
  }
  return null;
});

const resolvedAuditRef = computed(() =>
  props.proposal?.audit_ref
  || effectiveExecutionResult.value?.audit_ref
  || previewSummary.value?.execution_result?.audit_ref
  || previewSummary.value?.audit_ref
  || ''
);

const showResultPanel = computed(() =>
  ['executed', 'queued', 'conflict', 'failed'].includes(statusValue.value)
);

const resultPanelVariant = computed(() => {
  if (statusValue.value === 'executed') return 'executed';
  if (statusValue.value === 'queued') return 'queued';
  if (statusValue.value === 'conflict') return 'conflict';
  return 'failed';
});

const resultPanelColor = computed(() => {
  if (statusValue.value === 'executed') return 'success';
  if (statusValue.value === 'queued') return isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : (isChargesProposal.value ? '#42A5F5' : '#2563EB'));
  if (statusValue.value === 'conflict') return 'warning';
  return 'error';
});

const resultPanelIcon = computed(() => {
  if (statusValue.value === 'executed') return 'mdi-check-decagram-outline';
  if (statusValue.value === 'queued') return 'mdi-clock-fast';
  if (statusValue.value === 'conflict') return 'mdi-source-branch-sync';
  return 'mdi-alert-circle-outline';
});

const resultPanelTitle = computed(() => {
  if (statusValue.value === 'executed') return t('ai_mutation_result_executed_title');
  if (statusValue.value === 'queued') return t('ai_mutation_result_queued_title');
  if (statusValue.value === 'conflict') return t('ai_mutation_result_conflict_title');
  return t('ai_mutation_result_failed_title');
});

const resultSummaryMessage = computed(() => {
  const res = effectiveExecutionResult.value;
  return (
    res?.message
    || res?.summary
    || props.proposal?.execution_message
    || props.proposal?.error_message
    || (statusValue.value === 'executed'
      ? (isProductionProposal.value
          ? t('ai_mutation_production_snackbar_executed', { action: props.proposal?.action_name || 'production' })
          : (isShippingProposal.value
              ? t('ai_mutation_shipping_snackbar_executed', { action: props.proposal?.action_name || 'shippings' })
              : (isChargesProposal.value
                  ? t('ai_mutation_charges_snackbar_executed', { action: props.proposal?.action_name || 'charges' })
                  : t('ai_mutation_snackbar_executed_desc'))))
      : '')
  );
});

const resolvedExecutedAt = computed(() =>
  props.proposal?.executed_at || effectiveExecutionResult.value?.executed_at || null
);

const resolvedQueuedAt = computed(() =>
  props.proposal?.queued_at || effectiveExecutionResult.value?.queued_at || null
);

const resolvedMovementRef = computed(() =>
  effectiveExecutionResult.value?.movement?.reference
  || effectiveExecutionResult.value?.spare_part_movement?.reference
  || effectiveExecutionResult.value?.movement_reference
  || props.proposal?.movement_reference
  || ''
);

const resolvedAffectedCount = computed(() => {
  const raw = effectiveExecutionResult.value?.affected_count
    ?? props.proposal?.affected_count
    ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

function formatPreviewValue(val) {
  if (val === null || val === undefined || val === '') return '—';
  if (typeof val === 'object') {
    try {
      return JSON.stringify(val);
    } catch {
      return String(val);
    }
  }
  return String(val);
}

const previewValidationErrors = computed(() => {
  const raw = previewSummary.value?.validation_errors;
  if (!Array.isArray(raw)) return [];
  return raw
    .map((item) => (typeof item === 'string' ? item : (item?.message || item?.error || '')))
    .filter(Boolean);
});

const financialSummary = computed(() => {
  if (!isChargesProposal.value) return null;
  const fs = previewSummary.value?.financial_summary;
  return fs && typeof fs === 'object' ? fs : null;
});

const chargesTotalWeight = computed(() => {
  const fs = financialSummary.value;
  if (!fs) return null;
  const raw = fs.total_weight_kg ?? fs.total_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const chargesTvaRateLabel = computed(() => {
  const rate = financialSummary.value?.tva_rate;
  if (rate === null || rate === undefined || rate === '') return '—';
  return formatNum(rate);
});

const chargesDraftStateKey = computed(() => {
  const fs = financialSummary.value;
  const action = String(props.proposal?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_charge' || statusValue.value === 'cancelled' || fs?.is_cancelled || fs?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(fs?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const chargesDraftStateLabel = computed(() => {
  if (chargesDraftStateKey.value === 'cancelled') return t('ai_mutation_charges_state_cancelled');
  if (chargesDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_charges_state_invoicing_ready');
  return t('ai_mutation_charges_state_draft');
});

const chargesDraftStateColor = computed(() => {
  if (chargesDraftStateKey.value === 'cancelled') return 'error';
  if (chargesDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#42A5F5';
});

const chargesHighValueExceeded = computed(() =>
  Boolean(
    financialSummary.value?.exceeds_high_value_threshold
    ?? previewSummary.value?.exceeds_high_value_threshold
  )
);

const chargesPlafondWarning = computed(() => {
  const p = financialSummary.value?.plafond;
  return Boolean(p && (p.is_reached || p.is_blocked));
});

const chargeSupplierTag = computed(() => {
  const fs = financialSummary.value;
  const ps = previewSummary.value;
  const payloadCharge = props.proposal?.normalized_payload?.charge;
  const target0 = Array.isArray(props.proposal?.target_identifiers) ? props.proposal.target_identifiers[0] : null;
  const name = fs?.supplier_name || ps?.supplier_name || payloadCharge?.supplier_name;
  if (name) return String(name);
  const id = fs?.supplier_id ?? ps?.supplier_id ?? payloadCharge?.supplier_id ?? target0?.supplier_id;
  return id !== null && id !== undefined && id !== '' ? `#${id}` : '';
});

const chargeCategoryTag = computed(() => {
  const fs = financialSummary.value;
  const ps = previewSummary.value;
  const payloadCharge = props.proposal?.normalized_payload?.charge;
  const target0 = Array.isArray(props.proposal?.target_identifiers) ? props.proposal.target_identifiers[0] : null;
  const name = fs?.category_name || fs?.charge_category_name || ps?.category_name || ps?.charge_category_name;
  if (name) return String(name);
  const id = fs?.charge_category_id ?? ps?.charge_category_id ?? payloadCharge?.charge_category_id ?? target0?.charge_category_id;
  return id !== null && id !== undefined && id !== '' ? `#${id}` : '';
});

const chargeLines = computed(() => {
  if (!isChargesProposal.value) return [];
  const raw = previewSummary.value?.charge_lines;
  if (!Array.isArray(raw)) return [];
  return raw
    .filter((line) => line && typeof line === 'object')
    .map((line) => ({
      article:
        line.article_description
        || line.article
        || line.detail_charge_category_name
        || line.category_name
        || (line.detail_charge_category_id ? `#${line.detail_charge_category_id}` : '—'),
      weight: line.weight ?? 0,
      unit_price: line.unit_price ?? 0,
      total_price: line.total_price ?? 0,
      warehouse_name: line.warehouse_name || (line.warehouse_id ? `#${line.warehouse_id}` : ''),
      warehouse_operation: line.warehouse_operation || '',
      batch_index: line.batch_index !== undefined && line.batch_index !== null ? Number(line.batch_index) : null,
    }));
});

const productionSummary = computed(() => {
  if (!isProductionProposal.value) return null;
  const ps = previewSummary.value?.production_summary;
  return ps && typeof ps === 'object' ? ps : null;
});

const productionTotalWeight = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.total_weight_kg ?? ps.total_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionTotalPrice = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.total_price_mad ?? ps.total_price ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionSecondaryPkgCost = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.total_secondary_packaging_cost_mad ?? ps.total_secondary_packaging_cost ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionFreshWeight = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.fresh_reception_weight_kg ?? ps.fresh_reception_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionFrozenWeight = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.frozen_production_weight_kg ?? ps.frozen_production_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionGuanoWeight = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.guano_production_weight_kg ?? ps.guano_production_weight ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionEquilibriumKg = computed(() => {
  const ps = productionSummary.value;
  if (!ps) return null;
  const raw = ps.equilibrium_kg ?? ps.equilibrium ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const productionEquilibriumStatus = computed(() => {
  const st = String(productionSummary.value?.equilibrium_status || '').toLowerCase();
  if (['surplus', 'shortage', 'balanced'].includes(st)) return st;
  return '';
});

const productionEquilibriumColor = computed(() => {
  if (productionEquilibriumStatus.value === 'surplus') return 'warning';
  if (productionEquilibriumStatus.value === 'shortage') return 'error';
  return 'success';
});

const productionEquilibriumLabel = computed(() => {
  const st = productionEquilibriumStatus.value;
  if (st === 'surplus') return t('ai_mutation_production_eq_surplus');
  if (st === 'shortage') return t('ai_mutation_production_eq_shortage');
  if (st === 'balanced') return t('ai_mutation_production_eq_balanced');
  return '';
});

const productionChargeId = computed(() => {
  const ps = productionSummary.value;
  const target0 = Array.isArray(props.proposal?.target_identifiers)
    ? props.proposal.target_identifiers[0]
    : null;
  const raw = ps?.charge_id
    ?? props.proposal?.normalized_payload?.production?.charge_id
    ?? target0?.charge_id
    ?? null;
  if (raw === null || raw === undefined || raw === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) && n > 0 ? n : null;
});

const productionDraftStateKey = computed(() => {
  const ps = productionSummary.value;
  const action = String(props.proposal?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_production' || statusValue.value === 'cancelled' || ps?.is_cancelled || ps?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(ps?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const productionDraftStateLabel = computed(() => {
  if (productionDraftStateKey.value === 'cancelled') return t('ai_mutation_production_state_cancelled');
  if (productionDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_production_state_invoicing_ready');
  return t('ai_mutation_production_state_draft');
});

const productionDraftStateColor = computed(() => {
  if (productionDraftStateKey.value === 'cancelled') return 'error';
  if (productionDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#00897B';
});

function collectTrackingValues(field) {
  const ps = productionSummary.value;
  const prodPayload = props.proposal?.normalized_payload?.production;
  const targetList = Array.isArray(props.proposal?.target_identifiers) ? props.proposal.target_identifiers : [];
  const bulkItems = Array.isArray(props.proposal?.normalized_payload?.items)
    ? props.proposal.normalized_payload.items
    : [];
  const raw = [
    ...(Array.isArray(ps?.[field]) ? ps[field] : (ps?.[field] ? [ps[field]] : [])),
    ...(Array.isArray(prodPayload?.[field]) ? prodPayload[field] : (prodPayload?.[field] ? [prodPayload[field]] : [])),
    ...targetList.flatMap((tItem) => (Array.isArray(tItem?.[field]) ? tItem[field] : (tItem?.[field] ? [tItem[field]] : []))),
    ...bulkItems.flatMap((bItem) => (Array.isArray(bItem?.[field]) ? bItem[field] : (bItem?.[field] ? [bItem[field]] : []))),
  ];
  return [...new Set(raw.map((v) => String(v || '').trim()).filter(Boolean))];
}

const productionReceptionTracking = computed(() =>
  isProductionProposal.value ? collectTrackingValues('reception_tracking_number') : []
);

const productionOutputTracking = computed(() =>
  isProductionProposal.value ? collectTrackingValues('production_tracking_number') : []
);

const productionLines = computed(() => {
  if (!isProductionProposal.value) return [];
  const raw = previewSummary.value?.production_lines;
  if (!Array.isArray(raw)) return [];

  const warehouseNameByLine = new Map();
  const rawImpact = previewSummary.value?.stock_impact;
  if (Array.isArray(rawImpact)) {
    for (const sItem of rawImpact) {
      if (!sItem || typeof sItem !== 'object' || !sItem.warehouse_name) continue;
      const key = `${sItem.batch_index ?? 'single'}:${sItem.line ?? ''}`;
      if (!warehouseNameByLine.has(key)) {
        warehouseNameByLine.set(key, String(sItem.warehouse_name));
      }
    }
  }

  return raw
    .filter((line) => line && typeof line === 'object')
    .map((line) => {
      const batchIdx = line.batch_index !== undefined && line.batch_index !== null ? Number(line.batch_index) : null;
      const lookupKey = `${batchIdx ?? 'single'}:${line.line ?? ''}`;
      return {
        article:
          line.article_description
          || line.article
          || line.detail_production_category_name
          || line.category_name
          || (line.detail_production_category_id ? `#${line.detail_production_category_id}` : '—'),
        weight: line.weight ?? 0,
        nbr_box: line.nbr_box ?? 0,
        unit_price: line.unit_price ?? 0,
        total_price: line.total_price ?? 0,
        warehouse_name:
          line.warehouse_name
          || warehouseNameByLine.get(lookupKey)
          || (line.warehouse_id ? `#${line.warehouse_id}` : ''),
        warehouse_operation: line.warehouse_operation || '',
        batch_index: batchIdx,
      };
    });
});

const shippingSummary = computed(() => {
  if (!isShippingProposal.value) return null;
  const ss = previewSummary.value?.shipping_summary;
  if (ss && typeof ss === 'object') return ss;
  const fs = previewSummary.value?.financial_summary;
  return fs && typeof fs === 'object' ? fs : null;
});

const shippingSubtotalHt = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.subtotal_ht ?? ss.total_price_mad ?? previewSummary.value?.financial_summary?.subtotal_ht ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingTvaRateLabel = computed(() => {
  const rate = shippingSummary.value?.tva_rate ?? previewSummary.value?.financial_summary?.tva_rate;
  if (rate === null || rate === undefined || rate === '') return '—';
  return formatNum(rate);
});

const shippingTvaAmount = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.tva_amount ?? previewSummary.value?.financial_summary?.tva_amount ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingTotalTtc = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.total_ttc ?? previewSummary.value?.financial_summary?.total_ttc ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingTotalWeight = computed(() => {
  const ss = shippingSummary.value;
  if (!ss) return null;
  const raw = ss.total_weight_kg ?? ss.total_weight ?? previewSummary.value?.financial_summary?.total_weight_kg ?? null;
  if (raw === null || raw === undefined) return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
});

const shippingDirection = computed(() => {
  const ss = shippingSummary.value;
  const shipPayload = props.proposal?.normalized_payload?.shipping;
  const target0 = Array.isArray(props.proposal?.target_identifiers)
    ? props.proposal.target_identifiers[0]
    : null;
  const raw = ss?.direction ?? shipPayload?.direction ?? target0?.direction ?? '';
  const dir = String(raw || '').toLowerCase();
  if (dir === 'export' || dir === 'local') return dir;
  return '';
});

const shippingClientLabel = computed(() => {
  const ss = shippingSummary.value;
  const ps = previewSummary.value;
  const shipPayload = props.proposal?.normalized_payload?.shipping;
  const target0 = Array.isArray(props.proposal?.target_identifiers) ? props.proposal.target_identifiers[0] : null;
  const name = ss?.client_name || ps?.client_name || shipPayload?.client_name;
  if (name) return String(name);
  const id = ss?.client_id ?? ps?.client_id ?? shipPayload?.client_id ?? target0?.client_id;
  return id !== null && id !== undefined && id !== '' ? `#${id}` : '';
});

const shippingCarrierLabel = computed(() => {
  const ss = shippingSummary.value;
  const shipPayload = props.proposal?.normalized_payload?.shipping;
  const parts = [];
  const shipVal = ss?.ship_name || (ss?.ship_id ? `#${ss.ship_id}` : (shipPayload?.ship_id ? `#${shipPayload.ship_id}` : ''));
  if (shipVal) parts.push(`${t('ship')}: ${shipVal}`);

  const originVal = ss?.origin_name || (ss?.origin_id ? `#${ss.origin_id}` : (shipPayload?.origin_id ? `#${shipPayload.origin_id}` : ''));
  if (originVal) parts.push(`${t('origin')}: ${originVal}`);

  const rawTrucks = Array.isArray(ss?.truck_names) && ss.truck_names.length
    ? ss.truck_names
    : (ss?.truck_names && typeof ss.truck_names === 'string'
        ? [ss.truck_names]
        : (Array.isArray(ss?.truck_ids) && ss.truck_ids.length
            ? ss.truck_ids.map((id) => `#${id}`)
            : (Array.isArray(shipPayload?.truck_ids) && shipPayload.truck_ids.length
                ? shipPayload.truck_ids.map((id) => `#${id}`)
                : [])));
  if (rawTrucks.length > 0) {
    parts.push(`${t('truck')}: ${rawTrucks.join(', ')}`);
  }
  return parts.join(' · ');
});

const shippingTrackingChips = computed(() => {
  if (!isShippingProposal.value) return [];
  const ss = shippingSummary.value;
  const shipPayload = props.proposal?.normalized_payload?.shipping;
  const targetList = Array.isArray(props.proposal?.target_identifiers) ? props.proposal.target_identifiers : [];
  const bulkItems = Array.isArray(props.proposal?.normalized_payload?.items) ? props.proposal.normalized_payload.items : [];
  const rawImpact = Array.isArray(previewSummary.value?.stock_impact) ? previewSummary.value.stock_impact : [];
  const toList = (val) => (Array.isArray(val) ? val : (val ? [val] : []));
  const raw = [
    ...toList(ss?.shipping_tracking_number),
    ...toList(ss?.tracking_onp_numbers),
    ...toList(shipPayload?.shipping_tracking_number),
    ...toList(shipPayload?.tracking_onp_numbers),
    ...targetList.flatMap((tItem) => [
      ...toList(tItem?.shipping_tracking_number),
      ...toList(tItem?.tracking_onp_numbers),
    ]),
    ...bulkItems.flatMap((bItem) => [
      ...toList(bItem?.shipping_tracking_number),
      ...toList(bItem?.tracking_onp_numbers),
    ]),
    ...rawImpact.map((sItem) => sItem?.lot_number || (sItem?.selected_balance_id ? `Lot #${sItem.selected_balance_id}` : '')),
  ];
  return [...new Set(raw.map((v) => String(v || '').trim()).filter(Boolean))];
});

const shippingPlafondWarning = computed(() => {
  const p = shippingSummary.value?.client_plafond
    || shippingSummary.value?.plafond
    || previewSummary.value?.financial_summary?.plafond;
  return Boolean(p && (p.is_reached || p.is_blocked));
});

const shippingDraftStateKey = computed(() => {
  const ss = shippingSummary.value;
  const action = String(props.proposal?.action_name || '').toLowerCase();
  if (action === 'cancel_draft_shipping' || statusValue.value === 'cancelled' || ss?.is_cancelled || ss?.deleted_at) {
    return 'cancelled';
  }
  if (Boolean(ss?.allow_invoice)) {
    return 'invoicing_ready';
  }
  return 'draft';
});

const shippingDraftStateLabel = computed(() => {
  if (shippingDraftStateKey.value === 'cancelled') return t('ai_mutation_shipping_state_cancelled');
  if (shippingDraftStateKey.value === 'invoicing_ready') return t('ai_mutation_shipping_state_invoicing_ready');
  return t('ai_mutation_shipping_state_draft');
});

const shippingDraftStateColor = computed(() => {
  if (shippingDraftStateKey.value === 'cancelled') return 'error';
  if (shippingDraftStateKey.value === 'invoicing_ready') return 'success';
  return '#4643a0';
});

const shippingLines = computed(() => {
  if (!isShippingProposal.value) return [];
  const raw = previewSummary.value?.shipping_lines;
  if (!Array.isArray(raw)) return [];

  const warehouseNameByLine = new Map();
  const lotByLine = new Map();
  const rawImpact = previewSummary.value?.stock_impact;
  if (Array.isArray(rawImpact)) {
    for (const sItem of rawImpact) {
      if (!sItem || typeof sItem !== 'object') continue;
      const key = `${sItem.batch_index ?? 'single'}:${sItem.line ?? ''}`;
      if (sItem.warehouse_name && !warehouseNameByLine.has(key)) {
        warehouseNameByLine.set(key, String(sItem.warehouse_name));
      }
      const lotVal = sItem.lot_number || (sItem.selected_balance_id ? `Lot #${sItem.selected_balance_id}` : '');
      if (lotVal && !lotByLine.has(key)) {
        lotByLine.set(key, String(lotVal));
      }
    }
  }

  return raw
    .filter((line) => line && typeof line === 'object')
    .map((line) => {
      const batchIdx = line.batch_index !== undefined && line.batch_index !== null ? Number(line.batch_index) : null;
      const lookupKey = `${batchIdx ?? 'single'}:${line.line ?? ''}`;
      const lotRef = line.lot_number
        || lotByLine.get(lookupKey)
        || (line.selected_balance_id ? `Lot #${line.selected_balance_id}` : '');
      return {
        article:
          line.article_description
          || line.article
          || line.detail_shipping_category_name
          || line.category_name
          || (line.detail_shipping_category_id ? `#${line.detail_shipping_category_id}` : '—'),
        weight: line.weight ?? 0,
        nbr_box: line.nbr_box ?? 0,
        unit_price: line.unit_price ?? 0,
        total_price: line.total_price ?? 0,
        warehouse_name:
          line.warehouse_name
          || warehouseNameByLine.get(lookupKey)
          || (line.warehouse_id ? `#${line.warehouse_id}` : ''),
        warehouse_operation: line.warehouse_operation || '',
        lot_ref: lotRef,
        batch_index: batchIdx,
      };
    });
});

const stockImpactItems = computed(() => {
  const raw = previewSummary.value?.stock_impact;
  if (!raw) return [];
  const list = Array.isArray(raw) ? raw : (typeof raw === 'object' ? [raw] : []);
  return list
    .filter((item) => item && typeof item === 'object')
    .map((item) => {
      if (isProductionProposal.value || isShippingProposal.value) {
        const isWeight = item.weight_delta_kg !== undefined && item.weight_delta_kg !== null;
        const isBoxes = item.nbr_box_restored !== undefined || item.nbr_box !== undefined;
        const stockBefore = item.available_before_kg ?? item.stock_before ?? item.before ?? null;
        const rawDelta = isWeight
          ? item.weight_delta_kg
          : (item.nbr_box_restored !== undefined
              ? item.nbr_box_restored
              : (item.nbr_box !== undefined ? -Math.abs(Number(item.nbr_box)) : (item.delta ?? null)));
        const stockAfter = item.projected_after_kg ?? item.stock_after ?? item.after ?? null;
        const whName = item.warehouse_name || (item.warehouse_id ? `#${item.warehouse_id}` : '');
        const kindLabel = item.kind ? String(item.kind).replace(/_/g, ' ') : '';
        return {
          reference: item.lot_number || (item.selected_balance_id ? `Lot #${item.selected_balance_id}` : (item.line ? `#${item.line}` : '')),
          name: whName ? (kindLabel ? `${whName} · ${kindLabel}` : whName) : (kindLabel || '—'),
          movement_type: item.warehouse_operation || item.reversed_operation || item.kind || '',
          stock_before: stockBefore !== null && stockBefore !== undefined ? Number(stockBefore) : null,
          delta: rawDelta !== null && rawDelta !== undefined ? Number(rawDelta) : null,
          stock_after: stockAfter !== null && stockAfter !== undefined ? Number(stockAfter) : null,
          unit: isWeight ? 'Kg' : (isBoxes ? 'box' : (item.unit || '')),
          unit_cost: null,
          total_cost: item.secondary_packaging_cost_mad !== undefined && item.secondary_packaging_cost_mad !== null
            ? Number(item.secondary_packaging_cost_mad)
            : null,
          will_trigger_low_stock: Boolean(item.will_trigger_low_stock),
        };
      }
      const stockBefore = item.stock_before ?? item.before ?? null;
      const delta = item.delta ?? item.quantity_delta ?? item.quantity ?? null;
      const stockAfter = item.stock_after ?? item.after ?? null;
      const unitCost = item.unit_cost ?? item.unit_price ?? null;
      const totalCost = item.total_cost ?? item.total_price ?? item.total_amount ?? null;
      return {
        reference: item.reference || item.sku || item.part_reference || item.spare_part_reference || '',
        name: item.name || item.part_name || item.spare_part_name || '',
        movement_type: item.movement_type || item.movement || item.type || '',
        stock_before: stockBefore !== null && stockBefore !== undefined ? Number(stockBefore) : null,
        delta: delta !== null && delta !== undefined ? Number(delta) : null,
        stock_after: stockAfter !== null && stockAfter !== undefined ? Number(stockAfter) : null,
        unit: item.unit || '',
        unit_cost: unitCost !== null && unitCost !== undefined ? Number(unitCost) : null,
        total_cost: totalCost !== null && totalCost !== undefined ? Number(totalCost) : null,
        will_trigger_low_stock: Boolean(item.will_trigger_low_stock),
      };
    });
});

function movementBadgeColor(type) {
  const tVal = String(type || '').toLowerCase();
  if (tVal === 'stock_in' || tVal === 'return') return 'success';
  if (tVal === 'stock_out') return isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : '#2563EB');
  if (tVal === 'adjustment') return 'warning';
  if (tVal === 'reversal' || tVal.includes('reversal')) return 'error';
  return isProductionProposal.value ? '#00897B' : (isShippingProposal.value ? '#4643a0' : '#42A5F5');
}

function formatMovementLabel(type) {
  const tVal = String(type || '').toLowerCase();
  const key = `spare_part_movement_${tVal}`;
  const translated = t(key);
  if (translated && translated !== key) return translated;
  return tVal.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

const diffRows = computed(() => {
  const changes = previewSummary.value?.changes;
  if (!Array.isArray(changes) || changes.length === 0) return [];
  return changes.map((item, idx) => {
    if (!item || typeof item !== 'object') {
      return {
        target: `#${idx + 1}`,
        field: '—',
        before: '—',
        after: formatPreviewValue(item),
      };
    }
    return {
      target: String(item.target ?? item.record ?? item.label ?? item.id ?? `#${idx + 1}`),
      field: String(item.field ?? item.column ?? item.key ?? '—'),
      before: formatPreviewValue(item.before ?? item.old ?? item.old_value ?? item.previous),
      after: formatPreviewValue(item.after ?? item.new ?? item.new_value ?? item.next),
    };
  });
});

const aggregateItems = computed(() => {
  const raw = previewSummary.value?.totals || previewSummary.value?.aggregates;
  if (!raw) return [];
  if (Array.isArray(raw)) {
    return raw
      .filter((x) => x && typeof x === 'object')
      .map((x) => ({
        label: String(x.label ?? x.key ?? ''),
        value: formatPreviewValue(x.value ?? x.total),
      }));
  }
  if (typeof raw === 'object') {
    return Object.entries(raw).map(([k, v]) => ({
      label: String(k).replace(/_/g, ' '),
      value: formatPreviewValue(v),
    }));
  }
  return [];
});

const previewWarnings = computed(() => {
  const raw = previewSummary.value?.warnings;
  if (!Array.isArray(raw)) return [];
  return raw
    .map((w) => (typeof w === 'string' ? w : (w?.message || '')))
    .filter(Boolean);
});

const formattedPreviewJson = computed(() => {
  if (!previewSummary.value || diffRows.value.length > 0) return '';
  try {
    return JSON.stringify(previewSummary.value, null, 2);
  } catch {
    return String(previewSummary.value);
  }
});

const challengeMatches = computed(() => {
  if (!props.proposal?.requires_challenge) return true;
  const expected = String(props.proposal?.challenge_phrase || '').trim();
  if (!expected) return false;
  return String(typedChallenge.value || '').trim() === expected;
});

const canInteractWithProposal = computed(() => {
  if (!props.proposal?.uuid) return false;
  if (!props.mutationEnabled || isBusy.value || isExpired.value) return false;
  return statusValue.value === 'awaiting_confirmation';
});

const canCancelProposal = computed(() => {
  if (!props.proposal?.uuid) return false;
  return !['confirmed', 'executed', 'conflict', 'failed', 'cancelled', 'expired'].includes(statusValue.value);
});

const canSubmitConfirm = computed(() => {
  if (!canInteractWithProposal.value) return false;
  if (previewValidationErrors.value.length > 0) return false;
  if (!acknowledged.value) return false;
  if (props.proposal?.requires_challenge && !challengeMatches.value) return false;
  return true;
});

const canShowExecuteButton = computed(() =>
  statusValue.value === 'confirmed'
  && Boolean(props.proposal?.executable)
  && Boolean(props.mutationEnabled)
  && Boolean(props.executionAllowed)
  && !isExpired.value
);

function formatNum(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return String(val ?? '0');
  return n.toLocaleString();
}

function formatMoney(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return '0.00';
  return n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function formatDateTime(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  const map = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
  return new Intl.DateTimeFormat(map[code] || 'en-US', {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(d);
}

async function copyProposalHash() {
  const h = props.proposal?.proposal_hash;
  if (!h || typeof navigator === 'undefined' || !navigator.clipboard) return;
  try {
    await navigator.clipboard.writeText(h);
    hashCopied.value = true;
    if (copyResetTimer) clearTimeout(copyResetTimer);
    copyResetTimer = setTimeout(() => {
      hashCopied.value = false;
    }, 1800);
  } catch {
    // ignore clipboard permission errors
  }
}

async function copyBatchHash() {
  const h = dataEntryBatch.value?.canonical_hash;
  if (!h || typeof navigator === 'undefined' || !navigator.clipboard) return;
  try {
    await navigator.clipboard.writeText(String(h));
    batchHashCopied.value = true;
    setTimeout(() => {
      batchHashCopied.value = false;
    }, 1800);
  } catch {
    // ignore clipboard permission errors
  }
}

async function handleRefreshDataEntryBatch() {
  if (!dataEntryBatchKey.value) return;
  await store.fetchDataEntryBatchStatus(dataEntryBatchKey.value, { silent: false });
}

async function handleResumeDataEntryBatch() {
  if (!dataEntryBatchKey.value || isDataEntryBusy.value) return;
  rollbackConfirmOpen.value = false;
  await store.resumeDataEntryBatch(dataEntryBatchKey.value);
}

async function handleConfirmRollbackDataEntryBatch() {
  if (!dataEntryBatchKey.value || isDataEntryBusy.value) return;
  const res = await store.rollbackDataEntryBatch(dataEntryBatchKey.value);
  if (res?.ok) {
    rollbackConfirmOpen.value = false;
  }
}

function handleDialogToggle(val) {
  if (!val && !isBusy.value) {
    emit('update:modelValue', false);
  }
}

function handleConfirm() {
  if (!canSubmitConfirm.value || !props.proposal?.uuid) return;
  emit('confirm', {
    uuid: props.proposal.uuid,
    proposal_hash: props.proposal.proposal_hash,
    acknowledged: Boolean(acknowledged.value),
    challenge_phrase: props.proposal.requires_challenge ? String(typedChallenge.value || '').trim() : undefined,
  });
}

function handleExecute() {
  if (!canShowExecuteButton.value || isBusy.value || previewValidationErrors.value.length > 0 || !props.proposal?.uuid) return;
  emit('execute', {
    uuid: props.proposal.uuid,
    proposal_hash: props.proposal.proposal_hash,
  });
}

function handleCancel() {
  if (!canCancelProposal.value || isBusy.value || !props.proposal?.uuid) return;
  emit('cancel', {
    uuid: props.proposal.uuid,
    reason: String(cancelReason.value || '').trim(),
  });
}
</script>

<style scoped>
.ai-mut-modal {
  max-height: 92vh;
  background: var(--ai-canvas, #F8FAFC);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.ai-mut-modal--dark {
  background: var(--ai-canvas, #0B1221);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22));
}

.ai-mut-modal--fullscreen {
  max-height: 100dvh;
  height: 100dvh;
  border: none;
}

.ai-mut-body {
  min-height: 0;
  flex: 1 1 auto;
  overflow-y: auto;
  overflow-x: hidden;
}

.ai-mut-body :deep(.v-alert) {
  flex: 0 0 auto !important;
}

.ai-mut-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 14px 18px;
  color: #ffffff;
}

.ai-mut-hero--charges {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
}

.ai-mut-hero--production {
  background: linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%);
}

.ai-mut-hero--shippings {
  background: linear-gradient(135deg, #372e7d 0%, #4643a0 40%, #6c66bb 100%);
}

.ai-mut-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.28);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-mut-hero-title {
  font-size: 1rem;
  font-weight: 700;
  color: #ffffff;
  max-width: 360px;
}

.ai-mut-meta-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 10px;
}

.ai-mut-meta-card {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.22) !important;
}

.ai-mut-stock-card {
  background: rgba(37, 99, 235, 0.05);
  border-color: rgba(37, 99, 235, 0.24) !important;
}

.ai-mut-stock-pill {
  background: rgba(37, 99, 235, 0.07);
}

.ai-mut-charges-card {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.03) 0%, rgba(21, 101, 192, 0.04) 40%, rgba(66, 165, 245, 0.07) 100%);
  border-color: rgba(66, 165, 245, 0.32) !important;
}

.ai-mut-charges-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
}

.ai-mut-charges-kpi {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

.ai-mut-charges-kpi--ttc {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(66, 165, 245, 0.45) !important;
}

.ai-mut-modal--dark .ai-mut-charges-card,
.v-theme--dark .ai-mut-charges-card {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.16) 0%, rgba(21, 101, 192, 0.14) 40%, rgba(66, 165, 245, 0.12) 100%);
  border-color: rgba(66, 165, 245, 0.38) !important;
}

.ai-mut-modal--dark .ai-mut-charges-kpi,
.v-theme--dark .ai-mut-charges-kpi {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(66, 165, 245, 0.28) !important;
}

.ai-mut-modal--dark .ai-mut-charges-kpi--ttc,
.v-theme--dark .ai-mut-charges-kpi--ttc {
  background: rgba(66, 165, 245, 0.18);
  border-color: rgba(66, 165, 245, 0.5) !important;
}

.ai-mut-charges-lines-table th {
  background: rgba(66, 165, 245, 0.08);
  white-space: nowrap;
}

.ai-mut-modal--dark .ai-mut-charges-lines-table th,
.v-theme--dark .ai-mut-charges-lines-table th {
  background: rgba(66, 165, 245, 0.15);
}

.ai-mut-production-card {
  background: linear-gradient(135deg, rgba(0, 105, 92, 0.03) 0%, rgba(0, 137, 123, 0.04) 40%, rgba(38, 166, 154, 0.07) 100%);
  border-color: rgba(0, 137, 123, 0.34) !important;
}

.ai-mut-production-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
}

.ai-mut-production-kpi {
  background: rgba(0, 137, 123, 0.05);
  border-color: rgba(0, 137, 123, 0.24) !important;
}

.ai-mut-production-kpi--total {
  background: rgba(0, 137, 123, 0.1);
  border-color: rgba(0, 137, 123, 0.45) !important;
}

.ai-mut-modal--dark .ai-mut-production-card,
.v-theme--dark .ai-mut-production-card {
  background: linear-gradient(135deg, rgba(0, 105, 92, 0.16) 0%, rgba(0, 137, 123, 0.14) 40%, rgba(38, 166, 154, 0.12) 100%);
  border-color: rgba(38, 166, 154, 0.4) !important;
}

.ai-mut-modal--dark .ai-mut-production-kpi,
.v-theme--dark .ai-mut-production-kpi {
  background: rgba(0, 137, 123, 0.12);
  border-color: rgba(38, 166, 154, 0.28) !important;
}

.ai-mut-modal--dark .ai-mut-production-kpi--total,
.v-theme--dark .ai-mut-production-kpi--total {
  background: rgba(0, 137, 123, 0.2);
  border-color: rgba(38, 166, 154, 0.5) !important;
}

.ai-mut-production-lines-table th {
  background: rgba(0, 137, 123, 0.08);
  white-space: nowrap;
}

.ai-mut-modal--dark .ai-mut-production-lines-table th,
.v-theme--dark .ai-mut-production-lines-table th {
  background: rgba(0, 137, 123, 0.18);
}

.ai-mut-modal--production .ai-mut-meta-card,
.ai-mut-modal--production .ai-mut-agg-pill,
.ai-mut-modal--production .ai-mut-confirm-panel {
  background: rgba(0, 137, 123, 0.05);
  border-color: rgba(0, 137, 123, 0.24) !important;
}

.ai-mut-modal--production.ai-mut-modal--dark .ai-mut-meta-card,
.ai-mut-modal--production.ai-mut-modal--dark .ai-mut-agg-pill,
.ai-mut-modal--production.ai-mut-modal--dark .ai-mut-confirm-panel {
  background: rgba(0, 137, 123, 0.11);
  border-color: rgba(38, 166, 154, 0.3) !important;
}

.ai-mut-modal--production .ai-mut-stock-card {
  background: rgba(0, 137, 123, 0.05);
  border-color: rgba(0, 137, 123, 0.26) !important;
}

.ai-mut-modal--production .ai-mut-stock-pill {
  background: rgba(0, 137, 123, 0.08);
}

.ai-mut-modal--production.ai-mut-modal--dark .ai-mut-stock-card {
  background: rgba(0, 137, 123, 0.12);
  border-color: rgba(38, 166, 154, 0.34) !important;
}

.ai-mut-modal--production.ai-mut-modal--dark .ai-mut-stock-pill {
  background: rgba(0, 137, 123, 0.2);
}

.ai-mut-modal--production .ai-mut-challenge-section {
  border-top-color: rgba(0, 137, 123, 0.35);
}

.ai-mut-modal--production .ai-mut-result-panel--queued {
  background: rgba(0, 137, 123, 0.08);
  border-color: rgba(0, 137, 123, 0.35) !important;
}

.ai-mut-shipping-card {
  background: linear-gradient(135deg, rgba(55, 46, 125, 0.03) 0%, rgba(70, 67, 160, 0.04) 40%, rgba(108, 102, 187, 0.07) 100%);
  border-color: rgba(70, 67, 160, 0.34) !important;
}

.ai-mut-shipping-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
}

.ai-mut-shipping-kpi {
  background: rgba(70, 67, 160, 0.05);
  border-color: rgba(70, 67, 160, 0.24) !important;
}

.ai-mut-shipping-kpi--ttc {
  background: rgba(70, 67, 160, 0.1);
  border-color: rgba(70, 67, 160, 0.45) !important;
}

.ai-mut-modal--dark .ai-mut-shipping-card,
.v-theme--dark .ai-mut-shipping-card {
  background: linear-gradient(135deg, rgba(55, 46, 125, 0.2) 0%, rgba(70, 67, 160, 0.16) 40%, rgba(108, 102, 187, 0.12) 100%);
  border-color: rgba(108, 102, 187, 0.42) !important;
}

.ai-mut-modal--dark .ai-mut-shipping-kpi,
.v-theme--dark .ai-mut-shipping-kpi {
  background: rgba(70, 67, 160, 0.14);
  border-color: rgba(108, 102, 187, 0.3) !important;
}

.ai-mut-modal--dark .ai-mut-shipping-kpi--ttc,
.v-theme--dark .ai-mut-shipping-kpi--ttc {
  background: rgba(70, 67, 160, 0.24);
  border-color: rgba(108, 102, 187, 0.55) !important;
}

.ai-mut-shipping-lines-table th {
  background: rgba(70, 67, 160, 0.08);
  white-space: nowrap;
}

.ai-mut-modal--dark .ai-mut-shipping-lines-table th,
.v-theme--dark .ai-mut-shipping-lines-table th {
  background: rgba(70, 67, 160, 0.2);
}

.ai-mut-modal--shippings .ai-mut-meta-card,
.ai-mut-modal--shippings .ai-mut-agg-pill,
.ai-mut-modal--shippings .ai-mut-confirm-panel {
  background: rgba(70, 67, 160, 0.05);
  border-color: rgba(70, 67, 160, 0.24) !important;
}

.ai-mut-modal--shippings.ai-mut-modal--dark .ai-mut-meta-card,
.ai-mut-modal--shippings.ai-mut-modal--dark .ai-mut-agg-pill,
.ai-mut-modal--shippings.ai-mut-modal--dark .ai-mut-confirm-panel {
  background: rgba(70, 67, 160, 0.14);
  border-color: rgba(108, 102, 187, 0.34) !important;
}

.ai-mut-modal--shippings .ai-mut-stock-card {
  background: rgba(70, 67, 160, 0.05);
  border-color: rgba(70, 67, 160, 0.26) !important;
}

.ai-mut-modal--shippings .ai-mut-stock-pill {
  background: rgba(70, 67, 160, 0.08);
}

.ai-mut-modal--shippings.ai-mut-modal--dark .ai-mut-stock-card {
  background: rgba(70, 67, 160, 0.14);
  border-color: rgba(108, 102, 187, 0.36) !important;
}

.ai-mut-modal--shippings.ai-mut-modal--dark .ai-mut-stock-pill {
  background: rgba(70, 67, 160, 0.22);
}

.ai-mut-modal--shippings .ai-mut-challenge-section {
  border-top-color: rgba(70, 67, 160, 0.35);
}

.ai-mut-modal--shippings .ai-mut-result-panel--queued {
  background: rgba(70, 67, 160, 0.08);
  border-color: rgba(70, 67, 160, 0.35) !important;
}

.ai-mut-result-panel--executed {
  background: rgba(46, 125, 50, 0.07);
  border-color: rgba(46, 125, 50, 0.35) !important;
}

.ai-mut-result-panel--queued {
  background: rgba(37, 99, 235, 0.07);
  border-color: rgba(37, 99, 235, 0.35) !important;
}

.ai-mut-result-panel--conflict {
  background: rgba(245, 158, 11, 0.08);
  border-color: rgba(245, 158, 11, 0.4) !important;
}

.ai-mut-result-panel--failed {
  background: rgba(239, 83, 80, 0.08);
  border-color: rgba(239, 83, 80, 0.4) !important;
}

.ai-mut-agg-pill {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.2) !important;
}

.ai-mut-diff-wrap {
  max-height: 280px;
  overflow: auto;
}

.ai-mut-diff-table {
  background: transparent !important;
}

.ai-mut-diff-before {
  display: inline-block;
  background: rgba(239, 83, 80, 0.12);
  color: #c62828;
}

.ai-mut-diff-after {
  display: inline-block;
  background: rgba(67, 160, 71, 0.12);
  color: #2e7d32;
}

.v-theme--dark .ai-mut-meta-card,
.v-theme--dark .ai-mut-agg-pill {
  background: rgba(66, 165, 245, 0.1);
  border-color: rgba(66, 165, 245, 0.28) !important;
}

.v-theme--dark .ai-mut-stock-card {
  background: rgba(37, 99, 235, 0.12);
  border-color: rgba(66, 165, 245, 0.34) !important;
}

.v-theme--dark .ai-mut-stock-pill {
  background: rgba(37, 99, 235, 0.2);
}

.v-theme--dark .ai-mut-result-panel--executed {
  background: rgba(46, 125, 50, 0.16);
}

.v-theme--dark .ai-mut-result-panel--queued {
  background: rgba(37, 99, 235, 0.16);
}

.v-theme--dark .ai-mut-result-panel--conflict {
  background: rgba(245, 158, 11, 0.16);
}

.v-theme--dark .ai-mut-result-panel--failed {
  background: rgba(239, 83, 80, 0.16);
}

.v-theme--dark .ai-mut-diff-before {
  background: rgba(239, 83, 80, 0.2);
  color: #ff8a80;
}

.v-theme--dark .ai-mut-diff-after {
  background: rgba(102, 187, 106, 0.2);
  color: #a5d6a7;
}

.ai-mut-json-box {
  max-height: 260px;
  overflow: auto;
  background: rgba(128, 128, 128, 0.06);
}

.ai-mut-json-pre {
  margin: 0;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.78rem;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
}

.ai-mut-confirm-panel {
  background: rgba(66, 165, 245, 0.04);
  border-color: rgba(66, 165, 245, 0.22) !important;
}

.v-theme--dark .ai-mut-confirm-panel {
  background: rgba(66, 165, 245, 0.08);
}

.ai-mut-challenge-section {
  border-top: 1px dashed rgba(66, 165, 245, 0.35);
}

.ai-mut-challenge-badge {
  letter-spacing: 0.04em;
}

.ai-mut-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-variant-numeric: tabular-nums;
}

.ai-mut-timer-chip {
  font-variant-numeric: tabular-nums;
}

.ai-mut-diff-card {
  background: var(--ai-surface, #FFFFFF);
  border-color: var(--ai-border, rgba(21, 101, 192, 0.16)) !important;
}

.ai-mut-modal--dark .ai-mut-diff-card,
.v-theme--dark .ai-mut-diff-card {
  background: var(--ai-surface, #131B2E);
  border-color: var(--ai-border, rgba(66, 165, 245, 0.22)) !important;
}

.ai-mut-modal--dark .ai-mut-meta-card,
.ai-mut-modal--dark .ai-mut-confirm-panel,
.ai-mut-modal--dark .ai-mut-json-box,
.ai-mut-modal--dark .ai-mut-diff-wrap {
  background: var(--ai-surface, #131B2E);
}

.ai-mut-btn {
  transition: transform 150ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-mut-btn:active {
  transform: scale(0.97);
}

@media (prefers-reduced-motion: reduce) {
  .ai-mut-btn {
    transition: none;
    transform: none !important;
  }
}

.ai-mut-locked-pill {
  opacity: 0.85;
  cursor: not-allowed;
  user-select: none;
}

.ai-mut-hero--data-entry {
  background: linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%);
}

.ai-mut-data-entry-card {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.03) 0%, rgba(21, 101, 192, 0.04) 40%, rgba(66, 165, 245, 0.07) 100%);
  border-color: rgba(66, 165, 245, 0.34) !important;
}

.ai-mut-data-entry-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 8px;
}

.ai-mut-data-entry-kpi,
.ai-mut-data-entry-hash-row,
.ai-mut-data-entry-progress,
.ai-mut-de-counter {
  background: rgba(66, 165, 245, 0.05);
  border-color: rgba(66, 165, 245, 0.24) !important;
}

.ai-mut-data-entry-counters-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
  gap: 8px;
}

.ai-mut-data-entry-sample-table th {
  background: rgba(66, 165, 245, 0.09);
  white-space: nowrap;
}

.ai-mut-de-scroll-list {
  max-height: 220px;
  overflow-y: auto;
}

.ai-mut-modal--dark .ai-mut-data-entry-card,
.v-theme--dark .ai-mut-data-entry-card {
  background: linear-gradient(135deg, rgba(13, 71, 161, 0.16) 0%, rgba(21, 101, 192, 0.14) 40%, rgba(66, 165, 245, 0.12) 100%);
  border-color: rgba(66, 165, 245, 0.4) !important;
}

.ai-mut-modal--dark .ai-mut-data-entry-kpi,
.ai-mut-modal--dark .ai-mut-data-entry-hash-row,
.ai-mut-modal--dark .ai-mut-data-entry-progress,
.ai-mut-modal--dark .ai-mut-de-counter,
.v-theme--dark .ai-mut-data-entry-kpi,
.v-theme--dark .ai-mut-data-entry-hash-row,
.v-theme--dark .ai-mut-data-entry-progress,
.v-theme--dark .ai-mut-de-counter {
  background: rgba(66, 165, 245, 0.11);
  border-color: rgba(66, 165, 245, 0.3) !important;
}

.ai-mut-modal--dark .ai-mut-data-entry-sample-table th,
.v-theme--dark .ai-mut-data-entry-sample-table th {
  background: rgba(66, 165, 245, 0.16);
}

/* ── Governed Soft Delete & Trash Restore Theme ── */
.ai-mut-hero--soft-delete {
  background: linear-gradient(135deg, #B45309 0%, #D97706 52%, #E11D48 100%);
}

.ai-mut-hero--restore {
  background: linear-gradient(135deg, #047857 0%, #059669 52%, #10B981 100%);
}

.ai-mut-trash-card--soft-delete {
  background: linear-gradient(135deg, rgba(217, 119, 6, 0.04) 0%, rgba(225, 29, 72, 0.04) 100%);
  border-color: rgba(217, 119, 6, 0.34) !important;
}

.ai-mut-trash-card--restore {
  background: linear-gradient(135deg, rgba(5, 150, 105, 0.04) 0%, rgba(16, 185, 129, 0.06) 100%);
  border-color: rgba(16, 185, 129, 0.34) !important;
}

.ai-mut-modal--dark .ai-mut-trash-card--soft-delete,
.v-theme--dark .ai-mut-trash-card--soft-delete {
  background: linear-gradient(135deg, rgba(217, 119, 6, 0.14) 0%, rgba(225, 29, 72, 0.10) 100%);
  border-color: rgba(251, 191, 36, 0.38) !important;
}

.ai-mut-modal--dark .ai-mut-trash-card--restore,
.v-theme--dark .ai-mut-trash-card--restore {
  background: linear-gradient(135deg, rgba(5, 150, 105, 0.14) 0%, rgba(16, 185, 129, 0.10) 100%);
  border-color: rgba(52, 211, 153, 0.38) !important;
}

.ai-mut-trash-mobile-card {
  background: var(--ai-surface, #FFFFFF);
  border-color: var(--ai-border, rgba(15, 23, 42, 0.12)) !important;
}

.ai-mut-trash-table th {
  white-space: nowrap;
}
</style>
