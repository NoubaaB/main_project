<template>
  <v-dialog
    :model-value="modelValue"
    max-width="920"
    width="95vw"
    scrollable
    persistent
    :z-index="2660"
    content-class="ai-mutation-preview-dialog-content"
    @update:model-value="handleDialogToggle"
  >
    <v-card class="ai-mut-modal rounded-xl overflow-hidden elevation-10">
      <!-- Header Hero (#1565C0 -> #1E88E5 -> #42A5F5) -->
      <div class="ai-mut-hero">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="ai-mut-hero-icon flex-shrink-0">
              <v-icon size="24" color="white">mdi-shield-check-outline</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <span class="ai-mut-hero-title text-truncate">
                  {{ $t('ai_mutation_preview_title') }}
                </span>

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

                <!-- Action / Operation Chip -->
                <v-chip
                  v-if="proposal?.action_name || proposal?.operation_type"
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
                  {{ $t('ai_mutation_preview_subtitle') }}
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

                <!-- Live Expiry Countdown Timer -->
                <v-chip
                  v-if="proposal?.expires_at"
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
              :disabled="loading"
              :title="$t('close')"
              :aria-label="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>
      </div>

      <!-- Body -->
      <v-card-text class="ai-mut-body pa-4 pa-sm-5">
        <!-- Prominent Stage 4A Non-Executable Safety Banner -->
        <v-alert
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
          <!-- Proposal Integrity & Domain Metadata Grid -->
          <div class="ai-mut-meta-grid mb-4">
            <!-- Proposal Hash Chip with Full Tooltip -->
            <div class="ai-mut-meta-card rounded-lg border pa-3">
              <div class="text-caption text-medium-emphasis mb-1 d-flex align-center ga-1">
                <v-icon size="14" color="#42A5F5">mdi-pound-box-outline</v-icon>
                <span>{{ $t('ai_mutation_proposal_hash') }}</span>
              </div>
              <div class="d-flex align-center ga-2 flex-wrap">
                <v-tooltip location="top" max-width="460">
                  <template #activator="{ props: tooltipProps }">
                    <v-chip
                      v-bind="tooltipProps"
                      size="small"
                      color="#42A5F5"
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
                  color="#42A5F5"
                  :icon="hashCopied ? 'mdi-check' : 'mdi-content-copy'"
                  :title="$t('ai_mutation_copy_hash')"
                  @click="copyProposalHash"
                />
              </div>
            </div>

            <!-- Domain Service Metadata -->
            <div class="ai-mut-meta-card rounded-lg border pa-3">
              <div class="text-caption text-medium-emphasis mb-1 d-flex align-center ga-1">
                <v-icon size="14" color="#42A5F5">mdi-cog-outline</v-icon>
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
                <v-icon size="14" color="#42A5F5">mdi-bullseye-arrow</v-icon>
                <span>{{ $t('ai_mutation_target_count') }}</span>
              </div>
              <div class="d-flex align-center ga-2">
                <span class="text-h6 font-weight-bold" style="color: #42A5F5;">
                  {{ formatNum(proposal.target_count ?? 0) }}
                </span>
                <v-chip
                  v-if="proposal.operation_type"
                  size="x-small"
                  color="#42A5F5"
                  variant="outlined"
                  class="font-weight-bold"
                >
                  {{ proposal.operation_type }}
                </v-chip>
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
              <v-icon size="15" color="#42A5F5">mdi-sigma</v-icon>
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

          <!-- Deterministic Before / After Diff Table or JSON Fallback -->
          <div class="mb-4">
            <div class="text-caption font-weight-bold text-medium-emphasis mb-2 d-flex align-center ga-1">
              <v-icon size="15" color="#42A5F5">mdi-file-compare</v-icon>
              <span>
                {{ diffRows.length > 0 ? $t('ai_mutation_diff_title') : $t('ai_mutation_json_preview') }}
              </span>
            </div>

            <div v-if="diffRows.length > 0" class="rounded-xl border overflow-hidden ai-mut-diff-wrap">
              <v-table density="compact" class="ai-mut-diff-table">
                <thead>
                  <tr>
                    <th class="text-left font-weight-bold">{{ $t('ai_mutation_diff_target') }}</th>
                    <th class="text-left font-weight-bold">{{ $t('ai_mutation_diff_field') }}</th>
                    <th class="text-left font-weight-bold">{{ $t('ai_mutation_diff_before') }}</th>
                    <th class="text-left font-weight-bold">{{ $t('ai_mutation_diff_after') }}</th>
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

            <div v-else-if="formattedPreviewJson" class="ai-mut-json-box rounded-xl border pa-3">
              <pre class="ai-mut-json-pre">{{ formattedPreviewJson }}</pre>
            </div>

            <div v-else class="rounded-xl border pa-4 text-center text-caption text-medium-emphasis">
              {{ $t('ai_mutation_no_preview_data') }}
            </div>
          </div>

          <v-divider color="#42A5F5" class="mb-4" />

          <!-- Explicit Confirmation & Challenge Controls -->
          <div class="ai-mut-confirm-panel rounded-xl border pa-3 pa-sm-4">
            <v-checkbox
              v-model="acknowledged"
              color="#42A5F5"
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
                    color="#42A5F5"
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
                color="#42A5F5"
                :disabled="!canInteractWithProposal"
                :error="Boolean(typedChallenge) && !challengeMatches"
                :error-messages="Boolean(typedChallenge) && !challengeMatches ? $t('ai_mutation_challenge_mismatch') : ''"
                autocomplete="off"
                spellcheck="false"
                class="mt-2"
              />
            </div>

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
              color="#42A5F5"
              :disabled="loading"
              class="mt-3"
            />
          </div>
        </template>
      </v-card-text>

      <!-- Actions Footer -->
      <v-divider />
      <v-card-actions class="pa-4 d-flex align-center flex-wrap ga-2">
        <!-- Disabled / Locked Stage 4A Non-Executable Indicator Pill -->
        <v-chip
          size="small"
          color="warning"
          variant="tonal"
          class="font-weight-bold ai-mut-locked-pill"
          aria-disabled="true"
        >
          <v-icon start size="14">mdi-lock-outline</v-icon>
          {{ $t('ai_mutation_execute_blocked_pill') }}
        </v-chip>

        <v-spacer />

        <!-- Cancel Proposal -->
        <v-btn
          color="red-lighten-1"
          variant="tonal"
          rounded="pill"
          prepend-icon="mdi-cancel"
          class="text-none font-weight-bold"
          :disabled="!canCancelProposal || loading"
          @click="handleCancel"
        >
          {{ $t('ai_mutation_cancel_btn') }}
        </v-btn>

        <!-- Close -->
        <v-btn
          variant="text"
          rounded="pill"
          class="text-none"
          :disabled="loading"
          @click="emit('update:modelValue', false)"
        >
          {{ $t('close') }}
        </v-btn>

        <!-- Confirm Preview (Non-Executable) -->
        <v-btn
          color="#42A5F5"
          variant="flat"
          rounded="pill"
          prepend-icon="mdi-shield-check-outline"
          class="text-none text-white font-weight-bold px-4"
          :loading="loading"
          :disabled="!canSubmitConfirm"
          @click="handleConfirm"
        >
          {{ $t('ai_mutation_confirm_btn') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  proposal: { type: Object, default: null },
  mutationEnabled: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  errorMessage: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'confirm', 'cancel']);

const { t } = useI18n();

const acknowledged = ref(false);
const typedChallenge = ref('');
const cancelReason = ref('');
const hashCopied = ref(false);
const nowMs = ref(Date.now());

let countdownTimer = null;
let copyResetTimer = null;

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
      acknowledged.value = false;
      typedChallenge.value = '';
      cancelReason.value = '';
      hashCopied.value = false;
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

const statusChipColor = computed(() => {
  switch (statusValue.value) {
    case 'confirmed':
      return 'success';
    case 'cancelled':
      return 'grey-darken-1';
    case 'expired':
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
  if (!props.mutationEnabled || props.loading || isExpired.value) return false;
  return statusValue.value === 'awaiting_confirmation';
});

const canCancelProposal = computed(() => {
  if (!props.proposal?.uuid) return false;
  return !['confirmed', 'cancelled', 'expired'].includes(statusValue.value);
});

const canSubmitConfirm = computed(() => {
  if (!canInteractWithProposal.value) return false;
  if (!acknowledged.value) return false;
  if (props.proposal?.requires_challenge && !challengeMatches.value) return false;
  return true;
});

function formatNum(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return String(val ?? '0');
  return n.toLocaleString();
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

function handleDialogToggle(val) {
  if (!val && !props.loading) {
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

function handleCancel() {
  if (!canCancelProposal.value || props.loading || !props.proposal?.uuid) return;
  emit('cancel', {
    uuid: props.proposal.uuid,
    reason: String(cancelReason.value || '').trim(),
  });
}
</script>

<style scoped>
.ai-mut-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 16px 20px;
  color: #ffffff;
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
}

.ai-mut-locked-pill {
  opacity: 0.85;
  cursor: not-allowed;
  user-select: none;
}
</style>
