<?php

namespace App\Services;

use App\Mail\PasswordResetMail;
use App\Mail\TestSmtpMail;
use App\Models\CompanySetting;
use App\Models\MailSetting;
use App\Models\PasswordResetLog;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\MailFake;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

class DynamicMailService
{
    public const DEFAULT_SUPPORT_CONTACT_NAME = 'ELBACHIR NOUBAA';
    public const DEFAULT_SUPPORT_PHONE = '+212 616-550828';
    public const DEFAULT_SUPPORT_WHATSAPP = '+212 616-550828';
    public const DEFAULT_SUPPORT_EMAIL = 'bachirvillamar@gmail.com';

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
     * Locate a valid local CA certificate bundle (e.g., Windows XAMPP curl-ca-bundle.crt) for strict TLS verification.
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
     * Resolve a domain name to its IPv4 address first so Windows PHP does not stall on unreachable IPv6 [10051].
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
     * (1) MailSetting.app_base_url if non-empty
     * (2) config('app.url') if non-empty AND not localhost/127.0.0.1
     * (3) Live HTTP request()->getSchemeAndHttpHost() when host is non-empty and not localhost
     * (4) Fallback to config('app.url') or url('/')
     */
    public function resolvePublicBaseUrl(?MailSetting $setting = null): string
    {
        $effectiveSetting = $setting;
        if ($effectiveSetting === null) {
            try {
                $effectiveSetting = MailSetting::current();
            } catch (\Throwable) {
                $effectiveSetting = null;
            }
        }

        $override = rtrim(trim((string) ($effectiveSetting?->app_base_url ?? '')), '/');
        if ($override !== '') {
            return $override;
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
     * Configure the runtime 'dynamic_smtp' mailer directly from the DB MailSetting row.
     *
     * @param array{host?: string, port?: int, encryption?: ?string, timeout?: int}|null $smtpOverrides
     */
    public function configureDynamicMailer(MailSetting $setting, ?array $smtpOverrides = null): string
    {
        $mailer = strtolower(trim((string) ($setting->mailer ?: 'smtp')));
        $sslOptions = null;

        if ($mailer === 'smtp') {
            $originalHost = trim((string) ($smtpOverrides['host'] ?? ($setting->host ?: 'smtp.gmail.com')));
            $port = (int) ($smtpOverrides['port'] ?? ($setting->port ?: 587));
            $encryption = strtolower(trim((string) ($smtpOverrides['encryption'] ?? ($setting->encryption ?? ''))));
            $timeout = (int) ($smtpOverrides['timeout'] ?? 8);

            if (in_array($encryption, ['ssl', 'smtps'], true)) {
                $scheme = 'smtps';
                $autoTls = true;
            } elseif (in_array($encryption, ['tls', 'starttls'], true)) {
                $scheme = 'smtp';
                $autoTls = true;
            } elseif ($encryption === '' || $encryption === 'none') {
                $scheme = 'smtp';
                $autoTls = false;
            } else {
                $scheme = $port === 465 ? 'smtps' : 'smtp';
                $autoTls = true;
            }

            $connectHost = $this->resolveIpv4Host($originalHost);
            $sslOptions = [
                'peer_name' => $originalHost,
                'verify_peer' => true,
                'verify_peer_name' => true,
            ];
            $caFile = $this->resolveCaBundlePath();
            if ($caFile !== null) {
                $sslOptions['cafile'] = $caFile;
            }

            $localDomain = parse_url($this->resolvePublicBaseUrl($setting), PHP_URL_HOST) ?: 'localhost';

            config([
                'mail.mailers.dynamic_smtp' => [
                    'transport' => 'smtp',
                    'scheme' => $scheme,
                    'host' => $connectHost,
                    'port' => $port,
                    'encryption' => $encryption !== '' && $encryption !== 'none' ? $encryption : null,
                    'auto_tls' => $autoTls,
                    'username' => $setting->username,
                    'password' => $setting->decryptedPassword(),
                    'timeout' => $timeout,
                    'local_domain' => $localDomain,
                    'stream' => [
                        'ssl' => $sslOptions,
                    ],
                ],
            ]);
        } else {
            config([
                'mail.mailers.dynamic_smtp' => [
                    'transport' => in_array($mailer, ['log', 'array', 'sendmail'], true) ? $mailer : 'log',
                ],
            ]);
        }

        if (!empty($setting->from_address)) {
            config([
                'mail.from.address' => $setting->from_address,
                'mail.from.name' => $setting->from_name ?: config('app.name', 'Jupiter ERP — Villamar'),
            ]);
        }

        if (!(Mail::getFacadeRoot() instanceof MailFake)) {
            Mail::purge('dynamic_smtp');

            if ($mailer === 'smtp' && $sslOptions !== null) {
                $resolvedMailer = Mail::mailer('dynamic_smtp');
                $symfonyTransport = $resolvedMailer->getSymfonyTransport();
                if ($symfonyTransport instanceof EsmtpTransport) {
                    $stream = $symfonyTransport->getStream();
                    if ($stream instanceof SocketStream) {
                        $existing = $stream->getStreamOptions();
                        $existing['ssl'] = array_merge($existing['ssl'] ?? [], $sslOptions);
                        $stream->setStreamOptions($existing);
                    }
                }
            }
        }

        return 'dynamic_smtp';
    }

    /**
     * Dispatch a Mailable through the configured transport (SMTP or HTTPS Port 443 APIs)
     * while remaining fully compatible with Mail::fake() and Http::fake().
     */
    public function sendMailable(string $recipientEmail, Mailable $mailable, MailSetting $setting): void
    {
        if (Mail::getFacadeRoot() instanceof MailFake) {
            Mail::to($recipientEmail)->send($mailable);
            return;
        }

        $mailer = strtolower(trim((string) ($setting->mailer ?: 'smtp')));

        if ($mailer === 'google_script') {
            $this->sendViaGoogleScript($recipientEmail, $mailable, $setting);
            return;
        }

        if ($mailer === 'brevo') {
            $this->sendViaBrevo($recipientEmail, $mailable, $setting);
            return;
        }

        if ($mailer === 'resend') {
            $this->sendViaResend($recipientEmail, $mailable, $setting);
            return;
        }

        $mailerName = $this->configureDynamicMailer($setting);

        if ($mailer !== 'smtp') {
            Mail::mailer($mailerName)->to($recipientEmail)->send($mailable);
            return;
        }

        try {
            Mail::mailer($mailerName)->to($recipientEmail)->send($mailable);
        } catch (\Throwable $e) {
            $hostLower = strtolower(trim((string) ($setting->host ?: 'smtp.gmail.com')));
            $port = (int) ($setting->port ?: 587);

            if ($hostLower === 'smtp.gmail.com' && $port === 587 && $this->isConnectionBlockedMessage($e->getMessage())) {
                Log::info('[DynamicMailService] smtp.gmail.com:587 connection timed out; attempting fast fallback to smtp.gmail.com:465 (smtps).');
                $fallbackMailer = $this->configureDynamicMailer($setting, [
                    'host' => 'smtp.gmail.com',
                    'port' => 465,
                    'encryption' => 'ssl',
                    'timeout' => 5,
                ]);
                Mail::mailer($fallbackMailer)->to($recipientEmail)->send($mailable);
                return;
            }

            throw $e;
        }
    }

    /**
     * Extract subject, HTML body, plain-text body, and sender metadata from a Mailable.
     *
     * @return array{subject: string, html: string, text: string, from_email: string, from_name: string, reply_to: string}
     */
    protected function extractMailablePayload(Mailable $mailable, MailSetting $setting): array
    {
        $subject = method_exists($mailable, 'resolvedSubject')
            ? (string) $mailable->resolvedSubject()
            : (string) ($mailable->envelope()->subject ?? 'Notification');

        $html = $mailable->render();

        if (method_exists($mailable, 'renderText')) {
            $text = (string) $mailable->renderText();
        } else {
            $content = method_exists($mailable, 'content') ? $mailable->content() : null;
            if ($content !== null && !empty($content->text)) {
                $text = trim(view($content->text, $content->with)->render());
            } else {
                $text = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
            }
        }

        $fromEmail = trim((string) ($setting->from_address ?: $setting->username ?: config('mail.from.address', self::DEFAULT_SUPPORT_EMAIL)));
        $fromName = trim((string) ($setting->from_name ?: config('app.name', 'Jupiter ERP — Villamar')));

        return [
            'subject' => $subject,
            'html' => $html,
            'text' => $text,
            'from_email' => $fromEmail,
            'from_name' => $fromName,
            'reply_to' => $fromEmail,
        ];
    }

    /**
     * Strip <script>, <style>, and <noscript> blocks plus HTML tags to extract readable visible text.
     */
    protected function extractVisibleHtmlText(string $html): string
    {
        $withoutBlocks = (string) preg_replace(
            '#<(script|style|noscript)\b[^>]*>.*?</\1>#is',
            ' ',
            $html
        );
        $withoutBlocks = (string) preg_replace(
            '#<(script|style|noscript)\b[^>]*>.*$#is',
            ' ',
            $withoutBlocks
        );
        $decoded = html_entity_decode(strip_tags($withoutBlocks), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $decoded));
    }

    /**
     * Dispatch email over HTTPS Port 443 via Google Apps Script Gmail Bridge.
     */
    protected function sendViaGoogleScript(string $recipientEmail, Mailable $mailable, MailSetting $setting): void
    {
        $recipientEmail = trim($recipientEmail);
        if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new \RuntimeException('Recipient email address is missing or invalid.');
        }

        $url = trim((string) ($setting->webhook_url ?? ''));
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false || !str_starts_with(strtolower($url), 'https://')) {
            throw new \RuntimeException(
                'Gmail HTTPS Bridge webhook URL is missing or invalid. Please paste your deployed Google Apps Script https://script.google.com/macros/s/.../exec URL.'
            );
        }

        if ($urlIssue = MailSetting::appsScriptUrlIssue($url)) {
            throw new \RuntimeException($urlIssue);
        }

        $secret = trim((string) ($setting->decryptedApiKey() ?? ''));
        $payload = $this->extractMailablePayload($mailable, $setting);

        $response = Http::timeout(15)
            ->acceptJson()
            ->withOptions([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => false,
                ],
            ])
            ->post($url, [
                'secret' => $secret,
                'to' => $recipientEmail,
                'subject' => $payload['subject'],
                'html' => $payload['html'],
                'text' => $payload['text'],
                'from_name' => $payload['from_name'],
                'reply_to' => $payload['reply_to'],
            ]);

        $status = $response->status();
        $body = (string) $response->body();
        $lowerBody = strtolower($body);
        $contentType = strtolower((string) $response->header('Content-Type'));
        $json = $response->json();

        $isHtmlResponse = str_contains($contentType, 'text/html')
            || str_contains($lowerBody, '<html')
            || str_contains($lowerBody, '<!doctype html');

        $isGoogleSignIn = str_contains($lowerBody, "window['ppconfig']")
            || str_contains($lowerBody, 'window["ppconfig"]')
            || str_contains($lowerBody, 'accounts.google.com')
            || str_contains($lowerBody, 'servicelogin');

        $visibleHtmlText = ($json === null && ($isHtmlResponse || $isGoogleSignIn))
            ? $this->extractVisibleHtmlText($body)
            : '';

        if ($response->successful() && $json === null && $isHtmlResponse && str_contains(strtolower($visibleHtmlText), 'dopost')) {
            throw new \RuntimeException(
                'Gmail HTTPS Bridge error: Google Apps Script reported missing function doPost(e). In script.google.com, paste the full Code.gs (containing function doPost(e)), save (Ctrl+S), then click Deploy -> Manage deployments -> Edit -> Version: New version -> Deploy.'
            );
        }

        if (
            in_array($status, [401, 403], true)
            || ($json === null && $isGoogleSignIn)
            || (!$response->successful() && $json === null && $isHtmlResponse && $visibleHtmlText === '')
        ) {
            throw new \RuntimeException(
                "Gmail HTTPS Bridge returned HTTP {$status} (Google Sign-In required). In script.google.com, click Deploy -> Manage deployments -> Edit (pencil icon), set \"Who has access\" from \"Only myself\" to \"Anyone\", and click Deploy."
            );
        }

        if (!$response->successful()) {
            $detail = $visibleHtmlText !== ''
                ? Str::limit($visibleHtmlText, 240)
                : (string) ($response->json('error') ?? $response->json('message') ?? Str::limit(trim(strip_tags($body)), 240));
            throw new \RuntimeException("Gmail HTTPS Bridge (Google Apps Script) returned HTTP {$status}: {$detail}");
        }

        if ($json === null && $isHtmlResponse) {
            $anyoneHint = 'Ensure your Google Apps Script Web App is deployed with "Execute as: Me" and "Who has access: Anyone".';
            $message = $visibleHtmlText !== ''
                ? 'Gmail HTTPS Bridge returned an HTML page instead of JSON: ' . Str::limit($visibleHtmlText, 220) . " — {$anyoneHint}"
                : "Gmail HTTPS Bridge returned an HTML page instead of JSON. {$anyoneHint}";

            throw new \RuntimeException($message);
        }

        if (is_array($json)) {
            $explicitFailure = ($json['success'] ?? null) === false
                || ($json['ok'] ?? null) === false
                || ($json['sent'] ?? null) === false
                || strtolower((string) ($json['status'] ?? '')) === 'error';

            if ($explicitFailure) {
                $err = (string) ($json['error'] ?? $json['message'] ?? 'Google Apps Script reported delivery failure.');
                throw new \RuntimeException("Gmail HTTPS Bridge rejected delivery: {$err}");
            }
        }
    }

    /**
     * Dispatch email over HTTPS Port 443 via Brevo Transactional Email API.
     */
    protected function sendViaBrevo(string $recipientEmail, Mailable $mailable, MailSetting $setting): void
    {
        $apiKey = trim((string) ($setting->decryptedApiKey() ?? ''));
        if ($apiKey === '') {
            throw new \RuntimeException('Brevo API key is missing. Please configure and save your Brevo API key.');
        }

        $payload = $this->extractMailablePayload($mailable, $setting);

        $response = Http::timeout(15)
            ->acceptJson()
            ->withHeaders([
                'api-key' => $apiKey,
            ])
            ->post('https://api.brevo.com/v3/smtp/email', [
                'sender' => [
                    'name' => $payload['from_name'],
                    'email' => $payload['from_email'],
                ],
                'to' => [
                    ['email' => $recipientEmail],
                ],
                'subject' => $payload['subject'],
                'htmlContent' => $payload['html'],
                'textContent' => $payload['text'],
            ]);

        if (!$response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('code') ?? Str::limit(trim(strip_tags($response->body())), 240));
            throw new \RuntimeException("Brevo API delivery failed (HTTP {$response->status()}): {$detail}");
        }
    }

    /**
     * Dispatch email over HTTPS Port 443 via Resend Email API.
     */
    protected function sendViaResend(string $recipientEmail, Mailable $mailable, MailSetting $setting): void
    {
        $apiKey = trim((string) ($setting->decryptedApiKey() ?? ''));
        if ($apiKey === '') {
            throw new \RuntimeException('Resend API key is missing. Please configure and save your Resend API key.');
        }

        $payload = $this->extractMailablePayload($mailable, $setting);
        $fromHeader = $payload['from_name'] !== ''
            ? sprintf('%s <%s>', $payload['from_name'], $payload['from_email'])
            : $payload['from_email'];

        $response = Http::timeout(15)
            ->acceptJson()
            ->withToken($apiKey)
            ->post('https://api.resend.com/emails', [
                'from' => $fromHeader,
                'to' => [$recipientEmail],
                'subject' => $payload['subject'],
                'html' => $payload['html'],
                'text' => $payload['text'],
            ]);

        if (!$response->successful()) {
            $detail = (string) ($response->json('message') ?? $response->json('name') ?? Str::limit(trim(strip_tags($response->body())), 240));
            throw new \RuntimeException("Resend API delivery failed (HTTP {$response->status()}): {$detail}");
        }
    }

    /**
     * Build the frontend password reset URL using app_base_url, non-localhost APP_URL, or live HTTP host.
     */
    public function buildResetUrl(string $plainToken, string $email, ?MailSetting $setting = null): string
    {
        $baseUrl = $this->resolvePublicBaseUrl($setting);

        return $baseUrl
            . '/auth/reset-password?token=' . urlencode($plainToken)
            . '&email=' . urlencode($email);
    }

    /**
     * Generate a cryptographically secure hashed reset token, dispatch branded email,
     * and persist an auditable PasswordResetLog entry.
     *
     * @return array{sent: bool, log: PasswordResetLog, error: ?string, gmail_app_password_hint: bool, smtp_port_blocked: bool, transport_not_configured: bool}
     */
    public function issueAndSendPasswordReset(
        User $user,
        string $channel = 'self_request',
        ?User $initiator = null,
        ?string $locale = 'en',
        ?string $ipAddress = null
    ): array {
        $normalizedLocale = $this->normalizeLocale($locale);
        $setting = MailSetting::current();
        $expireMinutes = max(5, min(1440, (int) ($setting->reset_expire_minutes ?: 60)));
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

        $resetUrl = $this->buildResetUrl($plainToken, $user->email, $setting);
        $support = $this->getSupportContact();

        $mailable = new PasswordResetMail(
            userName: $user->name,
            userEmail: $user->email,
            resetUrl: $resetUrl,
            expireMinutes: $expireMinutes,
            locale: $normalizedLocale,
            isAdminInitiated: $channel === 'admin_resend',
            initiatorName: $initiator?->name,
            support: $support,
            fromAddress: $setting->from_address ?: $setting->username,
            fromName: $setting->from_name ?: 'Jupiter ERP — Villamar',
        );

        if (!$setting->is_active) {
            $errorMsg = 'Outgoing mail delivery is currently disabled by administrator.';
            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => 'failed',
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
            ];
        }

        try {
            $this->sendMailable($user->email, $mailable, $setting);

            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => 'sent',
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
            $diagnostic = $this->diagnoseSmtpException($e, $setting);
            Log::warning('[DynamicMailService] Password reset dispatch failed for ' . $user->email . ': ' . $diagnostic['message']);

            $log = PasswordResetLog::create([
                'user_id' => $user->id,
                'email' => $user->email,
                'initiated_by' => $initiator?->id,
                'channel' => $channel,
                'status' => 'failed',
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
     * Generate a single-use manual password recovery link for Super Admin copy / WhatsApp handoff
     * without requiring outbound email delivery.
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
        $setting = MailSetting::current();
        $expireMinutes = max(5, min(1440, (int) ($setting->reset_expire_minutes ?: 60)));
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

        $resetUrl = $this->buildResetUrl($plainToken, $user->email, $setting);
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
            'status' => 'sent',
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
     * Send a diagnostic test email through the active transport and persist telemetry on MailSetting.
     *
     * @return array{sent: bool, mail_setting: MailSetting, error: ?string, gmail_app_password_hint: bool, smtp_port_blocked: bool, transport_not_configured: bool}
     */
    public function sendTestEmail(string $recipientEmail, ?User $actor = null, ?string $locale = 'en'): array
    {
        $normalizedLocale = $this->normalizeLocale($locale);
        $setting = MailSetting::current();
        $support = $this->getSupportContact();
        $mailer = strtolower(trim((string) ($setting->mailer ?: 'smtp')));

        [$displayHost, $displayPort, $displayEncryption] = match ($mailer) {
            'google_script' => ['script.google.com (Gmail HTTPS Bridge)', 443, 'https'],
            'brevo' => ['api.brevo.com (Brevo HTTPS API)', 443, 'https'],
            'resend' => ['api.resend.com (Resend HTTPS API)', 443, 'https'],
            default => [$setting->host ?: 'smtp.gmail.com', (int) ($setting->port ?: 587), $setting->encryption],
        };

        $mailable = new TestSmtpMail(
            smtpHost: $displayHost,
            smtpPort: $displayPort,
            smtpEncryption: $displayEncryption,
            fromAddress: $setting->from_address ?: $setting->username,
            fromName: $setting->from_name ?: 'Jupiter ERP — Villamar',
            actorName: $actor?->name,
            support: $support,
            locale: $normalizedLocale,
        );

        try {
            $this->sendMailable($recipientEmail, $mailable, $setting);

            $setting->update([
                'last_tested_at' => now(),
                'last_test_status' => 'success',
                'last_test_error' => null,
            ]);

            return [
                'sent' => true,
                'mail_setting' => $setting->fresh(),
                'error' => null,
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        } catch (\Throwable $e) {
            $diagnostic = $this->diagnoseSmtpException($e, $setting);
            Log::warning('[DynamicMailService] Mail test failed: ' . $diagnostic['message']);

            $setting->update([
                'last_tested_at' => now(),
                'last_test_status' => 'failed',
                'last_test_error' => $diagnostic['message'],
            ]);

            return [
                'sent' => false,
                'mail_setting' => $setting->fresh(),
                'error' => $diagnostic['message'],
                'gmail_app_password_hint' => $diagnostic['gmail_app_password_hint'],
                'smtp_port_blocked' => $diagnostic['smtp_port_blocked'],
                'transport_not_configured' => $diagnostic['transport_not_configured'],
            ];
        }
    }

    /**
     * Render a live HTML preview of the branded PasswordResetMail for the admin preview modal.
     *
     * @return array{html: string, subject: string, locale: string}
     */
    public function renderPreviewResetEmail(?string $locale = 'en'): array
    {
        $normalizedLocale = $this->normalizeLocale($locale);
        $setting = MailSetting::current();
        $support = $this->getSupportContact();
        $expireMinutes = max(5, min(1440, (int) ($setting->reset_expire_minutes ?: 60)));

        $sampleUrl = $this->buildResetUrl('sample-secure-preview-token-64chars', 'operator@villamar.ma', $setting);

        $mailable = new PasswordResetMail(
            userName: 'Ahmed Benali',
            userEmail: 'operator@villamar.ma',
            resetUrl: $sampleUrl,
            expireMinutes: $expireMinutes,
            locale: $normalizedLocale,
            isAdminInitiated: true,
            initiatorName: $support['support_contact_name'],
            support: $support,
            fromAddress: $setting->from_address ?: $setting->username,
            fromName: $setting->from_name ?: 'Jupiter ERP — Villamar',
        );

        return [
            'html' => $mailable->render(),
            'subject' => $mailable->resolvedSubject(),
            'locale' => $normalizedLocale,
        ];
    }

    /**
     * Run fast 2.5s network/port probes for DNS, outbound SMTP (configured, 587, 465),
     * and HTTPS 443 mail endpoints (Google Apps Script, Brevo, Resend).
     *
     * @return array{
     *     checks: array<int, array{key: string, label: string, ok: bool, latency_ms: int, detail: string}>,
     *     smtp_reachable: bool,
     *     https_reachable: bool,
     *     recommended_mailer: 'smtp'|'google_script',
     *     summary: string
     * }
     */
    public function diagnoseNetworkConnectivity(MailSetting $setting): array
    {
        $checks = [];

        // 1. DNS resolution for smtp.gmail.com (IPv4 & IPv6)
        $checks[] = $this->probeDnsGmail();

        // 2. Configured SMTP host:port
        $cfgHost = trim((string) ($setting->host ?: 'smtp.gmail.com'));
        $cfgPort = (int) ($setting->port ?: 587);
        $cfgEnc = strtolower(trim((string) ($setting->encryption ?? '')));
        $cfgUseSsl = in_array($cfgEnc, ['ssl', 'smtps'], true) || $cfgPort === 465;

        $configuredProbe = $this->probeSocket($cfgHost, $cfgPort, $cfgUseSsl, 2.5);
        $checks[] = [
            'key' => 'smtp_configured',
            'label' => "Configured SMTP ({$cfgHost}:{$cfgPort})",
            'ok' => $configuredProbe['ok'],
            'latency_ms' => $configuredProbe['latency_ms'],
            'detail' => $configuredProbe['detail'],
        ];

        // 3. smtp.gmail.com:587 (IPv4 TCP) — reuse if identical to configured SMTP
        if (strtolower($cfgHost) === 'smtp.gmail.com' && $cfgPort === 587 && !$cfgUseSsl) {
            $gmail587 = $configuredProbe;
        } else {
            $gmail587 = $this->probeSocket('smtp.gmail.com', 587, false, 2.5);
        }
        $checks[] = [
            'key' => 'smtp_gmail_587',
            'label' => 'SMTP 587 (smtp.gmail.com)',
            'ok' => $gmail587['ok'],
            'latency_ms' => $gmail587['latency_ms'],
            'detail' => $gmail587['detail'],
        ];

        // 4. smtp.gmail.com:465 (IPv4 SSL) — reuse if identical to configured SMTP
        if (strtolower($cfgHost) === 'smtp.gmail.com' && $cfgPort === 465 && $cfgUseSsl) {
            $gmail465 = $configuredProbe;
        } else {
            $gmail465 = $this->probeSocket('smtp.gmail.com', 465, true, 2.5);
        }
        $checks[] = [
            'key' => 'smtp_gmail_465',
            'label' => 'SMTP 465 SSL (smtp.gmail.com)',
            'ok' => $gmail465['ok'],
            'latency_ms' => $gmail465['latency_ms'],
            'detail' => $gmail465['detail'],
        ];

        // 5. HTTPS 443 — Google Apps Script Gmail Bridge
        $httpsGoogleScript = $this->probeSocket('script.google.com', 443, true, 2.5);
        $checks[] = [
            'key' => 'https_google_script',
            'label' => 'HTTPS 443 (Google Script)',
            'ok' => $httpsGoogleScript['ok'],
            'latency_ms' => $httpsGoogleScript['latency_ms'],
            'detail' => $httpsGoogleScript['detail'],
        ];

        // 6. HTTPS 443 — Brevo API
        $httpsBrevo = $this->probeSocket('api.brevo.com', 443, true, 2.5);
        $checks[] = [
            'key' => 'https_brevo',
            'label' => 'HTTPS 443 (Brevo)',
            'ok' => $httpsBrevo['ok'],
            'latency_ms' => $httpsBrevo['latency_ms'],
            'detail' => $httpsBrevo['detail'],
        ];

        // 7. HTTPS 443 — Resend API
        $httpsResend = $this->probeSocket('api.resend.com', 443, true, 2.5);
        $checks[] = [
            'key' => 'https_resend',
            'label' => 'HTTPS 443 (Resend)',
            'ok' => $httpsResend['ok'],
            'latency_ms' => $httpsResend['latency_ms'],
            'detail' => $httpsResend['detail'],
        ];

        $smtpReachable = $configuredProbe['ok'] || $gmail587['ok'] || $gmail465['ok'];
        $httpsReachable = $httpsGoogleScript['ok'] || $httpsBrevo['ok'] || $httpsResend['ok'];
        $recommendedMailer = $smtpReachable ? 'smtp' : 'google_script';

        if ($smtpReachable) {
            $summary = 'Outbound SMTP ports are reachable. Standard SMTP delivery is available on this network.';
        } elseif ($httpsReachable) {
            $summary = 'Outbound SMTP ports (587/465) are blocked by your network firewall or ISP, while HTTPS port 443 is open. Recommended: switch to Gmail HTTPS Bridge (Google Apps Script), Brevo API, or Resend API.';
        } else {
            $summary = 'Neither outbound SMTP (587/465) nor HTTPS (443) mail endpoints could be reached from this server. Verify internet connectivity or use Generate Manual Recovery Link.';
        }

        return [
            'checks' => $checks,
            'smtp_reachable' => $smtpReachable,
            'https_reachable' => $httpsReachable,
            'recommended_mailer' => $recommendedMailer,
            'summary' => $summary,
        ];
    }

    /**
     * Probe DNS A / AAAA records for smtp.gmail.com.
     *
     * @return array{key: string, label: string, ok: bool, latency_ms: int, detail: string}
     */
    protected function probeDnsGmail(): array
    {
        $start = microtime(true);
        $records = @dns_get_record('smtp.gmail.com', DNS_A | DNS_AAAA);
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
            $fallbackIp = $this->resolveIpv4Host('smtp.gmail.com');
            if ($fallbackIp !== 'smtp.gmail.com') {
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
            'key' => 'dns_gmail',
            'label' => 'DNS (smtp.gmail.com)',
            'ok' => $ok,
            'latency_ms' => $latencyMs,
            'detail' => $ok ? implode(' | ', $parts) : 'DNS lookup failed for smtp.gmail.com.',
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
     * Determine whether an exception message reflects a network/firewall blocked outbound port.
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
     * Produce sanitized, actionable mail transport diagnostics without ever exposing credentials.
     *
     * @return array{message: string, gmail_app_password_hint: bool, smtp_port_blocked: bool, transport_not_configured: bool}
     */
    public function diagnoseSmtpException(\Throwable $e, MailSetting $setting): array
    {
        $raw = trim($e->getMessage());

        // Redact any accidental credential substring (SMTP password or API key) before returning or persisting
        foreach ([$setting->decryptedPassword(), $setting->decryptedApiKey()] as $secret) {
            if ($secret !== null && $secret !== '') {
                $raw = str_replace($secret, '[REDACTED]', $raw);
            }
        }

        $mailer = strtolower(trim((string) ($setting->mailer ?: 'smtp')));
        $lower = strtolower($raw);
        $isAuthFailure = str_contains($lower, '535')
            || str_contains($lower, '534-5.7.9')
            || str_contains($lower, 'username and password not accepted')
            || str_contains($lower, 'application-specific password')
            || str_contains($lower, 'badcredentials')
            || str_contains($lower, 'authentication failed')
            || str_contains($lower, 'failed to authenticate');

        $isGmail = str_contains(strtolower((string) $setting->host), 'gmail')
            || str_contains(strtolower((string) $setting->username), '@gmail.com');

        $gmailHint = $mailer === 'smtp' && $isAuthFailure && $isGmail;

        if ($gmailHint) {
            $friendly = 'SMTP authentication failed (Gmail 535 / Application-specific password required). '
                . 'Google requires a 16-character Gmail App Password generated under Google Account → Security → 2-Step Verification → App Passwords instead of your regular Gmail password. '
                . 'Details: ' . Str::limit($raw, 280);

            return [
                'message' => $friendly,
                'gmail_app_password_hint' => true,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        if ($mailer === 'smtp' && $isAuthFailure) {
            return [
                'message' => 'SMTP authentication failed. Please verify the SMTP username and password. Details: ' . Str::limit($raw, 300),
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
            ];
        }

        $isPortBlocked = $mailer === 'smtp' && $this->isConnectionBlockedMessage($raw);
        if ($isPortBlocked) {
            return [
                'message' => "Unable to connect to SMTP server {$setting->host}:{$setting->port} — outbound SMTP ports 587/465 appear blocked by your network firewall or ISP. "
                    . 'Switch to Gmail HTTPS Bridge (Port 443) or Brevo/Resend HTTPS API (Port 443), or use Generate Manual Recovery Link for immediate user recovery. '
                    . 'Details: ' . Str::limit($raw, 260),
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => true,
                'transport_not_configured' => false,
            ];
        }

        $isTransportNotConfigured = str_contains($lower, 'webhook url is missing')
            || str_contains($lower, 'api key is missing')
            || str_contains($lower, 'shared secret is missing')
            || str_contains($lower, 'disabled by administrator')
            || str_contains($lower, 'editor url detected')
            || str_contains($lower, 'macros/echo url detected')
            || preg_match('#/dev(?=$|[\s/?.,:;!)])#', $lower) === 1;

        if ($isTransportNotConfigured) {
            return [
                'message' => Str::limit($raw, 400),
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => true,
            ];
        }

        return [
            'message' => $raw !== '' ? Str::limit($raw, 400) : 'Unexpected mail transport error while sending email.',
            'gmail_app_password_hint' => false,
            'smtp_port_blocked' => false,
            'transport_not_configured' => false,
        ];
    }
}
