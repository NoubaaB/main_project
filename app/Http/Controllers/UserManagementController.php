<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Role;
use App\Services\LMStudioService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class UserManagementController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List all users with their roles.
     */
    public function index(): JsonResponse
    {
        $users = User::with('role')->get()->map(function ($user) {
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
                'is_active' => $user->is_active,
                'created_at' => $user->created_at,
            ];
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
        ]);

        $normalized = $this->normalizeAndValidateAiModels(
            $data['allowed_ai_models'] ?? null,
            $data['default_ai_model'] ?? null
        );
        if ($normalized instanceof JsonResponse) {
            return $normalized;
        }

        $fallbackDefault = trim((string) (config('services.lmstudio.model') ?? 'qwen/qwen4-35b-a3b')) ?: 'qwen/qwen4-35b-a3b';
        $data['allowed_ai_models'] = $normalized['allowed_ai_models'];
        $data['default_ai_model'] = $normalized['default_ai_model'] ?? $fallbackDefault;
        $data['password'] = Hash::make($data['password']);
        $data['is_active'] = true;

        $user = User::create($data);
        $user->load('role');

        $this->broadcastChange('User', 'created', $user->id, [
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
            'is_active' => $user->is_active,
        ]);

        return response()->json(['user' => $user], 201);
    }

    /**
     * Update user details (role, name, email, optionally password, AI model permissions).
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
                // Check if there are other super admin users
                $otherSuperAdmins = User::where('id', '!=', $user->id)
                    ->whereHas('role', fn($q) => $q->where('is_super_admin', true))
                    ->count();
                if ($otherSuperAdmins === 0) {
                    return response()->json([
                        'message' => 'Cannot change role. You are the only super admin.',
                    ], 422);
                }
            }
        }

        $fallbackDefault = trim((string) (config('services.lmstudio.model') ?? 'qwen/qwen4-35b-a3b')) ?: 'qwen/qwen4-35b-a3b';
        $updateData = [
            'name' => $data['name'],
            'email' => $data['email'],
            'role_id' => $data['role_id'],
            'can_select_ai_model' => array_key_exists('can_select_ai_model', $data) ? $data['can_select_ai_model'] : $user->can_select_ai_model,
            'allowed_ai_models' => array_key_exists('allowed_ai_models', $data) ? $normalized['allowed_ai_models'] : $user->allowed_ai_models,
            'default_ai_model' => $normalized['default_ai_model'] ?? $user->default_ai_model ?? $fallbackDefault,
        ];

        if (!empty($data['password'])) {
            $updateData['password'] = Hash::make($data['password']);
        }

        $user->update($updateData);
        $user->load('role');

        $this->broadcastChange('User', 'updated', $user->id, [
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
            'is_active' => $user->is_active,
        ]);

        return response()->json(['user' => $user]);
    }

    /**
     * Toggle user active/disabled status. Cannot disable self.
     */
    public function toggleActive(Request $request, User $user): JsonResponse
    {
        // Cannot disable your own account
        if ($request->user()->id === $user->id) {
            return response()->json(['message' => 'Cannot disable your own account.'], 422);
        }

        $user->update(['is_active' => !$user->is_active]);
        $user->load('role');

        // If user was disabled, revoke all their tokens
        if (!$user->is_active) {
            $user->tokens()->delete();
        }

        $this->broadcastChange('User', 'updated', $user->id, [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role_id' => $user->role_id,
            'role' => $user->role,
            'is_active' => $user->is_active,
        ]);

        return response()->json([
            'user' => $user,
            'message' => $user->is_active ? 'User enabled successfully.' : 'User disabled successfully.',
        ]);
    }

    /**
     * Normalize LM Studio model aliases and reject embedding models from user assignments.
     *
     * @param array<int, string>|null $allowedModels
     * @return array{allowed_ai_models: array<int, string>|null, default_ai_model: ?string}|JsonResponse
     */
    private function normalizeAndValidateAiModels(?array $allowedModels, ?string $defaultModel): array|JsonResponse
    {
        $lm = app(LMStudioService::class);

        $cleanDefault = null;
        if ($defaultModel !== null && trim($defaultModel) !== '') {
            $resolvedDefault = $lm->resolveModelIdAlias($defaultModel);
            if ($lm->isEmbeddingModel($defaultModel) || $lm->isEmbeddingModel($resolvedDefault)) {
                return response()->json([
                    'message' => "Embedding model '{$defaultModel}' cannot be assigned as an AI chat model.",
                    'errors' => ['default_ai_model' => ["Embedding model '{$defaultModel}' cannot be assigned."]],
                ], 422);
            }
            $cleanDefault = $resolvedDefault;
        }

        $cleanAllowed = null;
        if ($allowedModels !== null) {
            $cleanAllowed = [];
            foreach ($allowedModels as $rawId) {
                $trimmed = trim((string) $rawId);
                if ($trimmed === '') {
                    continue;
                }
                $resolvedId = $lm->resolveModelIdAlias($trimmed);
                if ($lm->isEmbeddingModel($trimmed) || $lm->isEmbeddingModel($resolvedId)) {
                    return response()->json([
                        'message' => "Embedding model '{$trimmed}' cannot be assigned as an allowed AI chat model.",
                        'errors' => ['allowed_ai_models' => ["Embedding model '{$trimmed}' cannot be assigned."]],
                    ], 422);
                }
                $cleanAllowed[] = $resolvedId;
            }
            $cleanAllowed = array_values(array_unique($cleanAllowed));
        }

        return [
            'allowed_ai_models' => $cleanAllowed,
            'default_ai_model' => $cleanDefault,
        ];
    }
}

