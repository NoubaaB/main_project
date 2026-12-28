<?php

namespace App\Services\Ai\Agent;

use App\Models\Role;
use App\Models\User;

/**
 * Strict zero-bypass RBAC permission guard for per-segment `.ai-header-segmented` AI tabs
 * (Chat, Triggers, Proactive/Alerts, Business Knowledge).
 *
 * Security invariants:
 * - Always reloads `User::withTrashed()->with('role')->find($user->id)` fresh from DB.
 * - Denies missing, soft-deleted, inactive (`is_active === false`), missing-role, or trashed-role users.
 * - Inspects `$role->permissions` directly for exact verbatim keys with ZERO `is_super_admin`
 *   bypass and ZERO `*.manage` wildcard expansion.
 */
class AiSegmentPermissionGuard
{
    public const PERM_CHAT_VIEW = 'ai.chat.view';
    public const PERM_CHAT_LEGACY = 'ai_prompt.view';

    public const PERM_TRIGGERS_VIEW = 'ai.triggers.view';
    public const PERM_TRIGGERS_CREATE = 'ai.triggers.create';
    public const PERM_TRIGGERS_EDIT = 'ai.triggers.edit';
    public const PERM_TRIGGERS_DELETE = 'ai.triggers.delete';

    public const PERM_PROACTIVE_VIEW = 'ai.proactive.view';
    public const PERM_PROACTIVE_RUN = 'ai.proactive.run';

    public const PERM_KNOWLEDGE_VIEW = 'ai.business_knowledge.view';

    /**
     * Reload the user with their role fresh from DB and verify both are active and non-trashed.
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
     * Chat segment access: verbatim `ai.chat.view` OR explicit verbatim `ai_prompt.view`
     * in `$role->permissions`. ZERO `is_super_admin` or `*.manage` bypass.
     */
    public function canAccessChat(User $user): bool
    {
        $perms = $this->extractFreshRolePermissions($user);
        if ($perms === null) {
            return false;
        }

        return in_array(self::PERM_CHAT_VIEW, $perms, true)
            || in_array(self::PERM_CHAT_LEGACY, $perms, true);
    }

    public function canViewTriggers(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_TRIGGERS_VIEW);
    }

    public function canCreateTriggers(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_TRIGGERS_CREATE);
    }

    public function canEditTriggers(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_TRIGGERS_EDIT);
    }

    public function canDeleteTriggers(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_TRIGGERS_DELETE);
    }

    public function canViewProactive(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_PROACTIVE_VIEW);
    }

    /**
     * Running proactive monitors / generating daily digest reports requires BOTH
     * explicit `ai.proactive.view` AND explicit `ai.proactive.run` (zero SA/wildcard bypass).
     */
    public function canRunProactive(User $user): bool
    {
        $perms = $this->extractFreshRolePermissions($user);
        if ($perms === null) {
            return false;
        }

        return in_array(self::PERM_PROACTIVE_VIEW, $perms, true)
            && in_array(self::PERM_PROACTIVE_RUN, $perms, true);
    }

    public function canViewKnowledge(User $user): bool
    {
        return $this->hasVerbatimPermission($user, self::PERM_KNOWLEDGE_VIEW);
    }

    public function canAccessAnySegment(User $user): bool
    {
        $perms = $this->extractFreshRolePermissions($user);
        if ($perms === null) {
            return false;
        }

        return in_array(self::PERM_CHAT_VIEW, $perms, true)
            || in_array(self::PERM_CHAT_LEGACY, $perms, true)
            || in_array(self::PERM_TRIGGERS_VIEW, $perms, true)
            || in_array(self::PERM_PROACTIVE_VIEW, $perms, true)
            || in_array(self::PERM_KNOWLEDGE_VIEW, $perms, true);
    }

    /**
     * Check a single segment permission key (fail-closed on unknown keys).
     */
    public function checkSegmentPermission(User $user, string $segmentKey): bool
    {
        return match (strtolower(trim($segmentKey))) {
            'chat' => $this->canAccessChat($user),
            'triggers.view' => $this->canViewTriggers($user),
            'triggers.create' => $this->canCreateTriggers($user),
            'triggers.edit' => $this->canEditTriggers($user),
            'triggers.delete' => $this->canDeleteTriggers($user),
            'proactive.view' => $this->canViewProactive($user),
            'proactive.run' => $this->canRunProactive($user),
            'knowledge.view' => $this->canViewKnowledge($user),
            default => false,
        };
    }

    /**
     * Map a middleware segment key to its canonical permission key string for 403 responses.
     */
    public function requiredPermissionForSegment(string $segmentKey): string
    {
        return match (strtolower(trim($segmentKey))) {
            'chat' => self::PERM_CHAT_VIEW,
            'triggers.view' => self::PERM_TRIGGERS_VIEW,
            'triggers.create' => self::PERM_TRIGGERS_CREATE,
            'triggers.edit' => self::PERM_TRIGGERS_EDIT,
            'triggers.delete' => self::PERM_TRIGGERS_DELETE,
            'proactive.view' => self::PERM_PROACTIVE_VIEW,
            'proactive.run' => self::PERM_PROACTIVE_RUN,
            'knowledge.view' => self::PERM_KNOWLEDGE_VIEW,
            default => trim($segmentKey),
        };
    }

    /**
     * Return fresh-DB segment visibility & explicit permission flags for the caller.
     *
     * @return array{
     *     segments: array{chat: bool, triggers: bool, proactive: bool, knowledge: bool},
     *     permissions: array<string, bool>
     * }
     */
    public function capabilitiesFor(User $user): array
    {
        $perms = $this->extractFreshRolePermissions($user);

        $canChat = $perms !== null && (
            in_array(self::PERM_CHAT_VIEW, $perms, true)
            || in_array(self::PERM_CHAT_LEGACY, $perms, true)
        );
        $canTriggersView = $perms !== null && in_array(self::PERM_TRIGGERS_VIEW, $perms, true);
        $canTriggersCreate = $perms !== null && in_array(self::PERM_TRIGGERS_CREATE, $perms, true);
        $canTriggersEdit = $perms !== null && in_array(self::PERM_TRIGGERS_EDIT, $perms, true);
        $canTriggersDelete = $perms !== null && in_array(self::PERM_TRIGGERS_DELETE, $perms, true);
        $canProactiveView = $perms !== null && in_array(self::PERM_PROACTIVE_VIEW, $perms, true);
        $canProactiveRun = $canProactiveView && in_array(self::PERM_PROACTIVE_RUN, $perms, true);
        $canKnowledgeView = $perms !== null && in_array(self::PERM_KNOWLEDGE_VIEW, $perms, true);

        return [
            'segments' => [
                'chat' => $canChat,
                'triggers' => $canTriggersView,
                'proactive' => $canProactiveView,
                'knowledge' => $canKnowledgeView,
            ],
            'permissions' => [
                self::PERM_CHAT_VIEW => $canChat,
                self::PERM_TRIGGERS_VIEW => $canTriggersView,
                self::PERM_TRIGGERS_CREATE => $canTriggersCreate,
                self::PERM_TRIGGERS_EDIT => $canTriggersEdit,
                self::PERM_TRIGGERS_DELETE => $canTriggersDelete,
                self::PERM_PROACTIVE_VIEW => $canProactiveView,
                self::PERM_PROACTIVE_RUN => $canProactiveRun,
                self::PERM_KNOWLEDGE_VIEW => $canKnowledgeView,
            ],
        ];
    }

    private function hasVerbatimPermission(User $user, string $permission): bool
    {
        $perms = $this->extractFreshRolePermissions($user);
        if ($perms === null) {
            return false;
        }

        return in_array($permission, $perms, true);
    }

    /**
     * @return array<int, string>|null
     */
    private function extractFreshRolePermissions(User $user): ?array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || !$freshUser->role instanceof Role) {
            return null;
        }

        $rawPerms = is_array($freshUser->role->permissions) ? $freshUser->role->permissions : [];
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
}
