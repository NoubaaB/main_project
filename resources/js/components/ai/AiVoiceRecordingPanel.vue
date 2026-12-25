<template>
  <!-- 1. Active Voice Capture & Transcription Deck -->
  <transition name="ai-voice-panel">
    <div
      v-if="isActiveState"
      class="ai-voice-panel"
      :class="{
        'ai-voice-panel--compact': compact,
        'ai-voice-panel--recording': status === 'recording',
        'ai-voice-panel--paused': status === 'paused',
        'ai-voice-panel--transcribing': status === 'transcribing',
      }"
      role="region"
      :aria-label="$t('ai_voice_panel_aria')"
    >
      <!-- Top Bar: Live Status + Timer + Language Selector Pill -->
      <div class="ai-voice-panel__top">
        <div class="ai-voice-status-badge">
          <span
            v-if="status === 'recording'"
            class="ai-voice-dot ai-voice-dot--recording"
            aria-hidden="true"
          />
          <span
            v-else-if="status === 'paused'"
            class="ai-voice-dot ai-voice-dot--paused"
            aria-hidden="true"
          />
          <v-progress-circular
            v-else
            indeterminate
            size="13"
            width="2"
            color="#42A5F5"
            class="flex-shrink-0"
          />
          <span class="ai-voice-status-text text-truncate">
            {{ statusLabel }}
          </span>
        </div>

        <div class="ai-voice-panel__meta">
          <!-- Tabular-nums Timer (amber warning in final 10 seconds) -->
          <div
            class="ai-voice-timer"
            :class="{ 'ai-voice-timer--near-cap': isNearCap }"
            aria-live="off"
          >
            <span class="ai-voice-timer__elapsed">{{ formattedElapsed }}</span>
            <span class="ai-voice-timer__sep">/</span>
            <span class="ai-voice-timer__max">{{ formattedMaxDuration }}</span>
          </div>

          <!-- Language Selector Pill (teleport-safe theme & z-index 2550) -->
          <v-menu
            :z-index="2550"
            offset="6"
            location="top end"
            :content-class="langMenuClass"
            :disabled="status === 'transcribing'"
          >
            <template #activator="{ props: menuProps }">
              <v-btn
                v-bind="menuProps"
                type="button"
                size="x-small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                :disabled="status === 'transcribing'"
                class="ai-voice-btn ai-voice-lang-pill text-none font-weight-bold"
                :aria-label="$t('ai_voice_language_label')"
              >
                <v-icon start size="13">mdi-translate</v-icon>
                <span>{{ activeLanguageShort }}</span>
                <v-icon end size="13">mdi-chevron-down</v-icon>
              </v-btn>
            </template>

            <v-list density="compact" rounded="xl" class="pa-1" min-width="206">
              <div class="px-3 pt-1 pb-1 text-caption font-weight-bold text-medium-emphasis d-flex align-center ga-1">
                <v-icon size="14" color="#42A5F5">mdi-translate</v-icon>
                <span>{{ $t('ai_voice_language_label') }}</span>
              </div>
              <v-list-item
                v-for="opt in languageOptions"
                :key="opt.code"
                rounded="lg"
                :active="language === opt.code"
                color="#42A5F5"
                @click="$emit('select-language', opt.code)"
              >
                <template #prepend>
                  <span class="ai-voice-lang-code-badge mr-2">{{ opt.badge }}</span>
                </template>
                <v-list-item-title class="text-caption font-weight-bold">
                  {{ opt.label }}
                </v-list-item-title>
                <v-list-item-subtitle v-if="opt.hint" class="text-caption" style="font-size: 10.5px !important;">
                  {{ opt.hint }}
                </v-list-item-subtitle>
                <template v-if="language === opt.code" #append>
                  <v-icon size="15" color="#42A5F5">mdi-check</v-icon>
                </template>
              </v-list-item>
            </v-list>
          </v-menu>
        </div>
      </div>

      <!-- Center: 60fps Canvas Waveform + Live Hint -->
      <div class="ai-voice-panel__wave">
        <AiVoiceWaveform
          :analyser-node="analyserNode"
          :status="status"
          :audio-level="audioLevel"
          :is-dark="isDark"
          :compact="compact"
          :aria-label="waveformAriaLabel"
        />
        <div
          class="ai-voice-hint text-center"
          :class="{ 'ai-voice-hint--near-cap': isNearCap }"
        >
          {{ liveHintText }}
        </div>
      </div>

      <!-- Bottom Controls: Cancel (left) | Pause/Resume + Finish & Transcribe (right) -->
      <div class="ai-voice-panel__actions">
        <v-btn
          type="button"
          size="small"
          variant="text"
          color="red-lighten-1"
          rounded="lg"
          prepend-icon="mdi-close"
          class="ai-voice-btn text-none font-weight-semibold"
          :aria-label="$t('ai_voice_cancel')"
          @click="$emit('cancel')"
        >
          {{ $t('ai_voice_cancel') }}
        </v-btn>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-btn
            v-if="status === 'recording' || status === 'paused'"
            type="button"
            size="small"
            variant="tonal"
            color="#42A5F5"
            rounded="pill"
            :prepend-icon="status === 'paused' ? 'mdi-play' : 'mdi-pause'"
            class="ai-voice-btn text-none font-weight-semibold px-3"
            :aria-label="status === 'paused' ? $t('ai_voice_resume') : $t('ai_voice_pause')"
            @click="status === 'paused' ? $emit('resume') : $emit('pause')"
          >
            {{ status === 'paused' ? $t('ai_voice_resume') : $t('ai_voice_pause') }}
          </v-btn>

          <v-btn
            type="button"
            size="small"
            variant="flat"
            color="#42A5F5"
            rounded="pill"
            :prepend-icon="status === 'transcribing' ? undefined : 'mdi-stop-circle-outline'"
            :loading="status === 'transcribing'"
            :disabled="status === 'transcribing' || status === 'requesting_permission'"
            class="ai-voice-btn text-white text-none font-weight-bold px-3"
            :aria-label="$t('ai_voice_finish_transcribe')"
            @click="$emit('finish')"
          >
            {{ compact ? $t('ai_voice_finish_short') : $t('ai_voice_finish_transcribe') }}
          </v-btn>
        </div>
      </div>
    </div>
  </transition>

  <!-- 2. Friendly Actionable Error Banner (still lets user type directly below!) -->
  <transition name="ai-voice-panel">
    <div
      v-if="status === 'error'"
      class="ai-voice-error-banner"
      :class="{
        'ai-voice-error-banner--warning': isWarningError,
      }"
      role="alert"
    >
      <div class="d-flex align-start ga-2 min-w-0 flex-grow-1">
        <v-icon
          size="18"
          :color="isWarningError ? '#F59E0B' : '#EF4444'"
          class="flex-shrink-0 mt-0.5"
        >
          {{ errorIcon }}
        </v-icon>
        <div class="min-w-0">
          <div class="text-caption font-weight-bold ai-voice-error-title">
            {{ errorTitle }}
          </div>
          <div class="text-caption ai-voice-error-desc">
            {{ errorDescription }}
          </div>
        </div>
      </div>

      <div class="d-flex align-center ga-1 flex-shrink-0">
        <v-btn
          v-if="canRetryError"
          type="button"
          size="x-small"
          variant="tonal"
          color="#42A5F5"
          rounded="pill"
          prepend-icon="mdi-refresh"
          class="ai-voice-btn text-none font-weight-bold"
          @click="$emit('retry')"
        >
          {{ $t('retry') }}
        </v-btn>
        <v-btn
          type="button"
          icon
          size="24"
          variant="text"
          :aria-label="$t('ai_voice_dismiss')"
          :title="$t('ai_voice_dismiss')"
          @click="$emit('dismiss-error')"
        >
          <v-icon size="15">mdi-close</v-icon>
        </v-btn>
      </div>
    </div>
  </transition>

  <!-- 3. Post-Dictation Editable Review Strip (above editable composer textarea) -->
  <transition name="ai-voice-panel">
    <div
      v-if="showReviewStrip && !isActiveState"
      class="ai-voice-review-strip"
      role="status"
      aria-live="polite"
    >
      <div class="ai-voice-review-strip__info min-w-0">
        <v-icon size="16" color="#42A5F5" class="flex-shrink-0">mdi-microphone-check</v-icon>
        <span class="ai-voice-review-strip__title text-truncate">
          {{ $t('ai_voice_review_ready') }}
        </span>
        <div class="ai-voice-review-strip__badges">
          <v-chip
            v-if="detectedLangBadge"
            size="x-small"
            color="#42A5F5"
            variant="tonal"
            class="font-weight-bold flex-shrink-0"
          >
            {{ detectedLangBadge }}
          </v-chip>
          <span v-if="reviewMetaSummary" class="ai-voice-review-strip__meta">
            {{ reviewMetaSummary }}
          </span>
        </div>
      </div>

      <div class="ai-voice-review-strip__actions flex-shrink-0">
        <v-btn
          type="button"
          size="x-small"
          variant="tonal"
          color="#42A5F5"
          rounded="pill"
          prepend-icon="mdi-microphone-plus"
          class="ai-voice-btn text-none font-weight-bold"
          :title="$t('ai_voice_dictate_more')"
          @click="$emit('dictate-more')"
        >
          {{ compact ? $t('ai_voice_dictate_more_short') : $t('ai_voice_dictate_more') }}
        </v-btn>

        <v-btn
          v-if="canUndo"
          type="button"
          size="x-small"
          variant="text"
          color="red-lighten-1"
          rounded="pill"
          prepend-icon="mdi-undo"
          class="ai-voice-btn text-none font-weight-semibold"
          :title="$t('ai_voice_undo_tooltip')"
          @click="$emit('undo-dictation')"
        >
          {{ $t('ai_voice_undo') }}
        </v-btn>

        <v-btn
          type="button"
          icon
          size="24"
          variant="text"
          :title="$t('ai_voice_dismiss')"
          :aria-label="$t('ai_voice_dismiss')"
          @click="$emit('dismiss-review')"
        >
          <v-icon size="15">mdi-close</v-icon>
        </v-btn>
      </div>
    </div>
  </transition>
</template>

<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDurationMmSs } from '@/composables/useAiVoiceRecording';
import AiVoiceWaveform from './AiVoiceWaveform.vue';

const props = defineProps({
  status: {
    type: String,
    default: 'idle',
  },
  language: {
    type: String,
    default: 'auto',
  },
  supportedLanguages: {
    type: Array,
    default: () => ['auto', 'ar', 'fr', 'en', 'es'],
  },
  elapsedMs: {
    type: Number,
    default: 0,
  },
  maxDurationMs: {
    type: Number,
    default: 90000,
  },
  remainingSeconds: {
    type: Number,
    default: 90,
  },
  isNearCap: {
    type: Boolean,
    default: false,
  },
  audioLevel: {
    type: Number,
    default: 0,
  },
  analyserNode: {
    type: Object,
    default: null,
  },
  errorCode: {
    type: String,
    default: '',
  },
  errorMessage: {
    type: String,
    default: '',
  },
  lastResult: {
    type: Object,
    default: null,
  },
  showReviewStrip: {
    type: Boolean,
    default: false,
  },
  canUndo: {
    type: Boolean,
    default: false,
  },
  isDark: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
  menuThemeClass: {
    type: String,
    default: 'v-theme--light',
  },
});

defineEmits([
  'pause',
  'resume',
  'finish',
  'cancel',
  'retry',
  'dismiss-error',
  'select-language',
  'dictate-more',
  'undo-dictation',
  'dismiss-review',
]);

const { t } = useI18n();

const isActiveState = computed(() => (
  props.status === 'requesting_permission'
  || props.status === 'recording'
  || props.status === 'paused'
  || props.status === 'transcribing'
));

const langMenuClass = computed(() => `ai-voice-lang-menu ${props.menuThemeClass}`);

const formattedElapsed = computed(() => formatDurationMmSs(props.elapsedMs));
const formattedMaxDuration = computed(() => formatDurationMmSs(props.maxDurationMs));

const LANGUAGE_CATALOG = computed(() => ({
  auto: { code: 'auto', badge: 'AUTO', label: t('ai_voice_lang_auto'), hint: t('ai_voice_lang_auto_hint') },
  ar: { code: 'ar', badge: 'AR', label: 'العربية', hint: t('ai_voice_lang_ar_hint') },
  fr: { code: 'fr', badge: 'FR', label: 'Français', hint: '' },
  en: { code: 'en', badge: 'EN', label: 'English', hint: '' },
  es: { code: 'es', badge: 'ES', label: 'Español', hint: '' },
}));

const languageOptions = computed(() => {
  const catalog = LANGUAGE_CATALOG.value;
  const list = Array.isArray(props.supportedLanguages) && props.supportedLanguages.length > 0
    ? props.supportedLanguages
    : ['auto', 'ar', 'fr', 'en', 'es'];
  return list
    .map((code) => catalog[String(code || '').toLowerCase()])
    .filter(Boolean);
});

const activeLanguageShort = computed(() => {
  const opt = LANGUAGE_CATALOG.value[props.language] || LANGUAGE_CATALOG.value.auto;
  return props.language === 'auto' ? t('ai_voice_lang_auto_short') : opt.badge;
});

const statusLabel = computed(() => {
  switch (props.status) {
    case 'requesting_permission':
      return t('ai_voice_status_requesting_mic');
    case 'recording':
      return t('ai_voice_status_recording');
    case 'paused':
      return t('ai_voice_status_paused');
    case 'transcribing':
      return t('ai_voice_status_transcribing');
    default:
      return '';
  }
});

const waveformAriaLabel = computed(() => {
  if (props.status === 'transcribing') return t('ai_voice_waveform_transcribing_aria');
  if (props.status === 'paused') return t('ai_voice_waveform_paused_aria');
  return t('ai_voice_waveform_recording_aria');
});

const liveHintText = computed(() => {
  if (props.status === 'requesting_permission') return t('ai_voice_hint_allow_mic');
  if (props.status === 'transcribing') return t('ai_voice_hint_transcribing');
  if (props.status === 'paused') return t('ai_voice_hint_paused');
  if (props.isNearCap) return t('ai_voice_hint_near_cap', { seconds: props.remainingSeconds });
  return t('ai_voice_hint_recording');
});

const WARNING_CODES = new Set([
  'offline',
  'voice_busy',
  'voice_service_busy',
  'empty_audio',
  'duration_exceeded',
  'rate_limited',
]);

const NON_RETRYABLE_CODES = new Set([
  'voice_disabled',
  'insecure_context',
  'unsupported_browser',
  'forbidden',
]);

const isWarningError = computed(() => WARNING_CODES.has(props.errorCode));
const canRetryError = computed(() => !NON_RETRYABLE_CODES.has(props.errorCode));

const errorIcon = computed(() => {
  switch (props.errorCode) {
    case 'offline':
      return 'mdi-wifi-off';
    case 'permission_denied':
    case 'no_microphone':
    case 'mic_in_use':
      return 'mdi-microphone-off';
    case 'voice_busy':
    case 'voice_service_busy':
    case 'rate_limited':
      return 'mdi-clock-alert-outline';
    case 'voice_disabled':
    case 'voice_not_configured':
    case 'voice_service_unavailable':
      return 'mdi-server-network-off';
    default:
      return 'mdi-alert-circle-outline';
  }
});

const errorTitle = computed(() => {
  switch (props.errorCode) {
    case 'offline':
      return t('ai_voice_err_offline_title');
    case 'permission_denied':
      return t('ai_voice_err_permission_title');
    case 'no_microphone':
      return t('ai_voice_err_no_mic_title');
    case 'mic_in_use':
      return t('ai_voice_err_mic_in_use_title');
    case 'insecure_context':
      return t('ai_voice_err_insecure_title');
    case 'unsupported_browser':
      return t('ai_voice_err_unsupported_title');
    case 'voice_disabled':
    case 'voice_not_configured':
      return t('ai_voice_err_disabled_title');
    case 'voice_busy':
    case 'voice_service_busy':
    case 'rate_limited':
      return t('ai_voice_err_busy_title');
    case 'voice_service_unavailable':
      return t('ai_voice_err_unavailable_title');
    case 'empty_audio':
      return t('ai_voice_err_empty_title');
    case 'duration_exceeded':
    case 'file_too_large':
      return t('ai_voice_err_too_long_title');
    default:
      return t('ai_voice_err_generic_title');
  }
});

const errorDescription = computed(() => {
  switch (props.errorCode) {
    case 'offline':
      return t('ai_voice_err_offline_desc');
    case 'permission_denied':
      return t('ai_voice_err_permission_desc');
    case 'no_microphone':
      return t('ai_voice_err_no_mic_desc');
    case 'mic_in_use':
      return t('ai_voice_err_mic_in_use_desc');
    case 'insecure_context':
      return t('ai_voice_err_insecure_desc');
    case 'unsupported_browser':
      return t('ai_voice_err_unsupported_desc');
    case 'voice_disabled':
    case 'voice_not_configured':
      return t('ai_voice_err_disabled_desc');
    case 'voice_busy':
    case 'voice_service_busy':
    case 'rate_limited':
      return t('ai_voice_err_busy_desc');
    case 'voice_service_unavailable':
      return t('ai_voice_err_unavailable_desc');
    case 'empty_audio':
      return t('ai_voice_err_empty_desc');
    case 'undecodable_audio':
    case 'invalid_audio':
      return t('ai_voice_err_undecodable_desc');
    case 'duration_exceeded':
    case 'file_too_large':
      return t('ai_voice_err_too_long_desc');
    default:
      return t('ai_voice_err_generic_desc');
  }
});

const detectedLangBadge = computed(() => {
  const code = String(props.lastResult?.detected_language || '').trim().toUpperCase();
  return code && code !== 'AUTO' ? code : '';
});

const reviewMetaSummary = computed(() => {
  if (!props.lastResult) return '';
  const parts = [];
  if (props.lastResult.duration_ms > 0) {
    parts.push(formatDurationMmSs(props.lastResult.duration_ms));
  }
  const words = Number(props.lastResult.word_count || 0);
  if (words > 0) {
    parts.push(t(words === 1 ? 'ai_voice_word_count_one' : 'ai_voice_word_count_many', { count: words }));
  }
  return parts.join(' · ');
});
</script>
