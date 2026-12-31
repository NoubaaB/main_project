<?php

namespace App\Services\Audit;

use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Strict zero-bypass RBAC permission guard for Stage 9C Read-Only Audit Log Center.
 *
 * Security invariants:
 * - Always reloads User + Role fresh from DB (`is_active === true`, non-deleted) on every call.
 * - NEVER checks `is_super_admin`, `isSuperAdmin()`, role names, `$user->hasPermission()`,
 *   `$role->hasPermission()`, or `<module>.manage` wildcards.
 * - Checks `$role->permissions` directly for verbatim key presence.
 * - Fail-closed on unmapped `auditable_type` values and unconditionally excludes `PasswordResetLog`.
 */
class AuditPermissionGuard
{
    public const SOURCE_GENERAL_AUDIT = 'general_audit';
    public const SOURCE_AI_MUTATIONS = 'ai_mutations';
    public const SOURCE_ACCOUNTING_JOURNAL = 'accounting_journal';
    public const SOURCE_AI_TOOL_CALLS = 'ai_tool_calls';

    public const ALL_SOURCES = [
        self::SOURCE_GENERAL_AUDIT,
        self::SOURCE_AI_MUTATIONS,
        self::SOURCE_ACCOUNTING_JOURNAL,
        self::SOURCE_AI_TOOL_CALLS,
    ];

    public const PERM_USERS_MANAGE = 'users.manage';
    public const PERM_AI_MUTATIONS_VIEW_AUDIT = 'ai.mutations.view_audit';
    public const PERM_ACCOUNTING_FEC_VIEW = 'accounting.fec.view';
    public const PERM_AI_PROMPT_VIEW = 'ai_prompt.view';
    public const PERM_AI_VIEW_SQL = 'ai.view_sql';

    public const AUDIT_ENTRY_PERMISSIONS = [
        self::PERM_USERS_MANAGE,
        self::PERM_AI_MUTATIONS_VIEW_AUDIT,
        self::PERM_ACCOUNTING_FEC_VIEW,
        self::PERM_AI_PROMPT_VIEW,
    ];

    public const TRACKED_PERMISSIONS = [
        self::PERM_USERS_MANAGE,
        self::PERM_AI_MUTATIONS_VIEW_AUDIT,
        self::PERM_ACCOUNTING_FEC_VIEW,
        self::PERM_AI_PROMPT_VIEW,
        self::PERM_AI_VIEW_SQL,
    ];

    /**
     * General Audit (`audit_logs`) normalized basename -> required explicit module permission(s) (OR).
     * Requires explicit `users.manage` PLUS at least one listed module permission.
     *
     * @var array<string, array<int, string>>
     */
    public const GENERAL_AUDIT_TYPE_PERMISSIONS = [
        // Charges & Reminders
        'Charge' => ['charges.view'],
        'DetailCharge' => ['charges.view'],
        'ChargeReminder' => ['charges.view'],

        // Production & Quality Control
        'Production' => ['production.view'],
        'DetailProduction' => ['production.view'],
        'QualityControl' => ['quality_control.view', 'production.view'],
        'QualityControlItem' => ['quality_control.view', 'production.view'],
        'QualityParameter' => ['settings.quality', 'settings.manage', 'quality_control.view'],
        'QualityTemplate' => ['settings.quality', 'settings.manage', 'quality_control.view'],
        'QualitySetting' => ['settings.quality', 'settings.manage', 'quality_control.view'],

        // Shippings
        'Shipping' => ['shippings.view'],
        'DetailShipping' => ['shippings.view'],

        // Warehouses & Storage
        'Warehouse' => ['warehouses.view'],
        'WarehouseBalance' => ['warehouses.view'],
        'WarehouseBalanceOperation' => ['warehouses.view'],
        'WarehouseStockReset' => ['warehouses.view'],
        'SejourRate' => ['warehouses.view'],
        'StorageInvoice' => ['warehouses.storage_invoices', 'warehouses.view'],
        'StorageInvoiceLine' => ['warehouses.storage_invoices', 'warehouses.view'],

        // Warehouse Transfers & Inventory
        'WarehouseTransfer' => ['warehouse_transfers.view'],
        'DetailWarehouseTransfer' => ['warehouse_transfers.view'],
        'Inventory' => ['inventory.view'],
        'DetailInventory' => ['inventory.view'],

        // Spare Parts
        'SparePart' => ['spare_parts.view'],
        'SparePartCategory' => ['spare_parts.view'],
        'SparePartMovement' => ['spare_parts.view'],
        'SparePartInvoiceItem' => ['spare_parts.view'],

        // Client & Supplier Invoices / Closings / Order Transfers
        'ClientInvoice' => ['client_invoices.view', 'client_invoices.settlement'],
        'ClientPayment' => ['client_invoices.view', 'client_invoices.settlement'],
        'ClientFiscalYearClosing' => ['client_invoices.view', 'client_invoices.settlement'],
        'ClientFiscalYearClosingLine' => ['client_invoices.view', 'client_invoices.settlement'],
        'SupplierInvoice' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'SupplierPayment' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'SupplierPaymentOrder' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'SupplierPaymentOrderInvoice' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'FiscalYearClosing' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'FiscalYearClosingLine' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
        'OrderTransfer' => ['order_transfers.view'],
        'OrderTransferBeneficiary' => ['order_transfers.view'],

        // Accounting & Stage 8B FEC
        'RapportANouveau' => ['accounting.chef', 'accounting.fec.view'],
        'ProfitAndLossAccount' => ['accounting.chef', 'accounting.fec.view'],
        'AccountingEntry' => ['accounting.fec.view'],
        'AccountingAccount' => ['accounting.fec.view'],
        'AccountingAccountMapping' => ['accounting.fec.view'],
        'AccountingFecSetting' => ['accounting.fec.view'],
        'AccountingJournal' => ['accounting.fec.view'],
        'AccountingOpeningBalances' => ['accounting.fec.view'],
        'AccountingBackfill' => ['accounting.fec.view'],
        'FecExport' => ['accounting.fec.view'],
        'AccountingFecExport' => ['accounting.fec.view'],

        // Workforce / HR
        'Workforce' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'WorkforceMovement' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'WorkforceFortnightPayment' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'FortnightActivity' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'Corporal' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'Team' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],
        'Section' => ['workforce.view', 'workforce.fortnight', 'workforce.absence', 'workforce.statistics'],

        // Record Issues
        'RecordIssue' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view'],

        // Settings & Master Parameters
        'WarehouseCategory' => ['settings.warehouses', 'settings.manage', 'warehouses.view'],
        'ChargeCategory' => ['settings.charges', 'settings.manage', 'charges.view'],
        'DetailChargeCategory' => ['settings.charges', 'settings.manage', 'charges.view'],
        'ShippingCategory' => ['settings.shippings', 'settings.manage', 'shippings.view'],
        'DetailShippingCategory' => ['settings.shippings', 'settings.manage', 'shippings.view'],
        'ProductionCategory' => ['settings.production', 'settings.manage', 'production.view'],
        'DetailProductionCategory' => ['settings.production', 'settings.manage', 'production.view'],
        'DetailInventoryCategory' => ['settings.inventory_categories', 'settings.manage', 'inventory.view'],
        'WarehouseTransferCategory' => ['settings.transfer_categories', 'settings.manage', 'warehouse_transfers.view'],
        'FishType' => ['settings.fish', 'settings.manage'],
        'FishFamily' => ['settings.fish', 'settings.manage'],
        'FishProcessType' => ['settings.fish', 'settings.manage'],
        'FishTypeWap' => ['settings.fish', 'settings.manage'],
        'FishTypePrice' => ['settings.fish', 'settings.manage'],
        'GuanoType' => ['settings.guano', 'settings.manage'],
        'GuanoTypePrice' => ['settings.guano', 'settings.manage'],
        'PackageType' => ['settings.packages', 'settings.manage'],
        'PackageTypeComponent' => ['settings.packages', 'settings.manage'],
        'PackageTypeStock' => ['settings.packages', 'settings.manage'],
        'PackageSecondaryConfig' => ['settings.packages', 'settings.manage'],
        'PackageTypePrice' => ['settings.packages', 'settings.manage'],
        'BankName' => ['settings.banks', 'settings.manage'],
        'CompanySetting' => ['settings.company', 'settings.manage'],
        'InvoiceLayoutSetting' => ['settings.company', 'settings.manage'],
        'FortnightSetting' => ['settings.fortnight', 'settings.manage'],
        'CustomChart' => ['settings.charts', 'settings.manage', 'dashboard.view'],
        'CustomChartSeries' => ['settings.charts', 'settings.manage', 'dashboard.view'],
        'StaticCharge' => ['settings.static_charges', 'settings.manage'],
        'CostConfiguration' => ['settings.cost_configuration', 'settings.manage'],
        'Supplier' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Client' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'MergedProvider' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Fishery' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Ship' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Origin' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Truck' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],
        'Formula' => ['settings.manage', 'charges.view', 'production.view', 'shippings.view', 'supplier_invoices.view', 'client_invoices.view'],

        // User & Role Management
        'User' => ['users.manage', 'users.roles'],
        'Role' => ['users.manage', 'users.roles'],

        // AI Assistant & Proactive Monitoring
        'AiToolCall' => ['ai_prompt.view', 'ai.chat.view'],
        'AiAttachment' => ['ai_prompt.view', 'ai.chat.view'],
        'AiConversation' => ['ai_prompt.view', 'ai.chat.view'],
        'AiMessage' => ['ai_prompt.view', 'ai.chat.view'],
        'AiTrigger' => ['ai_prompt.view', 'ai.triggers.view'],
        'AiTriggerLog' => ['ai_prompt.view', 'ai.triggers.view'],
        'AiTriggerAlert' => ['ai_prompt.view', 'ai.triggers.view'],
        'AiProactiveRun' => ['ai_prompt.view', 'ai.proactive.view'],
        'AiProactiveReport' => ['ai_prompt.view', 'ai.proactive.view'],
        'AiChangeEvaluation' => ['ai_prompt.view', 'ai.proactive.view'],
        'AiProactiveAlert' => ['ai_prompt.view', 'ai.proactive.view'],

        // AI Mutations & Data Entry
        'AiMutationAuditLog' => ['ai.mutations.view_audit'],
        'AiMutationProposal' => ['ai.mutations.view_audit'],
        'AiDataEntryBatch' => ['ai.mutations.view_audit'],
        'AiDataEntryChunk' => ['ai.mutations.view_audit'],
    ];

    /**
     * Normalized `auditable_type` basenames in `audit_logs` restricted to `audit_logs.user_id = authUser.id`.
     *
     * @var array<int, string>
     */
    public const SELF_SCOPED_GENERAL_AUDIT_TYPES = [
        'AiProactiveAlert',
    ];

    /**
     * Normalized `auditable_type` basenames unconditionally excluded from Stage 9C.
     *
     * @var array<int, string>
     */
    public const EXCLUDED_GENERAL_AUDIT_TYPES = [
        'PasswordResetLog',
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

        $rolePerms = $this->extractCleanPermissions($freshUser->role);
        foreach ($candidates as $perm) {
            if (!in_array($perm, $rolePerms, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Assert that the user is active and explicitly holds at least one audit-eligible permission.
     *
     * @throws AuthorizationException
     */
    public function assertAnyAuditPermission(?User $user): User
    {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('Forbidden: inactive user or missing role.');
        }

        if (!$this->hasExplicitPermission($freshUser, self::AUDIT_ENTRY_PERMISSIONS)) {
            throw new AuthorizationException('Forbidden: explicit audit permission required.');
        }

        return $freshUser;
    }

    /**
     * Assert that the user explicitly holds the required permission for the given audit source.
     *
     * @throws AuthorizationException
     */
    public function assertSourcePermission(?User $user, string $source): User
    {
        if ($user === null) {
            throw new AuthorizationException('Unauthorized.');
        }

        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            throw new AuthorizationException('Forbidden: inactive user or missing role.');
        }

        $required = $this->requiredPermissionForSource($source);
        if ($required === null || !$this->hasExplicitPermission($freshUser, $required)) {
            throw new AuthorizationException("Forbidden: explicit permission required for source '{$source}'.");
        }

        return $freshUser;
    }

    public function requiredPermissionForSource(string $source): ?string
    {
        return match ($source) {
            self::SOURCE_GENERAL_AUDIT => self::PERM_USERS_MANAGE,
            self::SOURCE_AI_MUTATIONS => self::PERM_AI_MUTATIONS_VIEW_AUDIT,
            self::SOURCE_ACCOUNTING_JOURNAL => self::PERM_ACCOUNTING_FEC_VIEW,
            self::SOURCE_AI_TOOL_CALLS => self::PERM_AI_PROMPT_VIEW,
            default => null,
        };
    }

    /**
     * Return all sources explicitly permitted for the user, in deterministic display order.
     *
     * @return array<int, string>
     */
    public function permittedSources(User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null) {
            return [];
        }

        $permitted = [];
        foreach (self::ALL_SOURCES as $source) {
            $req = $this->requiredPermissionForSource($source);
            if ($req !== null && $this->hasExplicitPermission($freshUser, $req)) {
                $permitted[] = $source;
            }
        }

        return $permitted;
    }

    /**
     * Return verbatim capability flags for the audit center UI.
     *
     * @return array<string, bool>
     */
    public function permissionsMapForUser(?User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        $role = $freshUser?->role;
        $rolePerms = $role !== null ? $this->extractCleanPermissions($role) : [];

        $map = [];
        foreach (self::TRACKED_PERMISSIONS as $perm) {
            $map[$perm] = $role !== null && in_array($perm, $rolePerms, true);
        }

        return $map;
    }

    /**
     * Normalize an `auditable_type` value (short basename or FQCN) to its short class basename.
     */
    public function normalizeEntityType(string $entityType): string
    {
        $clean = trim($entityType);
        if ($clean === '') {
            return '';
        }

        return class_basename(str_replace('/', '\\', $clean));
    }

    /**
     * Return the list of normalized `auditable_type` basenames the user is allowed to view in `general_audit`.
     *
     * @return array<int, string>
     */
    public function permittedGeneralAuditBasenames(User $user): array
    {
        $freshUser = $this->resolveFreshActiveUser($user);
        if ($freshUser === null || $freshUser->role === null) {
            return [];
        }

        if (!$this->hasExplicitPermission($freshUser, self::PERM_USERS_MANAGE)) {
            return [];
        }

        $rolePerms = $this->extractCleanPermissions($freshUser->role);
        $allowed = [];

        foreach (self::GENERAL_AUDIT_TYPE_PERMISSIONS as $basename => $requiredAny) {
            if (in_array($basename, self::EXCLUDED_GENERAL_AUDIT_TYPES, true)) {
                continue;
            }

            foreach ($requiredAny as $perm) {
                if (in_array($perm, $rolePerms, true)) {
                    $allowed[] = $basename;
                    break;
                }
            }
        }

        return $allowed;
    }

    /**
     * Return SQL-ready `auditable_type` variants (both `'Type'` and `'App\Models\Type'`)
     * for all `general_audit` types permitted for the user.
     *
     * @return array<int, string>
     */
    public function permittedGeneralAuditTypes(User $user): array
    {
        $basenames = $this->permittedGeneralAuditBasenames($user);

        return $this->expandTypeVariants($basenames);
    }

    /**
     * Expand a list of basenames to both short and `App\Models\*` FQCN variants.
     *
     * @param array<int, string> $basenames
     * @return array<int, string>
     */
    public function expandTypeVariants(array $basenames): array
    {
        $variants = [];
        foreach ($basenames as $name) {
            $base = $this->normalizeEntityType($name);
            if ($base === '' || in_array($base, self::EXCLUDED_GENERAL_AUDIT_TYPES, true)) {
                continue;
            }
            $variants[] = $base;
            $variants[] = 'App\\Models\\' . $base;
        }

        return array_values(array_unique($variants));
    }

    /**
     * Fail-closed check whether a user can view a specific `auditable_type` in `general_audit`.
     */
    public function canAccessGeneralAuditEntityType(User $user, string $entityType): bool
    {
        $basename = $this->normalizeEntityType($entityType);
        if ($basename === '' || in_array($basename, self::EXCLUDED_GENERAL_AUDIT_TYPES, true)) {
            return false;
        }

        return in_array($basename, $this->permittedGeneralAuditBasenames($user), true);
    }

    public function isSelfScopedGeneralAuditType(string $entityType): bool
    {
        $basename = $this->normalizeEntityType($entityType);

        return in_array($basename, self::SELF_SCOPED_GENERAL_AUDIT_TYPES, true);
    }

    public function canViewAllAiToolCalls(User $user): bool
    {
        return $this->hasAllExplicitPermissions($user, [
            self::PERM_AI_PROMPT_VIEW,
            self::PERM_USERS_MANAGE,
        ]);
    }

    public function canViewAiSql(User $user): bool
    {
        return $this->hasExplicitPermission($user, self::PERM_AI_VIEW_SQL);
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
