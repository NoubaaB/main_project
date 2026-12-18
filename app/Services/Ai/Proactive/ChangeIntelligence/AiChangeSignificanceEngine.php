<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use Illuminate\Support\Str;

/**
 * Pure deterministic significance rules engine (Stage 6 Wave 1).
 *
 * Always runs FIRST before any Unsloth AI call. Enforces:
 *  - mandatory_alert (mandatory=true, AI cannot suppress)
 *  - ignore (mandatory=false, zero AI call)
 *  - ai_evaluate (mandatory=false, candidate for circuit-broken Unsloth evaluation)
 *
 * Handles both single-record events and correlated/bulk batches (producing ONE
 * consolidated summary alert for bulk bursts instead of N per-row alerts).
 */
class AiChangeSignificanceEngine
{
    public const RULE_VERSION = 'stage6.v1';

    public const DECISION_MANDATORY_ALERT = 'mandatory_alert';
    public const DECISION_AI_EVALUATE = 'ai_evaluate';
    public const DECISION_IGNORE = 'ignore';

    private const DESTRUCTIVE_OPERATIONS = [
        'soft_deleted',
        'hard_deleted',
        'reference_deleted',
        'cancelled',
        'status_removed',
    ];

    private const COSMETIC_ONLY_FIELDS = [
        'updated_at',
        'created_at',
        'remember_token',
        'print_counter',
        'last_used_at',
        'sort_order',
        'display_order',
        'grid_cols',
        'color',
        'icon',
        'chart_color',
        'productivity_color',
        'image',
    ];

    private const TRIVIAL_MASTER_FIELDS = [
        'description',
        'notes',
        'name',
        'name_fr',
        'name_en',
        'name_es',
        'name_in_invoice',
        'size',
        'visibility',
        'is_visible',
        'website',
        'updated_at',
    ];

    private const INVOICE_LINK_FIELDS = [
        'invoice_id',
        'supplier_invoice_id',
        'client_invoice_id',
    ];

    private const ACCOUNTING_ENTRY_TABLES = [
        'rapport_a_nouveaus',
        'fiscal_year_closings',
        'client_fiscal_year_closings',
        'profit_and_loss_accounts',
        'warehouse_stock_resets',
    ];

    private const PAYMENT_TABLES = [
        'supplier_payments',
        'client_payments',
        'supplier_payment_orders',
        'workforce_fortnight_payments',
    ];

    public function __construct(
        private AiChangeModuleRegistry $registry
    ) {}

    /**
     * Evaluate a single sanitized change event.
     *
     * @param array<string, mixed> $sanitizedEvent
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function evaluateSingle(array $sanitizedEvent, array $context = []): array
    {
        return $this->evaluateBatch([$sanitizedEvent], $context);
    }

    /**
     * Evaluate one or a correlated batch of sanitized change events deterministically.
     *
     * @param array<int, array<string, mixed>> $sanitizedEvents
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function evaluateBatch(array $sanitizedEvents, array $context = []): array
    {
        $mappedEvents = array_values(array_filter(
            $sanitizedEvents,
            static fn ($ev): bool => is_array($ev) && !empty($ev['mapped']) && empty($ev['excluded'])
        ));

        if (empty($mappedEvents)) {
            $first = is_array($sanitizedEvents[0] ?? null) ? $sanitizedEvents[0] : [];
            $tableName = (string) ($first['table'] ?? $context['table'] ?? 'unknown');
            $operation = (string) ($first['operation'] ?? $context['operation'] ?? 'updated');

            return [
                'rule_version' => self::RULE_VERSION,
                'decision' => self::DECISION_IGNORE,
                'severity' => 'info',
                'rule_code' => 'UNMAPPED_OR_EXCLUDED_TABLE',
                'module' => 'system',
                'table_name' => $tableName,
                'operation' => $operation,
                'record_count' => count($sanitizedEvents),
                'permission_codes' => [],
                'required_permission' => '',
                'scope_context' => [],
                'title' => "Ignored change on {$tableName}",
                'summary' => "Table '{$tableName}' is excluded or unmapped (default-deny).",
                'recommended_action' => [
                    'kind' => 'none',
                    'summary' => 'No action required.',
                    'module' => 'system',
                    'route' => '/main-dashboard',
                    'executable' => false,
                ],
                'dedup_key' => $this->buildDedupKey('system', $tableName, $operation, 'UNMAPPED_OR_EXCLUDED_TABLE', $first['record_id'] ?? null, $context),
                'metric_snapshot' => [
                    'record_count' => count($sanitizedEvents),
                    'mapped_count' => 0,
                ],
                'target_route' => '/main-dashboard',
                'entity_type' => null,
                'entity_id' => null,
                'mandatory' => false,
                'reason' => 'Table is excluded or unmapped.',
            ];
        }

        $anchor = $this->selectAnchorEvent($mappedEvents);
        $table = (string) $anchor['table'];
        $module = (string) $anchor['module'];
        $permissions = array_values((array) ($anchor['permissions'] ?? []));
        $requiredPermission = implode('|', $permissions);
        $operation = (string) $anchor['operation'];
        $recordId = is_numeric($anchor['record_id'] ?? null) ? (int) $anchor['record_id'] : null;
        $entityType = $anchor['model_name'] ?? null;
        $scopeContext = $this->mergeScopeContexts($mappedEvents);
        $targetRoute = $this->registry->targetRouteFor($table, $recordId, $scopeContext);

        $recordCount = $this->computeRecordCount($mappedEvents, $context);
        $bulkThreshold = max(2, (int) ($context['bulk_mute_threshold'] ?? config('ai_proactive.change_intelligence.bulk_mute_threshold', 15)));
        $isBulk = $recordCount >= $bulkThreshold || !empty($context['is_bulk']);

        $metrics = $this->aggregateMetrics($mappedEvents, $recordCount);

        // 1. Security / Privilege / Account / Mail Config changes -> MANDATORY CRITICAL
        $securityCheck = $this->checkSecurityOrPrivilegeRule($mappedEvents);
        if ($securityCheck !== null) {
            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: 'critical',
                ruleCode: $securityCheck['rule_code'],
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $securityCheck['title'],
                summary: $securityCheck['summary'],
                recommendedActionText: $securityCheck['action'],
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: $securityCheck['reason'],
                metrics: $metrics,
                context: $context
            );
        }

        // 2. Destructive operation on financial/stock/security/high-sensitivity tables -> MANDATORY CRITICAL
        $destructiveEvents = array_values(array_filter(
            $mappedEvents,
            static fn (array $ev): bool => in_array((string) ($ev['operation'] ?? ''), self::DESTRUCTIVE_OPERATIONS, true)
                && (!empty($ev['is_financial_or_stock_critical']) || !empty($ev['is_security_table']) || ($ev['sensitivity'] ?? '') === 'high')
        ));
        if (!empty($destructiveEvents)) {
            $firstDest = $destructiveEvents[0];
            $destOp = (string) $firstDest['operation'];
            $destTable = (string) $firstDest['table'];
            $ruleCode = $isBulk ? 'BULK_DESTRUCTIVE_CRITICAL_OPERATION' : 'DESTRUCTIVE_CRITICAL_OPERATION';
            $opLabel = str_replace('_', ' ', $destOp);

            $title = $isBulk
                ? "Bulk {$opLabel} on {$destTable} ({$recordCount} records)"
                : ucfirst($opLabel) . " on {$destTable}" . ($recordId ? " #{$recordId}" : '');

            $snapshotContext = $this->formatSnapshotSummary($firstDest['pre_delete_snapshot'] ?? []);
            $summary = $isBulk
                ? "Detected a bulk {$opLabel} affecting {$recordCount} record(s) in {$destTable}."
                : "Critical {$opLabel} detected on {$destTable}" . ($recordId ? " (#{$recordId})" : '') . ($snapshotContext !== '' ? " — {$snapshotContext}" : '.');

            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: 'critical',
                ruleCode: $ruleCode,
                module: $module,
                tableName: $table,
                operation: $destOp,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $title,
                summary: $summary,
                recommendedActionText: 'Verify authorization and audit trail for this removal/cancellation.',
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: "Destructive operation ({$destOp}) on critical table {$destTable}.",
                metrics: $metrics,
                context: $context
            );
        }

        // 3. Invoice link removal, settlement reversal, or accounting entry mutation -> MANDATORY CRITICAL
        $financialCheck = $this->checkFinancialLinkOrAccountingRule($mappedEvents, $recordCount);
        if ($financialCheck !== null) {
            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: $financialCheck['severity'],
                ruleCode: $financialCheck['rule_code'],
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $financialCheck['title'],
                summary: $financialCheck['summary'],
                recommendedActionText: $financialCheck['action'],
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: $financialCheck['reason'],
                metrics: $metrics,
                context: $context
            );
        }

        // 4. Negative or below-minimum stock / warehouse balance -> MANDATORY ALERT
        $stockCheck = $this->checkStockThresholdRule($mappedEvents);
        if ($stockCheck !== null) {
            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: $stockCheck['severity'],
                ruleCode: $stockCheck['rule_code'],
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $stockCheck['title'],
                summary: $stockCheck['summary'],
                recommendedActionText: $stockCheck['action'],
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: $stockCheck['reason'],
                metrics: $metrics,
                context: $context
            );
        }

        // 5. Bulk mutation burst -> ONE consolidated correlation summary alert -> MANDATORY ALERT
        if ($recordCount >= $bulkThreshold) {
            $hasCritical = (bool) ($anchor['is_financial_or_stock_critical'] ?? false);
            $severity = $hasCritical ? 'warning' : 'info';

            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: $severity,
                ruleCode: 'BULK_MUTATION_BURST',
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: "Bulk {$operation} on {$table} ({$recordCount} records)",
                summary: "Consolidated bulk {$operation} batch detected across {$recordCount} record(s) in {$table} (module: {$module}).",
                recommendedActionText: 'Review the consolidated batch summary and verify batch totals.',
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: "Bulk mutation count ({$recordCount}) reached threshold ({$bulkThreshold}).",
                metrics: $metrics,
                context: $context
            );
        }

        // 6. Large weight / quantity / amount delta -> MANDATORY ALERT
        $deltaCheck = $this->checkLargeDeltaRule($mappedEvents, $metrics, $context);
        if ($deltaCheck !== null) {
            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: $deltaCheck['severity'],
                ruleCode: 'LARGE_NUMERIC_DELTA',
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $deltaCheck['title'],
                summary: $deltaCheck['summary'],
                recommendedActionText: $deltaCheck['action'],
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: $deltaCheck['reason'],
                metrics: $metrics,
                context: $context
            );
        }

        // 7. Quality control rejection / reinspection -> MANDATORY ALERT
        $qcCheck = $this->checkQualityControlRule($mappedEvents);
        if ($qcCheck !== null) {
            return $this->buildResult(
                decision: self::DECISION_MANDATORY_ALERT,
                severity: $qcCheck['severity'],
                ruleCode: 'QUALITY_CONTROL_REJECTION',
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: $qcCheck['title'],
                summary: $qcCheck['summary'],
                recommendedActionText: $qcCheck['action'],
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: true,
                reason: $qcCheck['reason'],
                metrics: $metrics,
                context: $context
            );
        }

        // 8. Cosmetic-only or zero-delta updates -> IGNORE
        if ($this->areAllCosmeticOrEmptyUpdates($mappedEvents)) {
            return $this->buildResult(
                decision: self::DECISION_IGNORE,
                severity: 'info',
                ruleCode: 'COSMETIC_OR_NO_BUSINESS_DELTA',
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: "Ignored cosmetic update on {$table}",
                summary: "Only timestamps, print counters, or display fields changed with zero business delta.",
                recommendedActionText: 'No action required.',
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: false,
                reason: 'Cosmetic or empty diff update.',
                metrics: $metrics,
                context: $context
            );
        }

        // 9. Low-impact trivial master-data notes -> IGNORE
        if ($this->areAllTrivialMasterDataNotes($mappedEvents)) {
            return $this->buildResult(
                decision: self::DECISION_IGNORE,
                severity: 'info',
                ruleCode: 'TRIVIAL_MASTER_DATA_EDIT',
                module: $module,
                tableName: $table,
                operation: $operation,
                recordCount: $recordCount,
                permissions: $permissions,
                requiredPermission: $requiredPermission,
                scopeContext: $scopeContext,
                title: "Ignored trivial master-data edit on {$table}",
                summary: "Minor text or description update on low-sensitivity reference table {$table} with no numeric or status impact.",
                recommendedActionText: 'No action required.',
                targetRoute: $targetRoute,
                entityType: $entityType,
                entityId: $recordId,
                mandatory: false,
                reason: 'Low-impact trivial master-data note/label edit.',
                metrics: $metrics,
                context: $context
            );
        }

        // 10. Ambiguous / medium-impact operational candidate -> AI_EVALUATE
        $changedNames = $this->collectChangedFieldNames($mappedEvents);
        $fieldsLabel = !empty($changedNames) ? implode(', ', array_slice($changedNames, 0, 6)) : $operation;
        $defaultSeverity = (!empty($anchor['is_financial_or_stock_critical']) || ($anchor['sensitivity'] ?? '') === 'high')
            ? 'warning'
            : 'info';

        return $this->buildResult(
            decision: self::DECISION_AI_EVALUATE,
            severity: $defaultSeverity,
            ruleCode: 'MODERATE_CANDIDATE_FOR_AI',
            module: $module,
            tableName: $table,
            operation: $operation,
            recordCount: $recordCount,
            permissions: $permissions,
            requiredPermission: $requiredPermission,
            scopeContext: $scopeContext,
            title: ucfirst($operation) . " on {$table}" . ($recordId ? " #{$recordId}" : ''),
            summary: "Operational {$operation} in {$module} ({$table}) affecting: {$fieldsLabel}.",
            recommendedActionText: 'Review change details if flagged significant.',
            targetRoute: $targetRoute,
            entityType: $entityType,
            entityId: $recordId,
            mandatory: false,
            reason: 'Non-trivial operational change below mandatory deterministic thresholds; queued for bounded AI classification.',
            metrics: $metrics,
            context: $context
        );
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, string>|null
     */
    private function checkSecurityOrPrivilegeRule(array $events): ?array
    {
        foreach ($events as $ev) {
            $table = (string) ($ev['table'] ?? '');
            $op = (string) ($ev['operation'] ?? '');
            $changed = is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : [];
            $after = is_array($ev['after'] ?? null) ? $ev['after'] : [];
            $before = is_array($ev['before'] ?? null) ? $ev['before'] : [];
            $recordId = $ev['record_id'] ?? null;

            if ($table === 'users') {
                if (in_array($op, self::DESTRUCTIVE_OPERATIONS, true)) {
                    return [
                        'rule_code' => 'SECURITY_USER_DELETED',
                        'title' => "User account removed" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "User account" . ($recordId ? " #{$recordId}" : '') . " underwent {$op}.",
                        'action' => 'Verify user account removal with Super Admin.',
                        'reason' => "User {$op} event.",
                    ];
                }
                if (isset($changed['is_active']) && ($changed['is_active']['after'] ?? null) === false) {
                    return [
                        'rule_code' => 'SECURITY_USER_DEACTIVATED',
                        'title' => "User account deactivated" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "User account" . ($recordId ? " #{$recordId}" : '') . " was deactivated (is_active=false).",
                        'action' => 'Confirm account deactivation in User & Role Management.',
                        'reason' => 'User account deactivated.',
                    ];
                }
                if (isset($changed['role_id']) || isset($changed['can_recover_password']) || isset($changed['daily_recovery_limit'])) {
                    return [
                        'rule_code' => 'SECURITY_USER_PRIVILEGE_CHANGED',
                        'title' => "User role or recovery policy updated" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "Security attributes changed on user" . ($recordId ? " #{$recordId}" : '') . ' (' . implode(', ', array_keys($changed)) . ').',
                        'action' => 'Review role assignment and recovery settings.',
                        'reason' => 'User role or recovery policy changed.',
                    ];
                }
                if ($op === 'created') {
                    return [
                        'rule_code' => 'SECURITY_USER_CREATED',
                        'title' => "New user account created" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "A new user account" . ($recordId ? " (#{$recordId})" : '') . " was created with role_id=" . ($after['role_id'] ?? 'n/a') . '.',
                        'action' => 'Verify new user role and access scope.',
                        'reason' => 'User account created.',
                    ];
                }
            }

            if ($table === 'roles') {
                if (in_array($op, self::DESTRUCTIVE_OPERATIONS, true) || $op === 'created' || isset($changed['permissions']) || isset($changed['is_super_admin']) || isset($changed['name'])) {
                    return [
                        'rule_code' => 'SECURITY_ROLE_OR_PERMISSIONS_CHANGED',
                        'title' => "Role or permissions modified" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "RBAC role definition" . ($recordId ? " #{$recordId}" : '') . " ({$op}) changed.",
                        'action' => 'Audit role permissions immediately in User & Role Management.',
                        'reason' => 'RBAC role or permissions changed.',
                    ];
                }
            }

            if ($table === 'mail_settings') {
                return [
                    'rule_code' => 'SECURITY_MAIL_SETTINGS_CHANGED',
                    'title' => 'Mail / SMTP configuration modified',
                    'summary' => "Mail configuration underwent {$op}.",
                    'action' => 'Verify mail transport and password-recovery configuration.',
                    'reason' => 'Mail settings modified.',
                ];
            }

            if ($table === 'company_settings') {
                $settingKey = (string) ($after['key'] ?? $before['key'] ?? '');
                if ($settingKey !== '' && preg_match('/(mail|smtp|recovery|password|support_email|support_phone|support_whatsapp|webhook)/i', $settingKey)) {
                    return [
                        'rule_code' => 'SECURITY_MAIL_OR_RECOVERY_SETTING_CHANGED',
                        'title' => "Security/mail setting '{$settingKey}' modified",
                        'summary' => "Company security or mail setting '{$settingKey}' underwent {$op}.",
                        'action' => 'Verify mail/recovery configuration in Company Settings.',
                        'reason' => "Security/mail company setting '{$settingKey}' changed.",
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, string>|null
     */
    private function checkFinancialLinkOrAccountingRule(array $events, int $recordCount): ?array
    {
        foreach ($events as $ev) {
            $table = (string) ($ev['table'] ?? '');
            $op = (string) ($ev['operation'] ?? '');
            $changed = is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : [];
            $deltas = is_array($ev['deltas'] ?? null) ? $ev['deltas'] : [];
            $recordId = $ev['record_id'] ?? null;

            // 1. Removing/voiding an invoice link on charges/productions/shippings/spare_parts
            if ($op === 'updated') {
                foreach (self::INVOICE_LINK_FIELDS as $linkField) {
                    if (isset($changed[$linkField])) {
                        $prev = $changed[$linkField]['before'] ?? null;
                        $next = $changed[$linkField]['after'] ?? null;
                        if ($prev !== null && $prev !== '' && ($next === null || $next === '' || (int) $next === 0)) {
                            return [
                                'severity' => 'critical',
                                'rule_code' => 'INVOICE_LINK_REMOVED',
                                'title' => "Invoice link removed on {$table}" . ($recordId ? " #{$recordId}" : ''),
                                'summary' => "Field {$linkField} was unlinked (from {$prev} to empty) on {$table}" . ($recordId ? " #{$recordId}" : '') . '.',
                                'action' => 'Verify why the invoice linkage was removed.',
                                'reason' => "Invoice reference {$linkField} removed.",
                            ];
                        }
                    }
                }

                if (isset($changed['allow_invoice']) && ($changed['allow_invoice']['before'] ?? null) === true && ($changed['allow_invoice']['after'] ?? null) === false) {
                    return [
                        'severity' => 'critical',
                        'rule_code' => 'INVOICE_ELIGIBILITY_DISABLED',
                        'title' => "Invoicing disabled on {$table}" . ($recordId ? " #{$recordId}" : ''),
                        'summary' => "allow_invoice was disabled on {$table}" . ($recordId ? " #{$recordId}" : '') . '.',
                        'action' => 'Confirm invoicing eligibility change.',
                        'reason' => 'allow_invoice switched to false.',
                    ];
                }
            }

            // 2. Closed/opening accounting entries or stock resets
            if (in_array($table, self::ACCOUNTING_ENTRY_TABLES, true)) {
                if ($op === 'updated' || $op === 'created') {
                    if ($table === 'fiscal_year_closings' || $table === 'client_fiscal_year_closings') {
                        $reopened = isset($changed['is_closed']) && ($changed['is_closed']['before'] ?? null) === true && ($changed['is_closed']['after'] ?? null) === false;
                        return [
                            'severity' => 'critical',
                            'rule_code' => $reopened ? 'FISCAL_YEAR_REOPENED' : 'FISCAL_YEAR_CLOSING_CHANGED',
                            'title' => $reopened ? "Fiscal year reopened ({$table})" : "Fiscal year closing {$op} ({$table})",
                            'summary' => "Accounting period change ({$op}) on {$table}" . ($recordId ? " #{$recordId}" : '') . '.',
                            'action' => 'Review fiscal year closing balances and audit trail.',
                            'reason' => 'Fiscal year closing entry created/modified.',
                        ];
                    }

                    return [
                        'severity' => 'critical',
                        'rule_code' => 'ACCOUNTING_OR_STOCK_RESET_MUTATION',
                        'title' => "Accounting/opening entry {$op} on {$table}" . ($recordId ? " #{$recordId}" : ''),
                        'summary' => "Sensitive accounting or stock reset record ({$table}" . ($recordId ? " #{$recordId}" : '') . ") was {$op}" . ($recordCount > 1 ? " ({$recordCount} records)" : '') . '.',
                        'action' => 'Verify accounting carry-forward or stock reset authorization.',
                        'reason' => "Accounting/reset table {$table} modified.",
                    ];
                }
            }

            // 3. Payment / settlement reversal or amount edit
            if ($op === 'updated' && in_array($table, self::PAYMENT_TABLES, true)) {
                if (isset($changed['is_paid']) && ($changed['is_paid']['before'] ?? null) === true && ($changed['is_paid']['after'] ?? null) === false) {
                    return [
                        'severity' => 'critical',
                        'rule_code' => 'SETTLEMENT_REVERSED',
                        'title' => "Payment settlement reversed on {$table}" . ($recordId ? " #{$recordId}" : ''),
                        'summary' => "Payment status reverted from paid to unpaid on {$table}" . ($recordId ? " #{$recordId}" : '') . '.',
                        'action' => 'Confirm settlement reversal with accounting.',
                        'reason' => 'is_paid reverted to false.',
                    ];
                }

                $amountDelta = $deltas['amount_delta'] ?? null;
                if ($amountDelta !== null && abs((float) $amountDelta) > 0.01) {
                    return [
                        'severity' => 'critical',
                        'rule_code' => 'PAYMENT_AMOUNT_MODIFIED',
                        'title' => "Payment amount modified on {$table}" . ($recordId ? " #{$recordId}" : ''),
                        'summary' => "Payment amount changed by {$amountDelta} on {$table}" . ($recordId ? " #{$recordId}" : '') . '.',
                        'action' => 'Reconcile payment change against bank/settlement records.',
                        'reason' => 'Existing payment amount modified.',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, string>|null
     */
    private function checkStockThresholdRule(array $events): ?array
    {
        foreach ($events as $ev) {
            $table = (string) ($ev['table'] ?? '');
            $after = is_array($ev['after'] ?? null) ? $ev['after'] : [];
            $changed = is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : [];
            $recordId = $ev['record_id'] ?? null;

            if ($table === 'warehouse_balances') {
                $rem = isset($after['remaining_weight']) && is_numeric($after['remaining_weight']) ? (float) $after['remaining_weight'] : null;
                $tot = isset($after['total_weight']) && is_numeric($after['total_weight']) ? (float) $after['total_weight'] : null;
                if (($rem !== null && $rem < 0) || ($tot !== null && $tot < 0)) {
                    return [
                        'severity' => 'critical',
                        'rule_code' => 'NEGATIVE_WAREHOUSE_BALANCE',
                        'title' => "Negative warehouse balance detected" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "Warehouse balance" . ($recordId ? " #{$recordId}" : '') . " dropped below zero (remaining={$rem} kg).",
                        'action' => 'Investigate warehouse FIFO stock movement immediately.',
                        'reason' => 'Negative warehouse balance.',
                    ];
                }
            }

            if ($table === 'warehouses' && isset($after['total_weight']) && is_numeric($after['total_weight']) && (float) $after['total_weight'] < 0) {
                return [
                    'severity' => 'critical',
                    'rule_code' => 'NEGATIVE_WAREHOUSE_TOTAL_WEIGHT',
                    'title' => "Negative total weight on warehouse" . ($recordId ? " #{$recordId}" : ''),
                    'summary' => "Warehouse total_weight dropped below zero ({$after['total_weight']} kg).",
                    'action' => 'Recalculate warehouse stock and inspect recent dispatches.',
                    'reason' => 'Negative warehouse total_weight.',
                ];
            }

            if ($table === 'package_type_stocks' && isset($after['quantity']) && is_numeric($after['quantity']) && (float) $after['quantity'] < 0) {
                return [
                    'severity' => 'critical',
                    'rule_code' => 'NEGATIVE_PACKAGE_STOCK',
                    'title' => "Negative packaging stock" . ($recordId ? " (#{$recordId})" : ''),
                    'summary' => "Package stock quantity dropped below zero ({$after['quantity']}).",
                    'action' => 'Audit packaging movements and stock counts.',
                    'reason' => 'Negative package stock.',
                ];
            }

            if ($table === 'spare_part_movements' && isset($after['stock_after']) && is_numeric($after['stock_after']) && (float) $after['stock_after'] < 0) {
                return [
                    'severity' => 'critical',
                    'rule_code' => 'NEGATIVE_SPARE_PART_MOVEMENT',
                    'title' => "Negative spare-part balance after movement",
                    'summary' => "Spare part movement resulted in negative stock_after ({$after['stock_after']}).",
                    'action' => 'Verify spare-part stock count and movement quantity.',
                    'reason' => 'Negative spare part stock_after.',
                ];
            }

            if ($table === 'spare_parts') {
                $current = isset($after['current_stock']) && is_numeric($after['current_stock']) ? (float) $after['current_stock'] : null;
                $min = isset($after['min_stock']) && is_numeric($after['min_stock']) ? (float) $after['min_stock'] : 0.0;
                $stockTouched = empty($changed) || isset($changed['current_stock']) || isset($changed['min_stock']);

                if ($current !== null && $current < 0) {
                    return [
                        'severity' => 'critical',
                        'rule_code' => 'NEGATIVE_SPARE_PART_STOCK',
                        'title' => "Negative spare-part stock" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "Spare part" . ($recordId ? " #{$recordId}" : '') . " has negative stock ({$current}).",
                        'action' => 'Audit spare-part stock ledger.',
                        'reason' => 'Negative spare_parts.current_stock.',
                    ];
                }

                if ($stockTouched && $current !== null && $min > 0 && $current <= $min) {
                    $isOut = $current <= 0;
                    return [
                        'severity' => $isOut ? 'critical' : 'warning',
                        'rule_code' => $isOut ? 'SPARE_PART_OUT_OF_STOCK' : 'SPARE_PART_BELOW_MIN',
                        'title' => $isOut
                            ? "Spare part out of stock" . ($recordId ? " (#{$recordId})" : '')
                            : "Spare part at/below minimum stock" . ($recordId ? " (#{$recordId})" : ''),
                        'summary' => "Current stock ({$current}) is at or below minimum threshold ({$min}).",
                        'action' => 'Plan spare-part replenishment.',
                        'reason' => 'Spare part stock <= min_stock.',
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $context
     * @return array<string, string>|null
     */
    private function checkLargeDeltaRule(array $events, array $metrics, array $context): ?array
    {
        $thresholds = is_array($context['thresholds'] ?? null) ? $context['thresholds'] : [];
        $pctThreshold = (float) ($thresholds['pct_delta'] ?? config('ai_proactive.change_intelligence.pct_delta_threshold', 25.0));
        $criticalPctThreshold = (float) ($thresholds['critical_pct_delta'] ?? 50.0);
        $amountAbsThreshold = (float) ($thresholds['amount_delta'] ?? config('ai_proactive.change_intelligence.amount_delta_threshold', 10000.0));
        $criticalAmountAbs = (float) ($thresholds['critical_amount_delta'] ?? 50000.0);
        $weightAbsThreshold = (float) ($thresholds['weight_delta'] ?? config('ai_proactive.change_intelligence.weight_delta_threshold', 1000.0));
        $criticalWeightAbs = (float) ($thresholds['critical_weight_delta'] ?? 5000.0);
        $qtyAbsThreshold = (float) ($thresholds['quantity_delta'] ?? config('ai_proactive.change_intelligence.quantity_delta_threshold', 50.0));
        $createdAmountThreshold = (float) ($thresholds['created_amount'] ?? $criticalAmountAbs);
        $createdWeightThreshold = (float) ($thresholds['created_weight'] ?? $criticalWeightAbs);

        $maxAmountDelta = (float) ($metrics['max_abs_amount_delta'] ?? 0);
        $maxWeightDelta = (float) ($metrics['max_abs_weight_delta'] ?? 0);
        $maxQtyDelta = (float) ($metrics['max_abs_quantity_delta'] ?? 0);
        $maxPct = (float) ($metrics['max_abs_pct_change'] ?? 0);

        $anchor = $events[0];
        $table = (string) ($anchor['table'] ?? '');
        $op = (string) ($anchor['operation'] ?? '');
        $recordId = $anchor['record_id'] ?? null;

        if ($op === 'created') {
            if ($maxAmountDelta >= $createdAmountThreshold || $maxWeightDelta >= $createdWeightThreshold) {
                return [
                    'severity' => 'warning',
                    'rule_code' => 'LARGE_NUMERIC_DELTA',
                    'title' => "High-value/volume {$table} created" . ($recordId ? " (#{$recordId})" : ''),
                    'summary' => "New {$table} record exceeds high-magnitude threshold (amount={$maxAmountDelta}, weight={$maxWeightDelta} kg).",
                    'action' => 'Verify high-value/volume entry totals.',
                    'reason' => 'Created record exceeded large magnitude threshold.',
                ];
            }

            return null;
        }

        $significantPctWithVolume = $maxPct >= $pctThreshold && ($maxAmountDelta >= 500.0 || $maxWeightDelta >= 100.0 || $maxQtyDelta >= 5.0);
        $significantAbs = $maxAmountDelta >= $amountAbsThreshold || $maxWeightDelta >= $weightAbsThreshold || $maxQtyDelta >= $qtyAbsThreshold;

        if (!$significantPctWithVolume && !$significantAbs) {
            return null;
        }

        $isCritical = $maxPct >= $criticalPctThreshold
            || $maxAmountDelta >= $criticalAmountAbs
            || $maxWeightDelta >= $criticalWeightAbs;

        return [
            'severity' => $isCritical ? 'critical' : 'warning',
            'rule_code' => 'LARGE_NUMERIC_DELTA',
            'title' => "Large numeric change on {$table}" . ($recordId ? " #{$recordId}" : ''),
            'summary' => sprintf(
                'Significant delta detected on %s (amount_delta=%.2f, weight_delta=%.2f kg, qty_delta=%.2f, max_pct=%.1f%%).',
                $table,
                $maxAmountDelta,
                $maxWeightDelta,
                $maxQtyDelta,
                $maxPct
            ),
            'action' => 'Inspect modified quantities, weights, or monetary totals.',
            'reason' => 'Numeric delta exceeded deterministic threshold.',
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, string>|null
     */
    private function checkQualityControlRule(array $events): ?array
    {
        foreach ($events as $ev) {
            if (($ev['table'] ?? '') !== 'quality_controls') {
                continue;
            }
            $after = is_array($ev['after'] ?? null) ? $ev['after'] : [];
            $decision = strtolower(trim((string) ($after['decision'] ?? '')));
            $grade = strtolower(trim((string) ($after['overall_grade'] ?? '')));
            $approval = strtolower(trim((string) ($after['approval_status'] ?? '')));
            $reinspection = !empty($after['reinspection_required']);
            $recordId = $ev['record_id'] ?? null;

            if ($decision === 'rejected' || $grade === 'non_admis' || $approval === 'rejected') {
                return [
                    'severity' => 'critical',
                    'title' => "Quality control rejected" . ($recordId ? " (#{$recordId})" : ''),
                    'summary' => "QC inspection" . ($recordId ? " #{$recordId}" : '') . " resulted in rejection (grade={$grade}, decision={$decision}).",
                    'action' => 'Quarantine lot and review corrective action.',
                    'reason' => 'Quality control rejected or non_admis.',
                ];
            }

            if ($reinspection) {
                return [
                    'severity' => 'warning',
                    'title' => "Quality control requires reinspection" . ($recordId ? " (#{$recordId})" : ''),
                    'summary' => "QC inspection" . ($recordId ? " #{$recordId}" : '') . " flagged reinspection_required=true.",
                    'action' => 'Schedule lot reinspection.',
                    'reason' => 'Quality control reinspection required.',
                ];
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     */
    private function areAllCosmeticOrEmptyUpdates(array $events): bool
    {
        foreach ($events as $ev) {
            if (($ev['operation'] ?? '') !== 'updated') {
                return false;
            }
            $deltas = is_array($ev['deltas'] ?? null) ? $ev['deltas'] : [];
            if (
                abs((float) ($deltas['weight_delta'] ?? 0)) > 0.00001
                || abs((float) ($deltas['amount_delta'] ?? 0)) > 0.00001
                || abs((float) ($deltas['quantity_delta'] ?? 0)) > 0.00001
                || ($deltas['previous_status'] ?? null) !== ($deltas['new_status'] ?? null)
            ) {
                return false;
            }

            $changedKeys = array_keys(is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : []);
            foreach ($changedKeys as $k) {
                if (!in_array($k, self::COSMETIC_ONLY_FIELDS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     */
    private function areAllTrivialMasterDataNotes(array $events): bool
    {
        foreach ($events as $ev) {
            if (($ev['operation'] ?? '') !== 'updated') {
                return false;
            }
            $sensitivity = (string) ($ev['sensitivity'] ?? 'medium');
            if ($sensitivity !== 'low' || !empty($ev['is_financial_or_stock_critical']) || !empty($ev['is_security_table'])) {
                return false;
            }
            $changedKeys = array_keys(is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : []);
            if (empty($changedKeys)) {
                return false;
            }
            foreach ($changedKeys as $k) {
                if (!in_array($k, self::TRIVIAL_MASTER_FIELDS, true)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function selectAnchorEvent(array $events): array
    {
        $best = $events[0];
        $bestScore = -1;

        $sensRank = ['high' => 30, 'medium' => 20, 'low' => 10];

        foreach ($events as $ev) {
            $score = 0;
            if (empty($ev['header_table'])) {
                $score += 100;
            }
            if (!empty($ev['is_security_table'])) {
                $score += 50;
            }
            if (!empty($ev['is_financial_or_stock_critical'])) {
                $score += 40;
            }
            if (in_array((string) ($ev['operation'] ?? ''), self::DESTRUCTIVE_OPERATIONS, true)) {
                $score += 25;
            }
            $score += $sensRank[(string) ($ev['sensitivity'] ?? 'low')] ?? 0;

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $ev;
            }
        }

        return $best;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @param array<string, mixed> $context
     */
    private function computeRecordCount(array $events, array $context): int
    {
        $count = count($events);
        if (isset($context['record_count']) && is_numeric($context['record_count'])) {
            $count = max($count, (int) $context['record_count']);
        }
        foreach ($events as $ev) {
            $metaCount = $ev['meta']['record_count'] ?? null;
            if (is_numeric($metaCount)) {
                $count = max($count, (int) $metaCount);
            }
        }

        return max(1, $count);
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function aggregateMetrics(array $events, int $recordCount): array
    {
        $totalWeightDelta = 0.0;
        $totalAmountDelta = 0.0;
        $totalQtyDelta = 0.0;
        $maxAbsWeight = 0.0;
        $maxAbsAmount = 0.0;
        $maxAbsQty = 0.0;
        $maxAbsPct = 0.0;
        $tables = [];
        $ops = [];
        $recordIds = [];

        foreach ($events as $ev) {
            $tables[] = (string) ($ev['table'] ?? '');
            $ops[] = (string) ($ev['operation'] ?? '');
            if (isset($ev['record_id']) && $ev['record_id'] !== null && count($recordIds) < 20) {
                $recordIds[] = $ev['record_id'];
            }

            $deltas = is_array($ev['deltas'] ?? null) ? $ev['deltas'] : [];
            $wd = (float) ($deltas['weight_delta'] ?? 0);
            $ad = (float) ($deltas['amount_delta'] ?? 0);
            $qd = (float) ($deltas['quantity_delta'] ?? 0);

            $totalWeightDelta += $wd;
            $totalAmountDelta += $ad;
            $totalQtyDelta += $qd;

            $maxAbsWeight = max($maxAbsWeight, abs($wd));
            $maxAbsAmount = max($maxAbsAmount, abs($ad));
            $maxAbsQty = max($maxAbsQty, abs($qd));

            foreach (['weight_pct_change', 'amount_pct_change', 'quantity_pct_change'] as $pctKey) {
                if (isset($deltas[$pctKey]) && is_numeric($deltas[$pctKey])) {
                    $maxAbsPct = max($maxAbsPct, abs((float) $deltas[$pctKey]));
                }
            }
        }

        return [
            'record_count' => $recordCount,
            'tables' => array_values(array_unique(array_filter($tables))),
            'operations' => array_values(array_unique(array_filter($ops))),
            'sample_record_ids' => $recordIds,
            'total_weight_delta' => round($totalWeightDelta, 4),
            'total_amount_delta' => round($totalAmountDelta, 4),
            'total_quantity_delta' => round($totalQtyDelta, 4),
            'max_abs_weight_delta' => round($maxAbsWeight, 4),
            'max_abs_amount_delta' => round($maxAbsAmount, 4),
            'max_abs_quantity_delta' => round($maxAbsQty, 4),
            'max_abs_pct_change' => round($maxAbsPct, 2),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<string, mixed>
     */
    private function mergeScopeContexts(array $events): array
    {
        $merged = [];
        foreach ($events as $ev) {
            $scope = is_array($ev['scope_context'] ?? null) ? $ev['scope_context'] : [];
            foreach ($scope as $k => $v) {
                if (!array_key_exists($k, $merged) && $v !== null && $v !== '') {
                    $merged[$k] = $v;
                }
            }
        }

        return $merged;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     * @return array<int, string>
     */
    private function collectChangedFieldNames(array $events): array
    {
        $names = [];
        foreach ($events as $ev) {
            foreach (array_keys(is_array($ev['changed_fields'] ?? null) ? $ev['changed_fields'] : []) as $k) {
                if ($k !== 'updated_at') {
                    $names[] = (string) $k;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    private function formatSnapshotSummary(array $snapshot): string
    {
        if (empty($snapshot)) {
            return '';
        }

        $parts = [];
        foreach (['total_ttc', 'total_amount', 'total_price', 'amount'] as $k) {
            if (isset($snapshot[$k]) && is_numeric($snapshot[$k])) {
                $parts[] = "amount={$snapshot[$k]}";
                break;
            }
        }
        foreach (['total_weight', 'weight', 'remaining_weight'] as $k) {
            if (isset($snapshot[$k]) && is_numeric($snapshot[$k])) {
                $parts[] = "weight={$snapshot[$k]}kg";
                break;
            }
        }
        foreach (['status', 'approval_status', 'decision'] as $k) {
            if (isset($snapshot[$k]) && $snapshot[$k] !== '') {
                $parts[] = "status={$snapshot[$k]}";
                break;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * @param array<int, string> $permissions
     * @param array<string, mixed> $scopeContext
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function buildResult(
        string $decision,
        string $severity,
        string $ruleCode,
        string $module,
        string $tableName,
        string $operation,
        int $recordCount,
        array $permissions,
        string $requiredPermission,
        array $scopeContext,
        string $title,
        string $summary,
        string $recommendedActionText,
        string $targetRoute,
        ?string $entityType,
        ?int $entityId,
        bool $mandatory,
        string $reason,
        array $metrics,
        array $context
    ): array {
        return [
            'rule_version' => self::RULE_VERSION,
            'decision' => $decision,
            'severity' => $severity,
            'rule_code' => $ruleCode,
            'module' => $module,
            'table_name' => $tableName,
            'operation' => $operation,
            'record_count' => $recordCount,
            'permission_codes' => $permissions,
            'required_permission' => $requiredPermission,
            'scope_context' => $scopeContext,
            'title' => Str::limit($title, 160, '…'),
            'summary' => Str::limit($summary, 500, '…'),
            'recommended_action' => [
                'kind' => 'change_review',
                'module' => $module,
                'route' => $targetRoute,
                'summary' => Str::limit($recommendedActionText, 300, '…'),
                'executable' => false,
            ],
            'dedup_key' => $this->buildDedupKey($module, $tableName, $operation, $ruleCode, $entityId, $context),
            'metric_snapshot' => $metrics,
            'target_route' => $targetRoute,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'mandatory' => $mandatory,
            'reason' => $reason,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function buildDedupKey(
        string $module,
        string $table,
        string $operation,
        string $ruleCode,
        int|string|null $recordId,
        array $context
    ): string {
        $batchKey = (string) ($context['batch_key'] ?? $context['correlation_id'] ?? '');
        $identity = $recordId !== null ? (string) $recordId : ($batchKey !== '' ? $batchKey : 'batch');

        return 'ci:' . hash('sha256', implode('|', [
            self::RULE_VERSION,
            $module,
            $table,
            $operation,
            $ruleCode,
            $identity,
        ]));
    }
}
