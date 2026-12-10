<?php

namespace App\Http\Controllers;

use App\Models\PasswordResetLog;
use App\Models\Role;
use App\Models\User;
use App\Services\DynamicMailService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserManagementController extends Controller
{
    use BroadcastsModelChanges;

    public function __construct(
        private ?DynamicMailService $mailService = null
    ) {
        $this->mailService ??= app(DynamicMailService::class);
    }

    /**
     * Format a user record consistently with AI permissions and password recovery quota fields.
     *
     * @return array<string, mixed>
     */
    private function formatUser(User $user, int $sentToday): array
    {
        $limit = $user->effectiveDailyRecoveryLimit();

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
            'daily_recovery_limit' => $limit,
            'sent_today' => $sentToday,
            'remaining_today' => max(0, $limit - $sentToday),
            'limit_reached' => $limit <= 0 || $sentToday >= $limit,
            'created_at' => $user->created_at,
        ];
    }

    /**
     * List all users with their roles and today's recovery usage.
     */
    public function index(): JsonResponse
    {
        $sentTodayByUser = PasswordResetLog::query()
            ->whereNotNull('user_id')
            ->where('status', PasswordResetLog::STATUS_SENT)
            ->where('created_at', '>=', now()->startOfDay())
            ->selectRaw('user_id, COUNT(*) as cnt')
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        $users = User::with('role')->get()->map(function (User $user) use ($sentTodayByUser) {
            $sentToday = (int) ($sentTodayByUser[$user->id] ?? 0);

            return $this->formatUser($user, $sentToday);
        });

        return response()->json([
            'users' => $users,
            'all_ai_models' => User::allAiModelsWithLiveLmStudio(),
        ]);
    }

    /**
     * Create a new user.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:50',
            'email' => 'required|string|email|unique:users,email|max:100',
            'password' => 'required|string|min:6|max:250',
            'role_id' => 'required|exists:roles,id',
            'can_select_ai_model' => 'nullable|boolean',
            'allowed_ai_models' => 'nullable|array',
            'allowed_ai_models.*' => 'string|max:150',
            'default_ai_model' => 'nullable|string|max:150',
            'can_recover_password' => 'sometimes|boolean',
            'daily_recovery_limit' => 'sometimes|nullable|integer|min:1|max:500',
        ]);

        $normalized = $this->normalizeAndValidateAiModels(
            $data['allowed_ai_models'] ?? null,
            $data['default_ai_model'] ?? null
        );
        if ($normalized instanceof JsonResponse) {
            return $normalized;
        }

        $fallbackDefault = User::defaultConfiguredAiModel();
        $data['allowed_ai_models'] = $normalized['allowed_ai_models'];
        $data['default_ai_model'] = $normalized['default_ai_model'] ?? $fallbackDefault;
        $data['password'] = Hash::make($data['password']);
        $data['is_active'] = true;
        $data['can_recover_password'] = array_key_exists('can_recover_password', $data)
            ? (bool) $data['can_recover_password']
            : true;
        $data['daily_recovery_limit'] = isset($data['daily_recovery_limit'])
            ? (int) $data['daily_recovery_limit']
            : $this->mailService->getDefaultDailyLimit();

        $user = User::create($data);
        $user->load('role');

        $payload = $this->formatUser($user, 0);
        $this->broadcastChange('User', 'created', $user->id, $payload);

        return response()->json(['user' => $payload], 201);
    }

    /**
     * Update user details (role, name, email, optionally password, AI model permissions, recovery quota).
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:50',
            'email' => 'required|email|max:100|unique:users,email,' . $user->id,
            'role_id' => 'required|exists:roles,id',
            'password' => 'nullable|string|min:6|max:250',
            'can_select_ai_model' => 'nullable|boolean',
            'allowed_ai_models' => 'nullable|array',
            'allowed_ai_models.*' => 'string|max:150',
            'default_ai_model' => 'nullable|string|max:150',
            'can_recover_password' => 'sometimes|boolean',
            'daily_recovery_limit' => 'sometimes|nullable|integer|min:1|max:500',
        ]);

        $normalized = $this->normalizeAndValidateAiModels(
            $data['allowed_ai_models'] ?? null,
            $data['default_ai_model'] ?? null
        );
        if ($normalized instanceof JsonResponse) {
            return $normalized;
        }

        // Prevent changing own role if it would remove super admin access
        if ($request->user()->id === $user->id) {
            $newRole = Role::find($data['role_id']);
            if ($user->isSuperAdmin() && !$newRole->is_super_admin) {
                $otherSuperAdmins = User::where('id', '!=', $user->id)
                    ->whereHas('role', fn ($q) => $q->where('is_super_admin', true))
                    ->count();
                if ($otherSuperAdmins === 0) {
                    return response()->json([
                        'message' => 'Cannot change role. You are the only super admin.',
                    ], 422);
                }
            }
        }

        $fallbackDefault = User::defaultConfiguredAiModel();
        $canRecover = array_key_exists('can_recover_password', $data)
            ? (bool) $data['can_recover_password']
            : (bool) ($user->can_recover_password ?? true);
        $dailyLimit = array_key_exists('daily_recovery_limit', $data) && $data['daily_recovery_limit'] !== null
            ? (int) $data['daily_recovery_limit']
            : $user->effectiveDailyRecoveryLimit();

        $updateData = [
            'name' => $data['name'],
            'email' => $data['email'],
            'role_id' => $data['role_id'],
            'can_select_ai_model' => array_key_exists('can_select_ai_model', $data) ? $data['can_select_ai_model'] : $user->can_select_ai_model,
            'allowed_ai_models' => array_key_exists('allowed_ai_models', $data) ? $normalized['allowed_ai_models'] : $user->allowed_ai_models,
            'default_ai_model' => $normalized['default_ai_model'] ?? $user->default_ai_model ?? $fallbackDefault,
            'can_recover_password' => $canRecover,
            'daily_recovery_limit' => $dailyLimit,
        ];

        if (!empty($data['password'])) {
            $updateData['password'] = Hash::make($data['password']);
        }

        $user->update($updateData);
        $user->load('role');

        if (!$canRecover) {
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        }

        $usage = $this->mailService->getDailyRecoveryUsage($user);
        $payload = $this->formatUser($user, $usage['sent_today']);

        $this->broadcastChange('User', 'updated', $user->id, $payload);

        return response()->json(['user' => $payload]);
    }

    /**
     * Toggle user active/disabled status. Cannot disable self.
     */
    public function toggleActive(Request $request, User $user): JsonResponse
    {
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'Cannot disable your own account.'], 422);
        }

        $user->update(['is_active' => !$user->is_active]);
        $user->load('role');

        if (!$user->is_active) {
            $user->tokens()->delete();
        }

        $usage = $this->mailService->getDailyRecoveryUsage($user);
        $payload = $this->formatUser($user, $usage['sent_today']);

        $this->broadcastChange('User', 'updated', $user->id, $payload);

        return response()->json([
            'user' => $payload,
            'message' => $user->is_active ? 'User enabled successfully.' : 'User disabled successfully.',
        ]);
    }

    /**
     * Normalize AI model aliases and reject embedding models from user assignments.
     *
     * @param array<int, string>|null $allowedModels
     * @return array{allowed_ai_models: array<int, string>|null, default_ai_model: ?string}|JsonResponse
     */
    private function normalizeAndValidateAiModels(?array $allowedModels, ?string $defaultModel): array|JsonResponse
    {
        $liveIds = array_values(array_column(User::allAiModelsWithLiveLmStudio(), 'id'));
        $result = User::normalizeAiModelAssignments($allowedModels, $defaultModel, $liveIds);
        if (!$result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'errors' => [$result['field'] => [$result['error']]],
            ], 422);
        }

        return [
            'allowed_ai_models' => $result['allowed_ai_models'],
            'default_ai_model' => $result['default_ai_model'],
        ];
    }
}
