<?php

namespace App\Services\Ai\DataEntry;

use App\Models\AiDataEntryBatch;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\DataEntry\Adapters\FortnightActivityDataEntryAdapter;
use App\Services\Ai\DataEntry\Adapters\ReferenceTableDataEntryAdapter;
use App\Services\Ai\DataEntry\Adapters\SparePartDataEntryAdapter;
use App\Services\Ai\ErpSchemaInspector;
use InvalidArgumentException;

/**
 * Metadata-only allowlist registry for the AI Data Entry Engine.
 *
 * Explicitly denies unmapped tables, sensitive/financial/auth tables
 * (users, roles, invoices, client_invoices, supplier_invoices, payments,
 * ai_*, sessions, personal_access_tokens), raw SQL, and hard_delete.
 */
class DataEntryTableRegistry
{
    /**
     * Sensitive / financial / auth tables explicitly denied from generic Data Entry.
     *
     * @var array<int, string>
     */
    public const EXPLICITLY_DENIED_TABLES = [
        'users',
        'roles',
        'permissions',
        'audit_logs',
        'notifications',
        'mail_settings',
        'sessions',
        'personal_access_tokens',
        'password_reset_tokens',
        'password_resets',
        'password_reset_logs',
        'push_subscriptions',
        'invoices',
        'client_invoices',
        'supplier_invoices',
        'storage_invoices',
        'storage_invoice_lines',
        'payments',
        'client_payments',
        'supplier_payments',
        'supplier_payment_orders',
        'supplier_payment_order_invoices',
        'order_transfers',
        'order_transfer_beneficiaries',
        'fiscal_year_closings',
        'fiscal_year_closing_lines',
        'client_fiscal_year_closings',
        'client_fiscal_year_closing_lines',
        'rapport_a_nouveaus',
        'profit_and_loss_accounts',
        'workforce_fortnight_payments',
        'ai_conversations',
        'ai_messages',
        'ai_triggers',
        'ai_trigger_logs',
        'ai_query_messages',
        'ai_tool_calls',
        'ai_attachments',
        'ai_mutation_proposals',
        'ai_mutation_audit_logs',
        'ai_data_entry_batches',
        'ai_data_entry_chunks',
        'ai_proactive_runs',
        'ai_proactive_alerts',
        'ai_proactive_alert_states',
        'ai_proactive_reports',
        'ai_change_evaluations',
        'ai_alert_deliveries',
        'ai_user_alert_preferences',
    ];

    /**
     * Operations strictly prohibited in the Data Entry Engine.
     *
     * @var array<int, string>
     */
    public const PROHIBITED_OPERATIONS = [
        'hard_delete',
        'delete',
        'force_delete',
        'raw_sql',
        'truncate',
        'drop',
        'alter',
        'generic_eloquent',
    ];

    /**
     * @var array<string, DataEntryAdapterInterface>
     */
    private array $adapterCache = [];

    public function __construct(
        private readonly ?ErpSchemaInspector $schemaInspector = null
    ) {}

    public function isExplicitlyDenied(string $table): bool
    {
        $clean = $this->normalizeTableName($table);
        if ($clean === '') {
            return true;
        }

        if (str_starts_with($clean, 'ai_')) {
            return true;
        }

        if (in_array($clean, self::EXPLICITLY_DENIED_TABLES, true)) {
            return true;
        }

        $inspector = $this->schemaInspector ?? app(ErpSchemaInspector::class);

        return $inspector->isMutationBlockedTable($clean);
    }

    public function isProhibitedOperation(string $operation): bool
    {
        $op = strtolower(trim($operation));
        if ($op === '') {
            return true;
        }

        if (in_array($op, self::PROHIBITED_OPERATIONS, true)) {
            return true;
        }

        return !in_array($op, AiDataEntryBatch::ALLOWED_OPERATIONS, true);
    }

    public function isAllowlisted(string $table): bool
    {
        $clean = $this->normalizeTableName($table);
        if ($clean === '' || $this->isExplicitlyDenied($clean)) {
            return false;
        }

        return in_array($clean, $this->allowedTables(), true);
    }

    /**
     * @return array<int, string>
     */
    public function allowedTables(): array
    {
        return array_values(array_unique(array_merge(
            ['fortnight_activities', 'spare_parts'],
            ReferenceTableDataEntryAdapter::supportedTables()
        )));
    }

    public function getAdapter(string $table): ?DataEntryAdapterInterface
    {
        $clean = $this->normalizeTableName($table);
        if (!$this->isAllowlisted($clean)) {
            return null;
        }

        if (isset($this->adapterCache[$clean])) {
            return $this->adapterCache[$clean];
        }

        $adapter = match ($clean) {
            'fortnight_activities' => new FortnightActivityDataEntryAdapter(),
            'spare_parts' => new SparePartDataEntryAdapter(),
            default => new ReferenceTableDataEntryAdapter($clean),
        };

        return $this->adapterCache[$clean] = $adapter;
    }

    public function resolve(string $table): DataEntryAdapterInterface
    {
        $clean = $this->normalizeTableName($table);
        if ($this->isExplicitlyDenied($clean)) {
            throw new InvalidArgumentException("Table '{$clean}' is strictly protected and denied for AI Data Entry.");
        }

        $adapter = $this->getAdapter($clean);
        if ($adapter === null) {
            throw new InvalidArgumentException("Table '{$clean}' is not allowlisted for AI Data Entry.");
        }

        return $adapter;
    }

    /**
     * Evaluate whether a user is authorized to run a Data Entry operation on the given table.
     *
     * Enforces BOTH:
     * 1. Explicit opt-in `ai.mutations.*` permissions (no super-admin or wildcard bypass)
     * 2. Domain table permissions (OR semantics within adapter's requiredPermissions)
     *
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   code: string,
     *   missing_permissions: array<int, string>,
     *   required_mutation_permissions: array<int, string>,
     *   required_table_permissions: array<int, string>
     * }
     */
    public function canUserMutateTable(
        User $user,
        string $table,
        string $operation = AiDataEntryBatch::OP_INSERT,
        int $rowCount = 1
    ): array {
        $cleanTable = $this->normalizeTableName($table);
        $cleanOp = strtolower(trim($operation));

        if ($this->isExplicitlyDenied($cleanTable)) {
            return [
                'allowed' => false,
                'reason' => "Table '{$cleanTable}' is strictly protected and denied for AI Data Entry.",
                'code' => 'table_denied',
                'missing_permissions' => ['system.protected'],
                'required_mutation_permissions' => [],
                'required_table_permissions' => [],
            ];
        }

        $adapter = $this->getAdapter($cleanTable);
        if ($adapter === null) {
            return [
                'allowed' => false,
                'reason' => "Table '{$cleanTable}' is not allowlisted for AI Data Entry.",
                'code' => 'table_unmapped',
                'missing_permissions' => ['table.unmapped'],
                'required_mutation_permissions' => [],
                'required_table_permissions' => [],
            ];
        }

        if ($this->isProhibitedOperation($cleanOp) || !in_array($cleanOp, $adapter->allowedOperations(), true)) {
            return [
                'allowed' => false,
                'reason' => "Operation '{$cleanOp}' is not allowed on '{$cleanTable}'. Allowed: " . implode(', ', $adapter->allowedOperations()) . '.',
                'code' => 'operation_prohibited',
                'missing_permissions' => [],
                'required_mutation_permissions' => [],
                'required_table_permissions' => [],
            ];
        }

        $userKey = $user->getKey();
        /** @var User|null $freshUser */
        $freshUser = $userKey !== null
            ? User::withTrashed()->with('role')->find($userKey)
            : null;

        if (!$freshUser || $freshUser->trashed() || $freshUser->is_active === false || !$freshUser->role) {
            return [
                'allowed' => false,
                'reason' => 'User account is inactive or has no assigned role.',
                'code' => 'inactive_or_no_role',
                'missing_permissions' => ['ai.mutations.propose'],
                'required_mutation_permissions' => $adapter->requiredMutationPermissions($cleanOp, $rowCount),
                'required_table_permissions' => $adapter->requiredPermissions($cleanOp),
            ];
        }

        $requiredMutationPerms = $adapter->requiredMutationPermissions($cleanOp, $rowCount);
        $requiredTablePerms = $adapter->requiredPermissions($cleanOp);
        $rolePerms = is_array($freshUser->role->permissions) ? $freshUser->role->permissions : [];

        // 1. Explicit opt-in AI mutation permissions (NEVER bypassed by is_super_admin)
        $missing = [];
        foreach ($requiredMutationPerms as $perm) {
            if (!Role::isExplicitOptInPermission($perm) || !in_array($perm, $rolePerms, true)) {
                $missing[] = $perm;
            }
        }

        if (!empty($missing)) {
            return [
                'allowed' => false,
                'reason' => 'Missing explicit opt-in AI mutation permission(s): ' . implode(', ', $missing) . '.',
                'code' => 'missing_ai_mutation_permission',
                'missing_permissions' => $missing,
                'required_mutation_permissions' => $requiredMutationPerms,
                'required_table_permissions' => $requiredTablePerms,
            ];
        }

        // 2. Domain module permissions (OR semantics within adapter list; respects Role::hasPermission)
        $hasDomainPerm = false;
        foreach ($requiredTablePerms as $perm) {
            if ($freshUser->hasPermission($perm)) {
                $hasDomainPerm = true;
                break;
            }
        }

        if (!$hasDomainPerm) {
            return [
                'allowed' => false,
                'reason' => "Permission denied: role lacks domain permission (" . implode(' or ', $requiredTablePerms) . ") for '{$cleanTable}'.",
                'code' => 'missing_domain_permission',
                'missing_permissions' => $requiredTablePerms,
                'required_mutation_permissions' => $requiredMutationPerms,
                'required_table_permissions' => $requiredTablePerms,
            ];
        }

        return [
            'allowed' => true,
            'reason' => null,
            'code' => 'allowed',
            'missing_permissions' => [],
            'required_mutation_permissions' => $requiredMutationPerms,
            'required_table_permissions' => $requiredTablePerms,
        ];
    }

    /**
     * Return allowlisted tables the given user is authorized to write to (with field metadata).
     *
     * @return array<string, array<string, mixed>>
     */
    public function listAuthorizedTables(User $user, string $operation = AiDataEntryBatch::OP_INSERT): array
    {
        $authorized = [];

        foreach ($this->allowedTables() as $table) {
            $check = $this->canUserMutateTable($user, $table, $operation, 1);
            if ($check['allowed']) {
                $authorized[$table] = $this->getTableSchemaMetadata($table);
            }
        }

        return $authorized;
    }

    /**
     * Combine adapter writable metadata with live ErpSchemaInspector metadata.
     *
     * @return array<string, mixed>
     */
    public function getTableSchemaMetadata(string $table): array
    {
        $adapter = $this->resolve($table);
        $inspector = $this->schemaInspector ?? app(ErpSchemaInspector::class);
        $liveMeta = $inspector->getTableMetadata($adapter->tableName()) ?? [];

        return [
            'table' => $adapter->tableName(),
            'module' => $adapter->moduleKey(),
            'allowed_operations' => $adapter->allowedOperations(),
            'unique_key_fields' => $adapter->uniqueKeyFields(),
            'supports_synthetic' => $adapter->supportsSynthetic(),
            'required_permissions' => [
                'insert' => $adapter->requiredPermissions(AiDataEntryBatch::OP_INSERT),
                'upsert' => $adapter->requiredPermissions(AiDataEntryBatch::OP_UPSERT),
                'update' => $adapter->requiredPermissions(AiDataEntryBatch::OP_UPDATE),
            ],
            'writable_fields' => $adapter->writableFieldsMetadata(),
            'soft_deletes' => (bool) ($liveMeta['soft_deletes'] ?? true),
            'db_columns' => $liveMeta['columns'] ?? [],
            'foreign_keys' => $liveMeta['foreign_keys'] ?? [],
        ];
    }

    private function normalizeTableName(string $table): string
    {
        $clean = strtolower(trim($table, " \t\n\r\0\x0B`\"[]"));
        if (str_contains($clean, '.')) {
            $parts = explode('.', $clean, 2);
            $clean = trim($parts[1] ?? '', " \t\n\r\0\x0B`\"[]");
        }

        return $clean;
    }
}
