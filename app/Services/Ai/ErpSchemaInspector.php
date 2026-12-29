<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\MoroccanTaxService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

class ErpSchemaInspector
{
    /**
     * Sensitive / internal tables blocked from arbitrary AI SQL querying.
     *
     * @var array<int, string>
     */
    private const SYSTEM_BLOCKED_TABLES = [
        'migrations',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
        'sessions',
        'password_reset_tokens',
        'password_resets',
        'password_reset_logs',
        'personal_access_tokens',
        'push_subscriptions',
        'notifications',
        'mail_settings',
        'ai_conversations',
        'ai_messages',
        'ai_triggers',
        'ai_trigger_logs',
        'ai_query_messages',
        'ai_tool_calls',
        'ai_attachments',
        'ai_exports',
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
        'ai_image_extraction_saves',
        'charge_reminders',
        'permissions',
        'chat_messages',
        'chat_conversations',
        'websockets_statistics_entries',
    ];

    /**
     * Table -> required permission key(s) (OR semantics: any matching permission grants read view).
     *
     * @var array<string, array<int, string>>
     */
    private const TABLE_PERMISSION_MAP = [
        // Core Operations
        'charges' => ['charges.view'],
        'detail_charges' => ['charges.view'],
        'charge_truck' => ['charges.view'],
        'productions' => ['production.view'],
        'detail_productions' => ['production.view'],
        'quality_controls' => ['quality_control.view'],
        'quality_control_items' => ['quality_control.view'],
        'quality_parameters' => ['quality_control.view', 'production.view', 'charges.view', 'shippings.view', 'settings.quality', 'settings.manage'],
        'quality_templates' => ['quality_control.view', 'production.view', 'charges.view', 'shippings.view', 'settings.quality', 'settings.manage'],
        'quality_settings' => ['quality_control.view', 'production.view', 'charges.view', 'shippings.view', 'settings.quality', 'settings.manage'],
        'shippings' => ['shippings.view'],
        'detail_shippings' => ['shippings.view'],
        'shipping_truck' => ['shippings.view'],

        // Warehouses, Stock & Transfers
        'warehouses' => ['warehouses.view'],
        'warehouse_balances' => ['warehouses.view'],
        'warehouse_balance_operations' => ['warehouses.view'],
        'sejour_rates' => ['warehouses.view', 'warehouses.sejour_rates'],
        'warehouse_stock_resets' => ['warehouses.view'],
        'storage_invoices' => ['warehouses.view', 'warehouses.storage_invoices'],
        'storage_invoice_lines' => ['warehouses.view', 'warehouses.storage_invoices'],
        'warehouse_transfers' => ['warehouse_transfers.view'],
        'detail_warehouse_transfers' => ['warehouse_transfers.view'],
        'warehouse_transfer_truck' => ['warehouse_transfers.view'],
        'inventories' => ['inventory.view'],
        'detail_inventories' => ['inventory.view'],

        // Spare Parts / MRO Storekeeper
        'spare_parts' => ['spare_parts.view'],
        'spare_part_categories' => ['spare_parts.view'],
        'spare_part_movements' => ['spare_parts.view'],
        'spare_part_invoice_items' => ['spare_parts.view', 'supplier_invoices.view', 'client_invoices.view'],

        // Workforce & Fortnight
        'workforces' => ['workforce.view'],
        'teams' => ['workforce.view', 'workforce.teams'],
        'team_workforce' => ['workforce.view', 'workforce.teams'],
        'workforce_movements' => ['workforce.view', 'workforce.absence'],
        'workforce_fortnight_payments' => ['workforce.view', 'workforce.fortnight'],
        'corporals' => ['workforce.view', 'workforce.corporals'],
        'sections' => ['workforce.view', 'workforce.sections'],
        'section_corporals' => ['workforce.view', 'workforce.sections'],
        'fortnight_activities' => ['workforce.view', 'workforce.fortnight'],

        // Invoices, Payments & Accounting
        'supplier_invoices' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'supplier_payments' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'supplier_payment_orders' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'supplier_payment_order_invoices' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'fiscal_year_closings' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'fiscal_year_closing_lines' => ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'],
        'client_invoices' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
        'client_payments' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
        'client_fiscal_year_closings' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
        'client_fiscal_year_closing_lines' => ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'],
        'rapport_a_nouveaus' => ['accounting.chef', 'supplier_invoices.view', 'supplier_invoices.settlement', 'client_invoices.view', 'client_invoices.settlement'],
        'profit_and_loss_accounts' => ['accounting.chef', 'supplier_invoices.view', 'supplier_invoices.settlement', 'client_invoices.view', 'client_invoices.settlement'],
        'order_transfers' => ['order_transfers.view'],
        'order_transfer_beneficiaries' => ['order_transfers.view'],

        // Partners & Reference Data
        'suppliers' => ['charges.view', 'production.view', 'warehouses.view', 'supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef', 'settings.manage'],
        'merged_providers' => ['charges.view', 'supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef', 'settings.manage'],
        'clients' => ['shippings.view', 'production.view', 'warehouses.view', 'client_invoices.view', 'client_invoices.settlement', 'accounting.chef', 'settings.manage'],
        'charge_categories' => ['charges.view', 'settings.charges', 'settings.manage'],
        'detail_charge_categories' => ['charges.view', 'settings.charges', 'settings.manage'],
        'production_categories' => ['production.view', 'settings.production', 'settings.manage'],
        'detail_production_categories' => ['production.view', 'settings.production', 'settings.manage'],
        'formulas' => ['production.view', 'settings.production', 'settings.manage'],
        'shipping_categories' => ['shippings.view', 'settings.shippings', 'settings.manage'],
        'detail_shipping_categories' => ['shippings.view', 'settings.shippings', 'settings.manage'],
        'detail_inventory_categories' => ['inventory.view', 'settings.inventory_categories', 'settings.manage'],
        'warehouse_categories' => ['warehouses.view', 'settings.warehouses', 'settings.manage'],
        'warehouse_transfer_categories' => ['warehouse_transfers.view', 'settings.transfer_categories', 'settings.manage'],
        'fish_types' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'inventory.view', 'warehouse_transfers.view', 'settings.fish', 'settings.manage'],
        'fish_families' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'settings.fish', 'settings.manage'],
        'fish_process_types' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'settings.fish', 'settings.manage'],
        'fish_type_waps' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'settings.fish', 'settings.manage'],
        'guano_types' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'inventory.view', 'settings.guano', 'settings.manage'],
        'package_types' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'inventory.view', 'settings.packages', 'settings.manage'],
        'package_type_components' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'settings.packages', 'settings.manage'],
        'package_type_stocks' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view', 'settings.packages', 'settings.manage'],
        'package_secondary_configs' => ['production.view', 'settings.packages', 'settings.manage'],
        'fisheries' => ['charges.view', 'production.view', 'shippings.view', 'settings.manage'],
        'ships' => ['charges.view', 'production.view', 'shippings.view', 'settings.manage'],
        'origins' => ['charges.view', 'production.view', 'shippings.view', 'settings.manage'],
        'trucks' => ['charges.view', 'production.view', 'shippings.view', 'warehouse_transfers.view', 'settings.manage'],
        'static_charges' => ['charges.view', 'dashboard.view', 'settings.static_charges', 'settings.manage'],
        'cost_configurations' => ['charges.view', 'production.view', 'dashboard.view', 'settings.cost_configuration', 'settings.manage'],
        'bank_names' => ['supplier_invoices.view', 'client_invoices.view', 'order_transfers.view', 'settings.banks', 'settings.manage'],
        'company_settings' => ['settings.company', 'settings.manage'],
        'invoice_layout_settings' => ['settings.company', 'settings.manage', 'supplier_invoices.view', 'client_invoices.view'],
        'fortnight_settings' => ['workforce.view', 'workforce.fortnight', 'settings.fortnight', 'settings.manage'],
        'custom_charts' => ['dashboard.view', 'settings.charts', 'settings.manage'],
        'custom_chart_series' => ['dashboard.view', 'settings.charts', 'settings.manage'],
        'record_issues' => ['charges.view', 'production.view', 'shippings.view', 'warehouses.view'],

        // Admin tables
        'users' => ['users.manage'],
        'roles' => ['users.manage'],
        'audit_logs' => ['users.manage'],
    ];

    /**
     * Sensitive columns always scrubbed from query outputs.
     *
     * @var array<int, string>
     */
    public const REDACTED_COLUMNS = [
        'password',
        'password_hash',
        'encrypted_password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'recovery_codes',
        'token',
        'secret',
        'api_token',
        'api_key',
        'smtp_password',
        'mail_password',
        'app_secret',
        'access_token',
        'refresh_token',
        'private_key',
        'encryption_key',
        'session_id',
        'webhook_url',
        'challenge_phrase',
        'challenge_phrase_hash',
        'ip_address',
        'user_agent',
    ];

    /**
     * Write/DDL/admin SQL keywords strictly blocked outside quoted string literals.
     *
     * @var array<int, string>
     */
    private const BLOCKED_SQL_KEYWORDS = [
        'INSERT',
        'UPDATE',
        'DELETE',
        'DROP',
        'ALTER',
        'TRUNCATE',
        'CREATE',
        'REPLACE',
        'GRANT',
        'REVOKE',
        'EXEC',
        'EXECUTE',
        'CALL',
        'MERGE',
        'LOCK',
        'UNLOCK',
        'LOAD_FILE',
        'PRAGMA',
        'ATTACH',
        'DETACH',
        'VACUUM',
        'REINDEX',
        'HANDLER',
        'BENCHMARK',
        'SLEEP',
        'SET',
        'SHOW',
        'USE',
        'DO',
    ];

    /**
     * Request-scoped schema cache keyed by connection driver + database name.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $schemaCache = [];

    /**
     * Request-scoped model metadata cache keyed by app models path mtime.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    private ?array $modelMetaCache = null;

    public function getDatabaseDriver(): string
    {
        try {
            return DB::connection()->getDriverName();
        } catch (Throwable) {
            return 'mysql';
        }
    }

    /**
     * Dynamically introspect ALL live DB tables, columns, foreign keys, plus Eloquent relationships & scopes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getSchema(bool $forceRefresh = false): array
    {
        $driver = $this->getDatabaseDriver();
        $dbName = (string) (DB::connection()->getDatabaseName() ?? 'default');
        $cacheKey = "{$driver}:{$dbName}";

        if (!$forceRefresh && isset($this->schemaCache[$cacheKey])) {
            return $this->schemaCache[$cacheKey];
        }

        $modelMetaByTable = $this->introspectModels($forceRefresh);
        $tables = [];

        try {
            $rawTables = Schema::getTables();
        } catch (Throwable) {
            $rawTables = [];
        }

        // Bulk-load columns & foreign keys on MySQL/MariaDB in 2 queries instead of 2*N information_schema round trips
        [$bulkColumnsByTable, $bulkFksByTable] = $this->bulkLoadColumnsAndForeignKeys($driver, $dbName);
        $hasBulkSchema = !empty($bulkColumnsByTable);

        foreach ($rawTables as $rawTable) {
            $tableArr = is_array($rawTable) ? $rawTable : (array) $rawTable;
            $tableName = (string) ($tableArr['name'] ?? '');
            $tableSchema = isset($tableArr['schema']) ? (string) $tableArr['schema'] : null;

            if ($tableName === '' || str_starts_with($tableName, 'sqlite_') || str_starts_with($tableName, 'pma__')) {
                continue;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true) && $dbName !== '' && $tableSchema !== null && $tableSchema !== '' && strcasecmp($tableSchema, $dbName) !== 0) {
                continue;
            }

            if ($hasBulkSchema && $driver !== 'sqlite' && !isset($bulkColumnsByTable[$tableName])) {
                continue;
            }

            $isBlocked = $this->isBlockedTable($tableName);
            $isMapped = isset(self::TABLE_PERMISSION_MAP[$tableName]);
            $columns = [];
            $columnNames = [];

            if (!$isBlocked) {
                $rawCols = $hasBulkSchema ? ($bulkColumnsByTable[$tableName] ?? []) : null;
                if ($rawCols === null) {
                    try {
                        $rawCols = Schema::getColumns($tableName);
                    } catch (Throwable) {
                        $rawCols = [];
                    }
                }
                foreach ($rawCols as $col) {
                    $colArr = is_array($col) ? $col : (array) $col;
                    $colName = (string) ($colArr['name'] ?? '');
                    if ($colName === '') {
                        continue;
                    }
                    $columnNames[] = $colName;
                    $columns[] = [
                        'name' => $colName,
                        'type' => (string) ($colArr['type_name'] ?? $colArr['type'] ?? 'string'),
                        'full_type' => (string) ($colArr['type'] ?? $colArr['type_name'] ?? 'string'),
                        'nullable' => (bool) ($colArr['nullable'] ?? false),
                        'comment' => (string) ($colArr['comment'] ?? ''),
                    ];
                }
            }

            $foreignKeys = [];
            if (!$isBlocked) {
                $rawFks = $hasBulkSchema ? ($bulkFksByTable[$tableName] ?? []) : null;
                if ($rawFks === null) {
                    try {
                        $rawFks = Schema::getForeignKeys($tableName);
                    } catch (Throwable) {
                        $rawFks = [];
                    }
                }
                foreach ($rawFks as $fk) {
                    $fkArr = is_array($fk) ? $fk : (array) $fk;
                    $foreignKeys[] = [
                        'columns' => array_values((array) ($fkArr['columns'] ?? [])),
                        'foreign_table' => (string) ($fkArr['foreign_table'] ?? ''),
                        'foreign_columns' => array_values((array) ($fkArr['foreign_columns'] ?? [])),
                    ];
                }
            }

            $modelInfo = $modelMetaByTable[$tableName] ?? null;

            $tables[$tableName] = [
                'name' => $tableName,
                'comment' => (string) ($tableArr['comment'] ?? ''),
                'model' => $modelInfo['model'] ?? null,
                'model_class' => $modelInfo['class'] ?? null,
                'soft_deletes' => (bool) ($modelInfo['soft_deletes'] ?? in_array('deleted_at', $columnNames, true)),
                'columns' => $columns,
                'column_names' => $columnNames,
                'foreign_keys' => $foreignKeys,
                'relationships' => $modelInfo['relationships'] ?? [],
                'scopes' => $modelInfo['scopes'] ?? [],
                'is_blocked' => $isBlocked,
                'is_mapped' => $isMapped,
                'required_permissions' => $this->getRequiredPermissionsForTable($tableName),
            ];
        }

        ksort($tables);
        $this->schemaCache[$cacheKey] = $tables;

        return $tables;
    }

    /**
     * Bulk-fetch columns and foreign keys on MySQL/MariaDB in 2 queries for sub-100ms introspection.
     *
     * @return array{0: array<string, array<int, array<string, mixed>>>, 1: array<string, array<int, array<string, mixed>>>}
     */
    private function bulkLoadColumnsAndForeignKeys(string $driver, string $dbName): array
    {
        if (!in_array($driver, ['mysql', 'mariadb'], true) || $dbName === '') {
            return [[], []];
        }

        $colsByTable = [];
        $fksByTable = [];

        try {
            $colRows = DB::select(
                'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS name, DATA_TYPE AS type_name, COLUMN_TYPE AS full_type, IS_NULLABLE AS is_nullable, COLUMN_COMMENT AS comment
                 FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = ?
                 ORDER BY TABLE_NAME, ORDINAL_POSITION',
                [$dbName]
            );
            foreach ($colRows as $r) {
                $tbl = (string) ($r->table_name ?? '');
                if ($tbl === '') {
                    continue;
                }
                $colsByTable[$tbl][] = [
                    'name' => (string) $r->name,
                    'type_name' => (string) ($r->type_name ?? 'string'),
                    'type' => (string) ($r->full_type ?? $r->type_name ?? 'string'),
                    'nullable' => strtoupper((string) ($r->is_nullable ?? 'NO')) === 'YES',
                    'comment' => (string) ($r->comment ?? ''),
                ];
            }

            $fkRows = DB::select(
                'SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS constraint_name, COLUMN_NAME AS col_name, REFERENCED_TABLE_NAME AS foreign_table, REFERENCED_COLUMN_NAME AS foreign_col
                 FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = ? AND REFERENCED_TABLE_NAME IS NOT NULL
                 ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION',
                [$dbName]
            );
            $groupedFks = [];
            foreach ($fkRows as $r) {
                $tbl = (string) ($r->table_name ?? '');
                $cname = (string) ($r->constraint_name ?? '');
                if ($tbl === '' || $cname === '') {
                    continue;
                }
                if (!isset($groupedFks[$tbl][$cname])) {
                    $groupedFks[$tbl][$cname] = [
                        'columns' => [],
                        'foreign_table' => (string) $r->foreign_table,
                        'foreign_columns' => [],
                    ];
                }
                $groupedFks[$tbl][$cname]['columns'][] = (string) $r->col_name;
                $groupedFks[$tbl][$cname]['foreign_columns'][] = (string) $r->foreign_col;
            }
            foreach ($groupedFks as $tbl => $constraints) {
                $fksByTable[$tbl] = array_values($constraints);
            }
        } catch (Throwable) {
            return [[], []];
        }

        return [$colsByTable, $fksByTable];
    }

    /**
     * Return schema entries filtered strictly to tables the given user is allowed to view.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getAuthorizedSchema(User $user, bool $forceRefresh = false): array
    {
        $all = $this->getSchema($forceRefresh);
        $authorized = [];

        foreach ($all as $tableName => $meta) {
            if ($this->canUserViewTable($user, $tableName)) {
                $authorized[$tableName] = $meta;
            }
        }

        $authorizedSet = array_fill_keys(array_map('strtolower', array_keys($authorized)), true);
        foreach ($authorized as $tableName => $meta) {
            $authorized[$tableName]['foreign_keys'] = $this->filterForeignKeysToAuthorized(
                is_array($meta['foreign_keys'] ?? null) ? $meta['foreign_keys'] : [],
                $authorizedSet
            );
            $authorized[$tableName]['relationships'] = $this->filterRelationshipsToAuthorized(
                is_array($meta['relationships'] ?? null) ? $meta['relationships'] : [],
                $authorizedSet
            );
        }

        return $authorized;
    }

    /**
     * Filter foreign key metadata entries strictly to authorized target tables.
     *
     * @param array<int, array<string, mixed>> $foreignKeys
     * @param array<string, bool> $authorizedSet
     * @return array<int, array<string, mixed>>
     */
    public function filterForeignKeysToAuthorized(array $foreignKeys, array $authorizedSet): array
    {
        $filtered = [];
        foreach ($foreignKeys as $fk) {
            if (!is_array($fk)) {
                continue;
            }
            $refTable = strtolower(trim((string) ($fk['foreign_table'] ?? '')));
            if ($refTable !== '' && isset($authorizedSet[$refTable])) {
                $filtered[] = $fk;
            }
        }

        return $filtered;
    }

    /**
     * Filter Eloquent relationship metadata entries strictly to authorized target tables.
     *
     * @param array<string, array<string, mixed>> $relationships
     * @param array<string, bool> $authorizedSet
     * @return array<string, array<string, mixed>>
     */
    public function filterRelationshipsToAuthorized(array $relationships, array $authorizedSet): array
    {
        $filtered = [];
        foreach ($relationships as $relName => $relInfo) {
            if (!is_array($relInfo)) {
                continue;
            }
            $relTable = strtolower(trim((string) ($relInfo['table'] ?? '')));
            if ($relTable === '') {
                $relType = strtolower((string) ($relInfo['type'] ?? ''));
                $relNameLower = strtolower((string) $relName);
                if ($relType === 'morphto' && !preg_match('/(?:user|role|audit|permission|creator|updater|actor)/i', $relNameLower)) {
                    $filtered[$relName] = $relInfo;
                }
                continue;
            }
            if (isset($authorizedSet[$relTable])) {
                $filtered[$relName] = $relInfo;
            }
        }

        return $filtered;
    }

    /**
     * Determine whether a table name is system-blocked, internal SQLite/phpMyAdmin, or metadata schema.
     */
    public function isBlockedTable(string $table): bool
    {
        $clean = strtolower(trim($table, " \t\n\r\0\x0B`\"[]"));
        if ($clean === '') {
            return true;
        }

        $base = $clean;
        $schemaPrefix = '';
        if (str_contains($clean, '.')) {
            $parts = explode('.', $clean, 2);
            $schemaPrefix = trim($parts[0], " \t\n\r\0\x0B`\"[]");
            $base = trim($parts[1] ?? '', " \t\n\r\0\x0B`\"[]");
        }

        $metadataSchemas = [
            'information_schema',
            'mysql',
            'performance_schema',
            'pg_catalog',
            'sys',
            'sqlite_master',
            'sqlite_temp_master',
            'sqlite_schema',
            'sqlite_temp_schema',
        ];

        if (
            in_array($clean, $metadataSchemas, true)
            || in_array($base, $metadataSchemas, true)
            || ($schemaPrefix !== '' && in_array($schemaPrefix, $metadataSchemas, true))
        ) {
            return true;
        }

        if (
            str_starts_with($clean, 'ai_')
            || str_starts_with($base, 'ai_')
            || str_starts_with($clean, 'sqlite_')
            || str_starts_with($base, 'sqlite_')
            || str_starts_with($clean, 'pma__')
            || str_starts_with($base, 'pma__')
        ) {
            return true;
        }

        return in_array($clean, self::SYSTEM_BLOCKED_TABLES, true)
            || in_array($base, self::SYSTEM_BLOCKED_TABLES, true);
    }

    /**
     * Determine whether a table is blocked from any AI data-entry or generic mutation access.
     */
    public function isMutationBlockedTable(string $table): bool
    {
        if ($this->isBlockedTable($table)) {
            return true;
        }

        $clean = strtolower(trim($table, " \t\n\r\0\x0B`\"[]"));
        if (str_contains($clean, '.')) {
            $parts = explode('.', $clean, 2);
            $clean = trim($parts[1] ?? '', " \t\n\r\0\x0B`\"[]");
        }

        if (str_starts_with($clean, 'ai_')) {
            return true;
        }

        return in_array($clean, [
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
        ], true);
    }

    /**
     * Return introspected metadata for a single non-blocked table, or null if blocked/missing.
     *
     * @return array<string, mixed>|null
     */
    public function getTableMetadata(string $table, bool $forceRefresh = false): ?array
    {
        $clean = strtolower(trim($table));
        if ($clean === '' || $this->isBlockedTable($clean)) {
            return null;
        }

        $schema = $this->getSchema($forceRefresh);

        return $schema[$clean] ?? null;
    }

    /**
     * Return column definitions for a non-blocked table.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTableColumns(string $table, bool $forceRefresh = false): array
    {
        $meta = $this->getTableMetadata($table, $forceRefresh);

        return is_array($meta['columns'] ?? null) ? $meta['columns'] : [];
    }

    /**
     * Determine whether a table is explicitly mapped in TABLE_PERMISSION_MAP.
     */
    public function isMappedTable(string $table): bool
    {
        $clean = strtolower(trim($table));

        return $clean !== '' && isset(self::TABLE_PERMISSION_MAP[$clean]);
    }

    /**
     * Return the full table -> permission map.
     *
     * @return array<string, array<int, string>>
     */
    public function getTablePermissionMap(): array
    {
        return self::TABLE_PERMISSION_MAP;
    }

    /**
     * Determine whether the user has RBAC permission to query/view a given table.
     */
    public function canUserViewTable(User $user, string $table): bool
    {
        $user->loadMissing('role');

        $cleanTable = strtolower(trim($table));
        if ($cleanTable === '' || $this->isBlockedTable($cleanTable)) {
            return false;
        }

        if (!isset(self::TABLE_PERMISSION_MAP[$cleanTable])) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        foreach (self::TABLE_PERMISSION_MAP[$cleanTable] as $perm) {
            if ($user->hasPermission($perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the list of OR-permissions required to view a table (strict default-deny: empty if blocked or unmapped).
     *
     * @return array<int, string>
     */
    public function getRequiredPermissionsForTable(string $table): array
    {
        $clean = strtolower(trim($table));
        if ($clean === '' || $this->isBlockedTable($clean)) {
            return [];
        }

        return self::TABLE_PERMISSION_MAP[$clean] ?? [];
    }

    /**
     * Build concise, accurate, context-budgeted schema + relationship + Moroccan TVA prompt context
     * scoped to user permissions. Never exceeds $maxChars.
     *
     * @param array<int, string> $priorityTables
     * @param array<int, string> $keywords
     */
    public function buildSchemaPrompt(
        User $user,
        array $priorityTables = [],
        int $maxChars = 11000,
        array $keywords = []
    ): string {
        $maxChars = max(1200, $maxChars);
        $authorized = $this->getAuthorizedSchema($user);
        $authorizedTableSet = array_fill_keys(array_map('strtolower', array_keys($authorized)), true);
        $fiscal = $this->safeFiscalContext();

        $orderedNames = $this->rankAuthorizedTables($authorized, $priorityTables, $keywords);

        $headerLines = [
            '=== LIVE DATABASE SCHEMA (STRICTLY RBAC-FILTERED) ===',
            'Current Date: ' . date('Y-m-d') . ' | Current Year: ' . date('Y'),
            'Fiscal Context: ' . ($fiscal['badge_label'] ?? 'Dakhla • 0% TVA') . ' — ' . ($fiscal['explanation'] ?? ''),
            'CRITICAL ACCOUNTING RULES:',
            '- Dakhla / Southern Provinces & Free Zones (ZAI): 0% TVA / Hors Champ (tva_rate = 0, tva_amount = 0, total_ttc = total_price / HT = Net).',
            '- Standard Moroccan cities (Casablanca, Agadir, Tanger, etc.): 20% normal TVA (Art. 99-A CGI) or 10% reduced, and 0% TVA on Export (Art. 92-I-1° CGI, shippings.direction = "export" or client_invoices.type_invoice = "export").',
            '- Soft deletes: ALWAYS include `deleted_at IS NULL` on tables that have a `deleted_at` column.',
            '- `charges` holds header totals (`total_price`, `total_weight` which equals `SUM(COALESCE(detail_charges.weight_invoice, detail_charges.weight))`, `tva_rate`, `tva_amount`, `total_ttc`, `supplier_id`, `charge_category_id`, `date`, `invoice_id`). Line items with `weight`, `weight_invoice`, `unit_price`, `total_price`, `stockable_type`, `stockable_id`, `warehouse_id` live in `detail_charges` (`charge_id`).',
            '- Same parent/detail split applies to `productions`->`detail_productions`, `shippings`->`detail_shippings`, `inventories`->`detail_inventories`, `warehouse_transfers`->`detail_warehouse_transfers`.',
            '- FIFO stock lives in `warehouse_balances` (`remaining_weight`, `is_finished`, `unit_price`, `stockable_type`, `stockable_id`, `warehouse_id`) and consumptions in `warehouse_balance_operations`.',
        ];

        if (isset($authorized['warehouses']) || isset($authorized['spare_parts']) || isset($authorized['spare_part_movements'])) {
            $headerLines[] = '- Warehouses (`warehouses.stock_type` = `company` | `third_party` | `spare_parts`): `company` (company-owned merchandise), `third_party` (client/partner merchandise storage with `sejour_rates`), `spare_parts` (MRO spare parts storekeeper warehouse — NEVER mixed into `warehouse_balances` or `detail_charges`/`detail_productions`/`detail_shippings`/`detail_inventories`/`detail_warehouse_transfers`).';
        }

        if (isset($authorized['spare_parts']) || isset($authorized['spare_part_movements'])) {
            $headerLines[] = '- Spare parts MRO: `spare_parts` (`reference`, `name`, `warehouse_id` referencing `warehouses` with `stock_type = \'spare_parts\'`, `current_stock`, `min_stock`, `unit_price`, `bin_location`, `condition`; low stock = `current_stock <= min_stock AND min_stock > 0`, out of stock = `current_stock <= 0`, valuation = `current_stock * unit_price`); movements (`stock_in`, `stock_out`, `return`, `adjustment`) live in `spare_part_movements` (`quantity`, `quantity_delta`, `stock_before`, `stock_after`, `total_cost`, `workforce_id`, `recipient_name`, `section_id`, `machine_name`, `work_order_ref`).';
        }

        $headerLines[] = '';
        $headerLines[] = 'AUTHORIZED TABLES (' . count($orderedNames) . '):';

        $output = implode("\n", $headerLines);

        if (empty($orderedNames)) {
            $output .= "\n(No business tables authorized for this user role.)";
            return strlen($output) > $maxChars ? substr($output, 0, $maxChars) : $output;
        }

        // Reserve ~68% of total budget for full-detail top-ranked tables, remainder for compact 1-line index
        $detailBudget = (int) floor($maxChars * 0.68);
        $inDetailPhase = true;
        $compactStarted = false;
        $omittedCount = 0;

        foreach ($orderedNames as $idx => $tableName) {
            $meta = $authorized[$tableName];

            if ($inDetailPhase) {
                $fullBlock = $this->formatFullTableBlock($tableName, $meta, $authorizedTableSet);
                $candidateLen = strlen($output) + 1 + strlen($fullBlock);

                if ($candidateLen <= $detailBudget || ($idx === 0 && $candidateLen <= $maxChars - 120)) {
                    $output .= "\n" . $fullBlock;
                    continue;
                }
                $inDetailPhase = false;
            }

            $compactLine = $this->formatCompactTableIndexLine($tableName, $meta);
            $prefix = !$compactStarted ? "\nOTHER AUTHORIZED TABLES (compact):\n" : "\n";
            $candidateLen = strlen($output) + strlen($prefix) + strlen($compactLine);

            if ($candidateLen <= ($maxChars - 70)) {
                $output .= $prefix . $compactLine;
                $compactStarted = true;
            } else {
                $omittedCount++;
            }
        }

        if ($omittedCount > 0) {
            $notice = "\n... (+{$omittedCount} more authorized table(s) omitted to fit context budget)";
            if (strlen($output) + strlen($notice) <= $maxChars) {
                $output .= $notice;
            }
        }

        if (strlen($output) > $maxChars) {
            $output = substr($output, 0, $maxChars);
        }

        return $output;
    }

    /**
     * Rank authorized tables by exact priority list, keyword match relevance, and core ERP importance.
     *
     * @param array<string, array<string, mixed>> $authorized
     * @param array<int, string> $priorityTables
     * @param array<int, string> $keywords
     * @return array<int, string>
     */
    private function rankAuthorizedTables(array $authorized, array $priorityTables, array $keywords): array
    {
        $corePriority = [
            'charges', 'detail_charges', 'charge_categories', 'detail_charge_categories',
            'productions', 'detail_productions', 'production_categories', 'detail_production_categories',
            'shippings', 'detail_shippings', 'shipping_categories', 'detail_shipping_categories',
            'warehouses', 'warehouse_balances', 'warehouse_balance_operations', 'sejour_rates',
            'inventories', 'detail_inventories', 'warehouse_transfers', 'detail_warehouse_transfers',
            'spare_parts', 'spare_part_movements', 'spare_part_categories',
            'suppliers', 'clients', 'fish_types', 'fish_type_waps', 'package_types', 'guano_types',
            'supplier_invoices', 'supplier_payments', 'supplier_payment_orders',
            'client_invoices', 'client_payments', 'rapport_a_nouveaus', 'order_transfers',
            'workforces', 'fortnight_activities', 'corporals', 'sections', 'teams',
            'static_charges', 'cost_configurations', 'quality_controls', 'storage_invoices',
        ];

        $priorityRanks = [];
        foreach (array_values($priorityTables) as $i => $tbl) {
            $clean = strtolower(trim((string) $tbl));
            if ($clean !== '' && !isset($priorityRanks[$clean])) {
                $priorityRanks[$clean] = $i;
            }
        }

        $coreRanks = [];
        foreach ($corePriority as $i => $tbl) {
            $coreRanks[$tbl] = $i;
        }

        $cleanKeywords = array_values(array_unique(array_filter(array_map(
            fn ($kw) => strtolower(trim((string) $kw)),
            $keywords
        ), fn ($kw) => strlen($kw) >= 2)));

        $scores = [];
        foreach ($authorized as $tableName => $meta) {
            $score = 0;

            if (isset($priorityRanks[$tableName])) {
                $score += 5000 - ($priorityRanks[$tableName] * 10);
            }

            if (!empty($cleanKeywords)) {
                $tableLower = strtolower($tableName);
                $modelLower = strtolower((string) ($meta['model'] ?? ''));
                $commentLower = strtolower((string) ($meta['comment'] ?? ''));
                $colsJoined = strtolower(implode(' ', $meta['column_names'] ?? []));

                foreach ($cleanKeywords as $kw) {
                    if ($tableLower === $kw) {
                        $score += 600;
                    } elseif (str_contains($tableLower, $kw)) {
                        $score += 320;
                    }
                    if ($modelLower !== '' && str_contains($modelLower, $kw)) {
                        $score += 140;
                    }
                    if ($commentLower !== '' && str_contains($commentLower, $kw)) {
                        $score += 80;
                    }
                    if (str_contains($colsJoined, $kw)) {
                        $score += 50;
                    }
                }
            }

            if (isset($coreRanks[$tableName])) {
                $score += 300 - ($coreRanks[$tableName] * 4);
            }

            $scores[$tableName] = $score;
        }

        $names = array_keys($authorized);
        usort($names, function (string $a, string $b) use ($scores): int {
            $cmp = ($scores[$b] ?? 0) <=> ($scores[$a] ?? 0);
            return $cmp !== 0 ? $cmp : strcmp($a, $b);
        });

        return $names;
    }

    /**
     * Format full table metadata (columns, foreign keys, Eloquent relationships, scopes).
     *
     * @param array<string, mixed> $meta
     * @param array<string, bool> $authorizedTableSet
     */
    private function formatFullTableBlock(string $tableName, array $meta, array $authorizedTableSet = []): string
    {
        $colParts = [];
        foreach ($meta['columns'] as $col) {
            $colName = $col['name'];
            if (in_array(strtolower((string) $colName), self::REDACTED_COLUMNS, true)) {
                continue;
            }
            $colParts[] = "{$colName}:{$col['type']}";
        }

        $header = "- {$tableName}";
        if (!empty($meta['model'])) {
            $header .= " [Model: {$meta['model']}]";
        }
        if ($meta['soft_deletes']) {
            $header .= ' (softDeletes)';
        }
        if (!empty($meta['comment'])) {
            $header .= ' — ' . $this->truncateText($meta['comment'], 100);
        }

        $lines = [$header, '  cols: ' . implode(', ', $colParts)];

        $foreignKeys = is_array($meta['foreign_keys'] ?? null) ? $meta['foreign_keys'] : [];
        if (!empty($authorizedTableSet)) {
            $foreignKeys = $this->filterForeignKeysToAuthorized($foreignKeys, $authorizedTableSet);
        }
        if (!empty($foreignKeys)) {
            $fkParts = [];
            foreach ($foreignKeys as $fk) {
                $localCols = implode('+', $fk['columns']);
                $refCols = implode('+', $fk['foreign_columns']);
                $fkParts[] = "{$localCols}->{$fk['foreign_table']}.{$refCols}";
            }
            $lines[] = '  fk: ' . implode(', ', $fkParts);
        }

        $relationships = is_array($meta['relationships'] ?? null) ? $meta['relationships'] : [];
        if (!empty($authorizedTableSet)) {
            $relationships = $this->filterRelationshipsToAuthorized($relationships, $authorizedTableSet);
        }
        if (!empty($relationships)) {
            $relParts = [];
            foreach (array_slice($relationships, 0, 8) as $relName => $relInfo) {
                $relTarget = $relInfo['table'] ? "({$relInfo['table']})" : '';
                $relParts[] = "{$relName}:{$relInfo['type']}{$relTarget}";
            }
            $lines[] = '  relations: ' . implode(', ', $relParts);
        }

        if (!empty($meta['scopes'])) {
            $lines[] = '  scopes: ' . implode(', ', $meta['scopes']);
        }

        return implode("\n", $lines);
    }

    /**
     * Format compact single-line schema index entry for lower-ranked authorized tables.
     *
     * @param array<string, mixed> $meta
     */
    private function formatCompactTableIndexLine(string $tableName, array $meta): string
    {
        $cols = [];
        foreach ($meta['column_names'] ?? [] as $colName) {
            if (in_array(strtolower((string) $colName), self::REDACTED_COLUMNS, true) || in_array($colName, ['created_at', 'updated_at'], true)) {
                continue;
            }
            $cols[] = $colName;
        }

        return "- {$tableName}: " . implode(', ', $cols);
    }

    /**
     * Extract all referenced physical table names from a SQL query (ignoring CTE aliases).
     *
     * @return array<int, string>
     */
    public function extractReferencedTables(string $sql): array
    {
        $cleaned = $this->stripCommentsAndStringLiterals($sql);
        $cteNames = $this->extractCteNames($cleaned);

        $tables = [];

        // Match FROM / JOIN clauses, including comma-separated tables after FROM
        if (preg_match_all('/\b(?:FROM|JOIN)\s+([^\(\);\r\n]+?)(?=\b(?:WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT|OFFSET|UNION|INTERSECT|EXCEPT|ON|USING|LEFT|RIGHT|INNER|OUTER|CROSS|FULL|JOIN|SET|VALUES|$)|[\);])/i', $cleaned, $matches)) {
            foreach ($matches[1] as $segment) {
                $parts = explode(',', $segment);
                foreach ($parts as $part) {
                    $part = trim($part);
                    if ($part === '' || str_starts_with($part, '(')) {
                        continue;
                    }
                    // First token before alias (`AS alias` or `alias`)
                    if (preg_match('/^([`"\[]?[a-zA-Z_][a-zA-Z0-9_]*(?:\.[`"\[]?[a-zA-Z_][a-zA-Z0-9_]*[`"\]]?)?[`"\]]?)/', $part, $tok)) {
                        $ident = $this->normalizeIdentifier($tok[1]);
                        if ($ident !== '' && !in_array($ident, $cteNames, true)) {
                            $tables[] = $ident;
                        }
                    }
                }
            }
        }

        // Also catch direct `FROM (` followed by subquery or `JOIN table`
        if (preg_match_all('/\b(?:FROM|JOIN)\s+([`"\[]?[a-zA-Z_][a-zA-Z0-9_]*(?:\.[`"\[]?[a-zA-Z_][a-zA-Z0-9_]*[`"\]]?)?[`"\]]?)/i', $cleaned, $directMatches)) {
            foreach ($directMatches[1] as $rawIdent) {
                $ident = $this->normalizeIdentifier($rawIdent);
                if ($ident !== '' && !in_array($ident, $cteNames, true)) {
                    $tables[] = $ident;
                }
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * Validate that SQL is a single read-only SELECT/CTE query and user has `.view` permission for all referenced tables.
     *
     * @return array{ok: bool, sql: string, tables_referenced: array<int, string>, permission_denied: bool, denied_tables: array<int, string>, error: ?string}
     */
    public function validateReadOnlySql(User $user, string $sql): array
    {
        $trimmed = trim($sql);
        // Strip markdown ```sql fences if accidentally included
        $trimmed = preg_replace('/^```(?:sql)?\s*/i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;
        $trimmed = trim($trimmed);

        if ($trimmed === '') {
            return $this->validationFailure($trimmed, [], false, [], 'Empty SQL query.');
        }

        // Strip trailing single semicolon safely
        $noTrailingSemi = rtrim($trimmed, " \t\n\r\0\x0B;");
        $strippedForChecks = $this->stripCommentsAndStringLiterals($noTrailingSemi);

        if (str_contains($strippedForChecks, ';')) {
            return $this->validationFailure($noTrailingSemi, [], false, [], 'Multiple SQL statements are not permitted.');
        }

        if (!preg_match('/^\s*(?:SELECT|WITH)\b/i', $strippedForChecks)) {
            return $this->validationFailure($noTrailingSemi, [], false, [], 'Only read-only SELECT queries are permitted.');
        }

        if (preg_match('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/i', $strippedForChecks)) {
            return $this->validationFailure($noTrailingSemi, [], false, [], 'INTO OUTFILE/DUMPFILE is blocked.');
        }

        foreach (self::BLOCKED_SQL_KEYWORDS as $kw) {
            if (preg_match('/\b' . preg_quote($kw, '/') . '\b/i', $strippedForChecks)) {
                return $this->validationFailure($noTrailingSemi, [], false, [], "Forbidden SQL keyword detected: {$kw}.");
            }
        }

        // Unconditionally block database system variables (@@version, @@hostname, @@datadir, etc.)
        if (preg_match('/@@\s*[a-zA-Z_]/i', $strippedForChecks)) {
            return $this->validationFailure($noTrailingSemi, [], true, ['system_metadata'], 'Access to database system variables is blocked.');
        }

        // Unconditionally block database-fingerprinting scalar functions even when empty($tables)
        if (
            preg_match('/\b(?:VERSION|SQLITE_VERSION|SQLITE_SOURCE_ID|SQLITE_COMPILEOPTION_USED|SQLITE_COMPILEOPTION_GET|DATABASE|SCHEMA|USER|CURRENT_USER|SYSTEM_USER|SESSION_USER|CONNECTION_ID|LOAD_FILE|BENCHMARK|SLEEP|PG_BACKEND_PID|INET_SERVER_ADDR|INET_SERVER_PORT)\s*\(/i', $strippedForChecks)
            || preg_match('/\b(?:CURRENT_USER|SYSTEM_USER|SESSION_USER)\b/i', $strippedForChecks)
        ) {
            return $this->validationFailure($noTrailingSemi, [], true, ['system_metadata'], 'Database metadata and fingerprinting functions are blocked.');
        }

        $tables = $this->extractReferencedTables($noTrailingSemi);
        if (preg_match('/\b(?:information_schema|performance_schema|pg_catalog|sqlite_master|sqlite_temp_master|sqlite_schema|sqlite_temp_schema)\b|\b(?:mysql|sys)\s*\.\s*[a-zA-Z0-9_`"\[\]]+/i', $strippedForChecks)) {
            return $this->validationFailure($noTrailingSemi, $tables, true, ['system_catalog'], 'Access to internal metadata schemas is blocked.');
        }

        if (empty($tables)) {
            // Allow benign scalar expressions like SELECT 1+1 or CURRENT_DATE if no table referenced,
            // while blocking any obfuscated catalog/engine references.
            if (preg_match('/\b(?:information_schema|sqlite_master|sqlite_temp_master|sqlite_schema|sqlite_temp_schema|pg_catalog|mysql|performance_schema|sys)\b/i', $strippedForChecks)) {
                return $this->validationFailure($noTrailingSemi, [], true, ['system_catalog'], 'Access to internal metadata schemas is blocked.');
            }
        }

        $schema = $this->getSchema();
        $deniedTables = [];
        $unknownTables = [];

        foreach ($tables as $tbl) {
            if ($this->isBlockedTable($tbl)) {
                $deniedTables[] = $tbl;
                continue;
            }
            if (!isset($schema[$tbl])) {
                $unknownTables[] = $tbl;
                continue;
            }
            if (!$this->canUserViewTable($user, $tbl)) {
                $deniedTables[] = $tbl;
            }
        }

        if (!empty($deniedTables)) {
            return $this->validationFailure(
                $noTrailingSemi,
                $tables,
                true,
                array_values(array_unique($deniedTables)),
                'Permission denied for referenced table(s): ' . implode(', ', array_unique($deniedTables)) . '.'
            );
        }

        if (!empty($unknownTables)) {
            return $this->validationFailure(
                $noTrailingSemi,
                $tables,
                false,
                [],
                'Unknown table(s) in query: ' . implode(', ', array_unique($unknownTables)) . '.'
            );
        }

        return [
            'ok' => true,
            'sql' => $noTrailingSemi,
            'tables_referenced' => $tables,
            'permission_denied' => false,
            'denied_tables' => [],
            'error' => null,
        ];
    }

    /**
     * Validate and execute a safe read-only SQL query, enforcing strict RBAC and returning structured rows + timing.
     *
     * @return array<string, mixed>
     */
    public function executeSafeReadQuery(User $user, string $sql, int $maxRows = 200): array
    {
        $validation = $this->validateReadOnlySql($user, $sql);
        if (!$validation['ok']) {
            return [
                'ok' => false,
                'sql' => $validation['sql'],
                'rows' => [],
                'columns' => [],
                'row_count' => 0,
                'total_fetched' => 0,
                'truncated' => false,
                'duration_ms' => 0.0,
                'tables_referenced' => $validation['tables_referenced'],
                'permission_denied' => $validation['permission_denied'],
                'denied_tables' => $validation['denied_tables'],
                'error' => $validation['error'],
            ];
        }

        $safeSql = $validation['sql'];
        $maxRows = max(1, min(1000, $maxRows));
        $fetchCap = $maxRows + 1;

        $querySql = $safeSql;
        if (!preg_match('/\bLIMIT\s+\d+(?:\s*(?:,|OFFSET)\s*\d+)?\s*$/i', $querySql)) {
            $querySql .= " LIMIT {$fetchCap}";
        }

        $started = microtime(true);
        try {
            $rawRows = DB::select($querySql);
            $durationMs = round((microtime(true) - $started) * 1000, 2);

            $filterSensitiveCompanySettings = in_array('company_settings', $validation['tables_referenced'], true);
            $rows = [];
            foreach ($rawRows as $row) {
                $assoc = is_array($row) ? $row : (array) $row;
                if ($filterSensitiveCompanySettings && array_key_exists('key', $assoc)) {
                    $settingKey = strtolower(trim((string) ($assoc['key'] ?? '')));
                    if (
                        str_starts_with($settingKey, 'recovery_')
                        || str_starts_with($settingKey, 'smtp_')
                        || str_starts_with($settingKey, 'mail_')
                    ) {
                        continue;
                    }
                }
                foreach (array_keys($assoc) as $colKey) {
                    if (in_array(strtolower((string) $colKey), self::REDACTED_COLUMNS, true)) {
                        unset($assoc[$colKey]);
                    }
                }
                $rows[] = $assoc;
            }

            $totalFetched = count($rows);
            $truncated = $totalFetched > $maxRows;
            if ($truncated) {
                $rows = array_slice($rows, 0, $maxRows);
            }

            $columns = !empty($rows) ? array_keys($rows[0]) : [];

            return [
                'ok' => true,
                'sql' => $safeSql,
                'executed_sql' => $querySql,
                'rows' => $rows,
                'columns' => $columns,
                'row_count' => count($rows),
                'total_fetched' => $totalFetched,
                'truncated' => $truncated,
                'duration_ms' => $durationMs,
                'tables_referenced' => $validation['tables_referenced'],
                'permission_denied' => false,
                'denied_tables' => [],
                'error' => null,
            ];
        } catch (Throwable $e) {
            $durationMs = round((microtime(true) - $started) * 1000, 2);
            return [
                'ok' => false,
                'sql' => $safeSql,
                'executed_sql' => $querySql,
                'rows' => [],
                'columns' => [],
                'row_count' => 0,
                'total_fetched' => 0,
                'truncated' => false,
                'duration_ms' => $durationMs,
                'tables_referenced' => $validation['tables_referenced'],
                'permission_denied' => false,
                'denied_tables' => [],
                'error' => $this->formatSqlError($e->getMessage()),
            ];
        }
    }

    /**
     * Inspect Eloquent models in app/Models/*.php for table names, relationships, and scopes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function introspectModels(bool $forceRefresh = false): array
    {
        if (!$forceRefresh && $this->modelMetaCache !== null) {
            return $this->modelMetaCache;
        }

        $modelsDir = app_path('Models');
        $byTable = [];

        if (!File::isDirectory($modelsDir)) {
            return $this->modelMetaCache = [];
        }

        foreach (File::allFiles($modelsDir) as $file) {
            $className = 'App\\Models\\' . pathinfo($file->getFilename(), PATHINFO_FILENAME);
            if (!class_exists($className)) {
                continue;
            }

            try {
                $ref = new ReflectionClass($className);
                if ($ref->isAbstract() || !$ref->isSubclassOf(Model::class)) {
                    continue;
                }

                /** @var Model $instance */
                $instance = $ref->newInstanceWithoutConstructor();
                $table = $instance->getTable();
                if ($table === '') {
                    continue;
                }

                $relationships = [];
                $scopes = [];
                $softDeletes = in_array(SoftDeletes::class, class_uses_recursive($className), true);

                foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                    if (
                        $method->class !== $className
                        || $method->isStatic()
                        || $method->getFileName() !== $ref->getFileName()
                    ) {
                        continue;
                    }
                    $mName = $method->getName();

                    if (str_starts_with($mName, 'scope') && strlen($mName) > 5) {
                        $scopes[] = lcfirst(substr($mName, 5));
                        continue;
                    }

                    if ($method->getNumberOfParameters() > 0 || $this->shouldSkipReflectionMethod($mName)) {
                        continue;
                    }

                    try {
                        $res = $method->invoke($instance);
                        if ($res instanceof Relation) {
                            $relType = lcfirst(class_basename($res));
                            $relatedTable = null;
                            try {
                                $relatedTable = $res->getRelated()->getTable();
                            } catch (Throwable) {
                                $relatedTable = null;
                            }
                            $relationships[$mName] = [
                                'type' => $relType,
                                'table' => $relatedTable,
                            ];
                        }
                    } catch (Throwable) {
                        // Guard against legacy relation methods referencing non-existent classes
                    }
                }

                $byTable[$table] = [
                    'model' => class_basename($className),
                    'class' => $className,
                    'soft_deletes' => $softDeletes,
                    'relationships' => $relationships,
                    'scopes' => array_values(array_unique($scopes)),
                ];
            } catch (Throwable) {
                continue;
            }
        }

        $this->modelMetaCache = $byTable;

        return $byTable;
    }

    private function shouldSkipReflectionMethod(string $name): bool
    {
        if (str_starts_with($name, '__')) {
            return true;
        }
        if (preg_match('/^(?:get|set|is|can|has|recalculate|compute|mark|sync|boot|normalize|resolve|check|all|permission|route|restore|delete|forceDelete|save|update|create|insert|upsert|touch|push|increment|decrement|fill|forceFill|prune|toArray|toJson|jsonSerialize|casts|newFactory|initialize)/', $name)) {
            return true;
        }

        return false;
    }

    private function stripCommentsAndStringLiterals(string $sql): string
    {
        // Strip block comments and line comments
        $noComments = preg_replace('/\/\*[\s\S]*?\*\//', ' ', $sql) ?? $sql;
        $noComments = preg_replace('/--[^\r\n]*/', ' ', $noComments) ?? $noComments;
        $noComments = preg_replace('/#[^\r\n]*/', ' ', $noComments) ?? $noComments;

        // Replace single-quoted string literals safely so keywords inside strings don't trigger false positives
        return preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", "''", $noComments) ?? $noComments;
    }

    /**
     * @return array<int, string>
     */
    private function extractCteNames(string $cleanedSql): array
    {
        $ctes = [];
        if (preg_match_all('/(?:\bWITH\s+(?:RECURSIVE\s+)?|,\s*)([`"\[]?[a-zA-Z_][a-zA-Z0-9_]*[`"\]]?)\s*(?:\([^)]*\))?\s+AS\s*\(/i', $cleanedSql, $matches)) {
            foreach ($matches[1] as $name) {
                $norm = $this->normalizeIdentifier($name);
                if ($norm !== '') {
                    $ctes[] = $norm;
                }
            }
        }

        return array_values(array_unique($ctes));
    }

    private function normalizeIdentifier(string $raw): string
    {
        $clean = trim($raw, " \t\n\r\0\x0B`\"[]");
        if (str_contains($clean, '.')) {
            $parts = explode('.', $clean);
            $clean = trim((string) end($parts), " \t\n\r\0\x0B`\"[]");
        }

        return strtolower($clean);
    }

    private function validationFailure(
        string $sql,
        array $tables,
        bool $permissionDenied,
        array $deniedTables,
        string $error
    ): array {
        return [
            'ok' => false,
            'sql' => $sql,
            'tables_referenced' => $tables,
            'permission_denied' => $permissionDenied,
            'denied_tables' => $deniedTables,
            'error' => $error,
        ];
    }

    /**
     * Scrub database engine/driver/PDO/SQLSTATE/connection fingerprints from error messages.
     * When $stripSql is true, also removes raw SQL clauses and Laravel (Connection: ..., SQL: ...) tails.
     */
    public static function scrubDatabaseError(string $rawMessage, bool $stripSql = false): string
    {
        if (trim($rawMessage) === '') {
            return '';
        }

        $cleaned = $rawMessage;

        if ($stripSql) {
            $cleaned = preg_replace('/\s*\((?:Connection:\s*[^,)]+,\s*)?SQL:[\s\S]*$/i', '', $cleaned) ?? $cleaned;
            $cleaned = preg_replace('/\b(?:SELECT|WITH)\s+[\s\S]*?\b(?:FROM|JOIN|WHERE|GROUP\s+BY|HAVING|ORDER\s+BY|LIMIT)\b[\s\S]*$/i', '', $cleaned) ?? $cleaned;
            $cleaned = preg_replace('/\bSQL:\s*[\s\S]*$/i', '', $cleaned) ?? $cleaned;
        }

        // Remove Laravel connection driver labels without disclosing mysql/mariadb/sqlite/pgsql
        $cleaned = preg_replace('/\s*\(\s*Connection:\s*[^,)]+\s*\)/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\(\s*Connection:\s*[^,)]+,\s*/i', '(', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\bConnection:\s*[a-zA-Z0-9_.-]+,?\s*/i', '', $cleaned) ?? $cleaned;

        // Remove SQLSTATE codes (e.g. SQLSTATE[42S22]: or SQLSTATE[HY000] [2002])
        $cleaned = preg_replace('/\bSQLSTATE\[[^\]]*\](?:\s*\[\d+\])?\s*:?\s*/i', '', $cleaned) ?? $cleaned;

        // Remove engine-specific syntax manual hints (e.g. MariaDB/MySQL server version)
        $cleaned = preg_replace('/;\s*check the manual that corresponds to your [^;]*?server version[^.;]*/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/check the manual that corresponds to your [^;]*?server version[^.;]*/i', 'invalid query syntax', $cleaned) ?? $cleaned;

        // Replace driver/engine/PDO exception class identifiers
        $cleaned = preg_replace(
            '/\b(?:PDOException|SQLite3?Exception|PostgreSQLException|MariaDBException|MySQLi?(?:_[a-zA-Z0-9_]+|Exception))\b\s*:?\s*/i',
            'Database error: ',
            $cleaned
        ) ?? $cleaned;
        // Replace remaining driver/engine/PDO identifiers
        $cleaned = preg_replace('/\b(?:MariaDB|MySQLi?|SQLite3?|PostgreSQL|Postgres|PgSQL|ODBC|PDO)\b/i', 'database', $cleaned) ?? $cleaned;
        // Collapse any repeated "Database error:" prefixes from chained exceptions
        $cleaned = preg_replace('/(?:\bDatabase error:\s*){2,}/i', 'Database error: ', $cleaned) ?? $cleaned;

        $cleaned = trim((string) (preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned), " \t\n\r\0\x0B:-;");

        if ($cleaned === '') {
            return 'Database query failed due to an execution error.';
        }

        return $cleaned;
    }

    private function formatSqlError(string $rawMessage): string
    {
        $msg = self::scrubDatabaseError($rawMessage, false);
        if (strlen($msg) > 400) {
            $msg = substr($msg, 0, 397) . '...';
        }

        return $msg;
    }

    private function safeFiscalContext(): array
    {
        try {
            return app(MoroccanTaxService::class)->getCompanyFiscalContext();
        } catch (Throwable) {
            return [
                'company_city' => 'Dakhla',
                'applies_tva' => false,
                'default_tva_rate' => 0.0,
                'badge_label' => 'Dakhla • 0% TVA',
                'explanation' => 'Zone exonérée / Hors Champ TVA (0% TVA — HT = Net).',
            ];
        }
    }

    private function truncateText(string $text, int $max): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if (mb_strlen($clean) <= $max) {
            return $clean;
        }

        return mb_substr($clean, 0, $max - 3) . '...';
    }
}
