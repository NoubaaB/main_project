<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class RoleController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List all roles with user counts.
     */
    public function index(): JsonResponse
    {
        $roles = Role::withCount('users')->get();
        return response()->json([
            'roles' => $roles,
            'permission_groups' => Role::permissionGroups(),
            'all_permissions' => Role::allPermissionKeys(),
            'all_ai_models' => User::allAiModelsWithLiveLmStudio(),
        ]);
    }

    /**
     * Create a new role.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:50|unique:roles,name',
            'is_super_admin' => 'boolean',
            'permissions' => 'array',
            'permissions.*' => 'string',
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

        // Only super admins can create other super admin roles
        if (!empty($data['is_super_admin']) && !$request->user()->isSuperAdmin()) {
            return response()->json(['message' => 'Cannot create super admin role.'], 403);
        }

        $fallbackDefault = User::defaultConfiguredAiModel();
        $role = Role::create([
            'name' => $data['name'],
            'is_super_admin' => $data['is_super_admin'] ?? false,
            'permissions' => $data['permissions'] ?? [],
            'allowed_ai_models' => $normalized['allowed_ai_models'],
            'default_ai_model' => $normalized['default_ai_model'] ?? $fallbackDefault,
        ]);

        $role->loadCount('users');
        $this->broadcastChange('Role', 'created', $role->id, $role->toArray());

        return response()->json(['role' => $role], 201);
    }

    /**
     * Update an existing role.
     */
    public function update(Request $request, Role $role): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:50|unique:roles,name,' . $role->id,
            'is_super_admin' => 'boolean',
            'permissions' => 'array',
            'permissions.*' => 'string',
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

        // Prevent removing super_admin from own role
        if ($role->is_super_admin && !($data['is_super_admin'] ?? true)) {
            // Check if this is the last super admin role
            $superAdminCount = Role::where('is_super_admin', true)->count();
            if ($superAdminCount <= 1) {
                return response()->json(['message' => 'Cannot remove super admin from the last super admin role.'], 422);
            }
        }

        $fallbackDefault = User::defaultConfiguredAiModel();
        $role->update([
            'name' => $data['name'],
            'is_super_admin' => $data['is_super_admin'] ?? false,
            'permissions' => $data['permissions'] ?? [],
            'allowed_ai_models' => array_key_exists('allowed_ai_models', $data) ? $normalized['allowed_ai_models'] : $role->allowed_ai_models,
            'default_ai_model' => $normalized['default_ai_model'] ?? $role->default_ai_model ?? $fallbackDefault,
        ]);

        $role->loadCount('users');
        $this->broadcastChange('Role', 'updated', $role->id, $role->toArray());

        return response()->json(['role' => $role]);
    }

    /**
     * Delete a role (if no users assigned).
     */
    public function destroy(Role $role): JsonResponse
    {
        if ($role->users()->count() > 0) {
            return response()->json(['message' => 'Cannot delete a role that has users assigned.'], 422);
        }

        if ($role->is_super_admin) {
            $superAdminCount = Role::where('is_super_admin', true)->count();
            if ($superAdminCount <= 1) {
                return response()->json(['message' => 'Cannot delete the last super admin role.'], 422);
            }
        }

        $id = $role->id;
        $role->delete();
        $this->broadcastChange('Role', 'deleted', $id);

        return response()->json(['message' => 'Role deleted successfully.']);
    }

    /**
     * Normalize AI model aliases and reject embedding models from role assignments.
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
