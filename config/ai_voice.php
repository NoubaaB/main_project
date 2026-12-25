<?php

return [
    /*
    |--------------------------------------------------------------------------
    | AI Assistant Private Voice-to-Text (ASR) Configuration
    |--------------------------------------------------------------------------
    |
    | Stateless private LAN automatic speech recognition configuration for the
    | AI Assistant composer. Audio is streamed transiently and never persisted
    | to storage or database. Endpoints are restricted to localhost / private
    | RFC1918 networks unless explicitly permitted below.
    |
    */

    'enabled' => (bool) env('AI_VOICE_ENABLED', false),

    'asr_url' => rtrim((string) env('AI_VOICE_ASR_URL', ''), '/'),

    'asr_token' => (string) env('AI_VOICE_ASR_TOKEN', ''),

    // 'raw' = private faster-whisper HTTP endpoint (raw audio body + X-ASR-Token/X-Language headers)
    // 'openai' = OpenAI-compatible multipart transcription endpoint
    'asr_protocol' => strtolower(trim((string) env('AI_VOICE_ASR_PROTOCOL', 'raw'))) ?: 'raw',

    'asr_path' => '/' . ltrim(trim((string) env('AI_VOICE_ASR_PATH', '/transcribe')) ?: '/transcribe', '/'),

    'health_path' => '/' . ltrim(trim((string) env('AI_VOICE_HEALTH_PATH', '/health')) ?: '/health', '/'),

    // Optional model identifier used when asr_protocol is set to 'openai'
    'asr_model' => (string) env('AI_VOICE_ASR_MODEL', 'whisper-1'),

    'timeout' => max(5, (int) env('AI_VOICE_ASR_TIMEOUT', 120)),

    'connect_timeout' => max(1, (int) env('AI_VOICE_CONNECT_TIMEOUT', 5)),

    'health_timeout' => max(1, (int) env('AI_VOICE_HEALTH_TIMEOUT', 3)),

    'health_cache_seconds' => max(0, (int) env('AI_VOICE_HEALTH_CACHE_SECONDS', 15)),

    'allow_external_provider' => (bool) env('AI_VOICE_ALLOW_EXTERNAL_PROVIDER', false),

    'max_bytes' => max(1024, (int) env('AI_VOICE_MAX_BYTES', 20971520)),

    'max_duration_seconds' => max(5, (int) env('AI_VOICE_MAX_DURATION_SECONDS', 90)),

    'duration_grace_seconds' => 2,

    'requests_per_minute' => max(1, (int) env('AI_VOICE_REQUESTS_PER_MINUTE', 10)),

    'supported_languages' => ['auto', 'ar', 'fr', 'en', 'es'],

    'default_language' => (string) env('AI_VOICE_DEFAULT_LANGUAGE', 'auto'),

    'temp_dir' => storage_path('app/private/ai_voice_tmp'),
];
