import { ref, shallowRef, computed, onBeforeUnmount, getCurrentInstance } from 'vue';

export const STORAGE_VOICE_LANG_KEY = 'jupiter_ai_voice_lang_v1';

export const SUPPORTED_VOICE_LANGUAGES = Object.freeze(['auto', 'ar', 'fr', 'en', 'es']);

export const PREFERRED_AUDIO_MIMES = Object.freeze([
  { mimeType: 'audio/webm;codecs=opus', extension: 'webm' },
  { mimeType: 'audio/webm', extension: 'webm' },
  { mimeType: 'audio/ogg;codecs=opus', extension: 'ogg' },
  { mimeType: 'audio/mp4', extension: 'mp4' },
]);

const KNOWN_ERROR_CODES = new Set([
  'permission_denied',
  'no_microphone',
  'mic_in_use',
  'insecure_context',
  'unsupported_browser',
  'offline',
  'voice_disabled',
  'voice_not_configured',
  'voice_busy',
  'voice_service_busy',
  'voice_service_unavailable',
  'empty_audio',
  'undecodable_audio',
  'duration_exceeded',
  'file_too_large',
  'invalid_audio',
  'unsupported_language',
  'rate_limited',
  'unauthorized',
  'forbidden',
  'aborted',
  'transcription_failed',
]);

const ERROR_CODE_ALIASES = Object.freeze({
  stt_not_configured: 'voice_not_configured',
  asr_not_configured: 'voice_not_configured',
  stt_busy: 'voice_busy',
  busy: 'voice_service_busy',
  service_busy: 'voice_service_busy',
  stt_engine_offline: 'voice_service_unavailable',
  asr_unavailable: 'voice_service_unavailable',
  service_unavailable: 'voice_service_unavailable',
  audio_empty: 'empty_audio',
  no_speech: 'empty_audio',
  audio_too_large: 'file_too_large',
  payload_too_large: 'file_too_large',
  too_many_requests: 'rate_limited',
  not_configured: 'voice_not_configured',
  disabled: 'voice_disabled',
  unavailable: 'voice_service_unavailable',
  model_loading: 'voice_service_busy',
  invalid_duration: 'invalid_audio',
});

/**
 * Inserts transcribed text cleanly at a cursor/selection range within an existing draft,
 * applying smart single-space separation while never dropping existing user text.
 *
 * @param {string} draft
 * @param {string} transcript
 * @param {number|null|undefined} selStart
 * @param {number|null|undefined} selEnd
 * @returns {{ text: string, cursorPos: number, inserted: boolean }}
 */
export function mergeTranscriptAtCursor(draft, transcript, selStart, selEnd) {
  const draftStr = String(draft ?? '');
  const cleanTranscript = String(transcript ?? '').replace(/\s+/g, ' ').trim();

  const fallbackEnd = draftStr.length;
  const rawStart = Number.isFinite(Number(selStart)) && selStart !== null && selStart !== undefined
    ? Math.trunc(Number(selStart))
    : fallbackEnd;
  const rawEnd = Number.isFinite(Number(selEnd)) && selEnd !== null && selEnd !== undefined
    ? Math.trunc(Number(selEnd))
    : rawStart;

  const start = Math.max(0, Math.min(draftStr.length, rawStart));
  const end = Math.max(start, Math.min(draftStr.length, rawEnd));

  if (!cleanTranscript) {
    return { text: draftStr, cursorPos: end, inserted: false };
  }

  const before = draftStr.slice(0, start);
  const after = draftStr.slice(end);

  const startsWithClosingPunct = /^[,.;:!?،؛؟)\]}]/.test(cleanTranscript);
  const afterStartsWithClosingPunct = /^[,.;:!?،؛؟)\]}]/.test(after);

  const sepBefore = before.length > 0 && !/\s$/.test(before) && !startsWithClosingPunct ? ' ' : '';
  const sepAfter = after.length > 0 && !/^\s/.test(after) && !afterStartsWithClosingPunct ? ' ' : '';

  const text = `${before}${sepBefore}${cleanTranscript}${sepAfter}${after}`;
  const cursorPos = before.length + sepBefore.length + cleanTranscript.length;

  return { text, cursorPos, inserted: true };
}

/**
 * Formats a millisecond duration into a zero-padded `MM:SS` string.
 *
 * @param {number} ms
 * @returns {string}
 */
export function formatDurationMmSs(ms) {
  const numeric = Number(ms);
  const safeMs = Number.isFinite(numeric) && numeric > 0 ? numeric : 0;
  const totalSeconds = Math.floor(safeMs / 1000);
  const minutes = Math.floor(totalSeconds / 60);
  const seconds = totalSeconds % 60;
  return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
}

/**
 * Selects the best supported MediaRecorder audio MIME type + file extension in priority order:
 * `audio/webm;codecs=opus` -> `audio/webm` -> `audio/ogg;codecs=opus` -> `audio/mp4` -> default.
 *
 * @param {(mimeType: string) => boolean} [isTypeSupportedFn]
 * @returns {{ mimeType: string, extension: string }}
 */
export function selectPreferredAudioMime(isTypeSupportedFn) {
  let checker = typeof isTypeSupportedFn === 'function' ? isTypeSupportedFn : null;
  if (!checker && typeof MediaRecorder !== 'undefined' && typeof MediaRecorder.isTypeSupported === 'function') {
    checker = (mime) => MediaRecorder.isTypeSupported(mime);
  }

  if (checker) {
    for (const candidate of PREFERRED_AUDIO_MIMES) {
      try {
        if (checker(candidate.mimeType)) {
          return { mimeType: candidate.mimeType, extension: candidate.extension };
        }
      } catch {
        // Ignore browser-specific isTypeSupported quirks and continue fallback chain.
      }
    }
  }

  return { mimeType: '', extension: 'webm' };
}

/**
 * Counts spoken words across Latin (EN/FR/ES), Arabic/Darija, and numeric tokens.
 *
 * @param {string} text
 * @returns {number}
 */
export function countWords(text) {
  const normalized = String(text ?? '').trim();
  if (!normalized) return 0;
  return normalized
    .split(/\s+/u)
    .filter((token) => /[\p{L}\p{N}]/u.test(token))
    .length;
}

/**
 * Maps browser MediaDevices/DOMException errors, offline/network states, and backend
 * voice HTTP/JSON error payloads to canonical localized error codes.
 *
 * @param {unknown} err
 * @returns {string}
 */
export function mapVoiceErrorCode(err) {
  if (!err) return 'transcription_failed';

  if (typeof err === 'string') {
    const raw = err.trim().toLowerCase();
    if (KNOWN_ERROR_CODES.has(raw)) return raw;
    if (ERROR_CODE_ALIASES[raw]) return ERROR_CODE_ALIASES[raw];
    return 'transcription_failed';
  }

  const rawCode = String(
    err.code
      || err.response?.data?.code
      || err.response?.data?.error
      || ''
  ).trim().toLowerCase();

  if (rawCode) {
    if (KNOWN_ERROR_CODES.has(rawCode)) return rawCode;
    if (ERROR_CODE_ALIASES[rawCode]) return ERROR_CODE_ALIASES[rawCode];
    if (rawCode === 'err_canceled' || rawCode === 'abort_err') return 'aborted';
    if (rawCode === 'err_network' || rawCode === 'econnaborted' || rawCode === 'etimedout') {
      return typeof navigator !== 'undefined' && navigator.onLine === false
        ? 'offline'
        : 'voice_service_unavailable';
    }
  }

  const name = String(err.name || '').trim();
  const message = String(err.message || '').trim().toLowerCase();

  if (name === 'InsecureContextError' || message.includes('insecure context') || message.includes('secure context')) {
    return 'insecure_context';
  }
  if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || name === 'SecurityError') {
    return 'permission_denied';
  }
  if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') {
    return 'no_microphone';
  }
  if (name === 'NotReadableError' || name === 'TrackStartError') {
    return 'mic_in_use';
  }
  if (name === 'AbortError' || name === 'CanceledError') {
    return 'aborted';
  }

  const status = Number(err.status ?? err.response?.status ?? 0);
  if (status === 401) return 'unauthorized';
  if (status === 403) return 'forbidden';
  if (status === 413) return 'file_too_large';
  if (status === 422) return 'invalid_audio';
  if (status === 429) return 'rate_limited';
  if (status === 502 || status === 503 || status === 504) return 'voice_service_unavailable';

  if (
    message.includes('offline')
    || message.includes('network error')
    || message.includes('failed to fetch')
    || (!status && typeof navigator !== 'undefined' && navigator.onLine === false)
  ) {
    return 'offline';
  }

  return 'transcription_failed';
}

function normalizeLanguage(lang, fallback = 'auto') {
  const val = String(lang || '').trim().toLowerCase();
  if (SUPPORTED_VOICE_LANGUAGES.includes(val)) return val;
  const short = val.split(/[-_]/)[0];
  if (SUPPORTED_VOICE_LANGUAGES.includes(short)) return short;
  return fallback;
}

function readStoredLanguage() {
  try {
    if (typeof localStorage === 'undefined') return 'auto';
    const stored = localStorage.getItem(STORAGE_VOICE_LANG_KEY);
    return normalizeLanguage(stored, 'auto');
  } catch {
    return 'auto';
  }
}

function persistStoredLanguage(lang) {
  try {
    if (typeof localStorage !== 'undefined') {
      localStorage.setItem(STORAGE_VOICE_LANG_KEY, lang);
    }
  } catch {
    // Ignore storage quota or private-mode restrictions.
  }
}

function nowMs() {
  if (typeof performance !== 'undefined' && typeof performance.now === 'function') {
    return performance.now();
  }
  return Date.now();
}

function checkSecureContext() {
  if (typeof window === 'undefined') return false;
  if (typeof window.isSecureContext === 'boolean') return window.isSecureContext;
  const protocol = window.location?.protocol || '';
  const hostname = window.location?.hostname || '';
  return protocol === 'https:' || hostname === 'localhost' || hostname === '127.0.0.1';
}

function checkMediaRecordingSupport() {
  if (!checkSecureContext()) return false;
  if (typeof navigator === 'undefined') return false;
  if (typeof navigator.mediaDevices?.getUserMedia !== 'function') return false;
  if (typeof MediaRecorder === 'undefined') return false;
  return true;
}

/**
 * Private LAN ASR voice recording composable using browser MediaRecorder + Web Audio AnalyserNode.
 * Guarantees deterministic track/AudioContext cleanup and NEVER auto-sends transcripts.
 */
export function useAiVoiceRecording({
  capabilitiesRef = null,
  transcribeFn = null,
  onTranscribed = null,
  onError = null,
} = {}) {
  const status = ref('idle'); // 'idle' | 'requesting_permission' | 'recording' | 'paused' | 'transcribing' | 'ready' | 'error'
  const language = ref(readStoredLanguage());
  const elapsedMs = ref(0);
  const audioLevel = ref(0);
  const analyserNode = shallowRef(null);
  const lastResult = ref(null);
  const errorCode = ref('');
  const errorMessage = ref('');

  const maxDurationMs = computed(() => {
    const secs = Number(capabilitiesRef?.value?.max_duration_seconds);
    return Number.isFinite(secs) && secs > 0 ? Math.round(secs * 1000) : 90000;
  });

  const maxBytes = computed(() => {
    const bytes = Number(capabilitiesRef?.value?.max_bytes);
    return Number.isFinite(bytes) && bytes > 0 ? Math.round(bytes) : 20971520;
  });

  const remainingSeconds = computed(() => {
    const remMs = Math.max(0, maxDurationMs.value - elapsedMs.value);
    return Math.ceil(remMs / 1000);
  });

  const isNearCap = computed(() => (
    (status.value === 'recording' || status.value === 'paused')
    && remainingSeconds.value <= 10
  ));

  const isActive = computed(() => (
    status.value === 'requesting_permission'
    || status.value === 'recording'
    || status.value === 'paused'
    || status.value === 'transcribing'
  ));

  const isSupported = computed(() => checkMediaRecordingSupport());

  const supportedLanguages = computed(() => {
    const raw = capabilitiesRef?.value?.supported_languages;
    if (Array.isArray(raw) && raw.length > 0) {
      const filtered = raw
        .map((l) => normalizeLanguage(l, ''))
        .filter((l, idx, arr) => l && arr.indexOf(l) === idx);
      if (filtered.length > 0) return filtered;
    }
    return [...SUPPORTED_VOICE_LANGUAGES];
  });

  const formattedElapsed = computed(() => formatDurationMmSs(elapsedMs.value));
  const formattedMaxDuration = computed(() => formatDurationMmSs(maxDurationMs.value));

  // Internal non-reactive resources for deterministic hardware lifecycle
  let mediaStream = null;
  let mediaRecorder = null;
  let audioContext = null;
  let sourceNode = null;
  let recordedChunks = [];
  let selectedMime = { mimeType: '', extension: 'webm' };
  let tickTimer = null;
  let segmentStartPerf = 0;
  let accumulatedMs = 0;
  let transcribeAbortController = null;
  let stopAction = null; // 'transcribe' | 'cancel' | null
  let sessionGeneration = 0;
  let rmsTimeBuffer = null;

  function clearTickTimer() {
    if (tickTimer !== null) {
      clearInterval(tickTimer);
      tickTimer = null;
    }
  }

  function releaseAudioHardware() {
    clearTickTimer();

    if (mediaRecorder) {
      try {
        mediaRecorder.ondataavailable = null;
        mediaRecorder.onstop = null;
        mediaRecorder.onerror = null;
      } catch {
        // ignore
      }
      mediaRecorder = null;
    }

    if (sourceNode) {
      try {
        sourceNode.disconnect();
      } catch {
        // ignore
      }
      sourceNode = null;
    }

    analyserNode.value = null;
    rmsTimeBuffer = null;

    if (audioContext) {
      const ctx = audioContext;
      audioContext = null;
      try {
        if (ctx.state !== 'closed' && typeof ctx.close === 'function') {
          Promise.resolve(ctx.close()).catch(() => {});
        }
      } catch {
        // ignore
      }
    }

    if (mediaStream) {
      const stream = mediaStream;
      mediaStream = null;
      try {
        const tracks = typeof stream.getTracks === 'function' ? stream.getTracks() : [];
        for (const track of tracks) {
          try {
            track.stop();
          } catch {
            // ignore
          }
        }
      } catch {
        // ignore
      }
    }

    audioLevel.value = 0;
  }

  function failWithError(err, explicitCode = null) {
    const code = explicitCode || mapVoiceErrorCode(err);
    const msg = typeof err === 'object' && err !== null && typeof err.message === 'string'
      ? err.message
      : '';
    errorCode.value = code;
    errorMessage.value = msg;
    status.value = 'error';
    onError?.({ code, message: msg, rawError: err });
    return { ok: false, code, message: msg };
  }

  function sampleAudioLevel() {
    const node = analyserNode.value;
    if (!node || typeof node.getByteTimeDomainData !== 'function') {
      return;
    }
    const len = node.fftSize || 256;
    if (!rmsTimeBuffer || rmsTimeBuffer.length !== len) {
      rmsTimeBuffer = new Uint8Array(len);
    }
    node.getByteTimeDomainData(rmsTimeBuffer);
    let sumSq = 0;
    for (let i = 0; i < rmsTimeBuffer.length; i += 1) {
      const centered = (rmsTimeBuffer[i] - 128) / 128;
      sumSq += centered * centered;
    }
    const rms = Math.sqrt(sumSq / rmsTimeBuffer.length);
    const boosted = Math.min(1, rms * 3.4);
    // Fast attack, graceful decay
    const prev = audioLevel.value;
    audioLevel.value = boosted > prev
      ? prev + (boosted - prev) * 0.55
      : prev + (boosted - prev) * 0.25;
  }

  function startTickTimer() {
    clearTickTimer();
    tickTimer = setInterval(() => {
      if (status.value !== 'recording') return;
      const current = accumulatedMs + Math.max(0, nowMs() - segmentStartPerf);
      const cap = maxDurationMs.value;
      if (current >= cap) {
        elapsedMs.value = cap;
        stopAndTranscribe();
        return;
      }
      elapsedMs.value = Math.round(current);
      sampleAudioLevel();
    }, 100);
  }

  async function finalizeAndTranscribe(chunks, durationMs, mimeInfo, gen) {
    if (gen !== sessionGeneration) return { ok: false, code: 'aborted' };

    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      return failWithError(new Error('offline'), 'offline');
    }

    const blobType = mimeInfo?.mimeType || chunks[0]?.type || 'audio/webm';
    const audioBlob = new Blob(chunks, { type: blobType });

    if (!audioBlob || audioBlob.size === 0) {
      return failWithError(new Error('empty_audio'), 'empty_audio');
    }

    if (audioBlob.size > maxBytes.value) {
      return failWithError(new Error('file_too_large'), 'file_too_large');
    }

    if (typeof transcribeFn !== 'function') {
      return failWithError(new Error('transcription_failed'), 'transcription_failed');
    }

    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
    transcribeAbortController = controller;

    try {
      const res = await transcribeFn(audioBlob, {
        language: language.value,
        durationMs: Math.max(0, Math.round(durationMs)),
        extension: mimeInfo?.extension || 'webm',
        signal: controller?.signal || null,
      });

      if (gen !== sessionGeneration) {
        return { ok: false, code: 'aborted' };
      }

      const transcript = String(res?.transcript ?? res?.text ?? '').trim();
      if (!transcript) {
        return failWithError(new Error('empty_audio'), 'empty_audio');
      }

      const finalDurationMs = Number.isFinite(Number(res?.duration_ms)) && Number(res.duration_ms) > 0
        ? Math.round(Number(res.duration_ms))
        : Math.max(0, Math.round(durationMs));

      const result = {
        transcript,
        detected_language: String(
          res?.detected_language
            || res?.language
            || (language.value !== 'auto' ? language.value : '')
        ).trim().toLowerCase(),
        language_probability: res?.language_probability ?? null,
        duration_ms: finalDurationMs,
        latency_ms: Number.isFinite(Number(res?.latency_ms)) ? Math.round(Number(res.latency_ms)) : null,
        word_count: countWords(transcript),
        request_id: String(res?.request_id || ''),
      };

      lastResult.value = result;
      errorCode.value = '';
      errorMessage.value = '';
      status.value = 'ready';

      // Hands transcript to editable composer ONLY — NEVER auto-sends!
      onTranscribed?.(result);
      return { ok: true, result };
    } catch (err) {
      if (gen !== sessionGeneration) {
        return { ok: false, code: 'aborted' };
      }
      const mapped = mapVoiceErrorCode(err);
      if (mapped === 'aborted') {
        status.value = 'idle';
        errorCode.value = '';
        errorMessage.value = '';
        return { ok: false, code: 'aborted' };
      }
      return failWithError(err, mapped);
    } finally {
      if (transcribeAbortController === controller) {
        transcribeAbortController = null;
      }
    }
  }

  async function startRecording() {
    if (isActive.value) {
      return { ok: false, code: 'voice_busy' };
    }

    errorCode.value = '';
    errorMessage.value = '';

    // 1. Offline check (never silently fall back to cloud speech!)
    if (typeof navigator !== 'undefined' && navigator.onLine === false) {
      return failWithError(new Error('offline'), 'offline');
    }

    // 2. Backend capability check (if loaded)
    const caps = capabilitiesRef?.value;
    if (caps && typeof caps === 'object') {
      if (caps.enabled === false) {
        return failWithError(new Error('voice_disabled'), 'voice_disabled');
      }
      if (caps.available === false) {
        const mappedReason = caps.reason ? mapVoiceErrorCode(caps.reason) : 'voice_service_unavailable';
        return failWithError(new Error(mappedReason), mappedReason);
      }
      if (caps.busy === true) {
        return failWithError(new Error('voice_service_busy'), 'voice_service_busy');
      }
    }

    // 3. Secure context + MediaRecorder support checks
    if (!checkSecureContext()) {
      return failWithError(new Error('insecure_context'), 'insecure_context');
    }
    if (
      typeof navigator === 'undefined'
      || typeof navigator.mediaDevices?.getUserMedia !== 'function'
      || typeof MediaRecorder === 'undefined'
    ) {
      return failWithError(new Error('unsupported_browser'), 'unsupported_browser');
    }

    const gen = ++sessionGeneration;
    status.value = 'requesting_permission';
    elapsedMs.value = 0;
    accumulatedMs = 0;
    segmentStartPerf = 0;
    recordedChunks = [];
    stopAction = null;

    let stream = null;
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        audio: {
          echoCancellation: true,
          noiseSuppression: true,
          autoGainControl: true,
        },
      });
    } catch (err) {
      if (gen !== sessionGeneration) return { ok: false, code: 'aborted' };
      releaseAudioHardware();
      return failWithError(err);
    }

    // Guard against cancellation/unmount while permission dialog was open
    if (gen !== sessionGeneration) {
      try {
        for (const t of stream.getTracks?.() || []) t.stop();
      } catch {
        // ignore
      }
      return { ok: false, code: 'aborted' };
    }

    mediaStream = stream;

    // Attach Web Audio AnalyserNode for live 60fps canvas waveform (non-fatal if unavailable)
    try {
      const AudioCtx = (typeof window !== 'undefined' && (window.AudioContext || window.webkitAudioContext))
        || (typeof globalThis !== 'undefined' && (globalThis.AudioContext || globalThis.webkitAudioContext));
      if (typeof AudioCtx === 'function') {
        const ctx = new AudioCtx();
        const source = ctx.createMediaStreamSource(stream);
        const analyser = ctx.createAnalyser();
        analyser.fftSize = 256;
        analyser.smoothingTimeConstant = 0.78;
        source.connect(analyser);
        if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
          Promise.resolve(ctx.resume()).catch(() => {});
        }
        audioContext = ctx;
        sourceNode = source;
        analyserNode.value = analyser;
      }
    } catch {
      // Waveform gracefully degrades without blocking recording.
    }

    // Instantiate MediaRecorder with preferred runtime MIME
    selectedMime = selectPreferredAudioMime();
    let recorder = null;
    try {
      recorder = selectedMime.mimeType
        ? new MediaRecorder(stream, { mimeType: selectedMime.mimeType })
        : new MediaRecorder(stream);
    } catch {
      try {
        selectedMime = { mimeType: '', extension: 'webm' };
        recorder = new MediaRecorder(stream);
      } catch (err) {
        releaseAudioHardware();
        return failWithError(err, 'unsupported_browser');
      }
    }

    mediaRecorder = recorder;

    recorder.ondataavailable = (event) => {
      if (gen !== sessionGeneration) return;
      if (event?.data && event.data.size > 0) {
        recordedChunks.push(event.data);
      }
    };

    recorder.onerror = (event) => {
      if (gen !== sessionGeneration) return;
      const err = event?.error || new Error('mic_in_use');
      releaseAudioHardware();
      recordedChunks = [];
      failWithError(err);
    };

    recorder.onstop = () => {
      const chunksSnapshot = recordedChunks.slice();
      const durationSnapshot = accumulatedMs;
      const mimeSnapshot = { ...selectedMime };
      const actionSnapshot = stopAction;

      recordedChunks = [];
      releaseAudioHardware();

      if (gen !== sessionGeneration || actionSnapshot === 'cancel') {
        return;
      }
      finalizeAndTranscribe(chunksSnapshot, durationSnapshot, mimeSnapshot, gen);
    };

    try {
      recorder.start(250);
    } catch (err) {
      releaseAudioHardware();
      return failWithError(err);
    }

    segmentStartPerf = nowMs();
    status.value = 'recording';
    startTickTimer();

    return { ok: true };
  }

  function pauseRecording() {
    if (status.value !== 'recording') return false;
    accumulatedMs = Math.min(maxDurationMs.value, accumulatedMs + Math.max(0, nowMs() - segmentStartPerf));
    elapsedMs.value = Math.round(accumulatedMs);
    clearTickTimer();

    if (mediaRecorder && mediaRecorder.state === 'recording' && typeof mediaRecorder.pause === 'function') {
      try {
        mediaRecorder.pause();
      } catch {
        // Some implementations omit pause(); timer still pauses cleanly.
      }
    }

    audioLevel.value = 0;
    status.value = 'paused';
    return true;
  }

  function resumeRecording() {
    if (status.value !== 'paused') return false;

    if (mediaRecorder && mediaRecorder.state === 'paused' && typeof mediaRecorder.resume === 'function') {
      try {
        mediaRecorder.resume();
      } catch {
        // ignore
      }
    }

    segmentStartPerf = nowMs();
    status.value = 'recording';
    startTickTimer();
    return true;
  }

  function stopAndTranscribe() {
    if (status.value !== 'recording' && status.value !== 'paused') return false;

    if (status.value === 'recording') {
      accumulatedMs = Math.min(maxDurationMs.value, accumulatedMs + Math.max(0, nowMs() - segmentStartPerf));
    }
    elapsedMs.value = Math.round(accumulatedMs);
    clearTickTimer();

    stopAction = 'transcribe';
    status.value = 'transcribing';
    audioLevel.value = 0;

    const gen = sessionGeneration;
    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
      try {
        mediaRecorder.stop();
        return true;
      } catch {
        // Fall through to manual finalization if stop() throws.
      }
    }

    const chunksSnapshot = recordedChunks.slice();
    const durationSnapshot = accumulatedMs;
    const mimeSnapshot = { ...selectedMime };
    recordedChunks = [];
    releaseAudioHardware();
    finalizeAndTranscribe(chunksSnapshot, durationSnapshot, mimeSnapshot, gen);
    return true;
  }

  function cleanup({ resetResult = false } = {}) {
    sessionGeneration += 1;
    stopAction = 'cancel';

    if (transcribeAbortController) {
      try {
        transcribeAbortController.abort();
      } catch {
        // ignore
      }
      transcribeAbortController = null;
    }

    if (mediaRecorder && mediaRecorder.state !== 'inactive') {
      try {
        mediaRecorder.ondataavailable = null;
        mediaRecorder.onstop = null;
        mediaRecorder.onerror = null;
        mediaRecorder.stop();
      } catch {
        // ignore
      }
    }

    releaseAudioHardware();
    recordedChunks = [];
    accumulatedMs = 0;
    segmentStartPerf = 0;
    elapsedMs.value = 0;
    errorCode.value = '';
    errorMessage.value = '';
    status.value = 'idle';

    if (resetResult) {
      lastResult.value = null;
    }
  }

  function cancelRecording() {
    cleanup({ resetResult: false });
  }

  function handleOffline() {
    if (!isActive.value) return;
    cleanup({ resetResult: false });
    failWithError(new Error('offline'), 'offline');
  }

  function dismissError() {
    errorCode.value = '';
    errorMessage.value = '';
    if (status.value === 'error') {
      status.value = 'idle';
    }
  }

  function setLanguage(lang) {
    const normalized = normalizeLanguage(lang, 'auto');
    language.value = normalized;
    persistStoredLanguage(normalized);
  }

  if (getCurrentInstance()) {
    onBeforeUnmount(() => {
      cleanup({ resetResult: true });
    });
  }

  return {
    // Reactive state
    status,
    language,
    elapsedMs,
    maxDurationMs,
    remainingSeconds,
    isNearCap,
    isActive,
    audioLevel,
    analyserNode,
    lastResult,
    errorCode,
    errorMessage,
    isSupported,
    supportedLanguages,
    formattedElapsed,
    formattedMaxDuration,
    // Actions
    startRecording,
    pauseRecording,
    resumeRecording,
    stopAndTranscribe,
    cancelRecording,
    handleOffline,
    dismissError,
    setLanguage,
    cleanup,
  };
}
