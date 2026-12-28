<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 680"
    :width="isCompactViewport ? '100%' : '94vw'"
    scrollable
    :z-index="2650"
    @update:model-value="onDialogToggle"
  >
    <v-card
      class="ai-dialog-surface ai-bk-approval-dialog d-flex flex-column overflow-hidden"
      :class="[
        isDark ? 'v-theme--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0' : 'rounded-xl',
      ]"
      elevation="12"
    >
      <!-- Hero Header -->
      <div class="ai-dialog-header ai-bk-approval-hero d-flex align-center justify-space-between ga-3 flex-shrink-0">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="ai-bk-approval-icon flex-shrink-0">
            <v-icon size="20" color="white">mdi-check-decagram-outline</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ $t('ai_bk_approval_dialog_title') }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.86;">
              {{ rule?.code }} · v{{ version?.version_number }}
            </div>
          </div>
        </div>

        <v-btn
          icon="mdi-close"
          size="small"
          variant="text"
          color="white"
          :disabled="bkStore.saving"
          :aria-label="$t('close')"
          @click="closeDialog"
        />
      </div>

      <!-- Body -->
      <v-card-text class="ai-dialog-body ai-scroll-pane pa-4 pa-sm-5 d-flex flex-column ga-4">
        <v-alert
          v-if="errorMsg"
          type="error"
          variant="tonal"
          density="compact"
          rounded="lg"
          closable
          class="text-caption"
          @click:close="errorMsg = ''"
        >
          {{ errorMsg }}
        </v-alert>

        <!-- Version Metadata Card -->
        <div v-if="version" class="ai-bk-card pa-4 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <v-chip size="small" color="#42A5F5" variant="flat" class="text-white font-weight-bold">
                v{{ version.version_number }}
              </v-chip>
              <v-chip size="small" :color="statusColor(version.status)" variant="tonal" class="font-weight-bold">
                {{ $t(`ai_bk_status_${version.status}`) }}
              </v-chip>
            </div>
            <code v-if="version.immutable_hash" class="text-caption text-medium-emphasis">
              {{ String(version.immutable_hash).slice(0, 12) }}…
            </code>
          </div>

          <div class="d-flex flex-column ga-1 text-caption">
            <div v-if="version.creator?.name">
              <span class="text-medium-emphasis">{{ $t('ai_bk_created_by') }}:</span>
              <strong class="ms-1">{{ version.creator.name }}</strong>
            </div>
            <div v-if="version.submitter?.name">
              <span class="text-medium-emphasis">{{ $t('ai_bk_submitted_by') }}:</span>
              <strong class="ms-1">{{ version.submitter.name }}</strong>
            </div>
            <div v-if="version.approver?.name">
              <span class="text-medium-emphasis">{{ $t('ai_bk_approved_by') }}:</span>
              <strong class="ms-1">{{ version.approver.name }}</strong>
            </div>
            <div v-if="version.rejection_reason" class="text-error mt-1">
              <strong>{{ $t('ai_bk_rejection_reason') }}:</strong> {{ version.rejection_reason }}
            </div>
          </div>
        </div>

        <!-- Self-Approval Guard Warning -->
        <v-alert
          v-if="isPending && isSelfSubmitter"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="xl"
          icon="mdi-shield-account-outline"
          class="text-caption font-weight-medium"
        >
          {{ $t('ai_bk_self_approval_blocked_hint') }}
        </v-alert>

        <!-- Submit for Approval (Draft / Rejected) -->
        <div v-if="canSubmit" class="ai-bk-card pa-4 rounded-xl">
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
              {{ $t('ai_bk_submit_for_approval') }}
            </div>
            <v-btn
              size="small"
              variant="flat"
              color="#42A5F5"
              rounded="pill"
              class="text-white text-none font-weight-bold px-4"
              :loading="bkStore.saving"
              prepend-icon="mdi-send-check-outline"
              @click="handleSubmit"
            >
              {{ $t('ai_bk_submit_for_approval') }}
            </v-btn>
          </div>
        </div>

        <!-- Approve / Reject Pending Version -->
        <template v-if="isPending && bkStore.canApprove">
          <div class="ai-bk-card pa-4 rounded-xl d-flex flex-column ga-3">
            <div class="text-subtitle-2 font-weight-bold text-success">
              {{ $t('ai_bk_approve_version') }}
            </div>

            <v-row dense style="row-gap: 8px;">
              <v-col cols="12" sm="5">
                <v-text-field
                  v-model="approveForm.effective_from"
                  type="date"
                  :label="$t('ai_bk_effective_from')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>
              <v-col cols="12" sm="7">
                <v-text-field
                  v-model="approveForm.comment"
                  :label="$t('ai_bk_approval_comment')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>
            </v-row>

            <div class="d-flex justify-end">
              <v-btn
                size="small"
                variant="flat"
                color="success"
                rounded="pill"
                class="text-white text-none font-weight-bold px-4"
                :loading="bkStore.saving"
                :disabled="isSelfSubmitter"
                prepend-icon="mdi-check-decagram-outline"
                @click="handleApprove"
              >
                {{ $t('ai_bk_approve_version') }}
              </v-btn>
            </div>
          </div>

          <div class="ai-bk-card pa-4 rounded-xl d-flex flex-column ga-3">
            <div class="text-subtitle-2 font-weight-bold text-error">
              {{ $t('ai_bk_reject_version') }}
            </div>

            <v-textarea
              v-model="rejectReason"
              :label="`${$t('ai_bk_rejection_reason_label')} *`"
              rows="2"
              auto-grow
              variant="outlined"
              density="compact"
              rounded
              color="#42A5F5"
              hide-details="auto"
            />

            <div class="d-flex justify-end">
              <v-btn
                size="small"
                variant="flat"
                color="error"
                rounded="pill"
                class="text-white text-none font-weight-bold px-4"
                :loading="bkStore.saving"
                :disabled="!rejectReason.trim()"
                prepend-icon="mdi-close-octagon-outline"
                @click="handleReject"
              >
                {{ $t('ai_bk_reject_version') }}
              </v-btn>
            </div>
          </div>
        </template>

        <!-- Rollback by Re-Approval -->
        <div v-if="canRollback" class="ai-bk-card pa-4 rounded-xl d-flex flex-column ga-3">
          <div class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
            {{ $t('ai_bk_rollback_to_version') }}
          </div>

          <v-select
            v-model="rollbackForm.target_version_id"
            :items="priorApprovedVersions"
            item-title="label"
            item-value="id"
            :label="$t('ai_bk_rollback_target_version')"
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            hide-details="auto"
          />

          <v-textarea
            v-model="rollbackForm.reason"
            :label="`${$t('ai_bk_rollback_reason_label')} *`"
            rows="2"
            auto-grow
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            hide-details="auto"
          />

          <div class="d-flex justify-end">
            <v-btn
              size="small"
              variant="flat"
              color="#42A5F5"
              rounded="pill"
              class="text-white text-none font-weight-bold px-4"
              :loading="bkStore.saving"
              :disabled="!rollbackForm.target_version_id || !rollbackForm.reason.trim()"
              prepend-icon="mdi-history"
              @click="handleRollback"
            >
              {{ $t('ai_bk_rollback_to_version') }}
            </v-btn>
          </div>
        </div>

        <!-- Archive Rule -->
        <div v-if="canArchive" class="ai-bk-card pa-4 rounded-xl d-flex flex-column ga-3">
          <div class="text-subtitle-2 font-weight-bold text-light-green-darken-1">
            {{ $t('ai_bk_archive_rule') }}
          </div>

          <v-text-field
            v-model="archiveReason"
            :label="$t('ai_bk_archive_reason_label')"
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            hide-details="auto"
          />

          <div class="d-flex justify-end">
            <v-btn
              size="small"
              variant="flat"
              color="light-green-darken-1"
              rounded="pill"
              class="text-white text-none font-weight-bold px-4"
              :loading="bkStore.saving"
              prepend-icon="mdi-archive-outline"
              @click="handleArchive"
            >
              {{ $t('ai_bk_archive_confirm') }}
            </v-btn>
          </div>
        </div>
      </v-card-text>

      <!-- Footer -->
      <v-divider color="#42A5F5" />
      <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex justify-end flex-shrink-0">
        <v-btn
          size="small"
          variant="tonal"
          color="red-lighten-1"
          rounded="pill"
          class="text-none font-weight-bold px-4"
          :disabled="bkStore.saving"
          @click="closeDialog"
        >
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAuth } from '@/stores/Auth';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  rule: { type: Object, default: null },
  version: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'updated']);

const { t } = useI18n();
const theme = useTheme();
const display = useDisplay();
const auth = useAuth();
const bkStore = useAiBusinessKnowledge();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const errorMsg = ref('');
const rejectReason = ref('');
const archiveReason = ref('');

const approveForm = reactive({
  effective_from: '',
  comment: '',
});

const rollbackForm = reactive({
  target_version_id: null,
  reason: '',
});

const isPending = computed(() => props.version?.status === 'pending' && !props.rule?.is_archived);
const canSubmit = computed(() =>
  !props.rule?.is_archived
  && (props.version?.status === 'draft' || props.version?.status === 'rejected')
  && (bkStore.canCreate || bkStore.canEdit)
);

const isSelfSubmitter = computed(() => {
  const uid = Number(auth.user?.id || 0);
  if (!uid || !props.version) return false;
  if (props.version.submitted_by !== null && props.version.submitted_by !== undefined) {
    return Number(props.version.submitted_by) === uid;
  }
  return Number(props.version.created_by) === uid;
});

const priorApprovedVersions = computed(() => {
  const versions = Array.isArray(props.rule?.versions) ? props.rule.versions : [];
  return versions
    .filter((v) => Boolean(v.approved_at) && Number(v.id) !== Number(props.rule?.active_version_id))
    .map((v) => ({
      id: v.id,
      label: `v${v.version_number} (${t(`ai_bk_status_${v.status}`)}) — ${v.name_en || v.name_fr || ''}`,
    }));
});

const canRollback = computed(() =>
  !props.rule?.is_archived
  && priorApprovedVersions.value.length > 0
  && (bkStore.canEdit || bkStore.canApprove)
);

const canArchive = computed(() =>
  Boolean(props.rule?.id && !props.rule?.is_archived && bkStore.canArchive)
);

function statusColor(status) {
  switch (status) {
    case 'active':
      return 'success';
    case 'pending':
      return 'warning';
    case 'rejected':
      return 'error';
    case 'archived':
      return 'light-green-darken-1';
    case 'superseded':
      return 'grey';
    default:
      return '#42A5F5';
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (!open) return;
    errorMsg.value = '';
    rejectReason.value = '';
    archiveReason.value = '';
    approveForm.effective_from = new Date().toISOString().slice(0, 10);
    approveForm.comment = '';
    rollbackForm.target_version_id = priorApprovedVersions.value[0]?.id || null;
    rollbackForm.reason = '';
  },
  { immediate: true }
);

async function handleSubmit() {
  if (!props.version?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.submitVersion(props.version.id);
    emit('updated', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleApprove() {
  if (!props.version?.id || isSelfSubmitter.value) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.approveVersion(props.version.id, {
      effective_from: approveForm.effective_from || null,
      comment: approveForm.comment.trim() || null,
    });
    emit('updated', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleReject() {
  if (!props.version?.id) return;
  if (!rejectReason.value.trim()) {
    errorMsg.value = t('ai_bk_rejection_reason_required');
    return;
  }
  errorMsg.value = '';
  try {
    const res = await bkStore.rejectVersion(props.version.id, rejectReason.value.trim());
    emit('updated', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleRollback() {
  if (!props.rule?.id || !rollbackForm.target_version_id || !rollbackForm.reason.trim()) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.rollbackRule(props.rule.id, {
      target_version_id: rollbackForm.target_version_id,
      reason: rollbackForm.reason.trim(),
    });
    emit('updated', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleArchive() {
  if (!props.rule?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.archiveRule(props.rule.id, archiveReason.value.trim() || null);
    emit('updated', res?.rule || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

function closeDialog() {
  if (bkStore.saving) return;
  emit('update:modelValue', false);
}

function onDialogToggle(val) {
  if (!val) closeDialog();
}
</script>

<style scoped>
.ai-bk-approval-dialog {
  max-height: 92dvh;
}

.ai-bk-approval-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 14px 18px;
}

.ai-bk-approval-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.28);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-bk-card {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.v-theme--dark .ai-bk-card {
  background: var(--ai-surface, #131B2E);
}
</style>
