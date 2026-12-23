<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Role;
use App\Models\User;

/**
 * Strict opt-in RBAC & kill-switch guard for Stage 4A AI Mutation Foundation.
 *
 * Security invariants:
 * - ZERO is_super_admin bypass for any `ai.mutations.*` permission.
 * - ZERO `ai_prompt.view` bypass.
 * - ZERO `ai.mutations.manage` wildcard bypass.
 * - Kill switch (`config('ai_mutations.enabled')`) blocks both new proposals AND pending confirmations.
 */
class AiMutationPermissionGuard
{
    public const PROHIBITED_DEFAULT_OPERATIONS = [
        'hard_delete',
        'raw_sql',
        'generic_eloquent',
    ];

    public function isKillSwitchEnabled(): bool
    {
        return (bool) config('ai_mutations.enabled', false);
    }

    public function isExecutionGloballyAllowed(): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        return (bool) config('ai_mutations.execution_allowed', false);
    }

    public function isExecutionAllowedInCurrentStage(?string $moduleKey = null): bool
    {
        if (!$this->isKillSwitchEnabled() || !$this->isExecutionGloballyAllowed()) {
            return false;
        }

        $allowedModules = array_values(array_filter(
            array_map('strval', (array) config('ai_mutations.allowed_modules', [])),
            static fn (string $m): bool => trim($m) !== ''
        ));

        if (empty($allowedModules)) {
            return false;
        }

        if ($moduleKey === null) {
            return true;
        }

        return in_array(trim($moduleKey), $allowedModules, true);
    }

    /**
     * Check whether the user holds an explicit opt-in AI mutation permission.
     * Super-admin, ai_prompt.view, and wildcard flags NEVER bypass this check.
     */
    public function hasMutationPermission(User $user, string $permission): bool
    {
        $cleanPermission = trim($permission);
        if ($cleanPermission === '') {
            return false;
        }

        $freshUser = $this->refreshUser($user);
        if (!$freshUser || $freshUser->is_active === false || !$freshUser->role) {
            return false;
        }

        if (!Role::isExplicitOptInPermission($cleanPermission)) {
            return false;
        }

        $rolePermissions = $freshUser->role->permissions ?? [];
        if (!is_array($rolePermissions)) {
            return false;
        }

        return in_array($cleanPermission, $rolePermissions, true);
    }

    /**
     * Check whether a proposal operation type is strictly prohibited.
     */
    public function isProhibitedOperation(string $operationType): bool
    {
        $normalized = strtolower(trim($operationType));
        if ($normalized === '') {
            return false;
        }

        $prohibited = config('ai_mutations.prohibited_operations', self::PROHIBITED_DEFAULT_OPERATIONS);
        if (!is_array($prohibited) || empty($prohibited)) {
            $prohibited = self::PROHIBITED_DEFAULT_OPERATIONS;
        }

        $normalizedList = array_map(
            static fn ($op): string => strtolower(trim((string) $op)),
            $prohibited
        );

        return in_array($normalized, $normalizedList, true);
    }

    /**
     * Evaluate whether a user can propose a mutation draft.
     *
     * @param array<string, mixed> $options
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   code: string,
     *   missing_permissions: array<int, string>,
     *   checked_permissions: array<int, string>
     * }
     */
    public function canPropose(User $user, array $options = []): array
    {
        if (!$this->isKillSwitchEnabled()) {
            return [
                'allowed' => false,
                'reason' => 'AI mutations are disabled by the global kill switch.',
                'code' => 'kill_switch_disabled',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $operationType = strtolower(trim((string) ($options['operation_type'] ?? '')));
        if ($this->isProhibitedOperation($operationType)) {
            return [
                'allowed' => false,
                'reason' => "Operation type '{$operationType}' is strictly prohibited.",
                'code' => 'prohibited_operation_blocked',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $freshUser = $this->refreshUser($user);
        if (!$freshUser || $freshUser->is_active === false) {
            return [
                'allowed' => false,
                'reason' => 'User account is inactive.',
                'code' => 'inactive_user',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$freshUser->role) {
            return [
                'allowed' => false,
                'reason' => 'User has no assigned role.',
                'code' => 'missing_role',
                'missing_permissions' => ['ai.mutations.propose'],
                'checked_permissions' => ['ai.mutations.propose'],
            ];
        }

        $targetCount = max(0, (int) ($options['target_count'] ?? 1));
        $isBulk = (bool) ($options['is_bulk'] ?? false) || $targetCount > 1;
        $riskLevel = strtolower(trim((string) ($options['risk_level'] ?? 'medium')));
        $threshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $isHighImpact = $riskLevel === AiMutationProposal::RISK_HIGH || $targetCount > $threshold;
        $isDelete = $this->isDeleteOperation($operationType);

        $checked = ['ai.mutations.propose'];
        if ($isBulk) {
            $checked[] = 'ai.mutations.bulk';
        }
        if ($isHighImpact) {
            $checked[] = 'ai.mutations.high_impact';
        }
        if ($isDelete) {
            $checked[] = 'ai.mutations.delete';
        }

        $modulePerms = $this->normalizePermissionList((array) ($options['required_permissions'] ?? []));
        $checked = array_values(array_unique(array_merge($checked, $modulePerms)));

        $missing = [];
        foreach ($checked as $perm) {
            if (!$this->userSatisfiesPermission($freshUser, $perm)) {
                $missing[] = $perm;
            }
        }

        if (!empty($missing)) {
            return [
                'allowed' => false,
                'reason' => 'Missing required permission(s): ' . implode(', ', $missing) . '.',
                'code' => 'missing_permissions',
                'missing_permissions' => $missing,
                'checked_permissions' => $checked,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'code' => 'ok',
            'missing_permissions' => [],
            'checked_permissions' => $checked,
        ];
    }

    /**
     * Evaluate whether a user can confirm a staged mutation proposal.
     * Checks kill switch FIRST so disabling blocks pending confirmations too.
     *
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   code: string,
     *   missing_permissions: array<int, string>,
     *   checked_permissions: array<int, string>
     * }
     */
    public function canConfirm(User $user, AiMutationProposal $proposal): array
    {
        if (!$this->isKillSwitchEnabled()) {
            return [
                'allowed' => false,
                'reason' => 'AI mutations are disabled by the global kill switch.',
                'code' => 'kill_switch_disabled',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if ((int) $proposal->user_id !== (int) $user->id) {
            return [
                'allowed' => false,
                'reason' => 'Proposal does not belong to the authenticated user.',
                'code' => 'ownership_mismatch',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $freshUser = $this->refreshUser($user);
        if (!$freshUser || $freshUser->is_active === false) {
            return [
                'allowed' => false,
                'reason' => 'User account is inactive.',
                'code' => 'inactive_user',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$freshUser->role) {
            return [
                'allowed' => false,
                'reason' => 'User has no assigned role.',
                'code' => 'missing_role',
                'missing_permissions' => ['ai.mutations.execute'],
                'checked_permissions' => ['ai.mutations.execute'],
            ];
        }

        if ($proposal->isExpired()) {
            return [
                'allowed' => false,
                'reason' => 'Proposal has expired.',
                'code' => 'proposal_expired',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$proposal->verifyIntegrity()) {
            return [
                'allowed' => false,
                'reason' => 'Proposal integrity verification failed.',
                'code' => 'hash_mismatch',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $operationType = strtolower(trim((string) $proposal->operation_type));
        if ($this->isProhibitedOperation($operationType)) {
            return [
                'allowed' => false,
                'reason' => "Operation type '{$operationType}' is strictly prohibited.",
                'code' => 'prohibited_operation_blocked',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $targetCount = max(0, (int) $proposal->target_count);
        $isBulk = (bool) $proposal->is_bulk || $targetCount > 1;
        $riskLevel = strtolower(trim((string) $proposal->risk_level));
        $threshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $isHighImpact = $riskLevel === AiMutationProposal::RISK_HIGH || $targetCount > $threshold;
        $isDelete = $this->isDeleteOperation($operationType);

        $checked = ['ai.mutations.execute'];
        if ($isBulk) {
            $checked[] = 'ai.mutations.bulk';
        }
        if ($isHighImpact) {
            $checked[] = 'ai.mutations.high_impact';
        }
        if ($isDelete) {
            $checked[] = 'ai.mutations.delete';
        }

        $modulePerms = $this->normalizePermissionList((array) ($proposal->required_permissions ?? []));
        $checked = array_values(array_unique(array_merge($checked, $modulePerms)));

        $missing = [];
        foreach ($checked as $perm) {
            if (!$this->userSatisfiesPermission($freshUser, $perm)) {
                $missing[] = $perm;
            }
        }

        if (!empty($missing)) {
            return [
                'allowed' => false,
                'reason' => 'Missing required permission(s): ' . implode(', ', $missing) . '.',
                'code' => 'missing_permissions',
                'missing_permissions' => $missing,
                'checked_permissions' => $checked,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'code' => 'ok',
            'missing_permissions' => [],
            'checked_permissions' => $checked,
        ];
    }

    /**
     * Evaluate whether a user can execute an allowlisted, confirmed proposal.
     * Always refreshes the user and role from DB so revoked permissions take effect immediately.
     *
     * @return array{
     *   allowed: bool,
     *   status: int,
     *   code: string,
     *   reason: ?string,
     *   missing_permissions: array<int, string>,
     *   checked_permissions: array<int, string>
     * }
     */
    public function canExecute(User $user, AiMutationProposal $proposal): array
    {
        if (!$this->isKillSwitchEnabled()) {
            return [
                'allowed' => false,
                'status' => 423,
                'code' => 'kill_switch_blocked',
                'reason' => 'AI mutations are disabled by the global kill switch.',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$this->isExecutionGloballyAllowed()) {
            $reason = app()->environment('production')
                ? 'AI mutation execution is blocked in production environment (execution_allowed is disabled).'
                : 'AI mutation execution is disabled (config ai_mutations.execution_allowed is false).';

            return [
                'allowed' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'reason' => $reason,
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $moduleKey = trim((string) $proposal->module_key);
        $actionName = trim((string) $proposal->action_name);
        $domainService = trim((string) $proposal->domain_service);
        $allowedModules = array_values(array_filter(
            array_map('strval', (array) config('ai_mutations.allowed_modules', [])),
            static fn (string $m): bool => trim($m) !== ''
        ));

        if (
            !$proposal->executable
            || !in_array($moduleKey, $allowedModules, true)
            || !AiMutationCatalogRegistry::isAllowlistedProposal($moduleKey, $actionName, $domainService)
        ) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'scope_violation_blocked',
                'reason' => "Proposal '{$moduleKey}.{$actionName}' is not allowlisted for execution in the current stage.",
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if ((int) $proposal->user_id !== (int) $user->id) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'ownership_mismatch',
                'reason' => 'Proposal does not belong to the authenticated user.',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $freshUser = $this->refreshUser($user);

        if (!$freshUser || $freshUser->is_active === false) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'inactive_user',
                'reason' => 'User account is inactive.',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$freshUser->role) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'missing_role',
                'reason' => 'User has no assigned role.',
                'missing_permissions' => ['ai.mutations.execute'],
                'checked_permissions' => ['ai.mutations.execute'],
            ];
        }

        if ($proposal->isExpired()) {
            return [
                'allowed' => false,
                'status' => 409,
                'code' => 'execution_expired',
                'reason' => 'Proposal confirmation window has expired.',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        if (!$proposal->verifyIntegrity()) {
            return [
                'allowed' => false,
                'status' => 409,
                'code' => 'hash_mismatch',
                'reason' => 'Proposal integrity verification failed.',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $operationType = strtolower(trim((string) $proposal->operation_type));
        if ($this->isProhibitedOperation($operationType)) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'prohibited_operation_blocked',
                'reason' => "Operation type '{$operationType}' is strictly prohibited.",
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $targetCount = max(0, (int) $proposal->target_count);
        $isBulk = (bool) $proposal->is_bulk || $targetCount > 1;
        $riskLevel = strtolower(trim((string) $proposal->risk_level));
        $threshold = (int) config('ai_mutations.high_impact_row_threshold', 10);
        $isHighImpact = $riskLevel === AiMutationProposal::RISK_HIGH || $targetCount > $threshold;
        $isDelete = $this->isDeleteOperation($operationType);

        $checked = ['ai.mutations.execute'];
        if ($isBulk) {
            $checked[] = 'ai.mutations.bulk';
        }
        if ($isHighImpact) {
            $checked[] = 'ai.mutations.high_impact';
        }
        if ($isDelete) {
            $checked[] = 'ai.mutations.delete';
        }

        $catalogPerms = AiMutationCatalogRegistry::resolveRequiredPermissions(
            $moduleKey,
            $actionName,
            is_array($proposal->normalized_payload) ? $proposal->normalized_payload : []
        );
        $storedPerms = $this->normalizePermissionList((array) ($proposal->required_permissions ?? []));
        $checked = array_values(array_unique(array_merge($checked, $catalogPerms, $storedPerms)));

        $missing = [];
        foreach ($checked as $perm) {
            if (!$this->userSatisfiesPermission($freshUser, $perm)) {
                $missing[] = $perm;
            }
        }

        if (!empty($missing)) {
            return [
                'allowed' => false,
                'status' => 403,
                'code' => 'execution_denied',
                'reason' => 'Missing required execution permission(s): ' . implode(', ', $missing) . '.',
                'missing_permissions' => $missing,
                'checked_permissions' => $checked,
            ];
        }

        return [
            'allowed' => true,
            'status' => 200,
            'code' => 'ok',
            'reason' => null,
            'missing_permissions' => [],
            'checked_permissions' => $checked,
        ];
    }

    public function canViewAllAuditLogs(User $user): bool
    {
        return $this->hasMutationPermission($user, 'ai.mutations.view_audit');
    }

    /**
     * Return explicit opt-in mutation permission flags for UI status reporting.
     *
     * @return array<string, bool>
     */
    public function getPermissionSummary(User $user): array
    {
        return [
            'propose' => $this->hasMutationPermission($user, 'ai.mutations.propose'),
            'execute' => $this->hasMutationPermission($user, 'ai.mutations.execute'),
            'bulk' => $this->hasMutationPermission($user, 'ai.mutations.bulk'),
            'high_impact' => $this->hasMutationPermission($user, 'ai.mutations.high_impact'),
            'delete' => $this->hasMutationPermission($user, 'ai.mutations.delete'),
            'view_audit' => $this->hasMutationPermission($user, 'ai.mutations.view_audit'),
        ];
    }

    /**
     * Compute a deterministic fingerprint of the actor's active role and explicit mutation permissions.
     */
    public function computePermissionFingerprint(User $user): string
    {
        $freshUser = $this->refreshUser($user);

        if (!$freshUser) {
            $payload = [
                'user_id' => $user->id,
                'is_active' => false,
                'role_id' => null,
                'is_super_admin' => false,
                'mutation_permissions' => [
                    'propose' => false,
                    'execute' => false,
                    'bulk' => false,
                    'high_impact' => false,
                    'delete' => false,
                    'view_audit' => false,
                ],
                'role_permissions' => [],
            ];

            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

            return hash('sha256', $json);
        }

        $rolePerms = is_array($freshUser->role?->permissions) ? $freshUser->role->permissions : [];
        sort($rolePerms, SORT_STRING);

        $payload = [
            'user_id' => $freshUser->id,
            'is_active' => $freshUser->is_active !== false,
            'role_id' => $freshUser->role_id,
            'is_super_admin' => (bool) ($freshUser->role?->is_super_admin ?? false),
            'mutation_permissions' => $this->getPermissionSummary($freshUser),
            'role_permissions' => array_values($rolePerms),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return hash('sha256', $json);
    }

    /**
     * Resolve an active, non-trashed user with a freshly loaded role from DB.
     */
    public function resolveActiveUser(User $user): ?User
    {
        return $this->refreshUser($user);
    }

    private function refreshUser(User $user): ?User
    {
        $key = $user->getKey();
        if (!$user->exists || $key === null) {
            return null;
        }

        /** @var User|null $fresh */
        $fresh = User::withTrashed()->with('role')->find($key);
        if (!$fresh || $fresh->trashed() || $fresh->is_active === false) {
            return null;
        }

        $user = $fresh;

        return $user;
    }

    private function userSatisfiesPermission(User $user, string $permission): bool
    {
        if (Role::isExplicitOptInPermission($permission)) {
            return $this->hasMutationPermission($user, $permission);
        }

        return $user->hasPermission($permission);
    }

    private function isDeleteOperation(string $operationType): bool
    {
        return str_starts_with($operationType, 'soft_delete')
            || str_starts_with($operationType, 'delete')
            || $operationType === 'restore';
    }

    /**
     * @param array<int|string, mixed> $permissions
     * @return array<int, string>
     */
    private function normalizePermissionList(array $permissions): array
    {
        $clean = [];
        foreach ($permissions as $perm) {
            $trimmed = trim((string) $perm);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return array_values(array_unique($clean));
    }
}
