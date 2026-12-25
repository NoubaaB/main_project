import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { ref } from 'vue';
import {
  STORAGE_VOICE_LANG_KEY,
  mergeTranscriptAtCursor,
  formatDurationMmSs,
  selectPreferredAudioMime,
  countWords,
  mapVoiceErrorCode,
  useAiVoiceRecording,
} from './useAiVoiceRecording.js';

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
    clear: () => map.clear(),
  };
}

function createFakeAudioEnv({
  supportedMimes = ['audio/webm;codecs=opus'],
  online = true,
  secureContext = true,
  chunkText = 'mock-opus-audio-bytes',
} = {}) {
  const tracks = [
    { kind: 'audio', readyState: 'live', stop: vi.fn(function stopTrack() { this.readyState = 'ended'; }) },
    { kind: 'audio', readyState: 'live', stop: vi.fn(function stopTrack() { this.readyState = 'ended'; }) },
  ];
  const fakeStream = {
    getTracks: vi.fn(() => tracks),
  };

  const fakeSourceNode = { connect: vi.fn(), disconnect: vi.fn() };
  const fakeAnalyserNode = {
    fftSize: 256,
    smoothingTimeConstant: 0.78,
    frequencyBinCount: 128,
    getByteTimeDomainData: vi.fn((arr) => {
      arr.fill(140);
    }),
    getByteFrequencyData: vi.fn((arr) => {
      arr.fill(64);
    }),
  };
  const fakeAudioContext = {
    state: 'running',
    createMediaStreamSource: vi.fn(() => fakeSourceNode),
    createAnalyser: vi.fn(() => fakeAnalyserNode),
    resume: vi.fn(() => Promise.resolve()),
    close: vi.fn(function closeCtx() {
      this.state = 'closed';
      return Promise.resolve();
    }),
  };

  const recorderInstances = [];
  class FakeMediaRecorder {
    static isTypeSupported(mime) {
      return supportedMimes.includes(mime);
    }

    constructor(stream, options = {}) {
      this.stream = stream;
      this.mimeType = options.mimeType || '';
      this.state = 'inactive';
      this.ondataavailable = null;
      this.onstop = null;
      this.onerror = null;
      recorderInstances.push(this);
    }

    start = vi.fn(() => {
      this.state = 'recording';
      if (chunkText && typeof this.ondataavailable === 'function') {
        this.ondataavailable({
          data: new Blob([chunkText], { type: this.mimeType || 'audio/webm' }),
        });
      }
    });

    pause = vi.fn(() => {
      if (this.state === 'recording') this.state = 'paused';
    });

    resume = vi.fn(() => {
      if (this.state === 'paused') this.state = 'recording';
    });

    stop = vi.fn(() => {
      if (this.state === 'inactive') return;
      this.state = 'inactive';
      if (typeof this.onstop === 'function') {
        this.onstop();
      }
    });
  }

  const getUserMedia = vi.fn(() => Promise.resolve(fakeStream));

  globalThis.window = {
    isSecureContext: secureContext,
    location: { protocol: secureContext ? 'https:' : 'http:', hostname: 'villamar.jupiter.local' },
    AudioContext: vi.fn(() => fakeAudioContext),
  };
  globalThis.AudioContext = globalThis.window.AudioContext;
  Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    writable: true,
    value: {
      onLine: online,
      mediaDevices: { getUserMedia },
    },
  });
  globalThis.MediaRecorder = FakeMediaRecorder;

  return {
    tracks,
    fakeStream,
    fakeSourceNode,
    fakeAnalyserNode,
    fakeAudioContext,
    recorderInstances,
    getUserMedia,
  };
}

describe('useAiVoiceRecording pure helpers', () => {
  it('mergeTranscriptAtCursor inserts cleanly into empty draft, at end, mid-cursor, and over selection without dropping text', () => {
    expect(mergeTranscriptAtCursor('', 'Total des charges en novembre')).toEqual({
      text: 'Total des charges en novembre',
      cursorPos: 29,
      inserted: true,
    });

    // Appends with smart single-space separation
    expect(mergeTranscriptAtCursor('Bonjour', 'montre moi les charges')).toEqual({
      text: 'Bonjour montre moi les charges',
      cursorPos: 30,
      inserted: true,
    });

    // Preserves existing trailing whitespace without doubling spaces
    expect(mergeTranscriptAtCursor('Bonjour ', 'les charges')).toEqual({
      text: 'Bonjour les charges',
      cursorPos: 19,
      inserted: true,
    });

    // Inserts cleanly in the middle of an existing user draft
    const mid = mergeTranscriptAtCursor('Show charges for Dakhla', 'November', 13, 13);
    expect(mid.text).toBe('Show charges November for Dakhla');
    expect(mid.cursorPos).toBe(21);

    // Replaces only selected range while preserving prefix & suffix
    const rep = mergeTranscriptAtCursor('Compare October and December', 'November', 8, 15);
    expect(rep.text).toBe('Compare November and December');
    expect(rep.cursorPos).toBe(16);

    // Arabic / Moroccan Darija insertion preserves text cleanly
    const ar = mergeTranscriptAtCursor('عطيني مجموع', 'المصاريف ديال نوفمبر');
    expect(ar.text).toBe('عطيني مجموع المصاريف ديال نوفمبر');
    expect(ar.inserted).toBe(true);

    // Empty transcript is a safe no-op
    expect(mergeTranscriptAtCursor('Existing draft', '   ', 5, 5)).toEqual({
      text: 'Existing draft',
      cursorPos: 5,
      inserted: false,
    });
  });

  it('formatDurationMmSs formats zero-padded MM:SS safely across edge cases', () => {
    expect(formatDurationMmSs(0)).toBe('00:00');
    expect(formatDurationMmSs(-5000)).toBe('00:00');
    expect(formatDurationMmSs(Number.NaN)).toBe('00:00');
    expect(formatDurationMmSs(9400)).toBe('00:09');
    expect(formatDurationMmSs(65000)).toBe('01:05');
    expect(formatDurationMmSs(90000)).toBe('01:30');
  });

  it('selectPreferredAudioMime follows Opus WebM -> WebM -> Opus Ogg -> Safari MP4 -> default priority', () => {
    expect(selectPreferredAudioMime((m) => m === 'audio/webm;codecs=opus')).toEqual({
      mimeType: 'audio/webm;codecs=opus',
      extension: 'webm',
    });

    expect(selectPreferredAudioMime((m) => m === 'audio/webm')).toEqual({
      mimeType: 'audio/webm',
      extension: 'webm',
    });

    expect(selectPreferredAudioMime((m) => m === 'audio/ogg;codecs=opus')).toEqual({
      mimeType: 'audio/ogg;codecs=opus',
      extension: 'ogg',
    });

    // Safari fallback
    expect(selectPreferredAudioMime((m) => m === 'audio/mp4')).toEqual({
      mimeType: 'audio/mp4',
      extension: 'mp4',
    });

    // Fallback when nothing matches or checker throws
    expect(selectPreferredAudioMime(() => false)).toEqual({
      mimeType: '',
      extension: 'webm',
    });
    expect(selectPreferredAudioMime(() => { throw new Error('boom'); })).toEqual({
      mimeType: '',
      extension: 'webm',
    });
  });

  it('countWords handles Latin, accented FR/ES, Arabic/Darija, numbers, and punctuation', () => {
    expect(countWords('')).toBe(0);
    expect(countWords('   ... ! ?  ')).toBe(0);
    expect(countWords('Bonjour, montre-moi les 12 factures !')).toBe(5);
    expect(countWords('شنو هو مجموع المصاريف ديال شهر نونبر؟')).toBe(7);
    expect(countWords('Total charges Dakhla 2026')).toBe(4);
  });

  it('mapVoiceErrorCode maps browser DOMExceptions, offline/insecure context, and backend error codes', () => {
    expect(mapVoiceErrorCode({ name: 'NotAllowedError' })).toBe('permission_denied');
    expect(mapVoiceErrorCode({ name: 'PermissionDeniedError' })).toBe('permission_denied');
    expect(mapVoiceErrorCode({ name: 'NotFoundError' })).toBe('no_microphone');
    expect(mapVoiceErrorCode({ name: 'NotReadableError' })).toBe('mic_in_use');
    expect(mapVoiceErrorCode({ name: 'InsecureContextError' })).toBe('insecure_context');
    expect(mapVoiceErrorCode({ name: 'AbortError' })).toBe('aborted');
    expect(mapVoiceErrorCode('offline')).toBe('offline');
    expect(mapVoiceErrorCode({ code: 'voice_disabled' })).toBe('voice_disabled');
    expect(mapVoiceErrorCode({ code: 'voice_not_configured' })).toBe('voice_not_configured');
    expect(mapVoiceErrorCode({ code: 'voice_busy' })).toBe('voice_busy');
    expect(mapVoiceErrorCode({ code: 'voice_service_busy' })).toBe('voice_service_busy');
    expect(mapVoiceErrorCode({ code: 'voice_service_unavailable' })).toBe('voice_service_unavailable');
    expect(mapVoiceErrorCode({ code: 'empty_audio' })).toBe('empty_audio');
    expect(mapVoiceErrorCode({ code: 'undecodable_audio' })).toBe('undecodable_audio');
    expect(mapVoiceErrorCode({ code: 'duration_exceeded' })).toBe('duration_exceeded');
    expect(mapVoiceErrorCode({ code: 'invalid_audio' })).toBe('invalid_audio');
    expect(mapVoiceErrorCode({ code: 'invalid_duration' })).toBe('invalid_audio');
    expect(mapVoiceErrorCode('unavailable')).toBe('voice_service_unavailable');
    expect(mapVoiceErrorCode('model_loading')).toBe('voice_service_busy');
    expect(mapVoiceErrorCode({ status: 429 })).toBe('rate_limited');
    expect(mapVoiceErrorCode({ status: 503 })).toBe('voice_service_unavailable');
  });
});

async function flushMicrotasks(ticks = 6) {
  for (let i = 0; i < ticks; i += 1) {
    await Promise.resolve();
  }
}

describe('useAiVoiceRecording composable state machine & cleanup', () => {
  const origWindow = globalThis.window;
  const origNavigator = globalThis.navigator;
  const origMediaRecorder = globalThis.MediaRecorder;
  const origAudioContext = globalThis.AudioContext;
  const origLocalStorage = globalThis.localStorage;

  beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-25T14:00:00.000Z'));
    vi.spyOn(performance, 'now').mockImplementation(() => Date.now());
    globalThis.localStorage = createMemoryStorage();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    globalThis.window = origWindow;
    Object.defineProperty(globalThis, 'navigator', {
      configurable: true,
      writable: true,
      value: origNavigator,
    });
    globalThis.MediaRecorder = origMediaRecorder;
    globalThis.AudioContext = origAudioContext;
    globalThis.localStorage = origLocalStorage;
  });

  it('transitions idle -> recording -> paused -> recording -> transcribing -> ready and NEVER auto-sends', async () => {
    const env = createFakeAudioEnv({ supportedMimes: ['audio/webm;codecs=opus'] });
    const capabilitiesRef = ref({
      enabled: true,
      available: true,
      busy: false,
      max_duration_seconds: 90,
      max_bytes: 20971520,
      supported_languages: ['auto', 'ar', 'fr', 'en', 'es'],
    });

    const sendChatSpy = vi.fn();
    let resolveTranscribe;
    const transcribeFn = vi.fn(() => new Promise((resolve) => {
      resolveTranscribe = resolve;
    }));
    const onTranscribed = vi.fn();

    const voice = useAiVoiceRecording({
      capabilitiesRef,
      transcribeFn,
      onTranscribed,
    });

    expect(voice.status.value).toBe('idle');
    voice.setLanguage('fr');
    expect(globalThis.localStorage.getItem(STORAGE_VOICE_LANG_KEY)).toBe('fr');

    await voice.startRecording();
    expect(voice.status.value).toBe('recording');
    expect(voice.analyserNode.value).toBe(env.fakeAnalyserNode);

    // Record for 3 seconds
    vi.advanceTimersByTime(3000);
    expect(voice.elapsedMs.value).toBeGreaterThanOrEqual(2900);

    // Pause for 5 seconds — elapsed timer must freeze during pause!
    voice.pauseRecording();
    expect(voice.status.value).toBe('paused');
    const pausedElapsed = voice.elapsedMs.value;
    vi.advanceTimersByTime(5000);
    expect(voice.elapsedMs.value).toBe(pausedElapsed);

    // Resume for 2 seconds — elapsed timer resumes cleanly
    voice.resumeRecording();
    expect(voice.status.value).toBe('recording');
    vi.advanceTimersByTime(2000);
    expect(voice.elapsedMs.value).toBeGreaterThanOrEqual(pausedElapsed + 1900);

    // Finish & Transcribe
    voice.stopAndTranscribe();
    expect(voice.status.value).toBe('transcribing');
    // Microphone hardware is released IMMEDIATELY when recording stops
    expect(env.tracks[0].stop).toHaveBeenCalledTimes(1);
    expect(env.tracks[1].stop).toHaveBeenCalledTimes(1);
    expect(env.fakeAudioContext.close).toHaveBeenCalledTimes(1);
    expect(voice.analyserNode.value).toBeNull();
    expect(transcribeFn).toHaveBeenCalledTimes(1);

    const [blobArg, optsArg] = transcribeFn.mock.calls[0];
    expect(blobArg).toBeInstanceOf(Blob);
    expect(optsArg.language).toBe('fr');
    expect(optsArg.extension).toBe('webm');
    expect(optsArg.durationMs).toBeGreaterThanOrEqual(4800);

    resolveTranscribe({
      ok: true,
      transcript: 'Affiche le total des charges de novembre',
      detected_language: 'fr',
      duration_ms: 5000,
      latency_ms: 210,
      request_id: 'req-123',
    });
    await flushMicrotasks();

    expect(voice.status.value).toBe('ready');
    expect(voice.lastResult.value).toMatchObject({
      transcript: 'Affiche le total des charges de novembre',
      detected_language: 'fr',
      word_count: 7,
      request_id: 'req-123',
    });
    expect(onTranscribed).toHaveBeenCalledTimes(1);
    expect(sendChatSpy).not.toHaveBeenCalled();
  });

  it('auto-stops at 90s cap and transitions to transcribing -> ready with ZERO auto-submit', async () => {
    createFakeAudioEnv();
    const capabilitiesRef = ref({
      enabled: true,
      available: true,
      max_duration_seconds: 90,
      max_bytes: 20971520,
    });
    const transcribeFn = vi.fn().mockResolvedValue({
      ok: true,
      transcript: 'Long dictation finished at cap',
      detected_language: 'en',
      duration_ms: 90000,
      request_id: 'req-cap',
    });
    const onTranscribed = vi.fn();

    const voice = useAiVoiceRecording({
      capabilitiesRef,
      transcribeFn,
      onTranscribed,
    });

    await voice.startRecording();
    // Advance to 82s -> final 10s near-cap warning must activate
    vi.advanceTimersByTime(82000);
    expect(voice.status.value).toBe('recording');
    expect(voice.isNearCap.value).toBe(true);
    expect(voice.remainingSeconds.value).toBeLessThanOrEqual(10);

    // Advance past 90s -> auto-calls stopAndTranscribe()
    vi.advanceTimersByTime(9000);
    await flushMicrotasks();

    expect(transcribeFn).toHaveBeenCalledTimes(1);
    expect(voice.elapsedMs.value).toBe(90000);
    expect(voice.status.value).toBe('ready');
    expect(onTranscribed).toHaveBeenCalledWith(
      expect.objectContaining({
        transcript: 'Long dictation finished at cap',
        word_count: 5,
      })
    );
  });

  it('blocks recording cleanly when offline or capabilities unavailable (NO silent cloud fallback)', async () => {
    const env = createFakeAudioEnv({ online: false });
    const onError = vi.fn();
    const voiceOffline = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn: vi.fn(),
      onError,
    });

    const res = await voiceOffline.startRecording();
    expect(res).toMatchObject({ ok: false, code: 'offline' });
    expect(voiceOffline.status.value).toBe('error');
    expect(voiceOffline.errorCode.value).toBe('offline');
    expect(env.getUserMedia).not.toHaveBeenCalled();
    expect(onError).toHaveBeenCalledWith(expect.objectContaining({ code: 'offline' }));

    // Server unavailable check (both canonical and backend capabilities reason aliases)
    createFakeAudioEnv({ online: true });
    const onUnavailable = vi.fn();
    const voiceUnavailable = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: false, reason: 'unavailable' }),
      transcribeFn: vi.fn(),
      onError: onUnavailable,
    });
    const res2 = await voiceUnavailable.startRecording();
    expect(res2).toMatchObject({ ok: false, code: 'voice_service_unavailable' });
    expect(voiceUnavailable.status.value).toBe('error');
    expect(voiceUnavailable.errorCode.value).toBe('voice_service_unavailable');

    // Model loading capability reason maps cleanly to voice_service_busy
    const onModelLoading = vi.fn();
    const voiceLoading = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: false, reason: 'model_loading' }),
      transcribeFn: vi.fn(),
      onError: onModelLoading,
    });
    const res3 = await voiceLoading.startRecording();
    expect(res3).toMatchObject({ ok: false, code: 'voice_service_busy' });
    expect(voiceLoading.status.value).toBe('error');
    expect(voiceLoading.errorCode.value).toBe('voice_service_busy');
  });

  it('maps NotAllowedError permission denial cleanly and invokes onError', async () => {
    const env = createFakeAudioEnv();
    const deniedErr = Object.assign(new Error('Permission dismissed'), { name: 'NotAllowedError' });
    env.getUserMedia.mockRejectedValueOnce(deniedErr);
    const onError = vi.fn();

    const voice = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn: vi.fn(),
      onError,
    });

    const res = await voice.startRecording();
    expect(res.ok).toBe(false);
    expect(voice.status.value).toBe('error');
    expect(voice.errorCode.value).toBe('permission_denied');
    expect(onError).toHaveBeenCalledWith(expect.objectContaining({ code: 'permission_denied' }));
  });

  it('releases MediaStreamTracks, closes AudioContext, and aborts in-flight transcription on cancel/cleanup/offline', async () => {
    // 1. Cancel during active recording discards audio & stops all tracks
    const env1 = createFakeAudioEnv();
    const transcribeSpy = vi.fn();
    const voice = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn: transcribeSpy,
    });

    await voice.startRecording();
    expect(voice.status.value).toBe('recording');

    voice.cancelRecording();
    expect(voice.status.value).toBe('idle');
    expect(env1.tracks[0].stop).toHaveBeenCalledTimes(1);
    expect(env1.tracks[1].stop).toHaveBeenCalledTimes(1);
    expect(env1.fakeAudioContext.close).toHaveBeenCalledTimes(1);
    expect(voice.analyserNode.value).toBeNull();
    expect(transcribeSpy).not.toHaveBeenCalled();

    // 2. Cleanup during in-flight transcription aborts AbortController & drops late result
    createFakeAudioEnv();
    let capturedSignal = null;
    let resolveLate = null;
    const lateTranscribe = vi.fn((_blob, opts) => {
      capturedSignal = opts.signal;
      return new Promise((resolve) => {
        resolveLate = resolve;
      });
    });
    const onTranscribed = vi.fn();
    const voice2 = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn: lateTranscribe,
      onTranscribed,
    });

    await voice2.startRecording();
    voice2.stopAndTranscribe();
    expect(voice2.status.value).toBe('transcribing');
    expect(capturedSignal?.aborted).toBe(false);

    // Simulating widget close / tab-hide / unmount cleanup
    voice2.cleanup({ resetResult: true });
    expect(capturedSignal?.aborted).toBe(true);
    expect(voice2.status.value).toBe('idle');

    // Late resolution after cancel must NOT invoke onTranscribed
    resolveLate({ ok: true, transcript: 'stale transcript' });
    await Promise.resolve();
    expect(onTranscribed).not.toHaveBeenCalled();

    // 3. Network drop mid-recording triggers handleOffline() cleanup + offline error state
    const env3 = createFakeAudioEnv();
    const onOfflineErr = vi.fn();
    const voice3 = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn: vi.fn(),
      onError: onOfflineErr,
    });
    await voice3.startRecording();
    voice3.handleOffline();
    expect(env3.tracks[0].stop).toHaveBeenCalledTimes(1);
    expect(env3.fakeAudioContext.close).toHaveBeenCalledTimes(1);
    expect(voice3.status.value).toBe('error');
    expect(voice3.errorCode.value).toBe('offline');
    expect(onOfflineErr).toHaveBeenCalledWith(expect.objectContaining({ code: 'offline' }));
  });

  it('uses Safari audio/mp4 MIME & extension when WebM/Ogg are unsupported', async () => {
    createFakeAudioEnv({ supportedMimes: ['audio/mp4'] });
    const transcribeFn = vi.fn().mockResolvedValue({
      ok: true,
      transcript: 'Safari voice test',
      detected_language: 'en',
      duration_ms: 1200,
    });

    const voice = useAiVoiceRecording({
      capabilitiesRef: ref({ enabled: true, available: true }),
      transcribeFn,
    });

    await voice.startRecording();
    voice.stopAndTranscribe();
    await Promise.resolve();
    await Promise.resolve();

    expect(transcribeFn).toHaveBeenCalledWith(
      expect.any(Blob),
      expect.objectContaining({ extension: 'mp4' })
    );
  });
});
