<?php

namespace App\Services\Charges;

use App\Models\Charge;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Strict zero-bypass RBAC permission guard for Stage 8A Charge Reminders.
 *
 * Mirrors StockLotPermissionGuard:
 * - Always reloads the user and role fresh from DB so revocations, deactivations,
 *   soft-deletes, or role swaps take immediate effect.
 * - NEVER checks `is_super_admin`, `isSuperAdmin()`, role names, `$user->hasPermission()`,
 *   or `$role->hasPermission()`.
 * - Checks `$role->permissions` directly for verbatim key presence.
 */
class ChargeReminderPermissionGuard
{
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
     * of the given verbatim permission keys (pipe-separated string or array of strings).
     * Zero Admin / Super Admin bypass.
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
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $candidates = $this->parseKeys($keys);
        if (empty($candidates)) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        if ($requireAll) {
            foreach ($candidates as $perm) {
                if (!$this->roleHasVerbatimKey($freshUser->role, $perm)) {
                    $required = implode(', ', $candidates);
                    throw new AuthorizationException(
                        "You do not have explicit permission ({$required}) to perform this action."
                    );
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
        throw new AuthorizationException(
            "You do not have explicit permission ({$required}) to perform this action."
        );
    }

    /**
     * Re-verify fresh owner eligibility and explicit `charges.view` permission immediately before delivery.
     *
     * @return array{eligible: bool, user: ?User, suppressed_reason: ?string}
     */
    public function checkDeliveryEligibility(int $userId, Charge $charge): array
    {
        if ($charge->trashed()) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'charge_trashed',
            ];
        }

        if ($userId <= 0) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'user_missing_or_trashed',
            ];
        }

        /** @var User|null $freshUser */
        $freshUser = User::withTrashed()
            ->with('role')
            ->find($userId);

        if ($freshUser === null || (method_exists($freshUser, 'trashed') && $freshUser->trashed())) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'user_missing_or_trashed',
            ];
        }

        if ($freshUser->is_active === false || !(bool) $freshUser->is_active) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'user_inactive',
            ];
        }

        $role = $freshUser->role;
        if ($role === null || (method_exists($role, 'trashed') && $role->trashed())) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'role_missing_or_trashed',
            ];
        }

        if (!$this->roleHasVerbatimKey($role, 'charges.view')) {
            return [
                'eligible' => false,
                'user' => null,
                'suppressed_reason' => 'missing_permission:charges.view',
            ];
        }

        return [
            'eligible' => true,
            'user' => $freshUser,
            'suppressed_reason' => null,
        ];
    }

    private function roleHasVerbatimKey(Role $role, string $permission): bool
    {
        $cleanPermission = trim($permission);
        if ($cleanPermission === '') {
            return false;
        }

        $rawPerms = is_array($role->permissions) ? $role->permissions : [];
        if (empty($rawPerms)) {
            return false;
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

        return in_array($cleanPermission, $perms, true);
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
