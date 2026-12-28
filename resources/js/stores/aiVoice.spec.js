import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

const { authMock } = vi.hoisted(() => {
  if (typeof globalThis.window === 'undefined') {
    globalThis.window = globalThis;
  }
  if (typeof globalThis.window.addEventListener !== 'function') {
    globalThis.window.addEventListener = () => {};
    globalThis.window.removeEventListener = () => {};
  }
  if (typeof globalThis.localStorage === 'undefined') {
    const store = new Map();
    globalThis.localStorage = {
      getItem: (k) => (store.has(k) ? store.get(k) : null),
      setItem: (k, v) => store.set(k, String(v)),
      removeItem: (k) => store.delete(k),
      clear: () => store.clear(),
    };
  }
  return {
    authMock: {
      user: {
        id: 21,
        name: 'Operations Manager',
        is_active: true,
        role: {
          name: 'Operations',
          permissions: ['ai_prompt.view', 'ai.chat.view'],
        },
      },
      token: 'test-sanctum-token',
      isSuperAdmin: false,
      canSelectAIModel: false,
      canViewAIThinking: true,
      canViewAISql: false,
      canExecuteAiMutations: false,
      canAccessAiChat: true,
      canViewAiTriggers: false,
      canCreateAiTriggers: false,
      canEditAiTriggers: false,
      canDeleteAiTriggers: false,
      canViewAiProactive: false,
      canRunAiProactive: false,
      canViewBusinessKnowledge: false,
      canAccessAnyAiSegment: true,
      allowedAiSegments: ['chat'],
      hasPermission: vi.fn((perm) => ['ai_prompt.view', 'ai.chat.view'].includes(perm)),
    },
  };
});

vi.mock('annyang', () => ({ default: {} }));

vi.mock('@/stores/Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('./Auth', () => ({
  useAuth: () => authMock,
}));

vi.mock('@/stores/Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('./Main', () => ({
  useMain: () => ({ snackbar: {} }),
}));

vi.mock('@/router', () => ({
  default: { push: vi.fn(() => Promise.resolve()) },
}));

vi.mock('@/echo.js', () => ({
  initSocket: vi.fn(),
  disconnectSocket: vi.fn(),
}));

vi.mock('@/plugins/i18n', () => ({
  default: {
    global: {
      locale: { value: 'fr' },
      t: (key) => key,
    },
  },
}));

import { useAiChat } from '@/stores/aiChat.js';

describe('aiChat store — Private LAN Voice Capabilities & Transcription', () => {
  const origNavigator = globalThis.navigator;

  beforeEach(() => {
    setActivePinia(createPinia());
    Object.defineProperty(globalThis, 'navigator', {
      configurable: true,
      writable: true,
      value: { onLine: true },
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    Object.defineProperty(globalThis, 'navigator', {
      configurable: true,
      writable: true,
      value: origNavigator,
    });
  });

  it('fetchVoiceCapabilities fetches, normalizes, caches, and supports force refresh', async () => {
    const store = useAiChat();
    const getSpy = vi.spyOn(axios, 'get').mockResolvedValueOnce({
      data: {
        ok: true,
        enabled: true,
        available: true,
        busy: false,
        reason: null,
        max_duration_seconds: 90,
        max_bytes: 20971520,
        max_upload_mb: 20,
        supported_languages: ['auto', 'ar', 'fr', 'en', 'es'],
        default_language: 'auto',
        supported_mime_types: ['audio/webm', 'audio/ogg', 'audio/mp4'],
      },
    });

    const caps = await store.fetchVoiceCapabilities();
    expect(getSpy).toHaveBeenCalledTimes(1);
    expect(getSpy).toHaveBeenCalledWith('/api/ai/voice/capabilities');
    expect(store.voiceCapabilitiesLoaded).toBe(true);
    expect(store.voiceCapabilitiesLoading).toBe(false);
    expect(caps).toMatchObject({
      enabled: true,
      available: true,
      busy: false,
      max_duration_seconds: 90,
      max_bytes: 20971520,
      max_upload_mb: 20,
      supported_languages: ['auto', 'ar', 'fr', 'en', 'es'],
      default_language: 'auto',
    });

    // Cached call without force does NOT hit network again
    await store.fetchVoiceCapabilities(false);
    expect(getSpy).toHaveBeenCalledTimes(1);

    // Force refresh updates busy/available state cleanly
    getSpy.mockResolvedValueOnce({
      data: {
        ok: true,
        enabled: true,
        available: true,
        busy: true,
        reason: 'voice_service_busy',
        max_duration_seconds: 60,
      },
    });
    const refreshed = await store.fetchVoiceCapabilities(true);
    expect(getSpy).toHaveBeenCalledTimes(2);
    expect(getSpy).toHaveBeenLastCalledWith('/api/ai/voice/capabilities', { params: { refresh: 1 } });
    expect(refreshed.busy).toBe(true);
    expect(refreshed.max_duration_seconds).toBe(60);
  });

  it('fetchVoiceCapabilities degrades safely on 503 and offline without throwing', async () => {
    const store = useAiChat();
    vi.spyOn(axios, 'get').mockRejectedValueOnce({
      response: {
        status: 503,
        data: { ok: false, code: 'voice_service_unavailable' },
      },
    });

    const caps503 = await store.fetchVoiceCapabilities(true);
    expect(caps503.available).toBe(false);
    expect(caps503.reason).toBe('voice_service_unavailable');
    expect(store.voiceCapabilitiesLoaded).toBe(true);

    // Offline network failure without HTTP response -> reason: 'offline'
    vi.spyOn(axios, 'get').mockRejectedValueOnce(new Error('Network Error'));
    const capsNet = await store.fetchVoiceCapabilities(true);
    expect(capsNet.available).toBe(false);
    expect(capsNet.reason).toBe('offline');
  });

  it('openWidget lazily triggers fetchVoiceCapabilities', async () => {
    const store = useAiChat();
    const getSpy = vi.spyOn(axios, 'get').mockImplementation((url) => {
      if (url === '/api/ai/voice/capabilities') {
        return Promise.resolve({
          data: { ok: true, enabled: true, available: true, max_duration_seconds: 90 },
        });
      }
      return Promise.resolve({ data: {} });
    });

    store.openWidget('chat');
    await Promise.resolve();
    await Promise.resolve();

    expect(getSpy).toHaveBeenCalledWith('/api/ai/voice/capabilities');
  });

  it('transcribeVoiceAudio sends multipart FormData with proper filename extension and normalizes 200 OK', async () => {
    const store = useAiChat();
    let inFlightFlag = false;
    let capturedFormData = null;

    const postSpy = vi.spyOn(axios, 'post').mockImplementationOnce(async (url, formData) => {
      inFlightFlag = store.voiceTranscribing;
      capturedFormData = formData;
      return {
        data: {
          ok: true,
          transcript: 'Donne moi le stock du poisson congelé',
          text: 'Donne moi le stock du poisson congelé',
          detected_language: 'fr',
          language_probability: 0.98,
          duration_ms: 4120,
          latency_ms: 195,
          request_id: 'voice-req-42',
        },
      };
    });

    const blob = new Blob(['fake-mp4-audio'], { type: 'audio/mp4' });
    const res = await store.transcribeVoiceAudio(blob, {
      language: 'fr',
      durationMs: 4100,
      extension: 'mp4',
    });

    expect(inFlightFlag).toBe(true);
    expect(store.voiceTranscribing).toBe(false);
    expect(postSpy).toHaveBeenCalledWith(
      '/api/ai/voice/transcribe',
      expect.any(FormData),
      expect.objectContaining({
        headers: { 'Content-Type': 'multipart/form-data' },
      })
    );
    expect(capturedFormData.get('language')).toBe('fr');
    expect(capturedFormData.get('duration_ms')).toBe('4100');
    const uploadedFile = capturedFormData.get('audio');
    expect(uploadedFile?.name).toBe('recording.mp4');

    expect(res).toEqual({
      ok: true,
      transcript: 'Donne moi le stock du poisson congelé',
      text: 'Donne moi le stock du poisson congelé',
      detected_language: 'fr',
      language_probability: 0.98,
      duration_ms: 4120,
      latency_ms: 195,
      request_id: 'voice-req-42',
    });
  });

  it('transcribeVoiceAudio throws structured errors on 422, 429, 503, and AbortError, clearing voiceTranscribing', async () => {
    const store = useAiChat();
    const blob = new Blob(['audio-bytes'], { type: 'audio/webm' });

    // 422 empty_audio
    vi.spyOn(axios, 'post').mockRejectedValueOnce({
      response: {
        status: 422,
        data: { ok: false, code: 'empty_audio', message: 'No speech detected', request_id: 'req-422' },
      },
    });
    await expect(store.transcribeVoiceAudio(blob)).rejects.toMatchObject({
      status: 422,
      code: 'empty_audio',
      message: 'No speech detected',
      requestId: 'req-422',
    });
    expect(store.voiceTranscribing).toBe(false);

    // 429 voice_busy
    vi.spyOn(axios, 'post').mockRejectedValueOnce({
      response: {
        status: 429,
        data: { ok: false, code: 'voice_busy', message: 'Busy', request_id: 'req-429' },
      },
    });
    await expect(store.transcribeVoiceAudio(blob)).rejects.toMatchObject({
      status: 429,
      code: 'voice_busy',
      requestId: 'req-429',
    });

    // 503 voice_service_unavailable
    vi.spyOn(axios, 'post').mockRejectedValueOnce({
      response: {
        status: 503,
        data: { ok: false, code: 'voice_service_unavailable', message: 'ASR down', request_id: 'req-503' },
      },
    });
    await expect(store.transcribeVoiceAudio(blob)).rejects.toMatchObject({
      status: 503,
      code: 'voice_service_unavailable',
      requestId: 'req-503',
    });

    // Canceled request -> code: 'aborted'
    vi.spyOn(axios, 'post').mockRejectedValueOnce({ code: 'ERR_CANCELED', name: 'CanceledError' });
    await expect(store.transcribeVoiceAudio(blob)).rejects.toMatchObject({
      code: 'aborted',
    });
    expect(store.voiceTranscribing).toBe(false);
  });

  it('resetUserSessionState resets all voice capabilities & transcribing flags cleanly on logout', async () => {
    const store = useAiChat();
    vi.spyOn(axios, 'get').mockResolvedValueOnce({
      data: {
        ok: true,
        enabled: false,
        available: true,
        busy: true,
        max_duration_seconds: 45,
      },
    });
    await store.fetchVoiceCapabilities(true);
    store.voiceTranscribing = true;

    expect(store.voiceCapabilitiesLoaded).toBe(true);
    expect(store.voiceCapabilities.enabled).toBe(false);

    store.resetUserSessionState();

    expect(store.voiceCapabilitiesLoaded).toBe(false);
    expect(store.voiceCapabilitiesLoading).toBe(false);
    expect(store.voiceTranscribing).toBe(false);
    expect(store.voiceCapabilities).toMatchObject({
      enabled: true,
      available: false,
      busy: false,
      max_duration_seconds: 90,
      max_bytes: 20971520,
    });
  });
});
