<?php

namespace App\Services\Ai\ImageExtraction;

use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Strict zero-bypass RBAC permission guard for AI Image Analysis & Interactive Form-Extraction-to-Save.
 *
 * Security invariants:
 * - Always reloads the user and role fresh from DB (including trashed check) so revocations,
 *   deactivations, soft-deletes, or role swaps take immediate effect.
 * - NEVER checks `is_super_admin`, `isSuperAdmin()`, role names, `$user->hasPermission()`,
 *   or `$role->hasPermission()`.
 * - Checks `$role->permissions` directly for verbatim key presence OR same-module `<module>.manage` expansion.
 */
class ImageExtractionPermissionGuard
{
    public const PERM_AI_VIEW = 'ai_prompt.view';

    public const MODULE_CHARGES = 'charges';
    public const MODULE_SHIPPINGS = 'shippings';
    public const MODULE_PRODUCTION = 'production';
    public const MODULE_FORTNIGHT = 'fortnight';
    public const MODULE_SUPPLIER_INVOICES = 'supplier_invoices';
    public const MODULE_CLIENT_INVOICES = 'client_invoices';
    public const MODULE_SUPPLIER_PAYMENTS = 'supplier_payments';
    public const MODULE_CLIENT_PAYMENTS = 'client_payments';

    /** @var array<int, string> */
    public const MODULE_KEYS = [
        self::MODULE_CHARGES,
        self::MODULE_SHIPPINGS,
        self::MODULE_PRODUCTION,
        self::MODULE_FORTNIGHT,
        self::MODULE_SUPPLIER_INVOICES,
        self::MODULE_CLIENT_INVOICES,
        self::MODULE_SUPPLIER_PAYMENTS,
        self::MODULE_CLIENT_PAYMENTS,
    ];

    /**
     * Required create permissions per module (user must satisfy ANY key in the list).
     *
     * @var array<string, array<int, string>>
     */
    public const CREATE_PERMISSIONS = [
        self::MODULE_CHARGES => ['charges.create'],
        self::MODULE_SHIPPINGS => ['shippings.create'],
        self::MODULE_PRODUCTION => ['production.create'],
        self::MODULE_FORTNIGHT => ['workforce.create', 'workforce.fortnight'],
        self::MODULE_SUPPLIER_INVOICES => ['supplier_invoices.create'],
        self::MODULE_CLIENT_INVOICES => ['client_invoices.create'],
        self::MODULE_SUPPLIER_PAYMENTS => ['supplier_invoices.settlement', 'supplier_invoices.create'],
        self::MODULE_CLIENT_PAYMENTS => ['client_invoices.settlement', 'client_invoices.create'],
    ];

    /**
     * Required view permissions per module (user must satisfy ANY key in the list).
     *
     * @var array<string, array<int, string>>
     */
    public const VIEW_PERMISSIONS = [
        self::MODULE_CHARGES => ['charges.view'],
        self::MODULE_SHIPPINGS => ['shippings.view'],
        self::MODULE_PRODUCTION => ['production.view'],
        self::MODULE_FORTNIGHT => ['workforce.view', 'workforce.fortnight'],
        self::MODULE_SUPPLIER_INVOICES => ['supplier_invoices.view'],
        self::MODULE_CLIENT_INVOICES => ['client_invoices.view'],
        self::MODULE_SUPPLIER_PAYMENTS => ['supplier_invoices.settlement', 'supplier_invoices.view'],
        self::MODULE_CLIENT_PAYMENTS => ['client_invoices.settlement', 'client_invoices.view'],
    ];

    /**
     * Normalize module aliases into one of the 8 locked canonical module keys.
     */
    public function normalizeModuleKey(?string $module): ?string
    {
        $clean = strtolower(trim((string) ($module ?? '')));
        $clean = str_replace(['-', ' '], '_', $clean);

        return match ($clean) {
            'charge', 'charges', 'achat', 'achats', 'reception', 'receptions' => self::MODULE_CHARGES,
            'shipping', 'shippings', 'shipment', 'shipments', 'livraison', 'livraisons', 'vente', 'ventes' => self::MODULE_SHIPPINGS,
            'production', 'productions' => self::MODULE_PRODUCTION,
            'fortnight', 'fortnights', 'fortnight_activity', 'fortnight_activities', 'workforce', 'quinzaine', 'pointage' => self::MODULE_FORTNIGHT,
            'supplier_invoice', 'supplier_invoices', 'facture_fournisseur' => self::MODULE_SUPPLIER_INVOICES,
            'client_invoice', 'client_invoices', 'facture_client' => self::MODULE_CLIENT_INVOICES,
            'supplier_payment', 'supplier_payments', 'supplier_settlement', 'reglement_fournisseur' => self::MODULE_SUPPLIER_PAYMENTS,
            'client_payment', 'client_payments', 'client_settlement', 'reglement_client' => self::MODULE_CLIENT_PAYMENTS,
            default => null,
        };
    }

    /**
     * Reload user + role fresh from DB and verify neither is missing, soft-deleted, or inactive.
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
            ->with(['role' => static function ($query): void {
                if (method_exists($query, 'withTrashed')) {
                    $query->withTrashed();
                }
            }])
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
     * Check whether the user's fresh active role holds ANY of the requested permission keys
     * via verbatim presence OR same-module `<module>.manage` expansion.
     * ZERO `is_super_admin` or role-name bypass.
     *
     * @param string|array<int, string> $keys
     */
    public function hasModulePermission(User $user, string|array $keys): bool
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
            if ($this->roleHasPermissionKey($freshUser->role, $perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assert that the user is fresh, active, and explicitly holds `ai.chat.view` or `ai_prompt.view`
     * (zero Super Admin / wildcard bypass).
     *
     * @throws AuthorizationException
     */
    public function assertAiAccess(?User $user): User
    {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('You do not have permission to access the AI assistant.');
        }

        if (
            !$this->roleHasPermissionKey($freshUser->role, AiSegmentPermissionGuard::PERM_CHAT_VIEW)
            && !$this->roleHasPermissionKey($freshUser->role, self::PERM_AI_VIEW)
        ) {
            throw new AuthorizationException('You do not have explicit permission (ai.chat.view) to access the AI assistant.');
        }

        return $freshUser;
    }

    /**
     * Assert that the user is fresh, active, and holds the required create permission for the target module.
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function assertModuleCreatePermission(?User $user, string $module): User
    {
        $canonical = $this->normalizeModuleKey($module);
        if ($canonical === null) {
            throw new InvalidArgumentException("Unsupported image extraction module '{$module}'.");
        }

        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $required = self::CREATE_PERMISSIONS[$canonical];
        foreach ($required as $perm) {
            if ($this->roleHasPermissionKey($freshUser->role, $perm)) {
                return $freshUser;
            }
        }

        throw new AuthorizationException(
            'Missing required permission (' . implode(' or ', $required) . ") to create records in module '{$canonical}'."
        );
    }

    /**
     * Assert that the user can either view or create records in the given module (for reference option catalogs).
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function assertModuleReadOrCreatePermission(?User $user, string $module): User
    {
        $canonical = $this->normalizeModuleKey($module);
        if ($canonical === null) {
            throw new InvalidArgumentException("Unsupported image extraction module '{$module}'.");
        }

        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('You do not have permission to view reference options for this module.');
        }

        $allowedKeys = array_values(array_unique(array_merge(
            self::CREATE_PERMISSIONS[$canonical],
            self::VIEW_PERMISSIONS[$canonical]
        )));

        foreach ($allowedKeys as $perm) {
            if ($this->roleHasPermissionKey($freshUser->role, $perm)) {
                return $freshUser;
            }
        }

        throw new AuthorizationException(
            'Missing required permission (' . implode(' or ', $allowedKeys) . ") to access module '{$canonical}' options."
        );
    }

    public function canCreateModule(User $user, string $module): bool
    {
        $canonical = $this->normalizeModuleKey($module);
        if ($canonical === null) {
            return false;
        }

        return $this->hasModulePermission($user, self::CREATE_PERMISSIONS[$canonical]);
    }

    public function canViewModule(User $user, string $module): bool
    {
        $canonical = $this->normalizeModuleKey($module);
        if ($canonical === null) {
            return false;
        }

        return $this->hasModulePermission($user, self::VIEW_PERMISSIONS[$canonical]);
    }

    /**
     * Return all module keys the user is authorized to create (or view when $includeViewOnly = true).
     *
     * @return array<int, string>
     */
    public function getAuthorizedModulesForUser(User $user, bool $includeViewOnly = false): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return [];
        }

        $authorized = [];
        foreach (self::MODULE_KEYS as $module) {
            $keys = $includeViewOnly
                ? array_values(array_unique(array_merge(self::CREATE_PERMISSIONS[$module], self::VIEW_PERMISSIONS[$module])))
                : self::CREATE_PERMISSIONS[$module];

            foreach ($keys as $perm) {
                if ($this->roleHasPermissionKey($freshUser->role, $perm)) {
                    $authorized[] = $module;
                    break;
                }
            }
        }

        return $authorized;
    }

    /**
     * @return array<int, string>
     */
    public function getCreatePermissionsForModule(string $module): array
    {
        $canonical = $this->normalizeModuleKey($module);

        return $canonical !== null ? self::CREATE_PERMISSIONS[$canonical] : [];
    }

    /**
     * @return array<int, string>
     */
    public function getViewPermissionsForModule(string $module): array
    {
        $canonical = $this->normalizeModuleKey($module);

        return $canonical !== null ? self::VIEW_PERMISSIONS[$canonical] : [];
    }

    /**
     * Direct inspection of `$role->permissions` with verbatim key match OR same-module `<module>.manage` expansion.
     * NEVER checks `is_super_admin`, role name, or `$role->hasPermission()`.
     */
    private function roleHasPermissionKey(Role $role, string $permission): bool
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

        if (in_array($cleanPermission, $perms, true)) {
            return true;
        }

        // Same-module `<module>.manage` expansion (except explicit opt-in permissions)
        if (!Role::isExplicitOptInPermission($cleanPermission) && str_contains($cleanPermission, '.')) {
            $prefix = explode('.', $cleanPermission, 2)[0];
            $manageKey = $prefix . '.manage';
            if ($cleanPermission !== $manageKey && in_array($manageKey, $perms, true)) {
                return true;
            }
        }

        return false;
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
