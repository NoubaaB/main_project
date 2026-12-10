<?php

namespace App\Services;

use App\Mail\PasswordResetMail;
use App\Models\CompanySetting;
use App\Models\PasswordResetLog;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class DynamicMailService
{
    public const DEFAULT_SUPPORT_CONTACT_NAME = 'ELBACHIR NOUBAA';
    public const DEFAULT_SUPPORT_PHONE = '+212 616-550828';
    public const DEFAULT_SUPPORT_WHATSAPP = '+212 616-550828';
    public const DEFAULT_SUPPORT_EMAIL = 'bachirvillamar@gmail.com';

    public const DEFAULT_RESET_EXPIRE_MINUTES = 60;
    public const DEFAULT_DAILY_RECOVERY_LIMIT = 10;

    /**
     * Normalize requested email language to en|fr|es.
     */
    public function normalizeLocale(?string $locale): string
    {
        $clean = strtolower(trim((string) $locale));

        return in_array($clean, ['en', 'fr', 'es'], true) ? $clean : 'en';
    }

    /**
     * Load live public company & support contact details from CompanySetting with safe fallbacks.
     *
     * @return array<string, string>
     */
    public function getSupportContact(): array
    {
        $all = CompanySetting::getAllSettings();

        $companyName = trim((string) ($all['company_name'] ?? $all['name'] ?? ''));
        if ($companyName === '') {
            $companyName = 'Villamar — Jupiter ERP';
        }

        $companyCity = trim((string) ($all['company_city'] ?? $all['company_origin'] ?? ''));

        $supportName = trim((string) ($all['support_contact_name'] ?? ''));
        if ($supportName === '') {
            $supportName = self::DEFAULT_SUPPORT_CONTACT_NAME;
        }

        $supportPhone = trim((string) ($all['support_phone'] ?? ''));
        if ($supportPhone === '') {
            $supportPhone = self::DEFAULT_SUPPORT_PHONE;
        }

        $supportWhatsapp = trim((string) ($all['support_whatsapp'] ?? ''));
        if ($supportWhatsapp === '') {
            $supportWhatsapp = self::DEFAULT_SUPPORT_WHATSAPP;
        }

        $supportEmail = trim((string) ($all['support_email'] ?? ''));
        if ($supportEmail === '') {
            $supportEmail = self::DEFAULT_SUPPORT_EMAIL;
        }

        $whatsappDigits = preg_replace('/\D+/', '', $supportWhatsapp) ?: '212616550828';
        $telDigits = preg_replace('/[^\d+]/', '', $supportPhone) ?: '+212616550828';

        return [
            'company_name' => $companyName,
            'company_city' => $companyCity,
            'support_contact_name' => $supportName,
            'support_phone' => $supportPhone,
            'support_whatsapp' => $supportWhatsapp,
            'support_email' => $supportEmail,
            'whatsapp_digits' => $whatsappDigits,
            'whatsapp_url' => 'https://wa.me/' . $whatsappDigits,
            'tel_url' => 'tel:' . $telDigits,
        ];
    }

    /**
     * Resolve configured reset link lifetime in minutes from company_settings (5..1440, default 60).
     */
    public function getResetExpireMinutes(): int
    {
        $raw = (int) (CompanySetting::getValue('recovery_reset_expire_minutes', (string) self::DEFAULT_RESET_EXPIRE_MINUTES)
            ?: self::DEFAULT_RESET_EXPIRE_MINUTES);

        return max(5, min(1440, $raw));
    }

    /**
     * Resolve global default daily recovery limit per user from company_settings (1..500, default 10).
     */
    public function getDefaultDailyLimit(): int
    {
        $raw = (int) (CompanySetting::getValue('recovery_default_daily_limit', (string) self::DEFAULT_DAILY_RECOVERY_LIMIT)
            ?: self::DEFAULT_DAILY_RECOVERY_LIMIT);

        return max(1, min(500, $raw));
    }

    /**
     * Determine whether outgoing password recovery mail delivery is enabled in company_settings.
     */
    public function isRecoveryMailActive(): bool
    {
        $raw = CompanySetting::getValue('recovery_mail_active', '1');
        if ($raw === null || trim($raw) === '') {
            return true;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? true;
    }

    /**
     * Read recovery policy and diagnostic test telemetry from company_settings.
     *
     * @return array<string, mixed>
     */
    public function getRecoveryPolicy(): array
    {
        $all = CompanySetting::getAllSettings();

        $expireMinutes = max(5, min(1440, (int) (($all['recovery_reset_expire_minutes'] ?? '') ?: self::DEFAULT_RESET_EXPIRE_MINUTES)));
        $defaultDailyLimit = max(1, min(500, (int) (($all['recovery_default_daily_limit'] ?? '') ?: self::DEFAULT_DAILY_RECOVERY_LIMIT)));

        $rawActive = $all['recovery_mail_active'] ?? '1';
        $isActive = ($rawActive === null || trim((string) $rawActive) === '')
            ? true
            : (filter_var($rawActive, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);

        $lastTestedAt = trim((string) ($all['recovery_last_tested_at'] ?? ''));
        $lastTestStatus = trim((string) ($all['recovery_last_test_status'] ?? ''));
        $lastTestError = trim((string) ($all['recovery_last_test_error'] ?? ''));
        $updatedBy = isset($all['recovery_updated_by']) && is_numeric($all['recovery_updated_by'])
            ? (int) $all['recovery_updated_by']
            : null;
        $updatedAt = trim((string) ($all['recovery_updated_at'] ?? ''));

        return [
            'reset_expire_minutes' => $expireMinutes,
            'default_daily_limit' => $defaultDailyLimit,
            'is_active' => $isActive,
            'last_tested_at' => $lastTestedAt !== '' ? $lastTestedAt : null,
            'last_test_status' => $lastTestStatus !== '' ? $lastTestStatus : null,
            'last_test_error' => $lastTestError !== '' ? $lastTestError : null,
            'updated_by' => $updatedBy,
            'updated_at' => $updatedAt !== '' ? $updatedAt : null,
        ];
    }

    /**
     * Return read-only outgoing SMTP configuration summary merged with company_settings recovery policy.
     * Guaranteed never to expose server mail credentials.
     *
     * @return array<string, mixed>
     */
    public function getSmtpSummary(): array
    {
        $smtpConfig = (array) config('mail.mailers.smtp', []);
        $host = trim((string) ($smtpConfig['host'] ?? ''));
        $port = (int) ($smtpConfig['port'] ?? 0);
        $scheme = strtolower(trim((string) ($smtpConfig['scheme'] ?? '')));
        $username = trim((string) ($smtpConfig['username'] ?? ''));
        $password = (string) ($smtpConfig['password'] ?? '');
        $hasPassword = trim($password) !== '';

        $fromAddress = trim((string) config('mail.from.address', ''));
        $fromName = trim((string) config('mail.from.name', config('app.name', 'Atlantic Kan Fish')));

        if ($scheme === '') {
            $encryption = $port === 465 ? 'smtps' : ($port === 587 ? 'tls' : 'smtp');
        } else {
            $encryption = $scheme;
        }

        $missing = [];
        if ($host === '') {
            $missing[] = 'host';
        }
        if ($port <= 0) {
            $missing[] = 'port';
        }
        if ($fromAddress === '') {
            $missing[] = 'from_address';
        }
        if (!$hasPassword && !in_array(strtolower($host), ['127.0.0.1', 'localhost'], true)) {
            $missing[] = 'password';
        }

        $configured = count($missing) === 0;
        $policy = $this->getRecoveryPolicy();

        return [
            'id' => 1,
            'mailer' => 'smtp',
            'transport' => 'smtp',
            'supported_transports' => ['smtp'],
            'configured_mailer' => strtolower(trim((string) config('mail.default', 'smtp'))),
            'host' => $host,
            'port' => $port,
            'scheme' => $scheme !== '' ? $scheme : null,
            'encryption' => $encryption,
            'username' => $username,
            'has_password' => $hasPassword,
            'from_address' => $fromAddress,
            'from_name' => $fromName,
            'app_base_url' => $this->resolvePublicBaseUrl(),
            'configured' => $configured,
            'is_configured' => $configured,
            'missing_requirements' => $missing,
            'reset_expire_minutes' => $policy['reset_expire_minutes'],
            'default_daily_limit' => $policy['default_daily_limit'],
            'is_active' => $policy['is_active'],
            'last_tested_at' => $policy['last_tested_at'],
            'last_test_status' => $policy['last_test_status'],
            'last_test_error' => $policy['last_test_error'],
            'updated_by' => $policy['updated_by'],
            'updated_at' => $policy['updated_at'],
        ];
    }

    /**
     * Compute today's sent recovery email usage vs per-user daily limit.
     *
     * @return array{limit: int, sent_today: int, remaining_today: int, limit_reached: bool}
     */
    public function getDailyRecoveryUsage(User $user): array
    {
        $limit = $user->effectiveDailyRecoveryLimit();
        $sentToday = PasswordResetLog::sentTodayForUser((int) $user->id)->count();
        $remainingToday = max(0, $limit - $sentToday);
        $limitReached = $limit <= 0 || $sentToday >= $limit;

        return [
            'limit' => $limit,
            'sent_today' => $sentToday,
            'remaining_today' => $remainingToday,
            'limit_reached' => $limitReached,
        ];
    }

    /**
     * Persist a 'blocked' PasswordResetLog audit entry when recovery access is disabled or daily limit is reached.
     */
    public function recordBlockedResetLog(
        User $user,
        string $channel = 'self_request',
        ?User $initiator = null,
        string $errorMessage = 'Password recovery request blocked.',
        ?string $locale = 'en',
        ?string $ipAddress = null
    ): PasswordResetLog {
        return PasswordResetLog::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'initiated_by' => $initiator?->id,
            'channel' => $channel,
            'status' => PasswordResetLog::STATUS_BLOCKED,
            'error_message' => $errorMessage,
            'locale' => $this->normalizeLocale($locale),
            'expires_at' => null,
            'ip_address' => $ipAddress,
        ])->load(['user:id,name,email', 'initiator:id,name,email']);
    }

    /**
     * Locate a valid local CA certificate bundle (e.g., Windows XAMPP curl-ca-bundle.crt).
     */
    public function resolveCaBundlePath(): ?string
    {
        $candidates = array_filter([
            (string) ini_get('openssl.cafile'),
            (string) ini_get('curl.cainfo'),
            'C:/xampp/apache/bin/curl-ca-bundle.crt',
            'C:/xampp/php/extras/ssl/cacert.pem',
            '/etc/ssl/certs/ca-certificates.crt',
        ]);

        foreach ($candidates as $path) {
            $trimmed = trim($path);
            if ($trimmed !== '' && is_file($trimmed)) {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * Resolve a domain name to its IPv4 address for diagnostics probing.
     */
    public function resolveIpv4Host(string $host): string
    {
        $trimmed = trim($host);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_IP) !== false) {
            return $trimmed;
        }

        $resolved = @gethostbyname($trimmed);
        if (is_string($resolved) && $resolved !== $trimmed && filter_var($resolved, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $resolved;
        }

        return $trimmed;
    }

    /**
     * Determine whether a URL points to a loopback / localhost address.
     */
    public function isLocalhostUrl(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST)));
        if ($host === '') {
            return true;
        }

        return in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]', '0.0.0.0'], true);
    }

    /**
     * Resolve the canonical public base URL for password reset links:
     * (1) Optional CompanySetting 'recovery_app_base_url' if non-empty
     * (2) config('app.url') if non-empty AND not localhost/127.0.0.1
     * (3) Live HTTP request()->getSchemeAndHttpHost() when host is non-empty and not localhost
     * (4) Fallback to config('app.url') or url('/')
     */
    public function resolvePublicBaseUrl(): string
    {
        try {
            $override = rtrim(trim((string) CompanySetting::getValue('recovery_app_base_url', '')), '/');
            if ($override !== '') {
                return $override;
            }
        } catch (\Throwable) {
            // Safe fallback before migrations run
        }

        $configUrl = rtrim(trim((string) config('app.url', '')), '/');
        if ($configUrl !== '' && !$this->isLocalhostUrl($configUrl)) {
            return $configUrl;
        }

        if (app()->bound('request')) {
            $req = request();
            $reqHost = trim((string) $req->getHost());
            $reqBase = rtrim((string) $req->getSchemeAndHttpHost(), '/');
            if ($reqHost !== '' && $reqBase !== '' && !$this->isLocalhostUrl($reqBase)) {
                return $reqBase;
            }
        }

        if ($configUrl !== '') {
            return $configUrl;
        }

        return rtrim((string) url('/'), '/');
    }

    /**
     * Dispatch a Mailable strictly via Laravel's Mail facade using .env SMTP configuration.
     */
    public function sendMailable(string $recipientEmail, Mailable $mailable): void
    {
        Mail::to($recipientEmail)->send($mailable);
    }

    /**
     * Build the frontend password reset URL using non-localhost APP_URL or live HTTP host.
     */
    public function buildResetUrl(string $plainToken, string $email): string
    {
        $baseUrl = $this->resolvePublicBaseUrl();

        return $baseUrl
            . '/auth/reset-password?token=' . urlencode($plainToken)
            . '&email=' . urlencode($email);
    }

    /**
     * Generate a cryptographically secure hashed reset token, dispatch branded email via SMTP,
     * and persist an auditable PasswordResetLog entry.
     *
     * @return array{
     *     sent: bool,
     *     log: PasswordResetLog,
     *     error: ?string,
     *     gmail_app_password_hint: bool,
     *     smtp_port_blocked: bool,
     *     transport_not_configured: bool,
     *     recovery_inactive?: bool
     * }
     */
    public function issueAndSendPasswordReset(
        User $user,
        string $channel = 'self_request',
        ?User $initiator = null,
        ?string $locale = 'en',
        ?string $ipAddress = null
    ): array {
        $normalizedLocale = $this->normalizeLocale($locale);
        $expireMinutes = $this->getResetExpireMinutes();
        $expiresAt = now()->addMinutes($expireMinutes);
        $support = $this->getSupportContact();

        if (!$user->can_recover_password) {
            $errorMsg = 'Password recovery is disabled for this account by an administrator.';
            $log = $this->recordBlockedResetLog(
                user: $user,
                channel: $channel,
                initiator: $initiator,
                errorMessage: $errorMsg,
                locale: $normalizedLocale,
                ipAddress: $ipAddress,
            );

            return [
                'sent' => false,
                'log' => $log,
                'error' => $errorMsg,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        $usage = $this->getDailyRecoveryUsage($user);
        if ($usage['limit_reached']) {
            $errorMsg = "Daily recovery mail limit reached ({$usage['sent_today']}/{$usage['limit']}).";
            $log = $this->recordBlockedResetLog(
                user: $user,
                channel: $channel,
                initiator: $initiator,
                errorMessage: $errorMsg,
                locale: $normalizedLocale,
                ipAddress: $ipAddress,
            );

            return [
                'sent' => false,
                'log' => $log,
                'error' => $errorMsg,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        if (!$this->isRecoveryMailActive()) {
            $errorMsg = 'Outgoing mail delivery is currently disabled by administrator.';
            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => PasswordResetLog::STATUS_FAILED,
                'error_message' => $errorMsg,
                'locale' => $normalizedLocale,
                'expires_at' => $expiresAt,
                'ip_address' => $ipAddress,
            ])->load(['user:id,name,email', 'initiator:id,name,email']);

            return [
                'sent' => false,
                'log' => $log,
                'error' => $errorMsg,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => true,
                'recovery_inactive' => true,
            ];
        }

        $plainToken = Str::random(64);
        $hashedToken = Hash::make($plainToken);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => $hashedToken,
                'created_at' => now(),
            ]
        );

        $resetUrl = $this->buildResetUrl($plainToken, $user->email);

        $mailable = new PasswordResetMail(
            userName: $user->name,
            userEmail: $user->email,
            resetUrl: $resetUrl,
            expireMinutes: $expireMinutes,
            locale: $normalizedLocale,
            isAdminInitiated: $channel === 'admin_resend',
            initiatorName: $initiator?->name,
            support: $support,
            fromAddress: (string) config('mail.from.address', ''),
            fromName: (string) config('mail.from.name', $support['company_name']),
        );

        try {
            $this->sendMailable($user->email, $mailable);

            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => PasswordResetLog::STATUS_SENT,
                'error_message' => null,
                'locale' => $normalizedLocale,
                'expires_at' => $expiresAt,
                'ip_address' => $ipAddress,
            ])->load(['user:id,name,email', 'initiator:id,name,email']);

            return [
                'sent' => true,
                'log' => $log,
                'error' => null,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        } catch (\Throwable $e) {
            $diagnostic = $this->diagnoseSmtpException($e);
            Log::warning('[DynamicMailService] Password reset dispatch failed for ' . $user->email . ': ' . $diagnostic['message']);

            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => PasswordResetLog::STATUS_FAILED,
                'error_message' => $diagnostic['message'],
                'locale' => $normalizedLocale,
                'expires_at' => $expiresAt,
                'ip_address' => $ipAddress,
            ])->load(['user:id,name,email', 'initiator:id,name,email']);

            return [
                'sent' => false,
                'log' => $log,
                'error' => $diagnostic['message'],
                'gmail_app_password_hint' => $diagnostic['gmail_app_password_hint'],
                'smtp_port_blocked' => $diagnostic['smtp_port_blocked'],
                'transport_not_configured' => $diagnostic['transport_not_configured'],
            ];
        }
    }

    /**
     * Generate a single-use manual password recovery link for Super Admin copy / WhatsApp handoff.
     *
     * @return array{reset_url: string, expires_at: string, expire_minutes: int, locale: string, whatsapp_text: string, log: PasswordResetLog}
     */
    public function generateManualResetLink(
        User $user,
        User $initiator,
        ?string $locale = 'en',
        ?string $ipAddress = null
    ): array {
        $normalizedLocale = $this->normalizeLocale($locale);
        $expireMinutes = $this->getResetExpireMinutes();
        $expiresAt = now()->addMinutes($expireMinutes);

        $plainToken = Str::random(64);
        $hashedToken = Hash::make($plainToken);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => $hashedToken,
                'created_at' => now(),
            ]
        );

        $resetUrl = $this->buildResetUrl($plainToken, $user->email);
        $support = $this->getSupportContact();
        $companyName = $support['company_name'];

        $whatsappText = match ($normalizedLocale) {
            'fr' => "Bonjour {$user->name},\n\nVoici votre lien sécurisé (usage unique) pour réinitialiser votre mot de passe {$companyName} :\n{$resetUrl}\n\nCe lien expire dans {$expireMinutes} minutes.",
            'es' => "Hola {$user->name},\n\nAquí tiene su enlace seguro (un solo uso) para restablecer su contraseña de {$companyName}:\n{$resetUrl}\n\nEste enlace caduca en {$expireMinutes} minutos.",
            default => "Hello {$user->name},\n\nHere is your secure single-use link to reset your {$companyName} password:\n{$resetUrl}\n\nThis link expires in {$expireMinutes} minutes.",
        };

        $log = PasswordResetLog::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'initiated_by' => $initiator->id,
            'channel' => 'admin_manual_link',
            'status' => PasswordResetLog::STATUS_SENT,
            'error_message' => null,
            'locale' => $normalizedLocale,
            'expires_at' => $expiresAt,
            'ip_address' => $ipAddress,
        ])->load(['user:id,name,email', 'initiator:id,name,email']);

        return [
            'reset_url' => $resetUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'expire_minutes' => $expireMinutes,
            'locale' => $normalizedLocale,
            'whatsapp_text' => $whatsappText,
            'log' => $log,
        ];
    }

    /**
     * Send a diagnostic test email via configured SMTP and persist telemetry in company_settings.
     *
     * @return array{sent: bool, mail_setting: array<string, mixed>, error: ?string, gmail_app_password_hint: bool, smtp_port_blocked: bool, transport_not_configured: bool}
     */
    public function sendTestEmail(string $recipientEmail, ?User $actor = null, ?string $locale = 'en'): array
    {
        $normalizedLocale = $this->normalizeLocale($locale);
        $support = $this->getSupportContact();
        $expireMinutes = $this->getResetExpireMinutes();
        $baseUrl = $this->resolvePublicBaseUrl();

        $mailable = new PasswordResetMail(
            userName: $actor?->name ?: 'Super Admin',
            userEmail: $recipientEmail,
            resetUrl: $baseUrl . '/login',
            expireMinutes: $expireMinutes,
            locale: $normalizedLocale,
            isAdminInitiated: true,
            initiatorName: $actor?->name,
            support: $support,
            fromAddress: (string) config('mail.from.address', ''),
            fromName: (string) config('mail.from.name', $support['company_name']),
            isTest: true,
        );

        try {
            $this->sendMailable($recipientEmail, $mailable);

            CompanySetting::setValue('recovery_last_tested_at', now()->toIso8601String());
            CompanySetting::setValue('recovery_last_test_status', 'success');
            CompanySetting::setValue('recovery_last_test_error', null);

            return [
                'sent' => true,
                'mail_setting' => $this->getSmtpSummary(),
                'error' => null,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        } catch (\Throwable $e) {
            $diagnostic = $this->diagnoseSmtpException($e);
            Log::warning('[DynamicMailService] SMTP test failed: ' . $diagnostic['message']);

            CompanySetting::setValue('recovery_last_tested_at', now()->toIso8601String());
            CompanySetting::setValue('recovery_last_test_status', 'failed');
            CompanySetting::setValue('recovery_last_test_error', $diagnostic['message']);

            return [
                'sent' => false,
                'mail_setting' => $this->getSmtpSummary(),
                'error' => $diagnostic['message'],
                'gmail_app_password_hint' => $diagnostic['gmail_app_password_hint'],
                'smtp_port_blocked' => $diagnostic['smtp_port_blocked'],
                'transport_not_configured' => $diagnostic['transport_not_configured'],
            ];
        }
    }

    /**
     * Render a live HTML and plain-text preview of the localized PasswordResetMail template.
     *
     * @return array{html: string, text: string, subject: string, locale: string}
     */
    public function renderPreviewResetEmail(?string $locale = 'en'): array
    {
        $normalizedLocale = $this->normalizeLocale($locale);
        $support = $this->getSupportContact();
        $expireMinutes = $this->getResetExpireMinutes();

        $sampleUrl = $this->buildResetUrl('sample-secure-preview-token-64chars', 'operator@villamar.ma');

        $mailable = new PasswordResetMail(
            userName: 'Ahmed Benali',
            userEmail: 'operator@villamar.ma',
            resetUrl: $sampleUrl,
            expireMinutes: $expireMinutes,
            locale: $normalizedLocale,
            isAdminInitiated: true,
            initiatorName: $support['support_contact_name'],
            support: $support,
            fromAddress: (string) config('mail.from.address', ''),
            fromName: (string) config('mail.from.name', $support['company_name']),
        );

        return [
            'html' => $mailable->render(),
            'text' => $mailable->renderText(),
            'subject' => $mailable->resolvedSubject(),
            'locale' => $normalizedLocale,
        ];
    }

    /**
     * Run fast DNS and TCP/TLS port checks strictly for the configured .env SMTP host (ports 465 and 587).
     *
     * @return array{
     *     host: string,
     *     configured_port: int,
     *     configured_scheme: string,
     *     checks: array<int, array{key: string, label: string, ok: bool, latency_ms: int, detail: string}>,
     *     smtp_reachable: bool,
     *     port_465_reachable: bool,
     *     port_587_reachable: bool,
     *     summary: string
     * }
     */
    public function diagnoseNetworkConnectivity(): array
    {
        $host = trim((string) config('mail.mailers.smtp.host', 'smtp.gmail.com')) ?: 'smtp.gmail.com';
        $configuredPort = (int) (config('mail.mailers.smtp.port', 465) ?: 465);
        $scheme = strtolower(trim((string) config('mail.mailers.smtp.scheme', 'smtps'))) ?: 'smtps';

        $checks = [];
        $checks[] = $this->probeDnsHost($host);

        $probe465 = $this->probeSocket($host, 465, true, 2.5);
        $checks[] = [
            'key' => 'smtp_465',
            'label' => "SMTP 465 SSL ({$host})",
            'ok' => $probe465['ok'],
            'latency_ms' => $probe465['latency_ms'],
            'detail' => $probe465['detail'],
        ];

        $probe587 = $this->probeSocket($host, 587, false, 2.5);
        $checks[] = [
            'key' => 'smtp_587',
            'label' => "SMTP 587 STARTTLS ({$host})",
            'ok' => $probe587['ok'],
            'latency_ms' => $probe587['latency_ms'],
            'detail' => $probe587['detail'],
        ];

        $configuredReachable = ($configuredPort === 465 && $probe465['ok']) || ($configuredPort === 587 && $probe587['ok']);
        if (!in_array($configuredPort, [465, 587], true) && $configuredPort > 0) {
            $useSsl = in_array($scheme, ['ssl', 'smtps'], true);
            $probeCustom = $this->probeSocket($host, $configuredPort, $useSsl, 2.5);
            $configuredReachable = $probeCustom['ok'];
            $checks[] = [
                'key' => 'smtp_configured',
                'label' => "Configured SMTP ({$host}:{$configuredPort})",
                'ok' => $probeCustom['ok'],
                'latency_ms' => $probeCustom['latency_ms'],
                'detail' => $probeCustom['detail'],
            ];
        }

        $smtpReachable = $configuredReachable || $probe465['ok'] || $probe587['ok'];

        if ($smtpReachable) {
            $summary = "Outbound SMTP connectivity to {$host} is reachable.";
        } else {
            $summary = "Outbound SMTP ports (465/587) on {$host} are unreachable — TCP traffic is being blocked upstream by your router, corporate firewall, or ISP.";
        }

        return [
            'host' => $host,
            'configured_port' => $configuredPort,
            'configured_scheme' => $scheme,
            'checks' => $checks,
            'smtp_reachable' => $smtpReachable,
            'port_465_reachable' => $probe465['ok'],
            'port_587_reachable' => $probe587['ok'],
            'summary' => $summary,
        ];
    }

    /**
     * Probe DNS A / AAAA records for the configured SMTP host.
     *
     * @return array{key: string, label: string, ok: bool, latency_ms: int, detail: string}
     */
    protected function probeDnsHost(string $host = 'smtp.gmail.com'): array
    {
        $start = microtime(true);
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        $ipv4 = [];
        $ipv6 = [];
        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ip'])) {
                    $ipv4[] = $record['ip'];
                }
                if (!empty($record['ipv6'])) {
                    $ipv6[] = $record['ipv6'];
                }
            }
        }

        if (empty($ipv4)) {
            $fallbackIp = $this->resolveIpv4Host($host);
            if ($fallbackIp !== $host) {
                $ipv4[] = $fallbackIp;
            }
        }

        $ok = !empty($ipv4) || !empty($ipv6);
        $parts = [];
        if (!empty($ipv4)) {
            $parts[] = 'IPv4: ' . implode(', ', array_slice($ipv4, 0, 2));
        }
        if (!empty($ipv6)) {
            $parts[] = 'IPv6: ' . implode(', ', array_slice($ipv6, 0, 1));
        }

        return [
            'key' => 'dns_smtp',
            'label' => "DNS ({$host})",
            'ok' => $ok,
            'latency_ms' => $latencyMs,
            'detail' => $ok ? implode(' | ', $parts) : "DNS lookup failed for {$host}.",
        ];
    }

    /**
     * Probe TCP or TLS/SSL connectivity over IPv4 with SNI peer verification.
     *
     * @return array{ok: bool, latency_ms: int, detail: string}
     */
    protected function probeSocket(string $host, int $port, bool $ssl, float $timeout = 2.5): array
    {
        $start = microtime(true);
        $targetHost = $this->resolveIpv4Host($host);
        $scheme = $ssl ? 'ssl' : 'tcp';
        $endpoint = "{$scheme}://{$targetHost}:{$port}";

        $contextOptions = [];
        if ($ssl) {
            $sslOpts = [
                'peer_name' => $host,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ];
            if ($caFile = $this->resolveCaBundlePath()) {
                $sslOpts['cafile'] = $caFile;
            }
            $contextOptions['ssl'] = $sslOpts;
        }

        $context = stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';

        $socket = @stream_socket_client($endpoint, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        $latencyMs = (int) round((microtime(true) - $start) * 1000);

        if (is_resource($socket)) {
            fclose($socket);
            $protoLabel = $ssl ? 'TLS/SSL' : 'TCP';
            return [
                'ok' => true,
                'latency_ms' => $latencyMs,
                'detail' => "Connected to {$targetHost}:{$port} ({$protoLabel})",
            ];
        }

        $cleanErr = trim($errstr) !== '' ? trim($errstr) : 'Connection timed out or blocked by firewall';
        $codeSuffix = $errno !== 0 ? " [{$errno}]" : '';

        return [
            'ok' => false,
            'latency_ms' => $latencyMs,
            'detail' => Str::limit("Failed {$targetHost}:{$port}{$codeSuffix}: {$cleanErr}", 200),
        ];
    }

    /**
     * Determine whether an exception message reflects a network/firewall blocked outbound SMTP port.
     */
    protected function isConnectionBlockedMessage(string $message): bool
    {
        $lower = strtolower($message);

        return str_contains($lower, 'could not be established')
            || str_contains($lower, 'timed out')
            || str_contains($lower, '10060')
            || str_contains($lower, '10051')
            || str_contains($lower, 'connection refused')
            || str_contains($lower, 'network is unreachable')
            || str_contains($lower, 'no route to host');
    }

    /**
     * Produce sanitized, actionable SMTP diagnostics without ever exposing credentials or framework internals.
     *
     * @return array{message: string, gmail_app_password_hint: bool, smtp_port_blocked: bool, transport_not_configured: bool}
     */
    public function diagnoseSmtpException(\Throwable $e): array
    {
        $raw = trim($e->getMessage());

        $host = trim((string) config('mail.mailers.smtp.host', 'smtp.gmail.com'));
        $port = (int) config('mail.mailers.smtp.port', 465);
        $username = trim((string) config('mail.mailers.smtp.username', ''));
        $password = (string) config('mail.mailers.smtp.password', '');

        if ($password !== '') {
            $raw = str_replace($password, '[REDACTED]', $raw);
        }

        // Strip internal framework/runtime function names from user-facing messages
        $raw = preg_replace('/\bstream_socket_client\(\):\s*/i', '', $raw) ?? $raw;
        $raw = preg_replace('/\bSymfony\\\\Component\\\\Mailer\\\\[^:\s]+:?\s*/i', '', $raw) ?? $raw;
        $raw = trim($raw);

        $lower = strtolower($raw);
        $isAuthFailure = str_contains($lower, '535')
            || str_contains($lower, '534-5.7.9')
            || str_contains($lower, 'username and password not accepted')
            || str_contains($lower, 'application-specific password')
            || str_contains($lower, 'badcredentials')
            || str_contains($lower, 'authentication failed')
            || str_contains($lower, 'failed to authenticate');

        $isGmail = str_contains(strtolower($host), 'gmail')
            || str_contains(strtolower($username), '@gmail.com');

        if ($isAuthFailure && $isGmail) {
            $friendly = 'SMTP authentication failed (Gmail 535 / Application-specific password required). '
                . 'Google requires a 16-character Gmail App Password configured in the server mail settings under Google Account → Security → 2-Step Verification → App Passwords. '
                . 'Details: ' . Str::limit($raw, 280);

            return [
                'message' => $friendly,
                'gmail_app_password_hint' => true,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        if ($isAuthFailure) {
            return [
                'message' => 'SMTP authentication failed. Please verify the configured server mail username and password. Details: ' . Str::limit($raw, 300),
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        if ($this->isConnectionBlockedMessage($raw)) {
            return [
                'message' => "Unable to connect to SMTP server {$host}:{$port} — outbound TCP traffic to SMTP ports 465/587 is blocked upstream by your router, corporate firewall, or ISP (DNS resolves, HTTPS port 443 works, but SMTP ports 465/587 time out). "
                    . 'Details: ' . Str::limit($raw, 260),
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => true,
                'transport_not_configured' => false,
            ];
        }

        $isNotConfigured = str_contains($lower, 'disabled by administrator')
            || $host === ''
            || $port <= 0
            || trim((string) config('mail.from.address', '')) === '';

        if ($isNotConfigured) {
            return [
                'message' => $raw !== '' ? Str::limit($raw, 400) : 'Outgoing mail server configuration is incomplete.',
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => true,
            ];
        }

        return [
            'message' => $raw !== '' ? Str::limit($raw, 400) : 'Unexpected SMTP transport error while sending email.',
            'gmail_app_password_hint' => false,
            'smtp_port_blocked' => false,
            'transport_not_configured' => false,
        ];
    }
}
