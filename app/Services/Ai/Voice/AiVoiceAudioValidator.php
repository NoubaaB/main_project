<?php

namespace App\Services\Ai\Voice;

use finfo;
use Illuminate\Http\UploadedFile;

/**
 * Pure-PHP strict validator for uploaded voice recordings.
 * Verifies upload integrity, size caps, extension allow/block lists,
 * active-content rejection, binary audio container magic bytes, and finfo MIME compatibility.
 */
class AiVoiceAudioValidator
{
    /** @var array<int, string> */
    private const BLOCKED_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8',
        'html', 'htm', 'xhtml', 'svg', 'svgz', 'xml', 'xsl',
        'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx',
        'exe', 'dll', 'com', 'bat', 'cmd', 'ps1', 'vbs', 'msi',
        'sh', 'bash', 'zsh', 'py', 'rb', 'pl', 'jar', 'jsp', 'asp', 'aspx', 'cgi', 'hta', 'swf',
        'zip', 'tar', 'gz', 'rar', '7z',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'json', 'sql', 'ini', 'env', 'htaccess',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'ico', 'heic', 'avif',
    ];

    /** @var array<int, string> */
    private const ALLOWED_EXTENSIONS = [
        'webm', 'weba', 'ogg', 'oga', 'opus', 'wav', 'wave',
        'mp4', 'm4a', 'mp3', 'mpeg', 'mpga', 'flac', 'aac', 'blob',
    ];

    /** @var array<int, string> */
    private const BLOCKED_MP4_IMAGE_BRANDS = [
        'heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'avif', 'avis', 'jp2 ', 'jpx ', 'jpm ', 'crx ',
    ];

    /** @var array<string, array<int, string>> */
    private const COMPATIBLE_FINFO_MIMES = [
        'audio/webm' => [
            'audio/webm', 'video/webm', 'video/x-matroska', 'audio/x-matroska', 'application/octet-stream',
        ],
        'audio/ogg' => [
            'audio/ogg', 'application/ogg', 'video/ogg', 'audio/opus', 'application/octet-stream',
        ],
        'audio/wav' => [
            'audio/wav', 'audio/x-wav', 'audio/vnd.wave', 'audio/wave', 'application/octet-stream',
        ],
        'audio/mp4' => [
            'audio/mp4', 'video/mp4', 'audio/x-m4a', 'audio/m4a', 'audio/aac', 'video/quicktime', 'application/mp4', 'application/octet-stream',
        ],
        'audio/mpeg' => [
            'audio/mpeg', 'audio/mp3', 'audio/x-mpeg', 'audio/aac', 'application/octet-stream',
        ],
        'audio/flac' => [
            'audio/flac', 'audio/x-flac', 'application/octet-stream',
        ],
    ];

    /** @var array<string, string> */
    private const CANONICAL_DEFAULT_EXTENSIONS = [
        'audio/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/mp4' => 'm4a',
        'audio/mpeg' => 'mp3',
        'audio/flac' => 'flac',
    ];

    /**
     * Validate an uploaded audio file and return canonical container metadata.
     *
     * @return array{mime: string, size_bytes: int, extension: string}
     *
     * @throws AiVoiceValidationException
     */
    public function validate(?UploadedFile $file): array
    {
        if ($file === null) {
            throw new AiVoiceValidationException('empty_audio', 'Audio recording is required.');
        }

        if (!$file->isValid()) {
            $uploadError = $file->getError();
            if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                throw new AiVoiceValidationException(
                    'file_too_large',
                    $this->tooLargeMessage($this->getMaxBytes())
                );
            }
            if ($uploadError === UPLOAD_ERR_NO_FILE) {
                throw new AiVoiceValidationException('empty_audio', 'Audio recording is required.');
            }

            throw new AiVoiceValidationException('invalid_audio', 'Audio upload failed or is incomplete.');
        }

        $realPath = $file->getRealPath();
        if (!$realPath || !is_file($realPath) || !is_readable($realPath)) {
            throw new AiVoiceValidationException('invalid_audio', 'Uploaded audio file could not be read.');
        }

        return $this->validateFilePath(
            $realPath,
            (string) $file->getClientOriginalName(),
            (string) $file->getClientMimeType()
        );
    }

    /**
     * Validate a local file path directly (useful for internal pipeline validation & unit tests).
     *
     * @return array{mime: string, size_bytes: int, extension: string}
     *
     * @throws AiVoiceValidationException
     */
    public function validateFilePath(string $realPath, ?string $originalName = null, ?string $clientMime = null): array
    {
        if (!is_file($realPath) || !is_readable($realPath)) {
            throw new AiVoiceValidationException('invalid_audio', 'Audio file could not be read.');
        }

        $size = @filesize($realPath);
        if ($size === false || $size <= 0) {
            throw new AiVoiceValidationException('empty_audio', 'Audio recording is empty.');
        }

        $maxBytes = $this->getMaxBytes();
        if ($size > $maxBytes) {
            throw new AiVoiceValidationException('file_too_large', $this->tooLargeMessage($maxBytes));
        }

        $ext = $this->extractAndValidateExtension($originalName);
        $this->assertClientMimeNotDangerous($clientMime);

        $header = $this->readHeaderBytes($realPath, 64);
        if (strlen($header) < 4) {
            throw new AiVoiceValidationException('invalid_audio', 'Audio file is too short or corrupted.');
        }

        $this->assertNoDangerousMagicHeader($header);

        $canonicalMime = $this->detectCanonicalAudioMimeFromMagicBytes($header);
        if ($canonicalMime === null) {
            throw new AiVoiceValidationException(
                'invalid_audio',
                'Unsupported audio format. Please record using WebM, Ogg, WAV, MP4, MP3, or FLAC.'
            );
        }

        $finfoMime = $this->detectFinfoMime($realPath);
        $this->assertFinfoMimeCompatible($finfoMime, $canonicalMime);

        $resolvedExtension = $this->resolveOutputExtension($canonicalMime, $ext);

        return [
            'mime' => $canonicalMime,
            'size_bytes' => (int) $size,
            'extension' => $resolvedExtension,
        ];
    }

    /**
     * Strip MIME parameters such as ";codecs=opus" cleanly.
     */
    public function stripMimeParameters(?string $mime): string
    {
        $raw = trim((string) ($mime ?? ''));
        if ($raw === '') {
            return '';
        }

        $semiPos = strpos($raw, ';');
        if ($semiPos !== false) {
            $raw = substr($raw, 0, $semiPos);
        }

        return strtolower(trim($raw));
    }

    private function getMaxBytes(): int
    {
        return max(1024, (int) config('ai_voice.max_bytes', 20971520));
    }

    private function tooLargeMessage(int $maxBytes): string
    {
        $maxMb = round($maxBytes / 1048576, 1);

        return "Audio recording exceeds the maximum allowed size of {$maxMb} MB.";
    }

    private function extractAndValidateExtension(?string $originalName): string
    {
        $name = trim((string) ($originalName ?? ''));
        if ($name === '') {
            return '';
        }

        $baseName = basename(str_replace('\\', '/', $name));
        $ext = strtolower(pathinfo($baseName, PATHINFO_EXTENSION));

        if ($ext === '') {
            return '';
        }

        if (in_array($ext, self::BLOCKED_EXTENSIONS, true)) {
            throw new AiVoiceValidationException('invalid_audio', 'Blocked or unsupported file type.');
        }

        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new AiVoiceValidationException('invalid_audio', 'Unsupported audio file extension.');
        }

        return $ext;
    }

    private function assertClientMimeNotDangerous(?string $clientMime): void
    {
        $clean = $this->stripMimeParameters($clientMime);
        if ($clean === '') {
            return;
        }

        foreach (['html', 'svg', 'xml', 'php', 'javascript', 'ecmascript', 'x-sh', 'x-dosexec', 'x-executable'] as $blocked) {
            if (str_contains($clean, $blocked)) {
                throw new AiVoiceValidationException('invalid_audio', 'Unsupported or blocked MIME type.');
            }
        }
    }

    private function readHeaderBytes(string $realPath, int $length): string
    {
        $fh = @fopen($realPath, 'rb');
        if ($fh === false) {
            throw new AiVoiceValidationException('invalid_audio', 'Unable to inspect uploaded audio file.');
        }

        try {
            $bytes = fread($fh, $length);

            return is_string($bytes) ? $bytes : '';
        } finally {
            @fclose($fh);
        }
    }

    private function assertNoDangerousMagicHeader(string $header): void
    {
        // Reject ELF, Windows PE/MZ, ZIP/JAR/Office, PDF, PNG, JPEG, GIF, WEBP binaries immediately
        if (
            str_starts_with($header, "\x7FELF")
            || str_starts_with($header, 'MZ')
            || str_starts_with($header, "PK\x03\x04")
            || str_starts_with($header, "PK\x05\x06")
            || str_starts_with($header, "PK\x07\x08")
            || str_starts_with($header, '%PDF-')
            || str_starts_with($header, "\x89PNG\r\n\x1A\n")
            || str_starts_with($header, "\xFF\xD8\xFF")
            || str_starts_with($header, 'GIF87a')
            || str_starts_with($header, 'GIF89a')
            || (strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WEBP')
            || str_starts_with($header, '#!')
        ) {
            throw new AiVoiceValidationException('invalid_audio', 'Uploaded file is not a supported audio recording.');
        }

        // Strip optional UTF-8 BOM and inspect ASCII/text active content markers
        $textSample = $header;
        if (str_starts_with($textSample, "\xEF\xBB\xBF")) {
            $textSample = substr($textSample, 3);
        }
        $lowerTrimmed = strtolower(ltrim($textSample));

        $blockedTextMarkers = [
            '<!doctype',
            '<html',
            '<head',
            '<body',
            '<svg',
            '<?xml',
            '<?php',
            '<?=',
            '<script',
            '<iframe',
        ];

        foreach ($blockedTextMarkers as $marker) {
            if (str_starts_with($lowerTrimmed, $marker) || str_contains($lowerTrimmed, $marker)) {
                throw new AiVoiceValidationException('invalid_audio', 'Active or text content is not permitted as audio.');
            }
        }
    }

    private function detectCanonicalAudioMimeFromMagicBytes(string $header): ?string
    {
        // WebM / Matroska (EBML header: 1A 45 DF A3)
        if (str_starts_with($header, "\x1A\x45\xDF\xA3")) {
            return 'audio/webm';
        }

        // Ogg / Opus / Vorbis (OggS)
        if (str_starts_with($header, 'OggS')) {
            return 'audio/ogg';
        }

        // WAV (RIFF....WAVE)
        if (strlen($header) >= 12 && substr($header, 0, 4) === 'RIFF' && substr($header, 8, 4) === 'WAVE') {
            return 'audio/wav';
        }

        // MP4 / M4A (....ftyp + non-image major brand)
        if (strlen($header) >= 12 && substr($header, 4, 4) === 'ftyp') {
            $majorBrand = strtolower(substr($header, 8, 4));
            if (in_array($majorBrand, self::BLOCKED_MP4_IMAGE_BRANDS, true)) {
                return null;
            }

            return 'audio/mp4';
        }

        // FLAC (fLaC)
        if (str_starts_with($header, 'fLaC')) {
            return 'audio/flac';
        }

        // MP3 / MPEG (ID3 tag or valid 11-bit MPEG frame sync excluding UTF-16 BOM 0xFF 0xFE & 0xFF 0xFF)
        if (str_starts_with($header, 'ID3')) {
            return 'audio/mpeg';
        }

        $b0 = ord($header[0]);
        $b1 = ord($header[1]);
        if ($b0 === 0xFF && ($b1 & 0xE0) === 0xE0 && $b1 !== 0xFF && $b1 !== 0xFE) {
            return 'audio/mpeg';
        }

        return null;
    }

    private function detectFinfoMime(string $realPath): string
    {
        if (!class_exists(finfo::class)) {
            return 'application/octet-stream';
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($realPath);

        return $this->stripMimeParameters(is_string($detected) ? $detected : '');
    }

    private function assertFinfoMimeCompatible(string $finfoMime, string $canonicalMime): void
    {
        if ($finfoMime === '') {
            throw new AiVoiceValidationException('invalid_audio', 'Unable to verify audio MIME type.');
        }

        // Explicitly block dangerous or clearly non-audio finfo detections
        foreach (['text/', 'image/', 'html', 'svg', 'xml', 'php', 'javascript', 'x-dosexec', 'x-executable', 'zip', 'pdf'] as $blocked) {
            if (str_contains($finfoMime, $blocked)) {
                throw new AiVoiceValidationException('invalid_audio', 'Uploaded file content does not match a valid audio recording.');
            }
        }

        if (str_starts_with($finfoMime, 'audio/')) {
            return;
        }

        $allowedForContainer = self::COMPATIBLE_FINFO_MIMES[$canonicalMime] ?? ['application/octet-stream'];
        if (in_array($finfoMime, $allowedForContainer, true)) {
            return;
        }

        throw new AiVoiceValidationException('invalid_audio', 'Uploaded file MIME signature is not compatible with supported audio formats.');
    }

    private function resolveOutputExtension(string $canonicalMime, string $clientExt): string
    {
        if ($canonicalMime === 'audio/mp4' && in_array($clientExt, ['mp4', 'm4a'], true)) {
            return $clientExt;
        }

        if ($canonicalMime === 'audio/ogg' && in_array($clientExt, ['ogg', 'oga', 'opus'], true)) {
            return $clientExt;
        }

        return self::CANONICAL_DEFAULT_EXTENSIONS[$canonicalMime] ?? 'webm';
    }
}
