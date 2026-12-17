<template>
  <v-dialog
    :model-value="modelValue"
    max-width="920"
    width="94vw"
    scrollable
    :z-index="2650"
    content-class="ai-attachment-preview-dialog-content"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <v-card class="ai-att-modal rounded-xl overflow-hidden elevation-10">
      <!-- Header Hero (#1565C0 -> #1E88E5 -> #42A5F5) -->
      <div class="ai-att-hero">
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0">
            <div class="ai-att-hero-icon flex-shrink-0">
              <v-icon size="24" color="white">{{ kindIcon }}</v-icon>
            </div>
            <div class="min-w-0">
              <div class="d-flex align-center ga-2 flex-wrap">
                <span class="ai-att-hero-title text-truncate">
                  {{ attachment?.original_name || $t('ai_attachment_preview_title') }}
                </span>
                <v-chip
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ kindLabel }}
                </v-chip>
                <v-chip
                  v-if="sizeLabel"
                  size="x-small"
                  color="white"
                  variant="outlined"
                  class="font-weight-bold text-white"
                  style="border-color: rgba(255, 255, 255, 0.45);"
                >
                  {{ sizeLabel }}
                </v-chip>
                <v-chip
                  v-if="isImage && attachment?.width && attachment?.height"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ $t('ai_attachment_dimensions', { width: attachment.width, height: attachment.height }) }}
                </v-chip>
                <v-chip
                  v-if="isPdf && attachment?.page_count"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ $t('ai_attachment_pages', { count: attachment.page_count }) }}
                </v-chip>
                <v-chip
                  v-if="isSpreadsheet && summary.sheet_count"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ $t('ai_attachment_sheets', { count: summary.sheet_count }) }}
                </v-chip>
                <v-chip
                  v-if="isSpreadsheet && summary.total_rows !== undefined"
                  size="x-small"
                  color="white"
                  variant="tonal"
                  class="font-weight-bold text-white"
                >
                  {{ $t('ai_attachment_rows_count', { count: formatNum(summary.total_rows) }) }}
                </v-chip>
              </div>
              <div class="text-caption text-white mt-1" style="opacity: 0.85;">
                {{ attachment?.mime_type || '' }}
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              v-if="isImage && imagePreviewUrl"
              size="small"
              variant="tonal"
              color="white"
              rounded="pill"
              :prepend-icon="zoomFull ? 'mdi-fit-to-screen-outline' : 'mdi-magnify-plus-outline'"
              class="text-none text-white font-weight-bold"
              @click="zoomFull = !zoomFull"
            >
              {{ $t('ai_attachment_zoom_toggle') }}
            </v-btn>
            <v-btn
              v-if="attachment"
              size="small"
              variant="tonal"
              color="white"
              rounded="pill"
              prepend-icon="mdi-download-outline"
              class="text-none text-white font-weight-bold"
              @click="store.downloadAttachment(attachment)"
            >
              {{ $t('ai_attachment_download') }}
            </v-btn>
            <v-btn
              icon="mdi-close"
              size="small"
              variant="text"
              color="white"
              :title="$t('close')"
              :aria-label="$t('close')"
              @click="emit('update:modelValue', false)"
            />
          </div>
        </div>

        <!-- Multi-Sheet Tabs for Spreadsheets -->
        <div v-if="isSpreadsheet && sheets.length > 1" class="mt-2">
          <v-tabs
            v-model="activeSheetIdx"
            bg-color="transparent"
            color="white"
            slider-color="white"
            density="compact"
            show-arrows
          >
            <v-tab
              v-for="(sheet, idx) in sheets"
              :key="`att-sheet-${idx}`"
              :value="idx"
              class="text-none text-white font-weight-bold"
            >
              <v-icon start size="15">mdi-table-large</v-icon>
              <span>{{ sheet.name }}</span>
              <v-chip size="x-small" color="white" variant="tonal" class="ml-2 text-white font-weight-bold">
                {{ formatNum(sheet.row_count || 0) }}
              </v-chip>
            </v-tab>
          </v-tabs>
        </div>
      </div>

      <!-- Body -->
      <v-card-text class="ai-att-body pa-4 pa-sm-5">
        <!-- 1. IMAGE PREVIEW -->
        <template v-if="isImage">
          <div class="ai-att-image-stage rounded-xl border d-flex align-center justify-center overflow-auto pa-3">
            <div v-if="loadingPreview" class="d-flex flex-column align-center justify-center py-8 ga-2">
              <v-progress-circular indeterminate color="#42A5F5" size="34" />
              <span class="text-caption text-medium-emphasis">{{ $t('loading') }}</span>
            </div>
            <img
              v-else-if="imagePreviewUrl"
              :src="imagePreviewUrl"
              :alt="attachment?.original_name || 'Attachment'"
              :class="zoomFull ? 'ai-att-img-full' : 'ai-att-img-fit'"
              class="rounded-lg elevation-2"
            />
            <div v-else class="text-caption text-medium-emphasis py-8">
              {{ $t('ai_attachment_no_text_preview') }}
            </div>
          </div>

          <div class="d-flex flex-wrap ga-2 mt-4">
            <v-btn
              size="small"
              variant="tonal"
              color="#42A5F5"
              rounded="pill"
              prepend-icon="mdi-text-recognition"
              class="text-none font-weight-bold"
              @click="emitPrompt($t('ai_attachment_prompt_ocr'))"
            >
              {{ $t('ai_attachment_prompt_ocr') }}
            </v-btn>
            <v-btn
              size="small"
              variant="tonal"
              color="#42A5F5"
              rounded="pill"
              prepend-icon="mdi-image-search-outline"
              class="text-none font-weight-bold"
              @click="emitPrompt($t('ai_attachment_prompt_summarize_image'))"
            >
              {{ $t('ai_attachment_prompt_summarize_image') }}
            </v-btn>
          </div>
        </template>

        <!-- 2. SPREADSHEET PREVIEW -->
        <template v-else-if="isSpreadsheet">
          <div v-if="activeSheet" class="d-flex flex-column ga-4">
            <!-- Summary Metrics & ERP Column Hints -->
            <div class="d-flex flex-wrap align-center ga-2">
              <v-chip size="small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                <v-icon start size="14">mdi-table-row</v-icon>
                {{ $t('ai_attachment_rows_count', { count: formatNum(activeSheet.row_count || 0) }) }}
              </v-chip>
              <v-chip size="small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                <v-icon start size="14">mdi-table-column</v-icon>
                {{ $t('ai_attachment_columns_count', { count: activeSheet.column_count || headers.length }) }}
              </v-chip>
              <template v-if="erpHintEntries.length > 0">
                <v-chip
                  v-for="hint in erpHintEntries"
                  :key="hint.col"
                  size="small"
                  color="teal"
                  variant="tonal"
                  class="font-weight-medium"
                >
                  <v-icon start size="13">mdi-link-variant</v-icon>
                  {{ hint.col }} → {{ hint.target }}
                </v-chip>
              </template>
            </div>

            <!-- Numeric Column Stats Strip -->
            <div v-if="numericStats.length > 0">
              <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                {{ $t('ai_attachment_column_stats') }}
              </div>
              <div class="ai-att-stats-grid">
                <div
                  v-for="stat in numericStats"
                  :key="stat.key"
                  class="ai-att-stat-card rounded-lg border pa-3"
                >
                  <div class="text-caption font-weight-bold text-truncate mb-1" :title="stat.label">
                    {{ stat.label }}
                  </div>
                  <div class="d-flex flex-wrap ga-2 text-caption text-medium-emphasis">
                    <span><strong>SUM:</strong> {{ formatNum(stat.sum) }}</span>
                    <span><strong>AVG:</strong> {{ formatNum(stat.avg) }}</span>
                    <span><strong>MIN:</strong> {{ formatNum(stat.min) }}</span>
                    <span><strong>MAX:</strong> {{ formatNum(stat.max) }}</span>
                  </div>
                </div>
              </div>
            </div>

            <!-- Sample Rows Table -->
            <div>
              <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                {{ $t('ai_attachment_sample_rows') }} ({{ sampleRows.length }} / {{ formatNum(activeSheet.row_count || 0) }})
              </div>
              <div class="ai-att-table-wrap rounded-xl border overflow-auto">
                <v-table density="compact" class="ai-att-sample-table">
                  <thead>
                    <tr>
                      <th class="text-caption font-weight-bold">#</th>
                      <th
                        v-for="h in headers"
                        :key="h.key"
                        class="text-caption font-weight-bold text-no-wrap"
                      >
                        {{ h.label || h.key }}
                      </th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, rIdx) in sampleRows" :key="rIdx">
                      <td class="text-caption text-medium-emphasis">{{ rIdx + 1 }}</td>
                      <td
                        v-for="h in headers"
                        :key="h.key"
                        class="text-caption text-no-wrap"
                      >
                        {{ formatCell(row[h.key]) }}
                      </td>
                    </tr>
                    <tr v-if="sampleRows.length === 0">
                      <td :colspan="headers.length + 1" class="text-center text-caption text-medium-emphasis py-6">
                        {{ $t('no_data') }}
                      </td>
                    </tr>
                  </tbody>
                </v-table>
              </div>
            </div>

            <!-- Spreadsheet Quick Prompts -->
            <div class="d-flex flex-wrap ga-2">
              <v-btn
                size="small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                prepend-icon="mdi-chart-box-outline"
                class="text-none font-weight-bold"
                @click="emitPrompt($t('ai_attachment_prompt_analyze_sheet'))"
              >
                {{ $t('ai_attachment_prompt_analyze_sheet') }}
              </v-btn>
              <v-btn
                size="small"
                variant="tonal"
                color="warning"
                rounded="pill"
                prepend-icon="mdi-alert-decagram-outline"
                class="text-none font-weight-bold"
                @click="emitPrompt($t('ai_attachment_prompt_anomalies_sheet'))"
              >
                {{ $t('ai_attachment_prompt_anomalies_sheet') }}
              </v-btn>
              <v-btn
                size="small"
                variant="tonal"
                color="teal"
                rounded="pill"
                prepend-icon="mdi-compare-horizontal"
                class="text-none font-weight-bold"
                @click="emitPrompt($t('ai_attachment_prompt_reconcile_erp'))"
              >
                {{ $t('ai_attachment_prompt_reconcile_erp') }}
              </v-btn>
            </div>
          </div>
          <div v-else class="text-caption text-medium-emphasis py-6 text-center">
            {{ $t('ai_attachment_no_text_preview') }}
          </div>
        </template>

        <!-- 3. PDF / DOCUMENT PREVIEW -->
        <template v-else>
          <div class="d-flex flex-wrap ga-2 mb-3">
            <v-chip
              v-if="summary.char_count !== undefined"
              size="small"
              color="#42A5F5"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ $t('ai_attachment_chars_count', { count: formatNum(summary.char_count) }) }}
            </v-chip>
            <v-chip
              v-if="summary.word_count !== undefined"
              size="small"
              color="#42A5F5"
              variant="tonal"
              class="font-weight-bold"
            >
              {{ $t('ai_attachment_words_count', { count: formatNum(summary.word_count) }) }}
            </v-chip>
            <v-chip
              v-if="summary.extractor"
              size="small"
              color="teal"
              variant="tonal"
              class="font-weight-medium"
            >
              {{ summary.extractor }}
            </v-chip>
          </div>

          <v-alert
            v-if="isPdf && summary.is_scanned_pdf"
            type="warning"
            variant="tonal"
            density="compact"
            rounded="lg"
            icon="mdi-file-eye-outline"
            class="mb-3 text-caption"
          >
            {{ $t('ai_attachment_scanned_pdf_notice') }}
          </v-alert>

          <div class="ai-att-doc-preview rounded-xl border pa-4">
            <pre v-if="previewText" class="ai-att-doc-pre">{{ previewText }}</pre>
            <div v-else class="text-caption text-medium-emphasis text-center py-6">
              {{ $t('ai_attachment_no_text_preview') }}
            </div>
          </div>

          <div v-if="previewText" class="d-flex flex-wrap ga-2 mt-4">
            <v-btn
              size="small"
              variant="tonal"
              color="#42A5F5"
              rounded="pill"
              prepend-icon="mdi-text-box-search-outline"
              class="text-none font-weight-bold"
              @click="emitPrompt($t('ai_attachment_prompt_summarize_doc'))"
            >
              {{ $t('ai_attachment_prompt_summarize_doc') }}
            </v-btn>
          </div>
        </template>
      </v-card-text>

      <!-- Footer -->
      <v-divider />
      <v-card-actions class="px-5 py-3 d-flex justify-space-between align-center flex-wrap ga-2">
        <div>
          <v-btn
            v-if="removable && attachment?.uuid"
            size="small"
            variant="tonal"
            color="red-lighten-1"
            rounded="pill"
            prepend-icon="mdi-delete-outline"
            class="text-none font-weight-bold"
            @click="emit('remove', attachment.uuid)"
          >
            {{ $t('ai_attachment_remove') }}
          </v-btn>
        </div>
        <div class="d-flex align-center ga-2">
          <v-btn
            size="small"
            variant="tonal"
            rounded="pill"
            class="text-none"
            @click="emit('update:modelValue', false)"
          >
            {{ $t('close') }}
          </v-btn>
          <v-btn
            v-if="attachment"
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            prepend-icon="mdi-download-outline"
            class="text-none text-white font-weight-bold"
            @click="store.downloadAttachment(attachment)"
          >
            {{ $t('ai_attachment_download') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAiChat } from '@/stores/aiChat';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  attachment: { type: Object, default: null },
  removable: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'use-prompt', 'remove']);

const { t } = useI18n();
const store = useAiChat();

const activeSheetIdx = ref(0);
const zoomFull = ref(false);
const loadingPreview = ref(false);

const kind = computed(() => String(props.attachment?.kind || '').toLowerCase());
const isImage = computed(() => kind.value === 'image');
const isSpreadsheet = computed(() => kind.value === 'spreadsheet');
const isPdf = computed(() => kind.value === 'pdf');
const summary = computed(() =>
  props.attachment?.parsed_summary && typeof props.attachment.parsed_summary === 'object'
    ? props.attachment.parsed_summary
    : {}
);

const kindIcon = computed(() => {
  switch (kind.value) {
    case 'image':
      return 'mdi-image-outline';
    case 'spreadsheet':
      return 'mdi-microsoft-excel';
    case 'pdf':
      return 'mdi-file-pdf-box';
    default:
      return 'mdi-file-document-outline';
  }
});

const kindLabel = computed(() => {
  switch (kind.value) {
    case 'image':
      return t('ai_attachment_kind_image');
    case 'spreadsheet':
      return t('ai_attachment_kind_spreadsheet');
    case 'pdf':
      return t('ai_attachment_kind_pdf');
    default:
      return t('ai_attachment_kind_document');
  }
});

const sizeLabel = computed(() => {
  const bytes = Number(props.attachment?.size_bytes || 0);
  if (!bytes) return '';
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
});

const imagePreviewUrl = computed(() => {
  const uuid = props.attachment?.uuid;
  if (!uuid || !isImage.value) return null;
  return store.attachmentBlobCache[uuid] || null;
});

const sheets = computed(() => (Array.isArray(summary.value.sheets) ? summary.value.sheets : []));
const activeSheet = computed(() => sheets.value[activeSheetIdx.value] || sheets.value[0] || null);
const headers = computed(() => (Array.isArray(activeSheet.value?.headers) ? activeSheet.value.headers : []));
const sampleRows = computed(() => (Array.isArray(activeSheet.value?.sample_rows) ? activeSheet.value.sample_rows : []));

const erpHintEntries = computed(() => {
  const hints = activeSheet.value?.erp_hints;
  if (!hints || typeof hints !== 'object') return [];
  return Object.entries(hints).map(([col, target]) => ({ col, target }));
});

const numericStats = computed(() => {
  const stats = activeSheet.value?.column_stats;
  if (!Array.isArray(stats)) return [];
  return stats.filter((s) => s?.type === 'number' && s.sum !== null).slice(0, 6);
});

const previewText = computed(() => String(summary.value?.preview_text || '').trim());

watch(
  () => [props.modelValue, props.attachment?.uuid],
  async ([open]) => {
    activeSheetIdx.value = 0;
    zoomFull.value = false;
    if (open && isImage.value && props.attachment?.uuid && !imagePreviewUrl.value) {
      loadingPreview.value = true;
      try {
        await store.loadAttachmentPreviewUrl(props.attachment);
      } finally {
        loadingPreview.value = false;
      }
    }
  },
  { immediate: true }
);

function formatNum(val) {
  const n = Number(val);
  if (!Number.isFinite(n)) return String(val ?? '');
  return n.toLocaleString(undefined, { maximumFractionDigits: 2 });
}

function formatCell(val) {
  if (val === null || val === undefined || val === '') return '—';
  return String(val);
}

function emitPrompt(promptText) {
  if (!promptText) return;
  emit('use-prompt', promptText);
}
</script>

<style scoped>
.ai-att-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 16px 20px;
  color: #ffffff;
}

.ai-att-hero-icon {
  width: 42px;
  height: 42px;
  border-radius: 12px;
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.28);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-att-hero-title {
  font-size: 1rem;
  font-weight: 700;
  color: #ffffff;
  max-width: 420px;
}

.ai-att-image-stage {
  min-height: 240px;
  max-height: 60vh;
  background: rgba(128, 128, 128, 0.06);
}

.ai-att-img-fit {
  max-width: 100%;
  max-height: 55vh;
  object-fit: contain;
}

.ai-att-img-full {
  max-width: none;
  max-height: none;
}

.ai-att-stats-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(195px, 1fr));
  gap: 10px;
}

.ai-att-stat-card {
  background: rgba(66, 165, 245, 0.06);
  border-color: rgba(66, 165, 245, 0.22) !important;
}

.ai-att-table-wrap {
  max-height: 300px;
}

.ai-att-doc-preview {
  max-height: 420px;
  overflow: auto;
  background: rgba(128, 128, 128, 0.05);
}

.ai-att-doc-pre {
  margin: 0;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  font-size: 0.78rem;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-word;
}
</style>
