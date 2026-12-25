<?php

namespace App\Services\Ai\Voice;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Private LAN Speech-to-Text (ASR) HTTP Client.
 * Supports Server 160 raw binary faster-whisper protocol (default) and optional OpenAI-compatible multipart protocol.
 * Strictly enforces localhost/RFC1918 endpoint allowlisting and whitelabel zero-leak error sanitization.
 */
class AiVoiceSttClient
{
    public const SUPPORTED_LANGUAGES = ['auto', 'ar', 'fr', 'en', 'es'];

    private const ERP_DOMAIN_BIAS_PROMPT = 'Dakhla, Jupiter ERP, MAD, HT, TTC, TVA, ICE, ONP, WAP, FIFO, congélation, chambre froide, charges, production, shipping, expédition, règlement, facture fournisseur, facture client, quinzaine, caporal, pièces de rechange, guano, emballage, rapport à nouveau.';

    public function __construct(
        private ?Client $httpClient = null,
    ) {
    }

    public function isEnabled(): bool
    {
        return (bool) config('ai_voice.enabled', false);
    }

    public function getAsrUrl(): string
    {
        return rtrim(trim((string) config('ai_voice.asr_url', '')), '/');
    }

    public function isConfigured(): bool
    {
        $url = $this->getAsrUrl();

        return $url !== '' && $this->isEndpointAllowed($url);
    }

    /**
     * Verify configured ASR endpoint stays within localhost/private LAN unless explicitly authorized.
     */
    public function isEndpointAllowed(?string $url = null): bool
    {
        $target = trim($url ?? $this->getAsrUrl());
        if ($target === '') {
            return false;
        }

        $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower(trim((string) parse_url($target, PHP_URL_HOST)));
        if ($host === '') {
            return false;
        }

        if ((bool) config('ai_voice.allow_external_provider', false)) {
            return true;
        }

        $normalizedHost = trim($host, '[]');

        if (in_array($normalizedHost, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($normalizedHost, '.local')) {
            return true;
        }

        if (filter_var($normalizedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $isPublic = filter_var(
                $normalizedHost,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;

            return !$isPublic;
        }

        if (filter_var($normalizedHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $isPublic = filter_var(
                $normalizedHost,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;

            return !$isPublic;
        }

        return false;
    }

    /**
     * Normalize requested language into one of the strict ASR language codes: auto|ar|fr|en|es.
     * Supports BCP-47 variants (e.g., fr-FR -> fr, en-US -> en, es-ES -> es, ar-MA -> ar).
     *
     * @throws AiVoiceValidationException
     */
    public function normalizeLanguage(?string $lang): string
    {
        $supported = $this->getSupportedLanguages();

        $raw = strtolower(trim((string) ($lang ?? '')));
        if ($raw === '') {
            $default = strtolower(trim((string) config('ai_voice.default_language', 'auto')));

            return in_array($default, $supported, true) ? $default : 'auto';
        }

        if (in_array($raw, $supported, true)) {
            return $raw;
        }

        // Accept BCP-47 variants like fr-FR, en-US, es-ES, ar-MA, ar_MA
        if (preg_match('/^([a-z]{2})(?:[-_][a-z0-9]{2,8})+$/', $raw, $matches) === 1) {
            $primary = $matches[1];
            if (in_array($primary, $supported, true)) {
                return $primary;
            }
        }

        throw new AiVoiceValidationException(
            'unsupported_language',
            'Unsupported transcription language. Supported languages: auto, ar, fr, en, es.'
        );
    }

    /**
     * Probe private ASR service health with short caching.
     * Never exposes internal URLs, IPs, ports, tokens, or vendor names.
     *
     * @return array{enabled: bool, configured: bool, available: bool, busy: bool, reason: string}
     */
    public function probeHealth(bool $refresh = false): array
    {
        if (!$this->isEnabled()) {
            return [
                'enabled' => false,
                'configured' => false,
                'available' => false,
                'busy' => false,
                'reason' => 'disabled',
            ];
        }

        $asrUrl = $this->getAsrUrl();
        if ($asrUrl === '' || !$this->isEndpointAllowed($asrUrl)) {
            return [
                'enabled' => true,
                'configured' => false,
                'available' => false,
                'busy' => false,
                'reason' => 'not_configured',
            ];
        }

        $healthPath = $this->getHealthPath();
        $protocol = $this->getProtocol();
        $cacheSeconds = $this->getHealthCacheSeconds();
        $cacheKey = 'ai_voice.asr_health:' . sha1($asrUrl . '|' . $healthPath . '|' . $protocol);

        if (!$refresh && $cacheSeconds > 0) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && array_key_exists('available', $cached)) {
                return $cached;
            }
        }

        $healthTimeout = $this->getHealthTimeout();
        $connectTimeout = min($this->getConnectTimeout(), $healthTimeout);
        $endpoint = $asrUrl . $healthPath;

        $headers = [
            'Accept' => 'application/json',
        ];
        $token = $this->getAsrToken();
        if ($token !== '') {
            if ($protocol === 'openai') {
                $headers['Authorization'] = 'Bearer ' . $token;
            } else {
                $headers['X-ASR-Token'] = $token;
            }
        }

        $result = [
            'enabled' => true,
            'configured' => true,
            'available' => false,
            'busy' => false,
            'reason' => 'unavailable',
        ];

        try {
            $response = $this->client()->request('GET', $endpoint, [
                'headers' => $headers,
                'timeout' => $healthTimeout,
                'connect_timeout' => $connectTimeout,
                'http_errors' => false,
            ]);

            $statusCode = $response->getStatusCode();
            $json = json_decode((string) $response->getBody(), true);
            $data = is_array($json) ? $json : [];

            if ($statusCode === 200) {
                if ($protocol === 'openai') {
                    $available = isset($data['data']) || strtolower((string) ($data['status'] ?? '')) === 'ok';
                    $busy = (bool) ($data['busy'] ?? false);
                    $result = [
                        'enabled' => true,
                        'configured' => true,
                        'available' => $available,
                        'busy' => $busy,
                        'reason' => $available ? ($busy ? 'busy' : 'ok') : 'unavailable',
                    ];
                } else {
                    $status = strtolower(trim((string) ($data['status'] ?? '')));
                    $modelLoaded = array_key_exists('model_loaded', $data)
                        ? (bool) $data['model_loaded']
                        : ($status === 'ok');
                    $busy = (bool) ($data['busy'] ?? false);
                    $available = ($status === 'ok' && $modelLoaded);

                    $reason = 'unavailable';
                    if ($available) {
                        $reason = $busy ? 'busy' : 'ok';
                    } elseif ($status === 'ok' && !$modelLoaded) {
                        $reason = 'model_loading';
                    }

                    $result = [
                        'enabled' => true,
                        'configured' => true,
                        'available' => $available,
                        'busy' => $busy,
                        'reason' => $reason,
                    ];
                }
            } elseif ($statusCode === 429 || ($statusCode === 503 && $this->responseIndicatesBusy($data, ''))) {
                $result = [
                    'enabled' => true,
                    'configured' => true,
                    'available' => false,
                    'busy' => true,
                    'reason' => 'busy',
                ];
            }
        } catch (Throwable) {
            $result = [
                'enabled' => true,
                'configured' => true,
                'available' => false,
                'busy' => false,
                'reason' => 'unavailable',
            ];
        }

        if ($cacheSeconds > 0) {
            Cache::put($cacheKey, $result, $cacheSeconds);
        }

        return $result;
    }

    /**
     * Stream an audio file to the private ASR service and return structured transcription output.
     *
     * @return array{
     *   transcript: string,
     *   text: string,
     *   detected_language: ?string,
     *   language_probability: ?float,
     *   duration_ms: ?int,
     *   latency_ms: int,
     *   request_id: string
     * }
     *
     * @throws AiVoiceUpstreamException
     * @throws AiVoiceValidationException
     */
    public function transcribe(string $filePath, string $canonicalMime, string $language, string $requestId): array
    {
        if (!$this->isEnabled()) {
            throw new AiVoiceUpstreamException(503, 'voice_disabled', 'Voice transcription is currently disabled.');
        }

        $asrUrl = $this->getAsrUrl();
        if ($asrUrl === '' || !$this->isEndpointAllowed($asrUrl)) {
            throw new AiVoiceUpstreamException(503, 'voice_not_configured', 'Voice transcription service is not configured.');
        }

        $normalizedLang = $this->normalizeLanguage($language);

        $stream = @fopen($filePath, 'rb');
        if ($stream === false) {
            throw new AiVoiceValidationException('invalid_audio', 'Unable to read audio file for transcription.');
        }

        $psrStream = null;
        $startedAt = microtime(true);

        try {
            $protocol = $this->getProtocol();
            $endpoint = $asrUrl . $this->getAsrPath();
            $token = $this->getAsrToken();
            $timeout = $this->getTimeout();
            $connectTimeout = $this->getConnectTimeout();

            if ($protocol === 'openai') {
                $headers = [
                    'Accept' => 'application/json',
                    'X-Request-Id' => $requestId,
                ];
                if ($token !== '') {
                    $headers['Authorization'] = 'Bearer ' . $token;
                }

                $multipart = [
                    [
                        'name' => 'file',
                        'contents' => $stream,
                        'filename' => 'recording.' . $this->extensionForMime($canonicalMime),
                        'headers' => ['Content-Type' => $canonicalMime],
                    ],
                    [
                        'name' => 'model',
                        'contents' => (string) config('ai_voice.asr_model', 'whisper-1'),
                    ],
                    [
                        'name' => 'response_format',
                        'contents' => 'verbose_json',
                    ],
                    [
                        'name' => 'prompt',
                        'contents' => self::ERP_DOMAIN_BIAS_PROMPT,
                    ],
                ];

                if ($normalizedLang !== 'auto') {
                    $multipart[] = [
                        'name' => 'language',
                        'contents' => $normalizedLang,
                    ];
                }

                $response = $this->client()->request('POST', $endpoint, [
                    'headers' => $headers,
                    'multipart' => $multipart,
                    'timeout' => $timeout,
                    'connect_timeout' => $connectTimeout,
                    'http_errors' => false,
                ]);
            } else {
                // Default verified 'raw' protocol: exact path without query string + raw audio stream body
                $headers = [
                    'Content-Type' => $canonicalMime,
                    'X-Request-Id' => $requestId,
                    'Accept' => 'application/json',
                    'X-Language' => $normalizedLang,
                ];
                if ($token !== '') {
                    $headers['X-ASR-Token'] = $token;
                }

                $psrStream = Utils::streamFor($stream);

                $response = $this->client()->request('POST', $endpoint, [
                    'headers' => $headers,
                    'body' => $psrStream,
                    'timeout' => $timeout,
                    'connect_timeout' => $connectTimeout,
                    'http_errors' => false,
                ]);
            }
        } catch (GuzzleException $e) {
            throw new AiVoiceUpstreamException(
                503,
                'voice_service_unavailable',
                'Voice transcription service is currently unavailable.',
                $e
            );
        } finally {
            if ($psrStream !== null) {
                try {
                    $psrStream->close();
                } catch (Throwable) {
                    // Ignore stream close errors
                }
            }
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }

        $elapsedMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);
        $json = is_array($decoded) ? $decoded : [];

        if ($statusCode === 200) {
            if (!is_array($decoded)) {
                throw new AiVoiceUpstreamException(
                    503,
                    'voice_service_unavailable',
                    'Voice transcription service returned an invalid response.'
                );
            }

            $rawTranscript = (string) ($json['transcript'] ?? $json['text'] ?? '');

            $detectedLang = $json['detected_language'] ?? $json['language'] ?? null;
            if (is_string($detectedLang) && trim($detectedLang) !== '') {
                $detectedLang = strtolower(trim($detectedLang));
            } else {
                $detectedLang = $normalizedLang !== 'auto' ? $normalizedLang : null;
            }

            $languageProbability = isset($json['language_probability']) && is_numeric($json['language_probability'])
                ? round((float) $json['language_probability'], 4)
                : null;

            $durationMs = null;
            if (isset($json['duration_ms']) && is_numeric($json['duration_ms'])) {
                $durationMs = max(0, (int) round((float) $json['duration_ms']));
            } elseif (isset($json['duration_s']) && is_numeric($json['duration_s'])) {
                $durationMs = max(0, (int) round((float) $json['duration_s'] * 1000));
            } elseif (isset($json['duration']) && is_numeric($json['duration'])) {
                $durationMs = max(0, (int) round((float) $json['duration'] * 1000));
            }

            if (isset($json['latency_ms']) && is_numeric($json['latency_ms'])) {
                $latencyMs = max(0, (int) round((float) $json['latency_ms']));
            } elseif (isset($json['latency_s']) && is_numeric($json['latency_s'])) {
                $latencyMs = max(0, (int) round((float) $json['latency_s'] * 1000));
            } else {
                $latencyMs = $elapsedMs;
            }

            $echoedRequestId = (isset($json['request_id']) && is_string($json['request_id']) && trim($json['request_id']) !== '')
                ? trim($json['request_id'])
                : $requestId;

            return [
                'transcript' => $rawTranscript,
                'text' => $rawTranscript,
                'detected_language' => $detectedLang,
                'language_probability' => $languageProbability,
                'duration_ms' => $durationMs,
                'latency_ms' => $latencyMs,
                'request_id' => $echoedRequestId,
            ];
        }

        if ($statusCode === 422) {
            $upstreamCode = strtolower(trim((string) ($json['error'] ?? $json['code'] ?? '')));

            match ($upstreamCode) {
                'empty_audio' => throw new AiVoiceUpstreamException(
                    422,
                    'empty_audio',
                    'No speech was detected in the audio recording.'
                ),
                'undecodable_audio' => throw new AiVoiceUpstreamException(
                    422,
                    'undecodable_audio',
                    'The audio recording could not be decoded. Please try recording again.'
                ),
                'unsupported_language' => throw new AiVoiceUpstreamException(
                    422,
                    'unsupported_language',
                    'The requested transcription language is not supported.'
                ),
                default => throw new AiVoiceUpstreamException(
                    422,
                    'invalid_audio',
                    'The audio recording could not be processed.'
                ),
            };
        }

        if ($statusCode === 429 || ($statusCode === 503 && $this->responseIndicatesBusy($json, $rawBody))) {
            throw new AiVoiceUpstreamException(
                503,
                'voice_service_busy',
                'Voice transcription service is currently busy. Please retry in a moment.'
            );
        }

        throw new AiVoiceUpstreamException(
            503,
            'voice_service_unavailable',
            'Voice transcription service is currently unavailable.'
        );
    }

    /**
     * Sanitize any error text for safe public API consumption.
     * Scrubs internal IPs, URLs, auth tokens, env var names, vendor strings, and stack traces.
     */
    public function sanitizeClientError(string $message): string
    {
        $clean = trim($message);
        if ($clean === '') {
            return 'Voice transcription service is currently unavailable.';
        }

        // Strip stack traces or multi-line internal details
        $clean = (string) preg_replace('/\bStack trace:.*$/is', '', $clean);
        $clean = (string) preg_replace('/\s*#\d+\s+.*$/m', '', $clean);

        // Scrub configured ASR token if ever present
        $token = $this->getAsrToken();
        if ($token !== '') {
            $clean = str_replace($token, '[redacted]', $clean);
        }

        // Scrub auth headers / token assignments
        $clean = (string) preg_replace('/\b(?:X-ASR-Token|Authorization)\s*[:=]\s*[^\s,;]+/i', 'auth credential', $clean);
        $clean = (string) preg_replace('/\bBearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'auth credential', $clean);

        // Scrub URLs and private/local IP:port patterns BEFORE env-var assignments
        $clean = (string) preg_replace('#https?://[^\s\'"<>,;)\]]+#i', 'voice service', $clean);
        $clean = (string) preg_replace(
            '/\b(?:127\.0\.0\.1|localhost|192\.168\.\d{1,3}\.\d{1,3}|10\.\d{1,3}\.\d{1,3}\.\d{1,3}|172\.(?:1[6-9]|2\d|3[01])\.\d{1,3}\.\d{1,3})(?::\d{2,5})?\b/i',
            'voice service',
            $clean
        );
        $clean = (string) preg_replace('/\[::1\](?::\d{2,5})?/i', 'voice service', $clean);

        // Scrub internal env var names and optional values (allowing dots inside values, excluding trailing sentence dot)
        $clean = (string) preg_replace('/\b(?:AI_VOICE|UNSLOTH)_[A-Z0-9_]+(?:=[^\s,;)]+(?<!\.))?/i', 'server configuration', $clean);

        // Scrub vendor/runtime branding
        $clean = (string) preg_replace('/\b(?:lmstudio-community|lmstudio|unsloth)\//i', '', $clean);
        $clean = (string) preg_replace('/\bUnsloth(?:\s+Studio)?\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\bLM[\s_-]*Studio\b/i', 'AI Engine', $clean);
        $clean = (string) preg_replace('/\blmstudio\b/i', 'AI Engine', $clean);

        // Collapse whitespace
        $clean = (string) preg_replace('/\s{2,}/', ' ', $clean);
        $clean = trim($clean);

        return $clean !== '' ? $clean : 'Voice transcription service is currently unavailable.';
    }

    private function client(): Client
    {
        if ($this->httpClient !== null) {
            return $this->httpClient;
        }

        return new Client([
            'timeout' => $this->getTimeout(),
            'connect_timeout' => $this->getConnectTimeout(),
            'http_errors' => false,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);
    }

    private function getAsrToken(): string
    {
        return trim((string) config('ai_voice.asr_token', ''));
    }

    private function getProtocol(): string
    {
        $protocol = strtolower(trim((string) config('ai_voice.asr_protocol', 'raw')));

        return $protocol === 'openai' ? 'openai' : 'raw';
    }

    private function getAsrPath(): string
    {
        $path = trim((string) config('ai_voice.asr_path', '/transcribe'));

        return '/' . ltrim($path !== '' ? $path : '/transcribe', '/');
    }

    private function getHealthPath(): string
    {
        $path = trim((string) config('ai_voice.health_path', '/health'));

        return '/' . ltrim($path !== '' ? $path : '/health', '/');
    }

    private function getTimeout(): int
    {
        return max(5, (int) config('ai_voice.timeout', 120));
    }

    private function getConnectTimeout(): int
    {
        return max(1, (int) config('ai_voice.connect_timeout', 5));
    }

    private function getHealthTimeout(): int
    {
        return max(1, (int) config('ai_voice.health_timeout', 3));
    }

    private function getHealthCacheSeconds(): int
    {
        return max(0, (int) config('ai_voice.health_cache_seconds', 15));
    }

    /**
     * @return array<int, string>
     */
    private function getSupportedLanguages(): array
    {
        $configured = config('ai_voice.supported_languages', self::SUPPORTED_LANGUAGES);
        if (!is_array($configured) || empty($configured)) {
            return self::SUPPORTED_LANGUAGES;
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $configured
        ))));
    }

    /**
     * @param array<string, mixed> $json
     */
    private function responseIndicatesBusy(array $json, string $rawBody): bool
    {
        if (!empty($json['busy'])) {
            return true;
        }

        $error = strtolower(trim((string) ($json['error'] ?? $json['code'] ?? $json['status'] ?? '')));
        if (str_contains($error, 'busy')) {
            return true;
        }

        return $rawBody !== '' && str_contains(strtolower($rawBody), 'busy');
    }

    private function extensionForMime(string $canonicalMime): string
    {
        return match ($canonicalMime) {
            'audio/ogg' => 'ogg',
            'audio/wav' => 'wav',
            'audio/mp4' => 'm4a',
            'audio/mpeg' => 'mp3',
            'audio/flac' => 'flac',
            default => 'webm',
        };
    }
}
