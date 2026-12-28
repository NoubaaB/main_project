<?php

namespace App\Services\Ai\Agent;

use App\Models\AiMessage;
use App\Models\AiToolCall;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Support\Collection;

/**
 * Centralized RBAC & Phase 2 read-only security guard using custom roles.permissions[].
 */
class AiPermissionGuard
{
    public const REDACTED_HISTORY_NOTICE = '[Previous assistant turn omitted due to updated permission scope]';

    private AppRouteCatalogService $routeCatalog;
    private AiSegmentPermissionGuard $segmentGuard;

    public function __construct(
        private ErpSchemaInspector $schemaInspector,
        ?AppRouteCatalogService $routeCatalog = null,
        ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->routeCatalog = $routeCatalog ?? app(AppRouteCatalogService::class);
        $this->segmentGuard = $segmentGuard ?? app(AiSegmentPermissionGuard::class);
    }

    public function canAccessAssistant(User $user): bool
    {
        return $this->segmentGuard->canAccessChat($user);
    }

    /**
     * Evaluate whether a user is authorized to execute a specific native AI tool.
     *
     * @return array{
     *   allowed: bool,
     *   required_permissions: array<int, string>,
     *   matched_permission: ?string,
     *   reason: ?string
     * }
     */
    public function canExecuteTool(User $user, AiToolInterface $tool): array
    {
        $user->loadMissing('role');

        $requiredPermissions = array_values(array_unique(array_filter(
            array_map('strval', $tool->requiredPermissions()),
            static fn (string $perm): bool => trim($perm) !== ''
        )));

        if (!$this->isActiveUser($user)) {
            return [
                'allowed' => false,
                'required_permissions' => $requiredPermissions,
                'matched_permission' => null,
                'reason' => 'User account is inactive.',
            ];
        }

        $freshUser = $this->resolveFreshUser($user);

        if (!$this->isActiveUser($freshUser)) {
            return [
                'allowed' => false,
                'required_permissions' => $requiredPermissions,
                'matched_permission' => null,
                'reason' => 'User account is inactive.',
            ];
        }

        if (!$tool->isReadOnly()) {
            return [
                'allowed' => false,
                'required_permissions' => $requiredPermissions,
                'matched_permission' => null,
                'reason' => 'Non-read-only tools are strictly disabled in Phase 2.',
            ];
        }

        if (!$this->canAccessAssistant($freshUser)) {
            return [
                'allowed' => false,
                'required_permissions' => array_values(array_unique(array_merge([AiSegmentPermissionGuard::PERM_CHAT_VIEW], $requiredPermissions))),
                'matched_permission' => null,
                'reason' => 'Missing explicit ai.chat.view permission.',
            ];
        }

        $matchedPermission = null;
        if (!empty($requiredPermissions)) {
            $hasExplicitOptIn = false;
            foreach ($requiredPermissions as $perm) {
                if (Role::isExplicitOptInPermission($perm)) {
                    $hasExplicitOptIn = true;
                    break;
                }
            }

            if ($hasExplicitOptIn) {
                $rolePerms = ($freshUser->role && !$freshUser->role->trashed() && is_array($freshUser->role->permissions))
                    ? $freshUser->role->permissions
                    : [];

                foreach ($requiredPermissions as $perm) {
                    if ($perm === AiSegmentPermissionGuard::PERM_CHAT_VIEW || $perm === AiSegmentPermissionGuard::PERM_CHAT_LEGACY) {
                        if ($this->canAccessAssistant($freshUser)) {
                            $matchedPermission = $perm;
                            break;
                        }
                    } elseif (Role::isExplicitOptInPermission($perm)) {
                        if (in_array($perm, $rolePerms, true)) {
                            $matchedPermission = $perm;
                            break;
                        }
                    } elseif ($freshUser->hasPermission($perm)) {
                        $matchedPermission = $perm;
                        break;
                    }
                }
            } elseif ($freshUser->isSuperAdmin()) {
                $matchedPermission = $requiredPermissions[0];
            } else {
                foreach ($requiredPermissions as $perm) {
                    if ($perm === AiSegmentPermissionGuard::PERM_CHAT_VIEW || $perm === AiSegmentPermissionGuard::PERM_CHAT_LEGACY) {
                        if ($this->canAccessAssistant($freshUser)) {
                            $matchedPermission = $perm;
                            break;
                        }
                    } elseif ($freshUser->hasPermission($perm)) {
                        $matchedPermission = $perm;
                        break;
                    }
                }
            }

            if ($matchedPermission === null) {
                return [
                    'allowed' => false,
                    'required_permissions' => $requiredPermissions,
                    'matched_permission' => null,
                    'reason' => 'Missing required permission: ' . implode(' or ', $requiredPermissions) . '.',
                ];
            }
        } else {
            $matchedPermission = AiSegmentPermissionGuard::PERM_CHAT_VIEW;
        }

        if ($tool->name() === 'query_erp_database') {
            $authorizedSchema = $this->schemaInspector->getAuthorizedSchema($freshUser);
            if (empty($authorizedSchema)) {
                return [
                    'allowed' => false,
                    'required_permissions' => $requiredPermissions,
                    'matched_permission' => null,
                    'reason' => 'No authorized ERP tables available for your role.',
                ];
            }
        }

        return [
            'allowed' => true,
            'required_permissions' => $requiredPermissions,
            'matched_permission' => $matchedPermission,
            'reason' => null,
        ];
    }

    public function canQueryTable(User $user, string $table): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        $clean = $this->normalizeTableName($table);
        if ($clean === '') {
            return false;
        }

        return $this->schemaInspector->canUserViewTable($user, $clean);
    }

    /**
     * Validate table-level access across all tables referenced in a multi-table query/join.
     *
     * @param array<int, string> $tables
     * @return array{
     *   allowed: bool,
     *   allowed_tables: array<int, string>,
     *   denied_tables: array<int, string>,
     *   reason: ?string
     * }
     */
    public function canJoinTables(User $user, array $tables): array
    {
        $user->loadMissing('role');

        $allowedTables = [];
        $deniedTables = [];

        foreach ($tables as $rawTable) {
            $clean = $this->normalizeTableName((string) $rawTable);
            if ($clean === '') {
                continue;
            }
            if ($this->canQueryTable($user, $clean)) {
                $allowedTables[] = $clean;
            } else {
                $deniedTables[] = $clean;
            }
        }

        $allowedTables = array_values(array_unique($allowedTables));
        $deniedTables = array_values(array_unique($deniedTables));

        if (!empty($deniedTables)) {
            return [
                'allowed' => false,
                'allowed_tables' => $allowedTables,
                'denied_tables' => $deniedTables,
                'reason' => 'Permission denied for table(s): ' . implode(', ', $deniedTables) . '.',
            ];
        }

        return [
            'allowed' => true,
            'allowed_tables' => $allowedTables,
            'denied_tables' => [],
            'reason' => null,
        ];
    }

    public function canViewSql(User $user): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        return $user->canViewAISql();
    }

    public function canViewThinking(User $user): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        return $user->canViewAIThinking();
    }

    /**
     * Determine whether a single historical message is safe to expose under the user's current permissions.
     */
    public function isMessageAuthorized(User $user, AiMessage|array $msg): bool
    {
        $user->loadMissing('role');
        $normalized = $this->normalizeHistoryItem($msg);
        if ($normalized === null) {
            return true;
        }

        $role = strtolower(trim((string) ($normalized['role'] ?? 'user')));
        if ($role === 'system' || $role === 'developer') {
            return true;
        }

        $registry = $this->resolveRegistry();

        return !$this->historyMessageHasUnauthorizedData($user, $normalized, $registry);
    }

    /**
     * Sanitize historical conversation turns so revoked table/tool/route permissions
     * never leak prior assistant outputs into future LLM prompts.
     *
     * @param array<int, array<string, mixed>|AiMessage> $messages
     * @return array<int, array<string, mixed>>
     */
    public function sanitizeConversationHistory(User $user, array $messages): array
    {
        $user->loadMissing('role');
        $registry = $this->resolveRegistry();
        $sanitized = [];

        foreach ($messages as $item) {
            $msg = $this->normalizeHistoryItem($item);
            if ($msg === null) {
                continue;
            }

            $role = strtolower(trim((string) ($msg['role'] ?? 'user')));
            if ($role === 'system' || $role === 'developer') {
                $sanitized[] = $msg;
                continue;
            }

            if ($this->historyMessageHasUnauthorizedData($user, $msg, $registry)) {
                $msg['content'] = self::REDACTED_HISTORY_NOTICE;
                if (array_key_exists('reasoning', $msg)) {
                    $msg['reasoning'] = null;
                }
                if (array_key_exists('sql_queries', $msg)) {
                    $msg['sql_queries'] = [];
                }
                if (array_key_exists('ui_components', $msg)) {
                    $msg['ui_components'] = [];
                }
                if (array_key_exists('tool_calls', $msg)) {
                    $msg['tool_calls'] = [];
                }
                if (array_key_exists('action_payload', $msg)) {
                    $msg['action_payload'] = null;
                }
                if (array_key_exists('trigger_payload', $msg)) {
                    $msg['trigger_payload'] = null;
                }
            }

            $sanitized[] = $msg;
        }

        return $sanitized;
    }

    /**
     * Generate a deterministic SHA-256 fingerprint of the user's current RBAC permission scope.
     */
    public function permissionFingerprint(User $user): string
    {
        $user->loadMissing('role');

        $perms = ($user->role && is_array($user->role->permissions))
            ? array_values(array_unique(array_map('strval', $user->role->permissions)))
            : [];
        sort($perms);

        $payload = json_encode([
            'active' => $this->isActiveUser($user),
            'super_admin' => $user->isSuperAdmin(),
            'role_id' => $user->role_id,
            'permissions' => $perms,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        return hash('sha256', $payload);
    }

    private function isActiveUser(User $user): bool
    {
        $user->loadMissing('role');

        if ($user->is_active === false) {
            return false;
        }

        if (method_exists($user, 'trashed') && $user->trashed()) {
            return false;
        }

        return true;
    }

    private function normalizeTableName(string $raw): string
    {
        $clean = strtolower(trim($raw, " \t\n\r\0\x0B`\"[]"));
        if ($clean === '') {
            return '';
        }
        if (str_contains($clean, '.') && !$this->schemaInspector->isBlockedTable($clean)) {
            $parts = explode('.', $clean);
            $clean = trim((string) end($parts), " \t\n\r\0\x0B`\"[]");
        }

        return $clean;
    }

    /**
     * @param array<string, mixed>|AiMessage|mixed $item
     * @return array<string, mixed>|null
     */
    private function normalizeHistoryItem(mixed $item): ?array
    {
        if ($item instanceof AiMessage) {
            $toolCalls = $item->relationLoaded('toolCalls')
                ? $item->toolCalls->all()
                : ($item->id ? $item->toolCalls()->get()->all() : []);

            return [
                'id' => $item->id,
                'role' => (string) $item->role,
                'content' => (string) ($item->content ?? ''),
                'reasoning' => $item->reasoning,
                'sql_queries' => is_array($item->sql_queries) ? $item->sql_queries : [],
                'ui_components' => is_array($item->ui_components) ? $item->ui_components : [],
                'tool_calls' => $toolCalls,
                'action_payload' => $item->action_payload,
                'trigger_payload' => $item->trigger_payload,
            ];
        }

        return is_array($item) ? $item : null;
    }

    private function historyMessageHasUnauthorizedData(User $user, array $msg, ?AiToolRegistry $registry): bool
    {
        // 1. Check sql_queries (extract tables via ErpSchemaInspector::extractReferencedTables)
        $sqlQueries = $msg['sql_queries'] ?? [];
        if (is_array($sqlQueries)) {
            foreach ($sqlQueries as $entry) {
                $sqlText = '';
                $explicitTables = [];
                if (is_string($entry)) {
                    $sqlText = $entry;
                } elseif (is_array($entry)) {
                    $sqlText = (string) ($entry['sql'] ?? $entry['executed_sql'] ?? $entry['query'] ?? '');
                    $explicitTables = array_merge(
                        is_array($entry['tables_referenced'] ?? null) ? $entry['tables_referenced'] : [],
                        is_array($entry['tables'] ?? null) ? $entry['tables'] : []
                    );
                }

                $extracted = $sqlText !== '' ? $this->schemaInspector->extractReferencedTables($sqlText) : [];
                $allTables = array_unique(array_merge($explicitTables, $extracted));
                foreach ($allTables as $tbl) {
                    if (!$this->canQueryTable($user, (string) $tbl)) {
                        return true;
                    }
                }
            }
        }

        // 2. Check tool_calls (result_summary.tables_referenced, tool_name, required_permissions, arguments)
        $toolCalls = $msg['tool_calls'] ?? [];
        if ($toolCalls instanceof Collection) {
            $toolCalls = $toolCalls->all();
        }
        if (is_array($toolCalls)) {
            foreach ($toolCalls as $tc) {
                if ($this->toolCallHasUnauthorizedScope($user, $tc, $registry)) {
                    return true;
                }
            }
        }

        // 3. Check ui_components (route_buttons and linked route_path references)
        $uiComponents = $msg['ui_components'] ?? [];
        if (is_array($uiComponents)) {
            foreach ($uiComponents as $component) {
                if (!is_array($component)) {
                    continue;
                }
                if ($this->uiComponentHasUnauthorizedRoute($user, $component)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function toolCallHasUnauthorizedScope(User $user, mixed $tc, ?AiToolRegistry $registry): bool
    {
        if ($tc instanceof AiToolCall) {
            $toolName = (string) $tc->tool_name;
            $requiredPerms = is_array($tc->required_permissions) ? $tc->required_permissions : [];
            $summary = is_array($tc->result_summary) ? $tc->result_summary : [];
            $arguments = is_array($tc->arguments) ? $tc->arguments : [];
        } elseif (is_array($tc)) {
            $fn = is_array($tc['function'] ?? null) ? $tc['function'] : [];
            $toolName = (string) ($tc['tool_name'] ?? $fn['name'] ?? $tc['name'] ?? '');
            $requiredPerms = is_array($tc['required_permissions'] ?? null) ? $tc['required_permissions'] : [];
            $summary = is_array($tc['result_summary'] ?? null) ? $tc['result_summary'] : [];
            $rawArgs = $tc['arguments'] ?? $fn['arguments'] ?? [];
            if (is_string($rawArgs)) {
                $decoded = json_decode($rawArgs, true);
                $arguments = is_array($decoded) ? $decoded : [];
            } else {
                $arguments = is_array($rawArgs) ? $rawArgs : [];
            }
        } else {
            return false;
        }

        $freshUser = $this->resolveFreshUser($user);

        if ($toolName !== '' && $registry !== null) {
            $tool = $registry->get($toolName);
            if ($tool !== null && !$this->canExecuteTool($freshUser, $tool)['allowed']) {
                return true;
            }
        }

        $cleanRequiredPerms = array_values(array_filter(
            $requiredPerms,
            static fn (mixed $perm): bool => is_string($perm) && trim($perm) !== ''
        ));

        if (!empty($cleanRequiredPerms)) {
            $hasExplicitOptIn = false;
            foreach ($cleanRequiredPerms as $perm) {
                if (Role::isExplicitOptInPermission($perm)) {
                    $hasExplicitOptIn = true;
                    break;
                }
            }

            if ($hasExplicitOptIn || !$freshUser->isSuperAdmin()) {
                $rolePerms = ($freshUser->role && !$freshUser->role->trashed() && is_array($freshUser->role->permissions))
                    ? $freshUser->role->permissions
                    : [];

                $hasAny = false;
                foreach ($cleanRequiredPerms as $perm) {
                    if ($perm === AiSegmentPermissionGuard::PERM_CHAT_VIEW || $perm === AiSegmentPermissionGuard::PERM_CHAT_LEGACY) {
                        if ($this->canAccessAssistant($freshUser)) {
                            $hasAny = true;
                            break;
                        }
                    } elseif (Role::isExplicitOptInPermission($perm)) {
                        if ($this->isActiveUser($freshUser) && in_array($perm, $rolePerms, true)) {
                            $hasAny = true;
                            break;
                        }
                    } elseif ($freshUser->hasPermission($perm)) {
                        $hasAny = true;
                        break;
                    }
                }
                if (!$hasAny) {
                    return true;
                }
            }
        }

        $tablesReferenced = [];
        if (is_array($summary['tables_referenced'] ?? null)) {
            $tablesReferenced = array_merge($tablesReferenced, $summary['tables_referenced']);
        }
        if (is_array($summary['tables'] ?? null)) {
            $tablesReferenced = array_merge($tablesReferenced, $summary['tables']);
        }
        if (!empty($summary['table']) && is_string($summary['table'])) {
            $tablesReferenced[] = $summary['table'];
        }
        if (!empty($arguments['table']) && is_string($arguments['table'])) {
            $tablesReferenced[] = $arguments['table'];
        }
        if (is_array($arguments['joins'] ?? null)) {
            foreach ($arguments['joins'] as $join) {
                if (is_array($join) && !empty($join['table']) && is_string($join['table'])) {
                    $tablesReferenced[] = $join['table'];
                }
            }
        }

        foreach ($tablesReferenced as $tbl) {
            if (is_string($tbl) && trim($tbl) !== '' && !$this->canQueryTable($user, $tbl)) {
                return true;
            }
        }

        return false;
    }

    private function uiComponentHasUnauthorizedRoute(User $user, array $component): bool
    {
        $type = strtolower(trim((string) ($component['type'] ?? '')));

        if (in_array($type, ['route_buttons', 'buttons', 'routes', 'navigation'], true)) {
            $buttons = $component['buttons'] ?? $component['items'] ?? $component['routes'] ?? [];
            if (is_array($buttons)) {
                foreach ($buttons as $btn) {
                    if (!is_array($btn)) {
                        continue;
                    }
                    $path = trim((string) ($btn['route_path'] ?? $btn['path'] ?? $btn['to'] ?? ''));
                    if ($path === '' && !empty($btn['route_name'])) {
                        $matched = $this->routeCatalog->findRouteByName((string) $btn['route_name']);
                        $path = (string) ($matched['path'] ?? '');
                    }
                    if ($path !== '' && !$this->routeCatalog->isRoutePermittedForUser($user, $path)) {
                        return true;
                    }
                }
            }
        }

        if ($type === 'kpi_cards' && is_array($component['cards'] ?? null)) {
            foreach ($component['cards'] as $card) {
                if (is_array($card) && !empty($card['route_path'])) {
                    if (!$this->routeCatalog->isRoutePermittedForUser($user, (string) $card['route_path'])) {
                        return true;
                    }
                }
            }
        }

        if (!empty($component['route_path']) && is_string($component['route_path'])) {
            if (!$this->routeCatalog->isRoutePermittedForUser($user, $component['route_path'])) {
                return true;
            }
        }

        return false;
    }

    private function resolveFreshUser(User $user): User
    {
        if ($user->getKey() === null) {
            $user->loadMissing('role');
            return $user;
        }

        if ($user->isDirty() || ($user->relationLoaded('role') && $user->role && $user->role->isDirty())) {
            return $user;
        }

        $fresh = User::withTrashed()->with('role')->find($user->getKey());
        if ($fresh !== null) {
            return $fresh;
        }

        $user->loadMissing('role');
        return $user;
    }

    private function resolveRegistry(): ?AiToolRegistry
    {
        try {
            if (app()->bound(AiToolRegistry::class)) {
                return app(AiToolRegistry::class);
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }
}
