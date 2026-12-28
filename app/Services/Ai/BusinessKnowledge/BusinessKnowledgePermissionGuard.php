<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleVersion;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Strict zero-bypass RBAC permission guard for the Business Knowledge & Rules Center.
 *
 * Security invariants:
 * - Always reloads User + Role fresh from DB (`is_active === true`, non-deleted) on every check.
 * - NEVER checks `is_super_admin`, `isSuperAdmin()`, role names, `$user->hasPermission()`,
 *   `$role->hasPermission()`, or `<module>.manage` wildcards.
 * - Evaluates `$role->permissions` directly for verbatim key presence.
 * - Enforces all-or-nothing per-source permissions on every referenced variable source.
 */
class BusinessKnowledgePermissionGuard
{
    public const PERM_VIEW = 'ai.business_knowledge.view';
    public const PERM_USE = 'ai.business_knowledge.use';
    public const PERM_CREATE = 'ai.business_knowledge.create';
    public const PERM_EDIT = 'ai.business_knowledge.edit';
    public const PERM_TEST = 'ai.business_knowledge.test';
    public const PERM_APPROVE = 'ai.business_knowledge.approve';
    public const PERM_ARCHIVE = 'ai.business_knowledge.archive';

    public const ALL_PERMISSIONS = Role::AI_BUSINESS_KNOWLEDGE_PERMISSIONS;

    public const CAPABILITY_MAP = [
        'view' => self::PERM_VIEW,
        'use' => self::PERM_USE,
        'create' => self::PERM_CREATE,
        'edit' => self::PERM_EDIT,
        'test' => self::PERM_TEST,
        'approve' => self::PERM_APPROVE,
        'archive' => self::PERM_ARCHIVE,
    ];

    /**
     * Reload the user with their role fresh from DB and verify both are active and non-deleted.
     */
    public function resolveFreshActiveUser(?User $user): ?User
    {
        if ($user === null) {
            return null;
        }

        $key = $user->getKey();
        if ($key === null) {
            return null;
        }

        /** @var User|null $freshUser */
        $freshUser = User::withTrashed()
            ->with('role')
            ->find($key);

        if ($freshUser === null) {
            return null;
        }

        if (method_exists($freshUser, 'trashed') && $freshUser->trashed()) {
            return null;
        }

        if ($freshUser->is_active !== true) {
            return null;
        }

        $role = $freshUser->role;
        if ($role === null || (method_exists($role, 'trashed') && $role->trashed())) {
            return null;
        }

        return $freshUser;
    }

    /**
     * Strictly verify whether the user's fresh active role explicitly holds ANY
     * of the given verbatim permission keys. Zero Admin / Super Admin or *.manage bypass.
     *
     * @param string|array<int, string> $keys
     */
    public function hasExplicitPermission(User $user, string|array $keys): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return false;
        }

        $candidates = $this->parseKeys($keys);
        if (empty($candidates)) {
            return false;
        }

        $rolePerms = $this->extractCleanPermissions($freshUser->role);
        foreach ($candidates as $perm) {
            if (in_array($perm, $rolePerms, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strictly verify whether the user's fresh active role explicitly holds ALL
     * of the given verbatim permission keys. Zero Admin / Super Admin or *.manage bypass.
     *
     * @param array<int, string> $keys
     */
    public function hasAllExplicitPermissions(User $user, array $keys): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return false;
        }

        $candidates = $this->parseKeys($keys);
        if (empty($candidates)) {
            return false;
        }

        $rolePerms = $this->extractCleanPermissions($freshUser->role);
        foreach ($candidates as $perm) {
            if (!in_array($perm, $rolePerms, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Assert that the user is active and explicitly holds ANY of the given verbatim permission keys.
     *
     * @param string|array<int, string> $keys
     * @throws AuthorizationException
     */
    public function assertPermission(
        ?User $user,
        string|array $keys,
        string $message = 'Forbidden: explicit business knowledge permission required.'
    ): User {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('Forbidden: inactive user or missing role.');
        }

        if (!$this->hasExplicitPermission($freshUser, $keys)) {
            throw new AuthorizationException($message);
        }

        return $freshUser;
    }

    /**
     * Assert that the user is active and explicitly holds ALL of the given verbatim permission keys.
     *
     * @param array<int, string> $keys
     * @throws AuthorizationException
     */
    public function assertAllPermissions(
        ?User $user,
        array $keys,
        string $message = 'Forbidden: explicit business knowledge permissions required.'
    ): User {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('Forbidden: inactive user or missing role.');
        }

        if (!$this->hasAllExplicitPermissions($freshUser, $keys)) {
            throw new AuthorizationException($message);
        }

        return $freshUser;
    }

    /**
     * Return UI capability flags (`view`, `use`, `create`, `edit`, `test`, `approve`, `archive`)
     * plus the raw verbatim permission map (`raw`) evaluated from the fresh DB role.
     *
     * @return array<string, mixed>
     */
    public function permissionsMapForUser(?User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        $role = $freshUser?->role;
        $rolePerms = $role !== null ? $this->extractCleanPermissions($role) : [];

        $raw = [];
        foreach (self::ALL_PERMISSIONS as $perm) {
            $raw[$perm] = $role !== null && in_array($perm, $rolePerms, true);
        }

        $map = [];
        foreach (self::CAPABILITY_MAP as $capability => $permKey) {
            $map[$capability] = $raw[$permKey] ?? false;
        }
        $map['raw'] = $raw;

        return $map;
    }

    /**
     * Verify ALL distinct `source_key`s referenced in `$version->variables` against the user's
     * fresh DB role permissions (all-or-nothing, zero Admin / Super Admin / *.manage bypass).
     *
     * @return array{
     *     allowed: bool,
     *     user_active: bool,
     *     checked_sources: array<int, string>,
     *     required_permissions: array<int, string>,
     *     missing_sources: array<int, string>,
     *     missing_permissions: array<int, string>
     * }
     */
    public function canAccessRuleSources(
        User $user,
        AiBusinessRuleVersion $version,
        BusinessKnowledgeSourceRegistry $registry
    ): array {
        $freshUser = $this->resolveFreshActiveUser($user);
        $rolePerms = ($freshUser !== null && $freshUser->role !== null)
            ? $this->extractCleanPermissions($freshUser->role)
            : [];
        $userActive = $freshUser !== null && $freshUser->role !== null;

        $variables = is_array($version->variables) ? $version->variables : [];
        $sourceKeys = [];
        $hasMalformedSource = false;

        foreach ($variables as $variable) {
            if (!is_array($variable)) {
                $hasMalformedSource = true;
                continue;
            }
            $sourceKey = trim((string) ($variable['source_key'] ?? ''));
            if ($sourceKey === '') {
                $hasMalformedSource = true;
                continue;
            }
            $sourceKeys[] = $sourceKey;
        }

        $sourceKeys = array_values(array_unique($sourceKeys));

        $requiredPermissions = [];
        $missingSources = [];
        $missingPermissions = [];

        if ($hasMalformedSource || empty($sourceKeys)) {
            return [
                'allowed' => false,
                'user_active' => $userActive,
                'checked_sources' => $sourceKeys,
                'required_permissions' => [],
                'missing_sources' => ['__invalid_source__'],
                'missing_permissions' => [],
            ];
        }

        foreach ($sourceKeys as $sourceKey) {
            if (!$registry->hasSource($sourceKey)) {
                $missingSources[] = $sourceKey;
                continue;
            }

            $sourcePerms = $registry->requiredPermissionsForSource($sourceKey);
            if (empty($sourcePerms)) {
                $missingSources[] = $sourceKey;
                continue;
            }

            $sourceMissingPerm = false;
            foreach ($sourcePerms as $perm) {
                $requiredPermissions[] = $perm;
                if (!$userActive || !in_array($perm, $rolePerms, true)) {
                    $missingPermissions[] = $perm;
                    $sourceMissingPerm = true;
                }
            }

            if ($sourceMissingPerm) {
                $missingSources[] = $sourceKey;
            }
        }

        $requiredPermissions = array_values(array_unique($requiredPermissions));
        $missingSources = array_values(array_unique($missingSources));
        $missingPermissions = array_values(array_unique($missingPermissions));

        return [
            'allowed' => $userActive && empty($missingSources) && empty($missingPermissions),
            'user_active' => $userActive,
            'checked_sources' => $sourceKeys,
            'required_permissions' => $requiredPermissions,
            'missing_sources' => $missingSources,
            'missing_permissions' => $missingPermissions,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function extractCleanPermissions(Role $role): array
    {
        $rawPerms = is_array($role->permissions) ? $role->permissions : [];
        if (empty($rawPerms)) {
            return [];
        }

        $perms = [];
        foreach ($rawPerms as $entry) {
            if (is_string($entry)) {
                $trimmed = trim($entry);
                if ($trimmed !== '') {
                    $perms[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($perms));
    }

    /**
     * @param string|array<int, string> $keys
     * @return array<int, string>
     */
    private function parseKeys(string|array $keys): array
    {
        $list = is_array($keys) ? $keys : explode('|', $keys);
        $out = [];

        foreach ($list as $item) {
            foreach (explode('|', (string) $item) as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $out[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($out));
    }
}
