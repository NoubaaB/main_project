<?php

namespace App\Services\Kpi;

use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Strict zero-bypass RBAC permission guard for Stage 9B KPI Dashboard.
 *
 * Mirrors AccountingFecPermissionGuard:
 * - Always reloads the user and role fresh from DB at action time so revocations,
 *   deactivations, soft-deletes, or role swaps take immediate effect.
 * - NEVER checks `is_super_admin`, `isSuperAdmin()`, role names, `$user->hasPermission()`,
 *   `$role->hasPermission()`, or wildcard `<module>.manage`.
 * - Checks `$role->permissions` directly for verbatim key presence.
 */
class KpiPermissionGuard
{
    public const PERM_DASHBOARD_VIEW = 'dashboard.view';

    /**
     * Reload the user with their role fresh from DB and verify both are active and not trashed.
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

        if ($freshUser->is_active === false || !(bool) $freshUser->is_active) {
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
     * of the given verbatim permission keys. Zero Admin / Super Admin bypass.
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

        foreach ($candidates as $perm) {
            if ($this->roleHasVerbatimKey($freshUser->role, $perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Strictly verify whether the user's fresh active role explicitly holds ALL
     * of the given verbatim permission keys. Zero Admin / Super Admin bypass.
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

        foreach ($candidates as $perm) {
            if (!$this->roleHasVerbatimKey($freshUser->role, $perm)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Assert that the user explicitly holds at least one (or all when $requireAll=true)
     * of the required verbatim permission keys. Throws AuthorizationException (HTTP 403) on denial.
     *
     * @param string|array<int, string> $keys
     * @throws AuthorizationException
     */
    public function assertPermission(?User $user, string|array $keys, bool $requireAll = false): User
    {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('Forbidden: inactive user or missing role.');
        }

        $candidates = $this->parseKeys($keys);
        if (empty($candidates)) {
            throw new AuthorizationException('Forbidden: explicit permission required.');
        }

        if ($requireAll) {
            foreach ($candidates as $perm) {
                if (!$this->roleHasVerbatimKey($freshUser->role, $perm)) {
                    $required = implode(', ', $candidates);
                    throw new AuthorizationException("Explicit permission required ({$required}).");
                }
            }

            return $freshUser;
        }

        foreach ($candidates as $perm) {
            if ($this->roleHasVerbatimKey($freshUser->role, $perm)) {
                return $freshUser;
            }
        }

        $required = implode('|', $candidates);
        throw new AuthorizationException("Explicit permission required ({$required}).");
    }

    /**
     * Return a capability map for UI gating, evaluated strictly from fresh explicit role keys.
     *
     * @return array<string, bool>
     */
    public function permissionsMapForUser(?User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        $role = $freshUser?->role;

        $map = [];
        foreach (KpiCatalogRegistry::ALL_PERMISSION_KEYS as $perm) {
            $map[$perm] = $role !== null && $this->roleHasVerbatimKey($role, $perm);
        }

        return $map;
    }

    /**
     * Return sorted unique verbatim explicit permissions held by the fresh active user's role.
     *
     * @return array<int, string>
     */
    public function sortedExplicitPermissions(?User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return [];
        }

        return $this->extractCleanPermissions($freshUser->role);
    }

    /**
     * Check verbatim key presence on a Role instance without triggering any bypass.
     */
    private function roleHasVerbatimKey(Role $role, string $permission): bool
    {
        $cleanPermission = trim($permission);
        if ($cleanPermission === '') {
            return false;
        }

        return in_array($cleanPermission, $this->extractCleanPermissions($role), true);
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

        $perms = array_values(array_unique($perms));
        sort($perms, SORT_STRING);

        return $perms;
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
