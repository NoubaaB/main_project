<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 780"
    :width="isCompactViewport ? '100%' : '94vw'"
    scrollable
    persistent
    :z-index="2650"
    @update:model-value="onDialogToggle"
  >
    <v-card
      class="ai-dialog-surface ai-bk-note-dialog d-flex flex-column overflow-hidden"
      :class="[
        isDark ? 'v-theme--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0' : 'rounded-xl',
      ]"
      elevation="12"
    >
      <!-- Hero Header -->
      <div class="ai-dialog-header ai-bk-note-hero d-flex align-center justify-space-between ga-3 flex-shrink-0">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="ai-bk-note-icon flex-shrink-0">
            <v-icon size="20" color="white">mdi-notebook-edit-outline</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ note?.id ? $t('ai_bk_edit_note') : $t('ai_bk_new_note') }}
            </div>
            <div class="d-flex align-center ga-2 flex-wrap">
              <span class="text-caption text-white" style="opacity: 0.86;">
                {{ $t('ai_bk_note_non_executable_badge') }}
              </span>
              <v-chip
                v-if="note?.status"
                size="x-small"
                :color="statusColor(note.status)"
                variant="flat"
                class="text-white font-weight-bold"
              >
                {{ $t(`ai_bk_status_${note.status}`) }}
              </v-chip>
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

      <!-- Scrollable Body -->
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

        <!-- Rejection Reason Banner -->
        <v-alert
          v-if="note?.rejection_reason"
          type="error"
          variant="tonal"
          density="compact"
          rounded="xl"
          class="text-caption"
        >
          <strong>{{ $t('ai_bk_rejection_reason') }}:</strong> {{ note.rejection_reason }}
        </v-alert>

        <!-- Note Fields Card -->
        <div class="ai-bk-note-card pa-4 rounded-xl">
          <v-row dense style="row-gap: 10px;">
            <v-col cols="12" sm="4">
              <v-text-field
                v-model="form.code"
                :label="`${$t('code')} *`"
                :disabled="Boolean(note?.id)"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
                prepend-inner-icon="mdi-identifier"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-select
                v-model="form.category"
                :items="categoryOptions"
                item-title="title"
                item-value="value"
                :label="$t('category')"
                :disabled="!canEditFields"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="4">
              <v-autocomplete
                v-model="form.linked_rule_id"
                :items="ruleOptions"
                item-title="title"
                item-value="id"
                :label="$t('ai_bk_note_linked_rule')"
                :disabled="!canEditFields"
                clearable
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.title_fr"
                :label="`${$t('ai_bk_note_title_fr')} *`"
                :disabled="!canEditFields"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.title_en"
                :label="`${$t('ai_bk_note_title_en')} *`"
                :disabled="!canEditFields"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.title_es"
                :label="`${$t('ai_bk_note_title_es')} *`"
                :disabled="!canEditFields"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-text-field
                v-model="form.title_ar"
                dir="rtl"
                :label="$t('ai_bk_note_title_ar')"
                :disabled="!canEditFields"
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-textarea
                v-model="form.content_fr"
                :label="$t('ai_bk_note_content_fr')"
                :disabled="!canEditFields"
                rows="3"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-textarea
                v-model="form.content_en"
                :label="$t('ai_bk_note_content_en')"
                :disabled="!canEditFields"
                rows="3"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-textarea
                v-model="form.content_es"
                :label="$t('ai_bk_note_content_es')"
                :disabled="!canEditFields"
                rows="3"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12" sm="6">
              <v-textarea
                v-model="form.content_ar"
                dir="rtl"
                :label="$t('ai_bk_note_content_ar')"
                :disabled="!canEditFields"
                rows="3"
                auto-grow
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
                hide-details="auto"
              />
            </v-col>

            <v-col cols="12">
              <v-combobox
                v-model="form.keywords"
                :label="$t('ai_bk_keywords')"
                :hint="$t('ai_bk_keywords_hint')"
                persistent-hint
                :disabled="!canEditFields"
                multiple
                chips
                closable-chips
                variant="outlined"
                density="compact"
                rounded
                color="#42A5F5"
              >
                <template #chip="{ props: chipProps, item }">
                  <v-chip v-bind="chipProps" color="#42A5F5" variant="tonal" size="small" class="font-weight-medium">
                    {{ item.raw }}
                  </v-chip>
                </template>
              </v-combobox>
            </v-col>
          </v-row>
        </div>

        <!-- Reject Reason Box (Pending + Approve Perm) -->
        <div v-if="isPending && bkStore.canApprove" class="ai-bk-note-card pa-4 rounded-xl d-flex flex-column ga-2">
          <v-textarea
            v-model="rejectReason"
            :label="$t('ai_bk_rejection_reason_label')"
            rows="2"
            auto-grow
            variant="outlined"
            density="compact"
            rounded
            color="#42A5F5"
            hide-details="auto"
          />
        </div>
      </v-card-text>

      <!-- Footer with Workflow Actions -->
      <v-divider color="#42A5F5" />
      <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex align-center justify-space-between flex-wrap ga-2 flex-shrink-0">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-btn
            v-if="canSubmitNote"
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            class="text-none font-weight-bold"
            :loading="bkStore.saving"
            prepend-icon="mdi-send-check-outline"
            @click="handleSubmit"
          >
            {{ $t('ai_bk_submit_for_approval') }}
          </v-btn>

          <v-btn
            v-if="isPending && bkStore.canApprove"
            size="small"
            variant="flat"
            color="success"
            rounded="pill"
            class="text-white text-none font-weight-bold"
            :loading="bkStore.saving"
            :disabled="isSelfSubmitter"
            prepend-icon="mdi-check-decagram-outline"
            @click="handleApprove"
          >
            {{ $t('ai_bk_approve_version') }}
          </v-btn>

          <v-btn
            v-if="isPending && bkStore.canApprove"
            size="small"
            variant="flat"
            color="error"
            rounded="pill"
            class="text-white text-none font-weight-bold"
            :loading="bkStore.saving"
            :disabled="!rejectReason.trim()"
            prepend-icon="mdi-close-octagon-outline"
            @click="handleReject"
          >
            {{ $t('ai_bk_reject_version') }}
          </v-btn>

          <v-btn
            v-if="canArchiveNote"
            size="small"
            variant="tonal"
            color="light-green-darken-1"
            rounded="pill"
            class="text-none font-weight-bold"
            :loading="bkStore.saving"
            prepend-icon="mdi-archive-outline"
            @click="handleArchive"
          >
            {{ $t('archive') }}
          </v-btn>
        </div>

        <div class="d-flex align-center ga-2">
          <v-btn
            size="small"
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            class="text-none font-weight-bold px-3"
            :disabled="bkStore.saving"
            @click="closeDialog"
          >
            {{ $t('cancel') }}
          </v-btn>

          <v-btn
            v-if="canEditFields"
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            class="text-white text-none font-weight-bold px-4"
            :loading="bkStore.saving"
            prepend-icon="mdi-content-save-outline"
            @click="handleSave"
          >
            {{ $t('save') }}
          </v-btn>
        </div>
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
  note: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'saved']);

const { t } = useI18n();
const theme = useTheme();
const display = useDisplay();
const auth = useAuth();
const bkStore = useAiBusinessKnowledge();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const errorMsg = ref('');
const rejectReason = ref('');

const form = reactive({
  code: '',
  category: 'procedure',
  linked_rule_id: null,
  title_fr: '',
  title_en: '',
  title_es: '',
  title_ar: '',
  content_fr: '',
  content_en: '',
  content_es: '',
  content_ar: '',
  keywords: [],
});

const categoryOptions = computed(() => [
  { title: t('ai_bk_note_cat_procedure'), value: 'procedure' },
  { title: t('ai_bk_note_cat_terminology'), value: 'terminology' },
  { title: t('ai_bk_note_cat_policy'), value: 'policy' },
  { title: t('ai_bk_note_cat_faq'), value: 'faq' },
]);

const ruleOptions = computed(() =>
  (bkStore.rules || []).map((r) => ({
    id: r.id,
    title: `${r.code} — ${r.active_version?.name_en || r.latest_version?.name_en || ''}`,
  }))
);

const canEditFields = computed(() => {
  if (!props.note?.id) return bkStore.canCreate;
  const editableStatus = props.note.status === 'draft' || props.note.status === 'rejected';
  return Boolean(editableStatus && bkStore.canEdit);
});

const isPending = computed(() => props.note?.status === 'pending');

const canSubmitNote = computed(() =>
  Boolean(
    props.note?.id
    && (props.note.status === 'draft' || props.note.status === 'rejected')
    && (bkStore.canCreate || bkStore.canEdit)
  )
);

const canArchiveNote = computed(() =>
  Boolean(props.note?.id && props.note.status !== 'archived' && bkStore.canArchive)
);

const isSelfSubmitter = computed(() => {
  const uid = Number(auth.user?.id || 0);
  if (!uid || !props.note) return false;
  if (props.note.submitted_by !== null && props.note.submitted_by !== undefined) {
    return Number(props.note.submitted_by) === uid;
  }
  return Number(props.note.created_by) === uid;
});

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
    const n = props.note;
    if (n?.id) {
      form.code = n.code || '';
      form.category = n.category || 'procedure';
      form.linked_rule_id = n.linked_rule_id || null;
      form.title_fr = n.title_fr || '';
      form.title_en = n.title_en || '';
      form.title_es = n.title_es || '';
      form.title_ar = n.title_ar || '';
      form.content_fr = n.content_fr || '';
      form.content_en = n.content_en || '';
      form.content_es = n.content_es || '';
      form.content_ar = n.content_ar || '';
      form.keywords = Array.isArray(n.keywords) ? [...n.keywords] : [];
    } else {
      form.code = '';
      form.category = 'procedure';
      form.linked_rule_id = null;
      form.title_fr = '';
      form.title_en = '';
      form.title_es = '';
      form.title_ar = '';
      form.content_fr = '';
      form.content_en = '';
      form.content_es = '';
      form.content_ar = '';
      form.keywords = [];
    }
  },
  { immediate: true }
);

function buildPayload() {
  return {
    code: String(form.code || '').trim(),
    category: form.category,
    linked_rule_id: form.linked_rule_id || null,
    title_fr: String(form.title_fr || '').trim(),
    title_en: String(form.title_en || '').trim(),
    title_es: String(form.title_es || '').trim(),
    title_ar: String(form.title_ar || '').trim() || null,
    content_fr: String(form.content_fr || '').trim() || null,
    content_en: String(form.content_en || '').trim() || null,
    content_es: String(form.content_es || '').trim() || null,
    content_ar: String(form.content_ar || '').trim() || null,
    keywords: (form.keywords || []).map((k) => String(k || '').trim()).filter(Boolean),
  };
}

async function handleSave() {
  errorMsg.value = '';
  try {
    const payload = buildPayload();
    const res = props.note?.id
      ? await bkStore.updateNote(props.note.id, payload)
      : await bkStore.createNote(payload);
    emit('saved', res?.note || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleSubmit() {
  if (!props.note?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.submitNote(props.note.id);
    emit('saved', res?.note || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleApprove() {
  if (!props.note?.id || isSelfSubmitter.value) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.approveNote(props.note.id);
    emit('saved', res?.note || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleReject() {
  if (!props.note?.id) return;
  if (!rejectReason.value.trim()) {
    errorMsg.value = t('ai_bk_rejection_reason_required');
    return;
  }
  errorMsg.value = '';
  try {
    const res = await bkStore.rejectNote(props.note.id, rejectReason.value.trim());
    emit('saved', res?.note || res);
    emit('update:modelValue', false);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleArchive() {
  if (!props.note?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.archiveNote(props.note.id);
    emit('saved', res?.note || res);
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
.ai-bk-note-dialog {
  max-height: 92dvh;
}

.ai-bk-note-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 14px 18px;
}

.ai-bk-note-icon {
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

.ai-bk-note-card {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.v-theme--dark .ai-bk-note-card {
  background: var(--ai-surface, #131B2E);
}
</style>
