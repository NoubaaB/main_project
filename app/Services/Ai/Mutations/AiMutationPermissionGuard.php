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

    public function isExecutionAllowedInCurrentStage(): bool
    {
        return (bool) config('ai_mutations.execution_allowed', false);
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

        if ($user->is_active === false) {
            return false;
        }

        $user->loadMissing('role');
        if (!$user->role) {
            return false;
        }

        if (!Role::isExplicitOptInPermission($cleanPermission)) {
            return false;
        }

        $rolePermissions = $user->role->permissions ?? [];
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

        if ($user->is_active === false) {
            return [
                'allowed' => false,
                'reason' => 'User account is inactive.',
                'code' => 'inactive_user',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $user->loadMissing('role');
        if (!$user->role) {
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
            if (!$this->userSatisfiesPermission($user, $perm)) {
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

        if ($user->is_active === false) {
            return [
                'allowed' => false,
                'reason' => 'User account is inactive.',
                'code' => 'inactive_user',
                'missing_permissions' => [],
                'checked_permissions' => [],
            ];
        }

        $user->loadMissing('role');
        if (!$user->role) {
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
            if (!$this->userSatisfiesPermission($user, $perm)) {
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
        $user->loadMissing('role');

        $rolePerms = is_array($user->role?->permissions) ? $user->role->permissions : [];
        sort($rolePerms, SORT_STRING);

        $payload = [
            'user_id' => $user->id,
            'is_active' => $user->is_active !== false,
            'role_id' => $user->role_id,
            'is_super_admin' => (bool) ($user->role?->is_super_admin ?? false),
            'mutation_permissions' => $this->getPermissionSummary($user),
            'role_permissions' => array_values($rolePerms),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        return hash('sha256', $json);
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
            || str_starts_with($operationType, 'delete');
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
