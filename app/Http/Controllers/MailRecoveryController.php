<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Models\PasswordResetLog;
use App\Models\User;
use App\Services\DynamicMailService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
     * Even users with 'users.manage' permission cannot manage recovery mail policy or quotas.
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
     * Build per-user recovery summary map across ALL users (even those with 0 logs).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildAllUsersSummary(): array
    {
        $startOfDay = now()->startOfDay();

        $sentTodayByUser = PasswordResetLog::query()
            ->whereNotNull('user_id')
            ->where('status', PasswordResetLog::STATUS_SENT)
            ->where('created_at', '>=', $startOfDay)
            ->selectRaw('user_id, COUNT(*) as cnt')
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        $allUserLogs = PasswordResetLog::with(['initiator:id,name,email'])
            ->whereNotNull('user_id')
            ->orderByDesc('id')
            ->get();

        $logStats = [];
        foreach ($allUserLogs as $log) {
            $uid = (int) $log->user_id;
            if (!isset($logStats[$uid])) {
                $effectiveStatus = $log->used_at ? 'used' : $log->status;
                $logStats[$uid] = [
                    'total_count' => 0,
                    'sent_count' => 0,
                    'failed_count' => 0,
                    'blocked_count' => 0,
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

            $logStats[$uid]['total_count']++;
            if ($log->status === PasswordResetLog::STATUS_SENT) {
                $logStats[$uid]['sent_count']++;
            } elseif ($log->status === PasswordResetLog::STATUS_FAILED) {
                $logStats[$uid]['failed_count']++;
            } elseif ($log->status === PasswordResetLog::STATUS_BLOCKED) {
                $logStats[$uid]['blocked_count']++;
            }
        }

        $summary = [];
        $users = User::query()
            ->select(['id', 'can_recover_password', 'daily_recovery_limit'])
            ->orderBy('id')
            ->get();

        foreach ($users as $u) {
            $uid = (int) $u->id;
            $limit = $u->effectiveDailyRecoveryLimit();
            $sentToday = (int) ($sentTodayByUser[$uid] ?? 0);
            $remainingToday = max(0, $limit - $sentToday);
            $limitReached = $limit <= 0 || $sentToday >= $limit;
            $stats = $logStats[$uid] ?? [
                'total_count' => 0,
                'sent_count' => 0,
                'failed_count' => 0,
                'blocked_count' => 0,
                'last_log_id' => null,
                'status' => 'never',
                'last_status' => 'never',
                'raw_status' => null,
                'last_channel' => null,
                'last_locale' => null,
                'last_sent_at' => null,
                'last_used_at' => null,
                'last_expires_at' => null,
                'last_error' => null,
                'initiated_by_name' => null,
            ];

            $summary[$uid] = array_merge([
                'user_id' => $uid,
                'can_recover_password' => (bool) ($u->can_recover_password ?? true),
                'daily_recovery_limit' => $limit,
                'sent_today' => $sentToday,
                'remaining_today' => $remainingToday,
                'limit_reached' => $limitReached,
                'has_history' => $stats['total_count'] > 0,
            ], $stats);
        }

        return $summary;
    }

    /**
     * Build recovery summary entry for a single user.
     *
     * @return array<string, mixed>
     */
    private function buildSingleUserSummary(User $user): array
    {
        $usage = $this->mailService->getDailyRecoveryUsage($user);

        $userLogs = PasswordResetLog::with(['initiator:id,name,email'])
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->get();

        $latest = $userLogs->first();
        $effectiveStatus = $latest ? ($latest->used_at ? 'used' : $latest->status) : 'never';

        $sentCount = 0;
        $failedCount = 0;
        $blockedCount = 0;
        foreach ($userLogs as $log) {
            if ($log->status === PasswordResetLog::STATUS_SENT) {
                $sentCount++;
            } elseif ($log->status === PasswordResetLog::STATUS_FAILED) {
                $failedCount++;
            } elseif ($log->status === PasswordResetLog::STATUS_BLOCKED) {
                $blockedCount++;
            }
        }

        return [
            'user_id' => (int) $user->id,
            'can_recover_password' => (bool) ($user->can_recover_password ?? true),
            'daily_recovery_limit' => $usage['limit'],
            'sent_today' => $usage['sent_today'],
            'remaining_today' => $usage['remaining_today'],
            'limit_reached' => $usage['limit_reached'],
            'has_history' => $userLogs->count() > 0,
            'total_count' => $userLogs->count(),
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'blocked_count' => $blockedCount,
            'last_log_id' => $latest?->id,
            'status' => $effectiveStatus,
            'last_status' => $effectiveStatus,
            'raw_status' => $latest?->status,
            'last_channel' => $latest?->channel,
            'last_locale' => $latest ? ($latest->locale ?: 'en') : null,
            'last_sent_at' => $latest?->created_at?->toIso8601String(),
            'last_used_at' => $latest?->used_at?->toIso8601String(),
            'last_expires_at' => $latest?->expires_at?->toIso8601String(),
            'last_error' => $latest?->error_message,
            'initiated_by_name' => $latest?->initiator?->name,
        ];
    }

    /**
     * Format User payload consistently for API responses and real-time broadcasts.
     *
     * @return array<string, mixed>
     */
    private function formatUserPayload(User $user): array
    {
        $user->loadMissing('role');
        $usage = $this->mailService->getDailyRecoveryUsage($user);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'role' => $user->role,
            'can_select_ai_model' => $user->can_select_ai_model,
            'can_select_ai_model_computed' => $user->can_select_ai_model_computed,
            'allowed_ai_models' => $user->allowed_ai_models,
            'effective_allowed_ai_models' => $user->effective_allowed_ai_models,
            'default_ai_model' => $user->default_ai_model,
            'effective_default_ai_model' => $user->effective_default_ai_model,
            'is_active' => (bool) $user->is_active,
            'can_recover_password' => (bool) ($user->can_recover_password ?? true),
            'daily_recovery_limit' => $usage['limit'],
            'sent_today' => $usage['sent_today'],
            'remaining_today' => $usage['remaining_today'],
            'limit_reached' => $usage['limit_reached'],
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /**
     * GET /api/admin/mail-settings
     * Return read-only .env SMTP summary + recovery policy, latest 250 logs, all-user recovery summary, and support contact.
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $logs = PasswordResetLog::with(['user:id,name,email', 'initiator:id,name,email'])
            ->latest('id')
            ->limit(250)
            ->get();

        $summary = $this->buildAllUsersSummary();

        return response()->json([
            'mail_setting' => $this->mailService->getSmtpSummary(),
            'logs' => $logs->map(fn (PasswordResetLog $log) => $log->toBroadcastArray())->values(),
            'user_recovery_summary' => (object) $summary,
            'support' => $this->mailService->getSupportContact(),
        ], 200);
    }

    /**
     * PUT /api/admin/mail-settings
     * Persist recovery policy (reset_expire_minutes, default_daily_limit, is_active) in company_settings.
     * Optionally propagates default_daily_limit to all users. Never alters .env secrets.
     */
    public function update(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'reset_expire_minutes' => 'required|integer|min:5|max:1440',
            'default_daily_limit' => 'required|integer|min:1|max:500',
            'is_active' => 'required|boolean',
            'apply_default_to_all_users' => 'sometimes|boolean',
        ]);

        $oldSummary = $this->mailService->getSmtpSummary();
        $expireMinutes = (int) $data['reset_expire_minutes'];
        $defaultDailyLimit = (int) $data['default_daily_limit'];
        $isActive = (bool) $data['is_active'];

        CompanySetting::setValue('recovery_reset_expire_minutes', (string) $expireMinutes);
        CompanySetting::setValue('recovery_default_daily_limit', (string) $defaultDailyLimit);
        CompanySetting::setValue('recovery_mail_active', $isActive ? '1' : '0');
        CompanySetting::setValue('recovery_updated_by', (string) $request->user()->id);
        CompanySetting::setValue('recovery_updated_at', now()->toIso8601String());

        $appliedToAll = !empty($data['apply_default_to_all_users']);
        if ($appliedToAll) {
            User::query()->update(['daily_recovery_limit' => $defaultDailyLimit]);
            $this->broadcastChange('User', 'updated', 0);
        }

        $newSummary = $this->mailService->getSmtpSummary();
        $this->broadcastChange('CompanySetting', 'updated', 0, $newSummary, $oldSummary);

        return response()->json([
            'mail_setting' => $newSummary,
            'applied_to_all_users' => $appliedToAll,
            'message' => 'Recovery mail policy updated successfully.',
        ], 200);
    }

    /**
     * POST /api/admin/mail-settings/test
     * Dispatch a diagnostic PasswordResetMail strictly via Laravel Mail (.env SMTP) and persist telemetry.
     */
    public function test(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        if (!$request->has('test_email') && $request->has('recipient_email')) {
            $request->merge(['test_email' => $request->input('recipient_email')]);
        }

        $data = $request->validate([
            'test_email' => 'required|email|max:255',
            'locale' => 'sometimes|nullable|string|in:en,fr,es',
        ]);

        $recipient = trim((string) $data['test_email']);
        $locale = $this->mailService->normalizeLocale($data['locale'] ?? 'en');
        $result = $this->mailService->sendTestEmail($recipient, $request->user(), $locale);
        $summary = $result['mail_setting'];

        $this->broadcastChange('CompanySetting', 'updated', 0, $summary);

        if ($result['sent']) {
            return response()->json([
                'success' => true,
                'message' => "Test email sent successfully to {$recipient}.",
                'gmail_app_password_hint' => false,
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
                'mail_setting' => $summary,
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'SMTP test failed.',
            'error' => $result['error'],
            'gmail_app_password_hint' => (bool) $result['gmail_app_password_hint'],
            'smtp_port_blocked' => (bool) ($result['smtp_port_blocked'] ?? false),
            'transport_not_configured' => (bool) ($result['transport_not_configured'] ?? false),
            'mail_setting' => $summary,
        ], 422);
    }

    /**
     * POST /api/admin/mail-settings/diagnostics (and alias /diagnose)
     * Probe DNS + TCP connectivity strictly for the .env SMTP host (ports 465 and 587).
     */
    public function diagnose(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        return response()->json(
            $this->mailService->diagnoseNetworkConnectivity(),
            200
        );
    }

    /**
     * GET /api/admin/mail-settings/preview (and alias /preview-reset-email)
     * Render the localized PasswordResetMail HTML & plain-text preview.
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
     * PATCH /api/admin/users/{user}/toggle-recovery
     * Enable or disable password recovery access (spam protection) for a user.
     * Deletes pending reset tokens immediately when disabled.
     */
    public function toggleRecovery(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'can_recover_password' => 'sometimes|boolean',
        ]);

        $newState = array_key_exists('can_recover_password', $data)
            ? (bool) $data['can_recover_password']
            : !(bool) ($user->can_recover_password ?? true);

        $user->update(['can_recover_password' => $newState]);
        $user->refresh();

        if (!$newState) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        $userPayload = $this->formatUserPayload($user);
        $summary = $this->buildSingleUserSummary($user);

        $this->broadcastChange('User', 'updated', (int) $user->id, $userPayload);

        return response()->json([
            'success' => true,
            'user' => $userPayload,
            'summary' => $summary,
            'message' => $newState
                ? "Password recovery enabled for {$user->email}."
                : "Password recovery disabled for {$user->email}.",
        ], 200);
    }

    /**
     * PATCH /api/admin/users/{user}/recovery-limit
     * Update a user's per-day password recovery email limit (1..500).
     */
    public function updateRecoveryLimit(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'daily_recovery_limit' => 'required|integer|min:1|max:500',
        ]);

        $user->update([
            'daily_recovery_limit' => (int) $data['daily_recovery_limit'],
        ]);
        $user->refresh();

        $userPayload = $this->formatUserPayload($user);
        $summary = $this->buildSingleUserSummary($user);

        $this->broadcastChange('User', 'updated', (int) $user->id, $userPayload);

        return response()->json([
            'success' => true,
            'user' => $userPayload,
            'summary' => $summary,
            'message' => "Daily recovery limit updated to {$user->daily_recovery_limit} for {$user->email}.",
        ], 200);
    }

    /**
     * POST /api/admin/users/{user}/send-password-reset
     * Dispatch or resend a branded password recovery email to an eligible user via Laravel Mail (.env SMTP).
     */
    public function sendUserPasswordReset(Request $request, User $user): JsonResponse
    {
        if ($denied = $this->ensureStrictSuperAdmin($request)) {
            return $denied;
        }

        $data = $request->validate([
            'locale' => 'nullable|string|in:en,fr,es',
        ]);

        $locale = $this->mailService->normalizeLocale($data['locale'] ?? 'en');

        if (!$user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot send password recovery email to a disabled account.',
                'error' => 'User account is disabled.',
            ], 422);
        }

        if (!$user->can_recover_password) {
            $errorMsg = 'Password recovery is disabled for this user account.';
            $log = $this->mailService->recordBlockedResetLog(
                user: $user,
                channel: 'admin_resend',
                initiator: $request->user(),
                errorMessage: $errorMsg,
                locale: $locale,
                ipAddress: $request->ip(),
            );
            $logPayload = $log->toBroadcastArray();
            $this->broadcastChange('PasswordResetLog', 'created', (int) $log->id, $logPayload);

            return response()->json([
                'success' => false,
                'recovery_disabled' => true,
                'log' => $logPayload,
                'summary' => $this->buildSingleUserSummary($user),
                'message' => "Password recovery is disabled for {$user->email}.",
                'error' => $errorMsg,
            ], 422);
        }

        $usage = $this->mailService->getDailyRecoveryUsage($user);
        if ($usage['limit_reached']) {
            $errorMsg = "Daily recovery mail limit reached ({$usage['sent_today']}/{$usage['limit']}).";
            $log = $this->mailService->recordBlockedResetLog(
                user: $user,
                channel: 'admin_resend',
                initiator: $request->user(),
                errorMessage: $errorMsg,
                locale: $locale,
                ipAddress: $request->ip(),
            );
            $logPayload = $log->toBroadcastArray();
            $this->broadcastChange('PasswordResetLog', 'created', (int) $log->id, $logPayload);

            return response()->json([
                'success' => false,
                'daily_limit_reached' => true,
                'daily_limit' => $usage['limit'],
                'sent_today' => $usage['sent_today'],
                'log' => $logPayload,
                'summary' => $this->buildSingleUserSummary($user),
                'message' => "Daily recovery mail limit reached ({$usage['sent_today']}/{$usage['limit']}) for {$user->email}.",
                'error' => $errorMsg,
            ], 422);
        }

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
                'summary' => $this->buildSingleUserSummary($user),
                'smtp_port_blocked' => false,
                'transport_not_configured' => false,
                'message' => "Password recovery email sent to {$user->email}.",
            ], 200);
        }

        return response()->json([
            'success' => false,
            'log' => $logPayload,
            'summary' => $this->buildSingleUserSummary($user),
            'message' => "Failed to send password recovery email to {$user->email}.",
            'error' => $result['error'],
            'recovery_inactive' => (bool) ($result['recovery_inactive'] ?? false),
            'gmail_app_password_hint' => (bool) $result['gmail_app_password_hint'],
            'smtp_port_blocked' => (bool) ($result['smtp_port_blocked'] ?? false),
            'transport_not_configured' => (bool) ($result['transport_not_configured'] ?? false),
        ], 422);
    }

    /**
     * POST /api/admin/users/{user}/generate-reset-link
     * Generate a single-use password recovery URL & WhatsApp handoff text for an eligible user.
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

        if (!$user->can_recover_password) {
            $errorMsg = 'Password recovery is disabled for this user account.';
            $log = $this->mailService->recordBlockedResetLog(
                user: $user,
                channel: 'admin_manual_link',
                initiator: $request->user(),
                errorMessage: $errorMsg,
                locale: $locale,
                ipAddress: $request->ip(),
            );
            $logPayload = $log->toBroadcastArray();
            $this->broadcastChange('PasswordResetLog', 'created', (int) $log->id, $logPayload);

            return response()->json([
                'success' => false,
                'recovery_disabled' => true,
                'log' => $logPayload,
                'summary' => $this->buildSingleUserSummary($user),
                'message' => "Password recovery is disabled for {$user->email}.",
                'error' => $errorMsg,
            ], 422);
        }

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
            'summary' => $this->buildSingleUserSummary($user),
            'message' => "Single-use password recovery link generated for {$user->email}.",
        ], 200);
    }
}
