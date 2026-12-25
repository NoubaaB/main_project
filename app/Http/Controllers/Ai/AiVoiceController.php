<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Voice\AiVoiceAudioValidator;
use App\Services\Ai\Voice\AiVoiceSttClient;
use App\Services\Ai\Voice\AiVoiceTranscriptNormalizer;
use App\Services\Ai\Voice\AiVoiceUpstreamException;
use App\Services\Ai\Voice\AiVoiceValidationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Stateless private LAN voice-to-text controller for the AI Assistant composer.
 * Audio is validated, streamed transiently to private ASR, and unconditionally purged.
 * Never persists audio, never creates AI messages or ERP writes, and never logs transcript/audio content.
 */
class AiVoiceController extends Controller
{
    public function __construct(
        private AiPermissionGuard $permissionGuard,
        private AiVoiceAudioValidator $audioValidator,
        private AiVoiceSttClient $sttClient,
        private AiVoiceTranscriptNormalizer $normalizer,
    ) {
    }

    /**
     * Report voice-to-text capabilities and live private ASR availability.
     */
    public function capabilities(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (!$user || !$this->permissionGuard->canAccessAssistant($user)) {
            return response()->json([
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You are not authorized to access the AI Assistant.',
            ], 403);
        }

        $health = $this->sttClient->probeHealth($request->boolean('refresh'));

        $maxBytes = max(1024, (int) config('ai_voice.max_bytes', 20971520));
        $maxDurationSeconds = max(5, (int) config('ai_voice.max_duration_seconds', 90));
        $maxUploadMb = (int) max(1, round($maxBytes / 1048576));

        $supportedLanguages = config('ai_voice.supported_languages', ['auto', 'ar', 'fr', 'en', 'es']);
        if (!is_array($supportedLanguages) || empty($supportedLanguages)) {
            $supportedLanguages = ['auto', 'ar', 'fr', 'en', 'es'];
        }

        $defaultLanguage = (string) config('ai_voice.default_language', 'auto');

        return response()->json([
            'ok' => true,
            'enabled' => (bool) $health['enabled'],
            'available' => (bool) $health['available'],
            'busy' => (bool) $health['busy'],
            'reason' => (string) $health['reason'],
            'max_duration_seconds' => $maxDurationSeconds,
            'max_bytes' => $maxBytes,
            'max_upload_mb' => $maxUploadMb,
            'supported_languages' => array_values($supportedLanguages),
            'default_language' => $defaultLanguage,
            'supported_mime_types' => [
                'audio/webm',
                'audio/ogg',
                'audio/wav',
                'audio/mp4',
                'audio/mpeg',
            ],
        ]);
    }

    /**
     * Validate and transcribe an uploaded audio clip via private LAN ASR.
     */
    public function transcribe(Request $request): JsonResponse
    {
        $requestId = (string) Str::uuid();
        $startedAt = microtime(true);

        /** @var User|null $user */
        $user = $request->user();
        if (!$user || !$this->permissionGuard->canAccessAssistant($user)) {
            return response()->json([
                'ok' => false,
                'code' => 'forbidden',
                'message' => 'You are not authorized to access the AI Assistant.',
                'request_id' => $requestId,
            ], 403);
        }

        if (!$this->sttClient->isEnabled()) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => null,
                'mime' => null,
                'duration_ms' => null,
                'requested_language' => null,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'rejected',
                'error_code' => 'voice_disabled',
            ]);

            return response()->json([
                'ok' => false,
                'code' => 'voice_disabled',
                'message' => 'Voice transcription is currently disabled.',
                'request_id' => $requestId,
            ], 503);
        }

        if (!$this->sttClient->isConfigured()) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => null,
                'mime' => null,
                'duration_ms' => null,
                'requested_language' => null,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'rejected',
                'error_code' => 'voice_not_configured',
            ]);

            return response()->json([
                'ok' => false,
                'code' => 'voice_not_configured',
                'message' => 'Voice transcription service is not configured.',
                'request_id' => $requestId,
            ], 503);
        }

        // Validate optional language
        $rawLanguage = $request->input('language');
        if ($rawLanguage !== null && !is_string($rawLanguage)) {
            return response()->json([
                'ok' => false,
                'code' => 'unsupported_language',
                'message' => 'Unsupported transcription language.',
                'request_id' => $requestId,
            ], 422);
        }

        try {
            $requestedLanguage = $this->sttClient->normalizeLanguage($rawLanguage);
        } catch (AiVoiceValidationException $e) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => null,
                'mime' => null,
                'duration_ms' => null,
                'requested_language' => is_string($rawLanguage) ? substr($rawLanguage, 0, 16) : null,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'validation_failed',
                'error_code' => $e->getErrorCode(),
            ]);

            return response()->json([
                'ok' => false,
                'code' => $e->getErrorCode(),
                'message' => $e->getMessage(),
                'request_id' => $requestId,
            ], $e->getHttpStatus());
        }

        // Validate optional duration_ms against max_duration_seconds + grace
        $maxDurationSeconds = max(5, (int) config('ai_voice.max_duration_seconds', 90));
        $graceSeconds = max(0, (int) config('ai_voice.duration_grace_seconds', 2));
        $maxDurationMs = ($maxDurationSeconds + $graceSeconds) * 1000;

        $clientDurationMs = null;
        if ($request->has('duration_ms') && $request->input('duration_ms') !== null && $request->input('duration_ms') !== '') {
            $rawDuration = $request->input('duration_ms');
            if (is_bool($rawDuration) || is_array($rawDuration) || filter_var($rawDuration, FILTER_VALIDATE_INT) === false) {
                $this->logAudit([
                    'request_id' => $requestId,
                    'user_id' => $user->id,
                    'size_bytes' => null,
                    'mime' => null,
                    'duration_ms' => null,
                    'requested_language' => $requestedLanguage,
                    'detected_language' => null,
                    'latency_ms' => $this->elapsedMs($startedAt),
                    'status' => 'validation_failed',
                    'error_code' => 'invalid_duration',
                ]);

                return response()->json([
                    'ok' => false,
                    'code' => 'invalid_duration',
                    'message' => 'Audio duration must be a non-negative integer in milliseconds.',
                    'request_id' => $requestId,
                ], 422);
            }

            $clientDurationMs = (int) $rawDuration;
            if ($clientDurationMs < 0) {
                return response()->json([
                    'ok' => false,
                    'code' => 'invalid_duration',
                    'message' => 'Audio duration must be a non-negative integer in milliseconds.',
                    'request_id' => $requestId,
                ], 422);
            }

            if ($clientDurationMs > $maxDurationMs) {
                $this->logAudit([
                    'request_id' => $requestId,
                    'user_id' => $user->id,
                    'size_bytes' => null,
                    'mime' => null,
                    'duration_ms' => $clientDurationMs,
                    'requested_language' => $requestedLanguage,
                    'detected_language' => null,
                    'latency_ms' => $this->elapsedMs($startedAt),
                    'status' => 'validation_failed',
                    'error_code' => 'duration_exceeded',
                ]);

                return response()->json([
                    'ok' => false,
                    'code' => 'duration_exceeded',
                    'message' => "Audio recording exceeds the maximum duration of {$maxDurationSeconds} seconds.",
                    'request_id' => $requestId,
                ], 422);
            }
        }

        // Accept audio under 'audio' (fallback 'file') and validate strictly
        $uploadedFile = $request->file('audio') ?? $request->file('file');
        if ($uploadedFile !== null && !$uploadedFile instanceof UploadedFile) {
            return response()->json([
                'ok' => false,
                'code' => 'invalid_audio',
                'message' => 'A single audio recording file is required.',
                'request_id' => $requestId,
            ], 422);
        }

        try {
            $audioMeta = $this->audioValidator->validate($uploadedFile);
        } catch (AiVoiceValidationException $e) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => ($uploadedFile instanceof UploadedFile && $uploadedFile->isValid()) ? $uploadedFile->getSize() : null,
                'mime' => null,
                'duration_ms' => $clientDurationMs,
                'requested_language' => $requestedLanguage,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'validation_failed',
                'error_code' => $e->getErrorCode(),
            ]);

            return response()->json([
                'ok' => false,
                'code' => $e->getErrorCode(),
                'message' => $e->getMessage(),
                'request_id' => $requestId,
            ], $e->getHttpStatus());
        }

        // Per-user concurrency lock
        $lockSeconds = max(30, (int) config('ai_voice.timeout', 120) + 10);
        $lock = Cache::lock("ai_voice_transcribe:user:{$user->id}", $lockSeconds);
        $lockAcquired = false;
        $tempPath = null;

        try {
            if (!$lock->get()) {
                $this->logAudit([
                    'request_id' => $requestId,
                    'user_id' => $user->id,
                    'size_bytes' => $audioMeta['size_bytes'],
                    'mime' => $audioMeta['mime'],
                    'duration_ms' => $clientDurationMs,
                    'requested_language' => $requestedLanguage,
                    'detected_language' => null,
                    'latency_ms' => $this->elapsedMs($startedAt),
                    'status' => 'busy',
                    'error_code' => 'voice_busy',
                ]);

                return response()->json([
                    'ok' => false,
                    'code' => 'voice_busy',
                    'message' => 'Another voice transcription is already in progress. Please wait for it to complete.',
                    'request_id' => $requestId,
                ], 429);
            }

            $lockAcquired = true;

            // Isolate upload into private temp directory with 0600 permissions & UUID filename
            $tempPath = $this->stageIsolatedTempFile($uploadedFile, $requestId, $audioMeta['extension']);

            $result = $this->sttClient->transcribe(
                $tempPath,
                $audioMeta['mime'],
                $requestedLanguage,
                $requestId
            );

            $effectiveDurationMs = $result['duration_ms'] ?? $clientDurationMs;

            if ($effectiveDurationMs !== null && $effectiveDurationMs > $maxDurationMs) {
                $this->logAudit([
                    'request_id' => $requestId,
                    'user_id' => $user->id,
                    'size_bytes' => $audioMeta['size_bytes'],
                    'mime' => $audioMeta['mime'],
                    'duration_ms' => $effectiveDurationMs,
                    'requested_language' => $requestedLanguage,
                    'detected_language' => $result['detected_language'],
                    'latency_ms' => $result['latency_ms'],
                    'status' => 'validation_failed',
                    'error_code' => 'duration_exceeded',
                ]);

                return response()->json([
                    'ok' => false,
                    'code' => 'duration_exceeded',
                    'message' => "Audio recording exceeds the maximum duration of {$maxDurationSeconds} seconds.",
                    'request_id' => $requestId,
                ], 422);
            }

            $normalizedTranscript = $this->normalizer->normalize((string) ($result['transcript'] ?? $result['text'] ?? ''));
            $responseRequestId = $result['request_id'] ?: $requestId;

            $this->logAudit([
                'request_id' => $responseRequestId,
                'user_id' => $user->id,
                'size_bytes' => $audioMeta['size_bytes'],
                'mime' => $audioMeta['mime'],
                'duration_ms' => $effectiveDurationMs,
                'requested_language' => $requestedLanguage,
                'detected_language' => $result['detected_language'],
                'latency_ms' => $result['latency_ms'],
                'status' => 'ok',
                'error_code' => null,
            ]);

            return response()->json([
                'ok' => true,
                'transcript' => $normalizedTranscript,
                'text' => $normalizedTranscript,
                'detected_language' => $result['detected_language'],
                'language_probability' => $result['language_probability'],
                'duration_ms' => $effectiveDurationMs,
                'latency_ms' => $result['latency_ms'],
                'request_id' => $responseRequestId,
            ]);
        } catch (AiVoiceValidationException $e) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => $audioMeta['size_bytes'],
                'mime' => $audioMeta['mime'],
                'duration_ms' => $clientDurationMs,
                'requested_language' => $requestedLanguage,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'validation_failed',
                'error_code' => $e->getErrorCode(),
            ]);

            return response()->json([
                'ok' => false,
                'code' => $e->getErrorCode(),
                'message' => $e->getMessage(),
                'request_id' => $requestId,
            ], $e->getHttpStatus());
        } catch (AiVoiceUpstreamException $e) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => $audioMeta['size_bytes'],
                'mime' => $audioMeta['mime'],
                'duration_ms' => $clientDurationMs,
                'requested_language' => $requestedLanguage,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'upstream_error',
                'error_code' => $e->getErrorCode(),
            ]);

            return response()->json([
                'ok' => false,
                'code' => $e->getErrorCode(),
                'message' => $this->sttClient->sanitizeClientError($e->getMessage()),
                'request_id' => $requestId,
            ], $e->getHttpStatus());
        } catch (Throwable) {
            $this->logAudit([
                'request_id' => $requestId,
                'user_id' => $user->id,
                'size_bytes' => $audioMeta['size_bytes'],
                'mime' => $audioMeta['mime'],
                'duration_ms' => $clientDurationMs,
                'requested_language' => $requestedLanguage,
                'detected_language' => null,
                'latency_ms' => $this->elapsedMs($startedAt),
                'status' => 'error',
                'error_code' => 'voice_service_unavailable',
            ]);

            return response()->json([
                'ok' => false,
                'code' => 'voice_service_unavailable',
                'message' => 'Voice transcription service is currently unavailable.',
                'request_id' => $requestId,
            ], 503);
        } finally {
            if ($tempPath !== null && is_file($tempPath)) {
                @unlink($tempPath);
            }
            if ($lockAcquired) {
                try {
                    $lock->release();
                } catch (Throwable) {
                    // Ignore lock release errors if lock already expired
                }
            }
        }
    }

    /**
     * Copy uploaded audio into an isolated private temporary file with 0600 permissions.
     */
    private function stageIsolatedTempFile(UploadedFile $file, string $requestId, string $extension): string
    {
        $tempDir = (string) config('ai_voice.temp_dir', storage_path('app/private/ai_voice_tmp'));
        if (!is_dir($tempDir) && !@mkdir($tempDir, 0700, true) && !is_dir($tempDir)) {
            throw new AiVoiceUpstreamException(
                503,
                'voice_service_unavailable',
                'Voice transcription temporary staging directory is unavailable.'
            );
        }

        $safeExt = preg_replace('/[^a-z0-9]/i', '', $extension) ?: 'bin';
        $tempPath = rtrim($tempDir, DIRECTORY_SEPARATOR . '/') . DIRECTORY_SEPARATOR . $requestId . '.' . strtolower($safeExt);

        $src = @fopen((string) $file->getRealPath(), 'rb');
        if ($src === false) {
            throw new AiVoiceValidationException('invalid_audio', 'Unable to read uploaded audio stream.');
        }

        $dst = @fopen($tempPath, 'wb');
        if ($dst === false) {
            @fclose($src);
            throw new AiVoiceUpstreamException(
                503,
                'voice_service_unavailable',
                'Unable to stage audio recording for transcription.'
            );
        }

        try {
            $copied = stream_copy_to_stream($src, $dst);
            if ($copied === false || $copied <= 0) {
                throw new AiVoiceValidationException('empty_audio', 'Audio recording is empty.');
            }
        } catch (Throwable $e) {
            @fclose($dst);
            @fclose($src);
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw $e;
        }

        @fclose($dst);
        @fclose($src);
        @chmod($tempPath, 0600);

        return $tempPath;
    }

    private function elapsedMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    /**
     * Log strictly non-sensitive audit metadata ONLY (never audio bytes or transcript text).
     *
     * @param array{
     *   request_id: string,
     *   user_id: int|string,
     *   size_bytes: ?int,
     *   mime: ?string,
     *   duration_ms: ?int,
     *   requested_language: ?string,
     *   detected_language: ?string,
     *   latency_ms: int,
     *   status: string,
     *   error_code: ?string
     * } $metadata
     */
    private function logAudit(array $metadata): void
    {
        $auditPayload = [
            'request_id' => $metadata['request_id'],
            'user_id' => $metadata['user_id'],
            'size_bytes' => $metadata['size_bytes'],
            'mime' => $metadata['mime'],
            'duration_ms' => $metadata['duration_ms'],
            'requested_language' => $metadata['requested_language'],
            'detected_language' => $metadata['detected_language'],
            'latency_ms' => $metadata['latency_ms'],
            'status' => $metadata['status'],
            'error_code' => $metadata['error_code'],
        ];

        if ($metadata['status'] === 'ok') {
            Log::info('[AiVoiceController] Voice transcription completed.', $auditPayload);
        } else {
            Log::warning('[AiVoiceController] Voice transcription did not complete.', $auditPayload);
        }
    }
}
