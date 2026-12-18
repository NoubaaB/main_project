<?php

namespace App\Services\Ai\Proactive;

use App\Models\AiProactiveAlert;
use App\Models\AiProactiveReport;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
     * Determine whether the user is active and authorized to open the Proactive AI Center.
     */
    public function canUseProactiveCenter(User $user): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        return $user->isSuperAdmin() || $user->hasPermission('ai_prompt.view');
    }

    /**
     * Evaluate whether the user satisfies any permission in a pipe-separated string or array.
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
     * Verify record/warehouse/module scope isolation for an alert (e.g. spare_parts vs company/client/emballage
     * warehouses, accounting vs client/supplier invoice scopes, and department/section scopes).
     */
    public function canAccessAlertRecordScope(User $user, AiProactiveAlert $alert): bool
    {
        if (!$this->isActiveUser($user)) {
            return false;
        }

        $user->loadMissing('role');
        if ($user->isSuperAdmin()) {
            return true;
        }

        $meta = $this->extractAlertMetadata($alert);
        $module = strtolower(trim((string) ($meta['module'] ?? $alert->module_key ?? '')));
        $table = strtolower(trim((string) ($meta['table_name'] ?? '')));
        $scopeContext = is_array($meta['scope_context'] ?? null) ? $meta['scope_context'] : [];

        // Accounting & invoice module isolation
        if ($module === 'accounting' || in_array($table, ['rapport_a_nouveaus', 'profit_and_loss_accounts'], true)) {
            $partnerType = strtolower(trim((string) ($scopeContext['partner_type'] ?? '')));
            if ($partnerType === 'client') {
                if (!$this->hasPermissionOrAny($user, ['accounting.chef', 'client_invoices.view', 'client_invoices.settlement'])) {
                    return false;
                }
            } elseif ($partnerType === 'supplier') {
                if (!$this->hasPermissionOrAny($user, ['accounting.chef', 'supplier_invoices.view', 'supplier_invoices.settlement'])) {
                    return false;
                }
            } elseif (!$this->hasPermissionOrAny($user, ['accounting.chef', 'supplier_invoices.view', 'client_invoices.view'])) {
                return false;
            }
        } elseif (
            $module === 'client_invoices'
            || in_array($table, ['client_invoices', 'client_payments', 'client_fiscal_year_closings', 'client_fiscal_year_closing_lines'], true)
        ) {
            if (!$this->hasPermissionOrAny($user, ['client_invoices.view', 'client_invoices.settlement', 'accounting.chef'])) {
                return false;
            }
        } elseif (
            $module === 'supplier_invoices'
            || in_array($table, [
                'supplier_invoices',
                'supplier_payments',
                'supplier_payment_orders',
                'supplier_payment_order_invoices',
                'fiscal_year_closings',
                'fiscal_year_closing_lines',
            ], true)
        ) {
            if (!$this->hasPermissionOrAny($user, ['supplier_invoices.view', 'supplier_invoices.settlement', 'accounting.chef'])) {
                return false;
            }
        }

        // Warehouse / stock-type isolation
        $warehouseIds = [];
        foreach (['warehouse_id', 'source_warehouse_id', 'destination_warehouse_id'] as $whKey) {
            if (isset($scopeContext[$whKey]) && is_numeric($scopeContext[$whKey]) && (int) $scopeContext[$whKey] > 0) {
                $warehouseIds[] = (int) $scopeContext[$whKey];
            }
        }

        $stockType = strtolower(trim((string) ($scopeContext['stock_type'] ?? $scopeContext['warehouse_type'] ?? '')));
        $isCartonSource = !empty($scopeContext['is_carton_source']);

        if ($stockType === '' && !empty($warehouseIds)) {
            $wh = Warehouse::withTrashed()
                ->select(['id', 'stock_type', 'warehouse_type', 'is_carton_source'])
                ->find($warehouseIds[0]);

            if ($wh !== null) {
                $stockType = strtolower(trim((string) ($wh->stock_type ?: $wh->warehouse_type ?: '')));
                $isCartonSource = $isCartonSource || (bool) $wh->is_carton_source;
            }
        }

        if ($stockType !== '' || $isCartonSource) {
            if ($stockType === 'spare_parts') {
                if (!$this->hasPermissionOrAny($user, 'spare_parts.view')) {
                    return false;
                }
            } elseif ($isCartonSource || in_array($stockType, ['emballage', 'packaging'], true)) {
                $allowedPerms = in_array($table, ['warehouses', 'warehouse_balances', 'warehouse_balance_operations'], true)
                    ? ['warehouses.view']
                    : ['warehouses.view', 'settings.packages'];
                if (!$this->hasPermissionOrAny($user, $allowedPerms)) {
                    return false;
                }
            } elseif (in_array($stockType, ['third_party', 'client'], true)) {
                $allowedPerms = ['warehouses.view', 'warehouses.storage_invoices', 'warehouses.sejour_rates'];
                if (in_array($module, ['charges', 'productions', 'shippings', 'inventory', 'warehouse_transfers'], true)) {
                    $allowedPerms = array_merge($allowedPerms, $this->moduleDefaultPermissions($module));
                }
                if (!$this->hasPermissionOrAny($user, $allowedPerms)) {
                    return false;
                }
            } elseif (in_array($stockType, ['company', 'fishtype'], true)) {
                $allowedPerms = ['warehouses.view'];
                if (in_array($module, ['charges', 'productions', 'shippings', 'inventory', 'warehouse_transfers'], true)) {
                    $allowedPerms = array_merge($allowedPerms, $this->moduleDefaultPermissions($module));
                }
                if (!$this->hasPermissionOrAny($user, $allowedPerms)) {
                    return false;
                }
            }
        }

        // Check destination warehouse separately if transfer crosses into spare_parts or packaging
        if (count($warehouseIds) > 1) {
            $destWh = Warehouse::withTrashed()
                ->select(['id', 'stock_type', 'is_carton_source'])
                ->find($warehouseIds[1]);
            if ($destWh !== null) {
                $destType = strtolower(trim((string) ($destWh->stock_type ?? '')));
                if ($destType === 'spare_parts' && !$this->hasPermissionOrAny($user, 'spare_parts.view')) {
                    return false;
                }
                if ($destWh->is_carton_source && !$this->hasPermissionOrAny($user, ['warehouses.view', 'settings.packages'])) {
                    return false;
                }
            }
        }

        // Section / department scope isolation
        if (!empty($scopeContext['section_id']) && $module === 'workforce') {
            if (!$this->hasPermissionOrAny($user, ['workforce.view', 'workforce.fortnight', 'workforce.sections'])) {
                return false;
            }
        }

        if (isset($scopeContext['department_id']) && $scopeContext['department_id'] !== null && $scopeContext['department_id'] !== '') {
            $userDept = $user->getAttribute('department_id');
            if ($userDept !== null && (int) $userDept !== (int) $scopeContext['department_id']) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determine whether the user may view a specific proactive alert.
     */
    public function canAccessAlert(User $user, AiProactiveAlert $alert): bool
    {
        if (!$this->canUseProactiveCenter($user)) {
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

        if (!$this->hasPermissionOrAny($user, $candidates)) {
            return false;
        }

        return $this->canAccessAlertRecordScope($user, $alert);
    }

    /**
     * Resolve all active users eligible to receive notifications for an alert,
     * strictly excluding the acting user when provided.
     *
     * @return Collection<int, User>
     */
    public function resolveEligibleRecipientsForAlert(AiProactiveAlert $alert, ?int $excludeUserId = null): Collection
    {
        $query = User::query()
            ->with('role')
            ->where('is_active', true);

        if ($excludeUserId !== null && $excludeUserId > 0) {
            $query->where('id', '!=', $excludeUserId);
        }

        return $query->get()
            ->filter(fn (User $user): bool => $this->canAccessAlert($user, $alert))
            ->values();
    }

    /**
     * Scope an AiProactiveAlert Eloquent query strictly to alerts the user may view.
     */
    public function filterAlertsQueryForUser(Builder $query, User $user): Builder
    {
        if (!$this->canUseProactiveCenter($user)) {
            return $query->whereRaw('1 = 0');
        }

        $user->loadMissing('role');
        if ($user->isSuperAdmin()) {
            return $query;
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
            if ($this->hasPermissionOrAny($user, (string) $permSpec)) {
                $allowedPermStrings[] = (string) $permSpec;
            }
        }

        $allowedSinglePerms = [];
        foreach (Role::allPermissionKeys() as $singlePerm) {
            if (!Role::isExplicitOptInPermission($singlePerm) && $this->hasPermissionOrAny($user, $singlePerm)) {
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
                if ($perm === '' || !$this->hasPermissionOrAny($user, $perm)) {
                    continue;
                }

                $filteredSections[$sectionKey] = $sectionData;
                $filteredMetrics[$sectionKey] = is_array($sectionData['metrics'] ?? null)
                    ? $sectionData['metrics']
                    : (is_array($rawMetrics[$sectionKey] ?? null) ? $rawMetrics[$sectionKey] : []);
            }
        }

        $allSectionsAllowed = $canCenter && !empty($rawSections) && count($filteredSections) === count($rawSections);

        if (!$canCenter || empty($filteredSections)) {
            $summaryMarkdown = "# {$report->title}\n\n_No module sections are authorized for your current permissions._";
        } elseif ($allSectionsAllowed && $report->generated_via === AiProactiveReport::GENERATED_UNSLOTH && trim((string) $report->summary_markdown) !== '') {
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
            'generated_via' => (string) ($report->generated_via ?? AiProactiveReport::GENERATED_DETERMINISTIC),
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
            'generated_via' => (string) ($report->generated_via ?? AiProactiveReport::GENERATED_DETERMINISTIC),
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

        if (!$this->canAccessAlert($user, $alert)) {
            return [
                'allowed' => false,
                'reason' => 'You do not have permission to access this proactive alert.',
                'module' => $targetModule !== '' ? $targetModule : null,
                'executable' => false,
                'required_permissions' => [],
            ];
        }

        if (!$user->hasExplicitMutationPermission('ai.mutations.propose')) {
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

            $hasView = $this->hasPermissionOrAny($user, 'spare_parts.view');
            $hasWrite = $this->hasPermissionOrAny($user, [$writePerm, 'spare_parts.edit']);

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

            $matched = $this->firstMatchedPermission($user, $candidates);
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
            $matched = $this->firstMatchedPermission($user, $candidates);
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
     * Check whether a user can execute a given monitor key.
     */
    public function canRunMonitor(User $user, string $monitorKey): bool
    {
        if (!$this->canUseProactiveCenter($user)) {
            return false;
        }

        return match ($monitorKey) {
            'low_spare_parts' => $this->hasPermissionOrAny($user, 'spare_parts.view'),
            'overdue_invoices' => $this->hasPermissionOrAny($user, [
                'supplier_invoices.view',
                'supplier_invoices.settlement',
                'client_invoices.view',
                'client_invoices.settlement',
                'invoices.view',
            ]),
            'inventory_discrepancies' => $this->hasPermissionOrAny($user, ['inventory.view', 'inventories.view']),
            default => false,
        };
    }

    public function isActiveUser(User $user): bool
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

    /**
     * @return array<int, string>
     */
    private function moduleDefaultPermissions(string $module): array
    {
        return match ($module) {
            'charges' => ['charges.view'],
            'production', 'productions' => ['production.view'],
            'shippings' => ['shippings.view'],
            'inventory' => ['inventory.view', 'inventories.view'],
            'warehouse_transfers' => ['warehouse_transfers.view'],
            default => [],
        };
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
    private function firstMatchedPermission(User $user, array $candidates): ?string
    {
        foreach ($candidates as $perm) {
            if ($this->hasPermissionOrAny($user, $perm)) {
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
