<?php

namespace App\Http\Controllers;

use App\Models\MailSetting;
use App\Models\PasswordResetLog;
use App\Models\User;
use App\Services\DynamicMailService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MailRecoveryController extends Controller
{
    use BroadcastsModelChanges;

    public function __construct(
        private ?DynamicMailService $mailService = null
    ) {
        $this->mailService ??= app(DynamicMailService::class);
    }

    /**
     * Strict Super Admin guard: only roles with is_super_admin === true are permitted.
     * Even users with 'users.manage' permission cannot access SMTP secrets or recovery dispatch.
     */
    private function ensureStrictSuperAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (!$user || $user->role?->is_super_admin !== true) {
            return response()->json([
                'message' => 'Forbidden. Strict Super Administrator privileges are required.',
            ], 403);
        }

        return null;
    }

    /**
     * GET /api/admin/mail-settings
     * Return safe SMTP configuration (never the password), recent recovery logs, per-user summary, and support contact.
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $setting = MailSetting::current();

        $logs = PasswordResetLog::with(['user:id,name,email', 'initiator:id,name,email'])
            ->latest('id')
            ->limit(50)
            ->get();

        // Build per-user recovery summary across all logs with user_id
        $allUserLogs = PasswordResetLog::with(['initiator:id,name,email'])
            ->whereNotNull('user_id')
            ->orderByDesc('id')
            ->get();

        $summary = [];
        foreach ($allUserLogs as $log) {
            $uid = (int) $log->user_id;
            if (!isset($summary[$uid])) {
                $effectiveStatus = $log->used_at ? 'used' : $log->status;
                $summary[$uid] = [
                    'user_id' => $uid,
                    'total_count' => 0,
                    'sent_count' => 0,
                    'failed_count' => 0,
                    'last_log_id' => $log->id,
                    'status' => $effectiveStatus,
                    'last_status' => $effectiveStatus,
                    'raw_status' => $log->status,
                    'last_channel' => $log->channel,
                    'last_locale' => $log->locale ?: 'en',
                    'last_sent_at' => $log->created_at?->toIso8601String(),
                    'last_used_at' => $log->used_at?->toIso8601String(),
                    'last_expires_at' => $log->expires_at?->toIso8601String(),
                    'last_error' => $log->error_message,
                    'initiated_by_name' => $log->initiator?->name,
                ];
            }

            $summary[$uid]['total_count']++;
            if ($log->status === 'sent') {
                $summary[$uid]['sent_count']++;
            } elseif ($log->status === 'failed') {
                $summary[$uid]['failed_count']++;
            }
        }

        return response()->json([
            'mail_setting' => $setting->toSafeArray(),
            'logs' => $logs->map(fn (PasswordResetLog $log) => $log->toBroadcastArray())->values(),
            'user_recovery_summary' => empty($summary) ? (object) [] : $summary,
            'support' => $this->mailService->getSupportContact(),
        ], 200);
    }

    /**
     * PUT /api/admin/mail-settings
     * Validate and persist mail transport settings; preserves stored encrypted secrets when blank/omitted.
     */
    public function update(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $setting = MailSetting::current();
        $oldSafe = $setting->toSafeArray();

        $effectiveMailer = strtolower(trim((string) $request->input('mailer', $setting->mailer ?: 'smtp')));
        $isSmtp = $effectiveMailer === 'smtp';

        $data = $request->validate([
            'mailer' => 'sometimes|string|in:smtp,google_script,brevo,resend,log',
            'host' => ($isSmtp ? 'required' : 'nullable') . '|string|max:255',
            'port' => ($isSmtp ? 'required' : 'nullable') . '|integer|min:1|max:65535',
            'encryption' => 'nullable|string|in:tls,ssl,starttls,smtps,none,',
            'username' => 'nullable|string|max:255',
            'password' => 'nullable|string|max:500',
            'webhook_url' => 'nullable|url|max:1000',
            'api_key' => 'nullable|string|max:500',
            'app_base_url' => 'nullable|url|max:255',
            'from_address' => 'required|email|max:255',
            'from_name' => 'nullable|string|max:255',
            'reset_expire_minutes' => 'required|integer|min:5|max:1440',
            'is_active' => 'sometimes|boolean',
        ]);

        $submittedWebhookUrl = trim((string) ($data['webhook_url'] ?? ''));
        if ($effectiveMailer === 'google_script' && $submittedWebhookUrl !== '') {
            if ($urlIssue = MailSetting::appsScriptUrlIssue($submittedWebhookUrl)) {
                throw ValidationException::withMessages([
                    'webhook_url' => [$urlIssue],
                ]);
            }
        }

        $encryption = array_key_exists('encryption', $data)
            ? strtolower(trim((string) ($data['encryption'] ?? '')))
            : $setting->encryption;
        if ($encryption === '' || $encryption === 'none') {
            $encryption = null;
        }

        $host = array_key_exists('host', $data) && $data['host'] !== null && trim((string) $data['host']) !== ''
            ? trim((string) $data['host'])
            : ($setting->host ?: 'smtp.gmail.com');

        $port = array_key_exists('port', $data) && $data['port'] !== null
            ? (int) $data['port']
            : (int) ($setting->port ?: 587);

        $updatePayload = [
            'mailer' => $data['mailer'] ?? $setting->mailer ?? 'smtp',
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'username' => array_key_exists('username', $data) ? ($data['username'] !== null ? trim((string) $data['username']) : null) : $setting->username,
            'webhook_url' => array_key_exists('webhook_url', $data)
                ? ($data['webhook_url'] !== null && trim((string) $data['webhook_url']) !== '' ? trim((string) $data['webhook_url']) : null)
                : $setting->webhook_url,
            'app_base_url' => array_key_exists('app_base_url', $data)
                ? ($data['app_base_url'] !== null && trim((string) $data['app_base_url']) !== '' ? rtrim(trim((string) $data['app_base_url']), '/') : null)
                : $setting->app_base_url,
            'from_address' => trim($data['from_address']),
            'from_name' => array_key_exists('from_name', $data) ? ($data['from_name'] !== null ? trim((string) $data['from_name']) : null) : $setting->from_name,
            'reset_expire_minutes' => (int) $data['reset_expire_minutes'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $setting->is_active,
            'updated_by' => $request->user()->id,
        ];

        // Only overwrite the encrypted password when a non-empty value is explicitly supplied
        if ($request->filled('password')) {
            $updatePayload['password'] = (string) $data['password'];
        }

        // Only overwrite the encrypted API key / Apps Script secret when a non-empty value is explicitly supplied
        if ($request->filled('api_key')) {
            $updatePayload['api_key'] = (string) $data['api_key'];
        }

        $setting->update($updatePayload);
        $setting->refresh();

        $safeArray = $setting->toSafeArray();
        $this->broadcastChange('MailSetting', 'updated', (int) $setting->id, $safeArray, $oldSafe);

        return response()->json([
            'mail_setting' => $safeArray,
            'message' => 'Mail settings updated successfully.',
        ], 200);
    }

    /**
     * POST /api/admin/mail-settings/test
     * Dispatch a diagnostic TestSmtpMail using DB config and persist test telemetry.
     */
    public function test(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'recipient_email' => 'nullable|email|max:255',
            'locale' => 'nullable|string|in:en,fr,es',
        ]);

        $recipient = trim((string) ($data['recipient_email'] ?? ''));
        if ($recipient === '') {
            $recipient = (string) $request->user()->email;
        }

        $locale = $this->mailService->normalizeLocale($data['locale'] ?? 'en');
        $result = $this->mailService->sendTestEmail($recipient, $request->user(), $locale);
        $safeSetting = $result['mail_setting']->toSafeArray();

        $this->broadcastChange('MailSetting', 'updated', (int) $result['mail_setting']->id, $safeSetting);

        if ($result['sent']) {
            return response()->json([
                'success' => true,
                'message' => "Test email sent successfully to {$recipient}.",
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
                'mail_setting' => $safeSetting,
            ], 200);
        }

        $mailer = strtolower(trim((string) ($safeSetting['mailer'] ?? 'smtp')));

        return response()->json([
            'success' => false,
            'message' => $mailer === 'smtp' ? 'SMTP test failed.' : 'Mail delivery test failed.',
            'error' => $result['error'],
            'gmail_app_password_hint' => (bool) $result['gmail_app_password_hint'],
            'smtp_port_blocked' => (bool) ($result['smtp_port_blocked'] ?? false),
            'transport_not_configured' => (bool) ($result['transport_not_configured'] ?? false),
            'mail_setting' => $safeSetting,
        ], 422);
    }

    /**
     * POST /api/admin/mail-settings/diagnose
     * Probe outbound SMTP (configured, 587, 465) vs HTTPS 443 (Google Script, Brevo, Resend) connectivity.
     */
    public function diagnose(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $diagnostics = $this->mailService->diagnoseNetworkConnectivity(MailSetting::current());

        return response()->json($diagnostics, 200);
    }

    /**
     * GET /api/admin/mail-settings/preview-reset-email
     * Render the live branded PasswordResetMail HTML template for EN/FR/ES preview.
     */
    public function previewResetEmail(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $locale = $this->mailService->normalizeLocale((string) $request->query('locale', 'en'));

        return response()->json(
            $this->mailService->renderPreviewResetEmail($locale),
            200
        );
    }

    /**
     * POST /api/admin/users/{user}/send-password-reset
     * Dispatch or resend a branded password recovery email to an active user.
     */
    public function sendUserPasswordReset(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'locale' => 'nullable|string|in:en,fr,es',
        ]);

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot send password recovery email to a disabled account.',
                'error' => 'User account is disabled.',
            ], 422);
        }

        $locale = $this->mailService->normalizeLocale($data['locale'] ?? 'en');
        $result = $this->mailService->issueAndSendPasswordReset(
            user: $user,
            channel: 'admin_resend',
            initiator: $request->user(),
            locale: $locale,
            ipAddress: $request->ip(),
        );

        $logPayload = $result['log']->toBroadcastArray();
        $this->broadcastChange('PasswordResetLog', 'created', (int) $result['log']->id, $logPayload);

        if ($result['sent']) {
            return response()->json([
                'success' => true,
                'log' => $logPayload,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
                'message' => "Password recovery email sent to {$user->email}.",
            ], 200);
        }

        return response()->json([
            'success' => false,
            'log' => $logPayload,
            'message' => "Failed to send password recovery email to {$user->email}.",
            'error' => $result['error'],
            'gmail_app_password_hint' => (bool) $result['gmail_app_password_hint'],
            'smtp_port_blocked' => (bool) ($result['smtp_port_blocked'] ?? false),
            'transport_not_configured' => (bool) ($result['transport_not_configured'] ?? false),
        ], 422);
    }

    /**
     * POST /api/admin/users/{user}/generate-reset-link
     * Generate a single-use password recovery URL & WhatsApp handoff text directly for an active user.
     */
    public function generateResetLink(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'locale' => 'nullable|string|in:en,fr,es',
        ]);

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot generate password recovery link for a disabled account.',
                'error' => 'User account is disabled.',
            ], 422);
        }

        $locale = $this->mailService->normalizeLocale($data['locale'] ?? 'en');
        $result = $this->mailService->generateManualResetLink(
            user: $user,
            initiator: $request->user(),
            locale: $locale,
            ipAddress: $request->ip(),
        );

        $logPayload = $result['log']->toBroadcastArray();
        $this->broadcastChange('PasswordResetLog', 'created', (int) $result['log']->id, $logPayload);

        return response()->json([
            'success' => true,
            'reset_url' => $result['reset_url'],
            'expires_at' => $result['expires_at'],
            'expire_minutes' => $result['expire_minutes'],
            'locale' => $result['locale'],
            'whatsapp_text' => $result['whatsapp_text'],
            'log' => $logPayload,
            'message' => "Single-use password recovery link generated for {$user->email}.",
        ], 200);
    }
}
