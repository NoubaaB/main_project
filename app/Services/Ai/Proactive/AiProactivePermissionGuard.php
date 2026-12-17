<?php

namespace App\Services\Ai\Proactive;

use App\Models\AiProactiveAlert;
use App\Models\AiProactiveReport;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Centralized RBAC & module-isolation guard for the Proactive AI Agent.
 *
 * Ensures users only see proactive alerts, daily report sections, and proposal
 * handoff actions belonging to ERP modules they are authorized to access.
 */
class AiProactivePermissionGuard
{
    private const KNOWN_ALERT_PERMISSIONS = [
        'spare_parts.view',
        'supplier_invoices.view',
        'supplier_invoices.view|supplier_invoices.settlement',
        'client_invoices.view',
        'client_invoices.view|client_invoices.settlement|invoices.view',
        'invoices.view',
        'inventory.view',
        'inventories.view',
        'inventory.view|inventories.view',
        'charges.view',
        'production.view',
        'shippings.view',
        'warehouses.view',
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
     * Determine whether the user may view a specific proactive alert.
     */
    public function canAccessAlert(User $user, AiProactiveAlert $alert): bool
    {
        if (!$this->canUseProactiveCenter($user)) {
            return false;
        }

        $required = trim((string) $alert->required_permission);
        if ($required === '') {
            return false;
        }

        return $this->hasPermissionOrAny($user, $required);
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

        if (empty($allowedPermStrings)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('required_permission', $allowedPermStrings);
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
