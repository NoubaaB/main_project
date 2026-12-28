<?php

namespace App\Services\Ai\Proactive;

use App\Models\AiProactiveAlert;
use App\Models\AiProactiveReport;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Centralized RBAC & module-isolation guard for the Proactive AI Agent.
 *
 * Ensures users only see proactive alerts, daily report sections, and proposal
 * handoff actions belonging to ERP modules they are authorized to access.
 */
class AiProactivePermissionGuard
{
    private const KNOWN_ALERT_PERMISSIONS = [
        // Core & AI
        'dashboard.view',
        'user_statistics.view',
        'ai_prompt.view',

        // Charges & Purchases
        'charges.view',
        'charges.view|supplier_invoices.view|spare_parts.view|settings.manage',

        // Production & Quality Control
        'production.view',
        'quality_control.view',
        'quality_control.view|production.view',

        // Shippings / Sales
        'shippings.view',
        'shippings.view|client_invoices.view|settings.manage',

        // Warehouses & Storage
        'warehouses.view',
        'warehouses.view|inventory.view',
        'warehouses.sejour_rates',
        'warehouses.sejour_rates|warehouses.view',
        'warehouses.storage_invoices',
        'warehouses.storage_invoices|warehouses.view',
        'warehouses.view|settings.packages',

        // Warehouse Transfers & Inventory
        'warehouse_transfers.view',
        'inventory.view',
        'inventories.view',
        'inventory.view|inventories.view',

        // Spare Parts Storekeeper
        'spare_parts.view',
        'spare_parts.view|supplier_invoices.view|client_invoices.view',

        // Invoices, Settlements & Accounting
        'supplier_invoices.view',
        'supplier_invoices.view|supplier_invoices.settlement',
        'supplier_invoices.view|supplier_invoices.settlement|accounting.chef',
        'client_invoices.view',
        'client_invoices.view|client_invoices.settlement|invoices.view',
        'client_invoices.view|client_invoices.settlement|accounting.chef',
        'invoices.view',
        'accounting.chef',
        'accounting.chef|supplier_invoices.view|client_invoices.view',
        'order_transfers.view',

        // Workforce / HR
        'workforce.view',
        'workforce.view|workforce.absence',
        'workforce.view|workforce.fortnight',
        'workforce.view|workforce.corporals',
        'workforce.view|workforce.teams',
        'workforce.view|workforce.sections',
        'workforce.fortnight|settings.fortnight|settings.manage',

        // Users, Roles & Settings
        'users.manage',
        'users.manage|users.roles',
        'users.manage|settings.company',
        'settings.manage',
        'settings.company|settings.manage',
        'settings.cost_configuration|settings.manage',
        'settings.static_charges|settings.manage',
        'settings.charges|settings.manage',
        'settings.production|settings.manage',
        'settings.shippings|settings.manage',
        'settings.warehouses|settings.manage',
        'settings.inventory_categories|settings.manage',
        'settings.transfer_categories|settings.manage',
        'settings.fish|settings.manage',
        'settings.fish|settings.manage|warehouses.view',
        'settings.guano|settings.manage',
        'settings.packages|settings.manage',
        'settings.banks|settings.manage',
        'settings.charts|settings.manage|dashboard.view',

        // Record Issues
        'charges.view|production.view|shippings.view|warehouses.view',
    ];

    private const SECTION_DEFAULT_PERMISSIONS = [
        'spare_parts' => 'spare_parts.view',
        'supplier_invoices' => 'supplier_invoices.view|supplier_invoices.settlement',
        'client_invoices' => 'client_invoices.view|client_invoices.settlement|invoices.view',
        'invoices' => 'supplier_invoices.view|client_invoices.view|invoices.view',
        'inventory' => 'inventory.view|inventories.view',
        'charges' => 'charges.view',
        'production' => 'production.view',
        'shipping' => 'shippings.view',
        'shippings' => 'shippings.view',
        'warehouses' => 'warehouses.view',
    ];

    /**
     * Reload the user with their role from the database so role swaps, permission revocations,
     * soft deletes, or deactivations take effect immediately without stale in-memory state.
     */
    public function resolveFreshActiveUser(User $user): ?User
    {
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
     * Strictly verify whether the user's fresh active role explicitly holds a single permission.
     *
     * Never checks `is_super_admin` or role names and never calls `$user->hasPermission()`
     * or `$role->hasPermission()`. Only matches verbatim keys or same-module `<module>.manage`
     * for non-opt-in keys.
     */
    public function hasExplicitRolePermission(User $user, string $permission): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return false;
        }

        return $this->roleHasExplicitPermission($freshUser->role, $permission);
    }

    /**
     * Strictly evaluate whether the user's fresh active role explicitly holds any permission
     * in a pipe-separated string or array (zero Super Admin / Admin bypass).
     *
     * @param string|array<int, string> $permissions
     */
    public function hasExplicitPermissionOrAny(User $user, string|array $permissions): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return false;
        }

        $candidates = $this->parsePermissions($permissions);
        if (empty($candidates)) {
            return false;
        }

        foreach ($candidates as $perm) {
            if ($this->roleHasExplicitPermission($freshUser->role, $perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether the user is active and explicitly authorized to open the Proactive AI Center.
     * Zero Super Admin / Admin bypass: requires explicit `ai.proactive.view` on the user's role.
     */
    public function canUseProactiveCenter(User $user): bool
    {
        return $this->hasExplicitRolePermission($user, 'ai.proactive.view');
    }

    /**
     * Determine whether the user is active and explicitly authorized to run proactive monitors
     * or generate daily digest reports. Zero Super Admin / Admin bypass:
     * requires BOTH explicit `ai.proactive.view` AND explicit `ai.proactive.run`.
     */
    public function canRunProactive(User $user): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return false;
        }

        return $this->roleHasExplicitPermission($freshUser->role, 'ai.proactive.view')
            && $this->roleHasExplicitPermission($freshUser->role, 'ai.proactive.run');
    }

    /**
     * Legacy helper preserved ONLY for `filterReportForUser()` so pre-existing
     * daily report CSV exports continue to work without regression.
     * Do NOT use for Stage 6 alert access, observability, or dispatch authorization.
     *
     * @param string|array<int, string> $permissions
     */
    public function hasPermissionOrAny(User $user, string|array $permissions): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        $user->loadMissing('role');

        $candidates = $this->parsePermissions($permissions);
        if (empty($candidates)) {
            return false;
        }

        foreach ($candidates as $perm) {
            if (Role::isExplicitOptInPermission($perm)) {
                if ($user->hasExplicitMutationPermission($perm)) {
                    return true;
                }
                continue;
            }

            if ($user->isSuperAdmin() || $user->hasPermission($perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract normalized Stage 6 metadata bag from an AiProactiveAlert (stored in `metrics` or `metadata`).
     *
     * @return array<string, mixed>
     */
    public function extractAlertMetadata(AiProactiveAlert $alert): array
    {
        $metrics = is_array($alert->metrics) ? $alert->metrics : [];
        $rawMeta = $alert->getAttribute('metadata');

        if (is_array($rawMeta)) {
            $metrics = array_merge($metrics, $rawMeta);
        } elseif (is_array($metrics['metadata'] ?? null)) {
            $metrics = array_merge($metrics, $metrics['metadata']);
        }

        return $metrics;
    }

    /**
     * Verify record/warehouse/module/partner/section scope isolation without any Super Admin
     * or Admin bypass. Enforces explicit effective permissions for every referenced scope.
     *
     * @param array<string, mixed> $scopeContext
     */
    public function canAccessScopeContext(
        User $user,
        string $module,
        string $table,
        array $scopeContext,
        ?string $entityType = null,
        ?int $entityId = null
    ): bool {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null) {
            return false;
        }

        $normalizedModule = strtolower(trim($module));
        $normalizedTable = strtolower(trim($table));

        // 1. Accounting, storage invoice & client/supplier invoice isolation
        if ($normalizedModule === 'accounting' || in_array($normalizedTable, ['rapport_a_nouveaus', 'profit_and_loss_accounts'], true)) {
            $partnerType = strtolower(trim((string) ($scopeContext['partner_type'] ?? '')));
            if ($partnerType === 'client') {
                if (!$this->hasExplicitPermissionOrAny($freshUser, ['accounting.chef', 'client_invoices.view', 'client_invoices.settlement'])) {
                    return false;
                }
            } elseif ($partnerType === 'supplier') {
                if (!$this->hasExplicitPermissionOrAny($freshUser, ['accounting.chef', 'supplier_invoices.view', 'supplier_invoices.settlement'])) {
                    return false;
                }
            } elseif (!$this->hasExplicitPermissionOrAny($freshUser, ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'])) {
                return false;
            }
        } elseif (
            $normalizedModule === 'client_invoices'
            || in_array($normalizedTable, ['client_invoices', 'client_payments', 'client_fiscal_year_closings', 'client_fiscal_year_closing_lines'], true)
        ) {
            if (!$this->hasExplicitPermissionOrAny($freshUser, ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'])) {
                return false;
            }
        } elseif (
            $normalizedModule === 'supplier_invoices'
            || in_array($normalizedTable, [
                'supplier_invoices',
                'supplier_payments',
                'supplier_payment_orders',
                'supplier_payment_order_invoices',
                'fiscal_year_closings',
                'fiscal_year_closing_lines',
            ], true)
        ) {
            if (!$this->hasExplicitPermissionOrAny($freshUser, ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'])) {
                return false;
            }
        } elseif (in_array($normalizedTable, ['storage_invoices', 'storage_invoice_lines'], true)) {
            if (!$this->hasExplicitPermissionOrAny($freshUser, ['warehouses.storage_invoices', 'warehouses.view'])) {
                return false;
            }
        } elseif ($normalizedTable === 'sejour_rates') {
            if (!$this->hasExplicitPermissionOrAny($freshUser, ['warehouses.sejour_rates', 'warehouses.view'])) {
                return false;
            }
        }

        // 2. Warehouse / chamber / stock-type isolation (all referenced IDs + DB fallback)
        $warehouseIds = [];
        $hasExplicitWarehouseRef = false;
        foreach (['warehouse_id', 'source_warehouse_id', 'destination_warehouse_id', 'chamber_id'] as $whKey) {
            if (array_key_exists($whKey, $scopeContext) && $scopeContext[$whKey] !== null && $scopeContext[$whKey] !== '') {
                $hasExplicitWarehouseRef = true;
                if (is_numeric($scopeContext[$whKey]) && (int) $scopeContext[$whKey] > 0) {
                    $warehouseIds[] = (int) $scopeContext[$whKey];
                }
            }
        }
        if (isset($scopeContext['warehouse_ids']) && is_array($scopeContext['warehouse_ids']) && !empty($scopeContext['warehouse_ids'])) {
            $hasExplicitWarehouseRef = true;
            foreach ($scopeContext['warehouse_ids'] as $whEntry) {
                if (is_numeric($whEntry) && (int) $whEntry > 0) {
                    $warehouseIds[] = (int) $whEntry;
                }
            }
        }

        if (empty($warehouseIds) && !$hasExplicitWarehouseRef && $entityId !== null && $entityId > 0) {
            $warehouseIds = $this->resolveWarehouseIdsFromRecordFallback($normalizedTable, $entityType, $entityId);
        }

        $warehouseIds = array_values(array_unique($warehouseIds));
        $contextStockType = strtolower(trim((string) ($scopeContext['stock_type'] ?? $scopeContext['warehouse_type'] ?? '')));
        $contextCartonSource = !empty($scopeContext['is_carton_source']);

        if (!empty($warehouseIds)) {
            foreach ($warehouseIds as $whId) {
                $wh = Warehouse::withTrashed()
                    ->select(['id', 'stock_type', 'warehouse_type', 'is_carton_source'])
                    ->find($whId);

                if ($wh === null) {
                    // Fail closed if any referenced warehouse is missing
                    if (!$this->hasExplicitPermissionOrAny($freshUser, 'warehouses.view')) {
                        return false;
                    }
                    continue;
                }

                $whStockType = strtolower(trim((string) ($wh->stock_type ?: $wh->warehouse_type ?: '')));
                if ($whStockType === '' && count($warehouseIds) === 1) {
                    $whStockType = $contextStockType;
                }
                $whIsCarton = (bool) $wh->is_carton_source || (count($warehouseIds) === 1 && $contextCartonSource);

                if (!$this->canAccessWarehouseScope($freshUser, $normalizedTable, $whStockType, $whIsCarton)) {
                    return false;
                }
            }
        } elseif ($hasExplicitWarehouseRef) {
            // Explicit warehouse reference could not be resolved to a valid warehouse -> fail closed
            if (!$this->hasExplicitPermissionOrAny($freshUser, 'warehouses.view')) {
                return false;
            }
        } elseif ($contextStockType !== '' || $contextCartonSource) {
            if (!$this->canAccessWarehouseScope($freshUser, $normalizedTable, $contextStockType, $contextCartonSource)) {
                return false;
            }
        }

        // 3. Section & department scope isolation
        if (!empty($scopeContext['section_id'])) {
            if ($normalizedModule !== 'spare_parts'
                && !$this->hasExplicitPermissionOrAny($freshUser, ['workforce.view', 'workforce.fortnight', 'workforce.sections'])) {
                return false;
            }

            $userSectionId = $freshUser->getAttribute('section_id');
            if ($userSectionId !== null && $userSectionId !== '' && (int) $userSectionId !== (int) $scopeContext['section_id']) {
                return false;
            }
        }

        if (isset($scopeContext['department_id']) && $scopeContext['department_id'] !== null && $scopeContext['department_id'] !== '') {
            $userDept = $freshUser->getAttribute('department_id');
            if ($userDept !== null && $userDept !== '' && (int) $userDept !== (int) $scopeContext['department_id']) {
                return false;
            }
        }

        // 4. Optional user-attribute-level warehouse, client, and supplier isolation
        $userWarehouseId = $freshUser->getAttribute('warehouse_id');
        $userAllowedWarehouses = $freshUser->getAttribute('allowed_warehouse_ids');
        $hasUserWarehouseAttr = ($userWarehouseId !== null && $userWarehouseId !== '') || is_array($userAllowedWarehouses);

        if ($hasUserWarehouseAttr && (!empty($warehouseIds) || $hasExplicitWarehouseRef)) {
            $allowedWhIds = [];
            if (is_numeric($userWarehouseId) && (int) $userWarehouseId > 0) {
                $allowedWhIds[] = (int) $userWarehouseId;
            }
            if (is_array($userAllowedWarehouses)) {
                foreach ($userAllowedWarehouses as $entry) {
                    if (is_numeric($entry) && (int) $entry > 0) {
                        $allowedWhIds[] = (int) $entry;
                    }
                }
            }
            $allowedWhIds = array_values(array_unique($allowedWhIds));

            if (empty($warehouseIds) || empty($allowedWhIds)) {
                return false;
            }

            foreach ($warehouseIds as $whId) {
                if (!in_array($whId, $allowedWhIds, true)) {
                    return false;
                }
            }
        }

        $userClientId = $freshUser->getAttribute('client_id');
        if ($userClientId !== null && $userClientId !== '' && is_numeric($userClientId)) {
            $ctxClientId = $scopeContext['client_id'] ?? null;
            if ($ctxClientId !== null && $ctxClientId !== '' && (int) $ctxClientId !== (int) $userClientId) {
                return false;
            }
        }

        $userSupplierId = $freshUser->getAttribute('supplier_id');
        if ($userSupplierId !== null && $userSupplierId !== '' && is_numeric($userSupplierId)) {
            $ctxSupplierId = $scopeContext['supplier_id'] ?? null;
            if ($ctxSupplierId !== null && $ctxSupplierId !== '' && (int) $ctxSupplierId !== (int) $userSupplierId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Verify record/warehouse/module scope isolation for an alert without any Super Admin bypass.
     */
    public function canAccessAlertRecordScope(User $user, AiProactiveAlert $alert): bool
    {
        $meta = $this->extractAlertMetadata($alert);
        $module = strtolower(trim((string) ($meta['module'] ?? $alert->module_key ?? '')));
        $table = strtolower(trim((string) ($meta['table_name'] ?? '')));
        $scopeContext = is_array($meta['scope_context'] ?? null) ? $meta['scope_context'] : [];
        $entityType = $alert->entity_type !== null ? (string) $alert->entity_type : null;
        $entityId = $alert->entity_id !== null
            ? (int) $alert->entity_id
            : (isset($meta['record_id']) && is_numeric($meta['record_id']) ? (int) $meta['record_id'] : null);

        return $this->canAccessScopeContext($user, $module, $table, $scopeContext, $entityType, $entityId);
    }

    /**
     * Determine whether the user may view a specific proactive alert (zero Super Admin / Admin bypass).
     */
    public function canAccessAlert(User $user, AiProactiveAlert $alert): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null) {
            return false;
        }

        if (!$this->canUseProactiveCenter($freshUser)) {
            return false;
        }

        $meta = $this->extractAlertMetadata($alert);
        $permissionCodes = array_values(array_filter(array_map(
            static fn ($p): string => trim((string) $p),
            (array) ($meta['permission_codes'] ?? [])
        )));
        $required = trim((string) $alert->required_permission);

        $candidates = array_values(array_unique(array_merge(
            $this->parsePermissions($required),
            $permissionCodes
        )));

        if (empty($candidates)) {
            return false;
        }

        if (!$this->hasExplicitPermissionOrAny($freshUser, $candidates)) {
            return false;
        }

        return $this->canAccessAlertRecordScope($freshUser, $alert);
    }

    /**
     * Verify whether a user is explicitly authorized to navigate to a source-record target route
     * (and when an alert is supplied, verify alert + scope access as well).
     */
    public function canAccessAlertTargetRoute(User $user, ?string $route, ?AiProactiveAlert $alert = null): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null) {
            return false;
        }

        if ($alert !== null && !$this->canAccessAlert($freshUser, $alert)) {
            return false;
        }

        $trimmed = trim((string) ($route ?? ''));
        if ($trimmed === '' || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return false;
        }

        $pathOnly = strtok($trimmed, '?#');
        $normalizedPath = strtolower(rtrim((string) ($pathOnly !== false ? $pathOnly : ''), '/'));
        if ($normalizedPath === '') {
            $normalizedPath = '/';
        }

        $requiredPermissions = $this->requiredPermissionsForRoute($normalizedPath, $alert);
        if (empty($requiredPermissions)) {
            return false;
        }

        return $this->hasExplicitPermissionOrAny($freshUser, $requiredPermissions);
    }

    /**
     * Resolve the verified deep-link target route for an alert, or `null` if unauthorized.
     */
    public function resolveAuthorizedTargetRoute(User $user, AiProactiveAlert $alert): ?string
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null) {
            return null;
        }

        $meta = $this->extractAlertMetadata($alert);
        $candidate = trim((string) ($alert->route_path ?: ($meta['target_route'] ?? '')));
        if ($candidate === '') {
            return null;
        }

        return $this->canAccessAlertTargetRoute($freshUser, $candidate, $alert) ? $candidate : null;
    }

    /**
     * Resolve all active users eligible to receive notifications for an alert,
     * strictly excluding the acting user when provided (zero Super Admin / Admin bypass).
     *
     * @return Collection<int, User>
     */
    public function resolveEligibleRecipientsForAlert(AiProactiveAlert $alert, ?int $excludeUserId = null): Collection
    {
        $query = User::query()
            ->with('role')
            ->where('is_active', true)
            ->whereNull('deleted_at');

        if ($excludeUserId !== null && $excludeUserId > 0) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->get()
            ->filter(fn (User $user): bool => $this->canAccessAlert($user, $alert))
            ->values();
    }

    /**
     * Scope an AiProactiveAlert Eloquent query strictly to alerts the user may view
     * using explicit effective role permissions (zero Super Admin / Admin bypass).
     */
    public function filterAlertsQueryForUser(Builder $query, User $user): Builder
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || !$this->canUseProactiveCenter($freshUser)) {
            return $query->whereRaw('1 = 0');
        }

        $distinctPerms = AiProactiveAlert::query()
            ->distinct()
            ->pluck('required_permission')
            ->filter(static fn ($v): bool => is_string($v) && trim($v) !== '')
            ->values()
            ->all();

        $candidates = array_values(array_unique(array_merge(self::KNOWN_ALERT_PERMISSIONS, $distinctPerms)));
        $allowedPermStrings = [];

        foreach ($candidates as $permSpec) {
            if ($this->hasExplicitPermissionOrAny($freshUser, (string) $permSpec)) {
                $allowedPermStrings[] = (string) $permSpec;
            }
        }

        $allowedSinglePerms = [];
        foreach (Role::allPermissionKeys() as $singlePerm) {
            if (!Role::isExplicitOptInPermission($singlePerm) && $this->hasExplicitPermissionOrAny($freshUser, $singlePerm)) {
                $allowedSinglePerms[] = $singlePerm;
            }
        }
        $allowedSinglePerms = array_values(array_unique($allowedSinglePerms));

        if (empty($allowedPermStrings) && empty($allowedSinglePerms)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $subQuery) use ($allowedPermStrings, $allowedSinglePerms): void {
            $hasFirst = false;

            if (!empty($allowedPermStrings)) {
                $subQuery->whereIn('required_permission', $allowedPermStrings);
                $hasFirst = true;
            }

            foreach ($allowedSinglePerms as $perm) {
                if ($hasFirst) {
                    $subQuery->orWhereJsonContains('metrics->permission_codes', $perm);
                } else {
                    $subQuery->whereJsonContains('metrics->permission_codes', $perm);
                    $hasFirst = true;
                }
            }
        });
    }

    /**
     * Return a permission-filtered copy of a daily report containing ONLY sections
     * the user is authorized to read, regenerating summary_markdown & metrics accordingly.
     *
     * @return array<string, mixed>
     */
    public function filterReportForUser(AiProactiveReport $report, User $user): array
    {
        $canCenter = $this->canUseProactiveCenter($user);
        $rawSections = is_array($report->sections) ? $report->sections : [];
        $rawMetrics = is_array($report->metrics) ? $report->metrics : [];

        $filteredSections = [];
        $filteredMetrics = [];

        if ($canCenter) {
            foreach ($rawSections as $key => $sectionData) {
                if (!is_array($sectionData)) {
                    continue;
                }

                $sectionKey = (string) ($sectionData['key'] ?? $key);
                $perm = trim((string) ($sectionData['required_permission'] ?? self::SECTION_DEFAULT_PERMISSIONS[$sectionKey] ?? ''));
                if ($perm === '' || !$this->hasExplicitPermissionOrAny($user, $perm)) {
                    continue;
                }

                $filteredSections[$sectionKey] = $sectionData;
                $filteredMetrics[$sectionKey] = is_array($sectionData['metrics'] ?? null)
                    ? $sectionData['metrics']
                    : (is_array($rawMetrics[$sectionKey] ?? null) ? $rawMetrics[$sectionKey] : []);
            }
        }

        $allSectionsAllowed = $canCenter && !empty($rawSections) && count($filteredSections) === count($rawSections);

        $rawGeneratedVia = (string) ($report->generated_via ?? AiProactiveReport::GENERATED_DETERMINISTIC);
        $isAiGenerated = in_array($rawGeneratedVia, [AiProactiveReport::GENERATED_AI, 'unsloth'], true);
        $safeGeneratedVia = $isAiGenerated ? AiProactiveReport::GENERATED_AI : $rawGeneratedVia;

        if (!$canCenter || empty($filteredSections)) {
            $summaryMarkdown = "# {$report->title}\n\n_No module sections are authorized for your current permissions._";
        } elseif ($allSectionsAllowed && $isAiGenerated && trim((string) $report->summary_markdown) !== '') {
            $summaryMarkdown = (string) $report->summary_markdown;
        } else {
            $summaryMarkdown = $this->buildFilteredMarkdown($report, $filteredSections);
        }

        $emailPreview = is_array($report->email_payload_preview) ? $report->email_payload_preview : [];
        $sanitizedEmailPreview = [
            'delivery_enabled' => (bool) ($emailPreview['delivery_enabled'] ?? false),
            'mode' => (string) ($emailPreview['mode'] ?? 'prepared_only'),
            'subject' => (string) ($emailPreview['subject'] ?? $report->title),
            'recipient_count' => (int) ($emailPreview['recipient_count'] ?? 0),
            'sections' => array_keys($filteredSections),
            'generated_via' => $safeGeneratedVia,
        ];

        return [
            'id' => (int) $report->id,
            'report_uuid' => (string) $report->report_uuid,
            'run_id' => $report->run_id !== null ? (int) $report->run_id : null,
            'report_type' => (string) $report->report_type,
            'report_date' => $report->report_date ? $report->report_date->format('Y-m-d') : null,
            'period_start' => $report->period_start?->toIso8601String(),
            'period_end' => $report->period_end?->toIso8601String(),
            'title' => (string) $report->title,
            'summary_markdown' => $summaryMarkdown,
            'sections' => $filteredSections,
            'metrics' => $filteredMetrics,
            'email_status' => (string) $report->email_status,
            'email_payload_preview' => $sanitizedEmailPreview,
            'generated_via' => $safeGeneratedVia,
            'authorized_section_count' => count($filteredSections),
            'created_at' => $report->created_at?->toIso8601String(),
            'updated_at' => $report->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Evaluate whether the user may stage a mutation proposal from a proactive alert.
     *
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   module: ?string,
     *   executable: bool,
     *   required_permissions: array<int, string>
     * }
     */
    public function canPrepareProposalForAlert(User $user, AiProactiveAlert $alert): array
    {
        $recommended = is_array($alert->recommended_action) ? $alert->recommended_action : [];
        $targetModule = trim((string) ($recommended['module'] ?? $alert->module_key));

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || !$this->canAccessAlert($freshUser, $alert)) {
            return [
                'allowed' => false,
                'reason' => 'You do not have permission to access this proactive alert.',
                'module' => $targetModule !== '' ? $targetModule : null,
                'executable' => false,
                'required_permissions' => [],
            ];
        }

        if (!$this->hasExplicitRolePermission($freshUser, 'ai.mutations.propose')) {
            return [
                'allowed' => false,
                'reason' => 'Missing explicit opt-in permission: ai.mutations.propose.',
                'module' => $targetModule !== '' ? $targetModule : null,
                'executable' => false,
                'required_permissions' => ['ai.mutations.propose'],
            ];
        }

        if ($targetModule === 'spare_parts') {
            $actionType = strtolower(trim((string) ($recommended['action_type'] ?? 'spare_parts.stock_in')));
            $writePerm = str_contains($actionType, 'stock_out')
                ? 'spare_parts.stock_out'
                : 'spare_parts.stock_in';

            $hasView = $this->hasExplicitPermissionOrAny($freshUser, 'spare_parts.view');
            $hasWrite = $this->hasExplicitPermissionOrAny($freshUser, [$writePerm, 'spare_parts.edit']);

            if (!$hasView || !$hasWrite) {
                return [
                    'allowed' => false,
                    'reason' => "Missing spare parts permission ({$writePerm}).",
                    'module' => 'spare_parts',
                    'executable' => true,
                    'required_permissions' => ['ai.mutations.propose', 'spare_parts.view', $writePerm],
                ];
            }

            return [
                'allowed' => true,
                'reason' => null,
                'module' => 'spare_parts',
                'executable' => true,
                'required_permissions' => ['ai.mutations.propose', 'spare_parts.view', $writePerm],
            ];
        }

        if ($targetModule === 'charges') {
            $candidates = $alert->module_key === 'charges'
                ? ['charges.create', 'charges.edit']
                : ['charges.create', 'charges.edit', 'supplier_invoices.settlement', 'client_invoices.settlement'];

            $matched = $this->firstMatchedExplicitPermission($freshUser, $candidates);
            if ($matched === null) {
                return [
                    'allowed' => false,
                    'reason' => 'Missing permission to prepare a charges/settlement draft proposal.',
                    'module' => 'charges',
                    'executable' => false,
                    'required_permissions' => ['ai.mutations.propose', 'charges.edit'],
                ];
            }

            return [
                'allowed' => true,
                'reason' => null,
                'module' => 'charges',
                'executable' => false,
                'required_permissions' => ['ai.mutations.propose', $matched],
            ];
        }

        if ($targetModule === 'inventory') {
            $candidates = ['inventory.edit', 'inventory.create', 'inventories.edit', 'inventories.create'];
            $matched = $this->firstMatchedExplicitPermission($freshUser, $candidates);
            if ($matched === null) {
                return [
                    'allowed' => false,
                    'reason' => 'Missing permission to prepare an inventory reconciliation draft proposal.',
                    'module' => 'inventory',
                    'executable' => false,
                    'required_permissions' => ['ai.mutations.propose', 'inventory.edit'],
                ];
            }

            return [
                'allowed' => true,
                'reason' => null,
                'module' => 'inventory',
                'executable' => false,
                'required_permissions' => ['ai.mutations.propose', $matched],
            ];
        }

        return [
            'allowed' => false,
            'reason' => "Module '{$targetModule}' does not support proposal staging.",
            'module' => $targetModule !== '' ? $targetModule : null,
            'executable' => false,
            'required_permissions' => [],
        ];
    }

    /**
     * Check whether a user can execute a given monitor key (zero Super Admin / Admin bypass).
     */
    public function canRunMonitor(User $user, string $monitorKey): bool
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || !$this->canRunProactive($freshUser)) {
            return false;
        }

        return match ($monitorKey) {
            'low_spare_parts' => $this->hasExplicitPermissionOrAny($freshUser, 'spare_parts.view'),
            'overdue_invoices' => $this->hasExplicitPermissionOrAny($freshUser, [
                'supplier_invoices.view',
                'supplier_invoices.settlement',
                'client_invoices.view',
                'client_invoices.settlement',
                'invoices.view',
            ]),
            'inventory_discrepancies' => $this->hasExplicitPermissionOrAny($freshUser, ['inventory.view', 'inventories.view']),
            default => false,
        };
    }

    public function isActiveUser(User $user): bool
    {
        return $this->resolveFreshActiveUser($user) !== null;
    }

    private function roleHasExplicitPermission(Role $role, string $permission): bool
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

        // Explicit opt-in keys (ai.mutations.*) require exact verbatim presence; never wildcard .manage
        if (Role::isExplicitOptInPermission($cleanPermission)) {
            return false;
        }

        if (str_contains($cleanPermission, '.')) {
            $module = explode('.', $cleanPermission, 2)[0];
            if ($module !== '' && $cleanPermission !== $module . '.manage' && in_array($module . '.manage', $perms, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fallback lookup for warehouse IDs when `scope_context` omits them and only `entity_id` is available.
     *
     * @return array<int, int>
     */
    private function resolveWarehouseIdsFromRecordFallback(string $table, ?string $entityType, int $entityId): array
    {
        $normalizedEntity = strtolower(trim((string) ($entityType ?? '')));
        $ids = [];

        try {
            if ($table === 'warehouses' || $normalizedEntity === 'warehouse') {
                return [$entityId];
            }

            if ($table === 'warehouse_balances' || $normalizedEntity === 'warehousebalance') {
                $whId = DB::table('warehouse_balances')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'warehouse_balance_operations' || $normalizedEntity === 'warehousebalanceoperation') {
                $balanceId = DB::table('warehouse_balance_operations')->where('id', $entityId)->value('warehouse_balance_id');
                if (is_numeric($balanceId) && (int) $balanceId > 0) {
                    $whId = DB::table('warehouse_balances')->where('id', (int) $balanceId)->value('warehouse_id');
                    if (is_numeric($whId) && (int) $whId > 0) {
                        $ids[] = (int) $whId;
                    }
                }
            } elseif ($table === 'spare_parts' || in_array($normalizedEntity, ['sparepart', 'spare_part'], true)) {
                $whId = DB::table('spare_parts')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'spare_part_movements' || $normalizedEntity === 'sparepartmovement') {
                $partId = DB::table('spare_part_movements')->where('id', $entityId)->value('spare_part_id');
                if (is_numeric($partId) && (int) $partId > 0) {
                    $whId = DB::table('spare_parts')->where('id', (int) $partId)->value('warehouse_id');
                    if (is_numeric($whId) && (int) $whId > 0) {
                        $ids[] = (int) $whId;
                    }
                }
            } elseif ($table === 'detail_charges' || $normalizedEntity === 'detailcharge') {
                $whId = DB::table('detail_charges')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'detail_productions' || $normalizedEntity === 'detailproduction') {
                $whId = DB::table('detail_productions')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'detail_shippings' || $normalizedEntity === 'detailshipping') {
                $whId = DB::table('detail_shippings')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'detail_inventories' || $normalizedEntity === 'detailinventory') {
                $whId = DB::table('detail_inventories')->where('id', $entityId)->value('warehouse_id');
                if (is_numeric($whId) && (int) $whId > 0) {
                    $ids[] = (int) $whId;
                }
            } elseif ($table === 'detail_warehouse_transfers' || $normalizedEntity === 'detailwarehousetransfer') {
                $row = DB::table('detail_warehouse_transfers')
                    ->where('id', $entityId)
                    ->first(['source_warehouse_id', 'destination_warehouse_id']);
                if ($row !== null) {
                    if (is_numeric($row->source_warehouse_id) && (int) $row->source_warehouse_id > 0) {
                        $ids[] = (int) $row->source_warehouse_id;
                    }
                    if (is_numeric($row->destination_warehouse_id) && (int) $row->destination_warehouse_id > 0) {
                        $ids[] = (int) $row->destination_warehouse_id;
                    }
                }
            } elseif ($table === 'warehouse_transfers' || $normalizedEntity === 'warehousetransfer') {
                $rows = DB::table('detail_warehouse_transfers')
                    ->where('warehouse_transfer_id', $entityId)
                    ->get(['source_warehouse_id', 'destination_warehouse_id']);
                foreach ($rows as $row) {
                    if (is_numeric($row->source_warehouse_id) && (int) $row->source_warehouse_id > 0) {
                        $ids[] = (int) $row->source_warehouse_id;
                    }
                    if (is_numeric($row->destination_warehouse_id) && (int) $row->destination_warehouse_id > 0) {
                        $ids[] = (int) $row->destination_warehouse_id;
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }

        return array_values(array_unique($ids));
    }

    private function canAccessWarehouseScope(User $freshUser, string $table, string $stockType, bool $isCartonSource): bool
    {
        $normalizedType = strtolower(trim($stockType));

        if ($normalizedType === 'spare_parts') {
            return $this->hasExplicitPermissionOrAny($freshUser, 'spare_parts.view');
        }

        if ($isCartonSource || in_array($normalizedType, ['emballage', 'packaging'], true)) {
            $allowedPerms = in_array($table, ['warehouses', 'warehouse_balances', 'warehouse_balance_operations'], true)
                ? ['warehouses.view']
                : ['warehouses.view', 'settings.packages'];

            return $this->hasExplicitPermissionOrAny($freshUser, $allowedPerms);
        }

        if (in_array($normalizedType, ['third_party', 'client'], true)) {
            return $this->hasExplicitPermissionOrAny($freshUser, [
                'warehouses.view',
                'warehouses.storage_invoices',
                'warehouses.sejour_rates',
            ]);
        }

        if (in_array($normalizedType, ['company', 'fishtype'], true)) {
            return $this->hasExplicitPermissionOrAny($freshUser, 'warehouses.view');
        }

        // Unknown or missing stock_type -> fail closed requiring explicit warehouses.view
        return $this->hasExplicitPermissionOrAny($freshUser, 'warehouses.view');
    }

    /**
     * Resolve explicit RBAC permissions required to navigate to an internal ERP route.
     *
     * @return array<int, string>
     */
    private function requiredPermissionsForRoute(string $normalizedPath, ?AiProactiveAlert $alert = null): array
    {
        // Specific spare_parts override when an alert's warehouse has stock_type === 'spare_parts'
        if ($alert !== null && ($normalizedPath === '/warehouses' || str_starts_with($normalizedPath, '/warehouses/')
            || $normalizedPath === '/spare-parts' || str_starts_with($normalizedPath, '/spare-parts/'))) {
            $meta = $this->extractAlertMetadata($alert);
            $scopeContext = is_array($meta['scope_context'] ?? null) ? $meta['scope_context'] : [];
            $stockType = strtolower(trim((string) ($scopeContext['stock_type'] ?? '')));
            $whId = isset($scopeContext['warehouse_id']) && is_numeric($scopeContext['warehouse_id'])
                ? (int) $scopeContext['warehouse_id']
                : null;
            if ($stockType === '' && $whId !== null && $whId > 0) {
                $wh = Warehouse::withTrashed()->select(['id', 'stock_type'])->find($whId);
                if ($wh !== null) {
                    $stockType = strtolower(trim((string) $wh->stock_type));
                }
            }
            if ($stockType === 'spare_parts') {
                return ['spare_parts.view'];
            }
        }

        $prefixMap = [
            '/parameters/fortnight-settings' => ['workforce.fortnight', 'settings.fortnight', 'settings.manage'],
            '/parameters/client-management' => ['shippings.view', 'client_invoices.view', 'settings.manage'],
            '/parameters/supplier-management' => ['charges.view', 'supplier_invoices.view', 'spare_parts.view', 'settings.manage'],
            '/parameters/company-settings' => ['settings.company', 'settings.manage', 'users.manage'],
            '/parameters/cost-configuration-management' => ['settings.cost_configuration', 'settings.manage'],
            '/parameters/static-charge-management' => ['settings.static_charges', 'settings.manage'],
            '/parameters/charge-management' => ['settings.charges', 'settings.manage'],
            '/parameters/production-management' => ['settings.production', 'settings.manage'],
            '/parameters/shipping-management' => ['settings.shippings', 'settings.manage'],
            '/parameters/warehouse-management' => ['settings.warehouses', 'settings.manage'],
            '/parameters/detail-inventory-category-management' => ['settings.inventory_categories', 'settings.manage'],
            '/parameters/warehouse-transfer-category-management' => ['settings.transfer_categories', 'settings.manage'],
            '/parameters/fish-management' => ['settings.fish', 'settings.manage', 'warehouses.view'],
            '/parameters/guano-management' => ['settings.guano', 'settings.manage'],
            '/parameters/package-management' => ['settings.packages', 'settings.manage'],
            '/parameters/bank-name-management' => ['settings.banks', 'settings.manage'],
            '/parameters/chart-management' => ['settings.charts', 'settings.manage', 'dashboard.view'],
            '/charges' => ['charges.view'],
            '/production' => ['production.view'],
            '/quality-control' => ['quality_control.view', 'production.view'],
            '/shippings' => ['shippings.view'],
            '/storage-invoices' => ['warehouses.storage_invoices', 'warehouses.view'],
            '/warehouses' => ['warehouses.view', 'warehouses.storage_invoices', 'warehouses.sejour_rates'],
            '/warehouse-transfers' => ['warehouse_transfers.view'],
            '/inventory' => ['inventory.view', 'inventories.view'],
            '/spare-parts' => ['spare_parts.view'],
            '/client-invoices' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            '/client_invoice' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
            '/supplier-invoices' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            '/supplier_invoice' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
            '/accounting' => ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'],
            '/order-transfers' => ['order_transfers.view'],
            '/workforce' => ['workforce.view', 'workforce.fortnight', 'workforce.sections', 'workforce.absence', 'workforce.corporals', 'workforce.teams'],
            '/admin/users' => ['users.manage', 'users.roles'],
            '/users' => ['users.manage', 'users.roles'],
            '/settings' => [
                'settings.manage', 'settings.company', 'settings.warehouses', 'settings.fish',
                'settings.charges', 'settings.shippings', 'settings.production',
                'settings.inventory_categories', 'settings.transfer_categories', 'settings.guano',
                'settings.packages', 'settings.banks', 'settings.fortnight', 'settings.charts',
                'settings.static_charges', 'settings.cost_configuration',
            ],
            '/parameters' => [
                'settings.manage', 'settings.company', 'settings.warehouses', 'settings.fish',
                'settings.charges', 'settings.shippings', 'settings.production',
                'settings.inventory_categories', 'settings.transfer_categories', 'settings.guano',
                'settings.packages', 'settings.banks', 'settings.fortnight', 'settings.charts',
                'settings.static_charges', 'settings.cost_configuration',
            ],
            '/main-dashboard' => ['dashboard.view'],
        ];

        foreach ($prefixMap as $prefix => $perms) {
            if ($normalizedPath === $prefix || str_starts_with($normalizedPath, $prefix . '/')) {
                return $perms;
            }
        }

        return [];
    }

    /**
     * @param string|array<int, string> $permissions
     * @return array<int, string>
     */
    private function parsePermissions(string|array $permissions): array
    {
        $rawList = is_string($permissions) ? [$permissions] : $permissions;
        $out = [];

        foreach ($rawList as $entry) {
            foreach (explode('|', (string) $entry) as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $out[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param array<int, string> $candidates
     */
    private function firstMatchedExplicitPermission(User $user, array $candidates): ?string
    {
        foreach ($candidates as $perm) {
            if ($this->hasExplicitPermissionOrAny($user, $perm)) {
                return $perm;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $filteredSections
     */
    private function buildFilteredMarkdown(AiProactiveReport $report, array $filteredSections): string
    {
        $dateLabel = $report->report_date ? $report->report_date->format('Y-m-d') : now()->toDateString();
        $lines = [
            "# {$report->title}",
            "Date: {$dateLabel}",
            '',
        ];

        foreach ($filteredSections as $sectionKey => $section) {
            $sectionMd = trim((string) ($section['markdown'] ?? ''));
            if ($sectionMd !== '') {
                $lines[] = $sectionMd;
                $lines[] = '';
                continue;
            }

            $heading = (string) ($section['title'] ?? ucfirst(str_replace('_', ' ', (string) $sectionKey)));
            $lines[] = "## {$heading}";
            $metrics = is_array($section['metrics'] ?? null) ? $section['metrics'] : [];
            foreach ($metrics as $mKey => $mVal) {
                if (is_scalar($mVal)) {
                    $lines[] = "- {$mKey}: {$mVal}";
                }
            }
            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }
}
