<?php

namespace App\Services\Ai;

use App\Events\ModelChanged;
use App\Models\AiTrigger;
use App\Models\AiTriggerLog;
use App\Models\Notification;
use App\Models\User;
use App\Services\Ai\Agent\AiSegmentPermissionGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class AiTriggerEvaluatorService
{
    /** @var array<string, bool> */
    private static array $evaluatingTables = [];

    private const VALID_METRICS = ['sum', 'count', 'avg', 'min', 'max'];
    private const VALID_SCOPES = ['daily', 'monthly', 'yearly', 'all_time'];
    private const VALID_OPERATORS = ['>=', '>', '<=', '<', '=='];

    /**
     * Table -> default frontend route path for trigger alert navigation.
     *
     * @var array<string, string>
     */
    private const TABLE_ROUTE_MAP = [
        'charges' => '/charges/list_charge',
        'detail_charges' => '/charges/list_charge',
        'productions' => '/production/list',
        'detail_productions' => '/production/list',
        'shippings' => '/shippings/list_shipping',
        'detail_shippings' => '/shippings/list_shipping',
        'warehouses' => '/warehouses',
        'warehouse_balances' => '/warehouses',
        'warehouse_balance_operations' => '/warehouses',
        'inventories' => '/inventory/list',
        'warehouse_transfers' => '/warehouse-transfers/list',
        'supplier_invoices' => '/supplier_invoice/list_supplier_invoice',
        'supplier_payments' => '/supplier_invoice/supplier_settlement',
        'supplier_payment_orders' => '/supplier_invoice/payment_orders',
        'client_invoices' => '/client_invoice/list_client_invoice',
        'client_payments' => '/client_invoice/client_settlement',
        'order_transfers' => '/order-transfers',
        'workforces' => '/workforce/management',
        'fortnight_activities' => '/workforce/fortnight',
        'static_charges' => '/parameters/static-charge-management',
        'storage_invoices' => '/storage-invoices',
        'quality_controls' => '/production/list',
        'spare_parts' => '/spare-parts',
        'spare_part_categories' => '/spare-parts',
        'spare_part_movements' => '/spare-parts',
    ];

    public function __construct(
        private ?ErpSchemaInspector $schemaInspector = null,
        private ?AppRouteCatalogService $routeCatalog = null,
        private ?AiSegmentPermissionGuard $segmentGuard = null
    ) {
        $this->schemaInspector ??= app(ErpSchemaInspector::class);
        $this->routeCatalog ??= app(AppRouteCatalogService::class);
        $this->segmentGuard ??= app(AiSegmentPermissionGuard::class);
    }

    /**
     * Parse, validate, and persist a new real-time AI Trigger watcher scoped to the user's RBAC permissions.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function parseAndCreateTrigger(User $user, array $spec, bool $evaluateImmediately = false): array
    {
        $freshUser = $this->segmentGuard->resolveFreshActiveUser($user);
        if (!$freshUser || !$this->segmentGuard->canCreateTriggers($freshUser)) {
            return [
                'ok' => false,
                'status' => 403,
                'permission_denied' => true,
                'required_permission' => AiSegmentPermissionGuard::PERM_TRIGGERS_CREATE,
                'message' => 'Permission denied: explicit ai.triggers.create permission is required to create triggers.',
            ];
        }

        $table = strtolower(trim((string) ($spec['target_table'] ?? $spec['table'] ?? '')));
        if ($table === '' || !Schema::hasTable($table)) {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'message' => "Target table '{$table}' does not exist.",
            ];
        }

        if (!$this->schemaInspector->canUserViewTable($freshUser, $table)) {
            $reqPerms = $this->schemaInspector->getRequiredPermissionsForTable($table);
            return [
                'ok' => false,
                'status' => 403,
                'permission_denied' => true,
                'required_permission' => $reqPerms[0] ?? 'users.manage',
                'message' => "Permission denied: your role cannot monitor table '{$table}'.",
            ];
        }

        $metricType = $this->normalizeMetricType((string) ($spec['metric_type'] ?? 'sum'));
        $metricColumn = trim((string) ($spec['metric_column'] ?? ($metricType === 'count' ? '*' : '')));
        if ($metricType === 'count' && $metricColumn === '') {
            $metricColumn = '*';
        }

        $tableColumns = Schema::getColumnListing($table);
        if ($metricColumn !== '*' && !in_array($metricColumn, $tableColumns, true)) {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'message' => "Metric column '{$metricColumn}' was not found on table '{$table}'.",
            ];
        }

        if (!isset($spec['threshold']) || !is_numeric($spec['threshold'])) {
            return [
                'ok' => false,
                'status' => 422,
                'permission_denied' => false,
                'message' => 'Numeric threshold is required.',
            ];
        }

        $threshold = (float) $spec['threshold'];
        $operator = $this->normalizeOperator((string) ($spec['operator'] ?? '>='));
        $scope = $this->normalizeScope((string) ($spec['scope'] ?? 'daily'));

        $requestedDateCol = trim((string) ($spec['date_column'] ?? 'date'));
        $dateColumn = null;
        if ($scope !== 'all_time') {
            if ($requestedDateCol !== '' && in_array($requestedDateCol, $tableColumns, true)) {
                $dateColumn = $requestedDateCol;
            } elseif (in_array('date', $tableColumns, true)) {
                $dateColumn = 'date';
            } elseif (in_array('created_at', $tableColumns, true)) {
                $dateColumn = 'created_at';
            } else {
                $scope = 'all_time';
            }
        }

        $filters = [];
        if (!empty($spec['filters']) && is_array($spec['filters'])) {
            foreach ($spec['filters'] as $col => $val) {
                if (is_string($col) && in_array($col, $tableColumns, true)) {
                    $filters[$col] = $val;
                }
            }
        }

        $cooldownMinutes = max(0, (int) ($spec['cooldown_minutes'] ?? 60));
        $unit = $this->resolveUnit($spec['unit'] ?? null, $metricType, $metricColumn);
        $title = trim((string) ($spec['title'] ?? ''));
        if ($title === '') {
            $expr = $metricColumn === '*' ? 'COUNT(*)' : strtoupper($metricType) . "({$metricColumn})";
            $title = ucfirst(str_replace('_', ' ', $table)) . " {$expr} {$operator} " . number_format($threshold, 0) . ($unit ? " {$unit}" : '');
        }

        $routePath = $this->resolveRoutePath($spec['route_path'] ?? null, $table, $user);
        $permKey = $this->resolvePermissionKey($table);
        $modelName = $this->resolveModelName($table);
        $sqlPreview = $this->buildSqlPreview($table, $metricType, $metricColumn, $scope, $dateColumn, $filters, in_array('deleted_at', $tableColumns, true));

        $trigger = AiTrigger::create([
            'user_id' => $user->id,
            'title' => $title,
            'description' => isset($spec['description']) ? (string) $spec['description'] : null,
            'natural_prompt' => isset($spec['natural_prompt']) ? (string) $spec['natural_prompt'] : null,
            'target_table' => $table,
            'model_name' => $modelName,
            'metric_type' => $metricType,
            'metric_column' => $metricColumn,
            'scope' => $scope,
            'date_column' => $dateColumn,
            'operator' => $operator,
            'threshold' => $threshold,
            'filters' => !empty($filters) ? $filters : null,
            'sql_preview' => $sqlPreview,
            'route_path' => $routePath,
            'permission_key' => $permKey,
            'is_active' => array_key_exists('is_active', $spec) ? (bool) $spec['is_active'] : true,
            'cooldown_minutes' => $cooldownMinutes,
        ]);

        // Measure initial value cleanly; optionally evaluate+notify immediately if explicitly requested
        if ($evaluateImmediately || !empty($spec['evaluate_now'])) {
            $evalResult = $this->evaluateTrigger($trigger, false);
            $trigger->refresh();
        } else {
            $baseline = $this->computeMetricValue($trigger);
            $trigger->forceFill([
                'last_value' => $baseline,
                'last_evaluated_at' => now(),
            ])->save();
            $evalResult = [
                'ok' => true,
                'measured_value' => $baseline,
                'matched' => $this->compareValue($baseline, $trigger->operator, (float) $trigger->threshold),
                'notified' => false,
            ];
        }

        return [
            'ok' => true,
            'status' => 201,
            'permission_denied' => false,
            'trigger' => $this->formatTriggerPayload($trigger),
            'evaluation' => $evalResult,
        ];
    }

    /**
     * Evaluate a single AI Trigger safely and fire Notification + AiTriggerLog + ModelChanged when matched.
     *
     * @return array<string, mixed>
     */
    public function evaluateTrigger(AiTrigger $trigger, bool $forceNotify = false): array
    {
        if (!$trigger->is_active && !$forceNotify) {
            return [
                'ok' => true,
                'trigger_id' => $trigger->id,
                'skipped' => true,
                'reason' => 'paused',
                'matched' => false,
                'notified' => false,
                'measured_value' => $trigger->last_value,
            ];
        }

        if (!Schema::hasTable($trigger->target_table)) {
            return [
                'ok' => false,
                'trigger_id' => $trigger->id,
                'matched' => false,
                'notified' => false,
                'error' => "Target table '{$trigger->target_table}' missing.",
            ];
        }

        // Re-verify owner still holds explicit triggers view permission + RBAC view permission for target table
        $rawOwner = $trigger->relationLoaded('user') ? $trigger->user : User::withTrashed()->with('role')->find($trigger->user_id);
        $owner = $this->segmentGuard->resolveFreshActiveUser($rawOwner);
        if (!$owner || !$this->segmentGuard->canViewTriggers($owner)) {
            return [
                'ok' => false,
                'trigger_id' => $trigger->id,
                'matched' => false,
                'notified' => false,
                'permission_denied' => true,
                'required_permission' => AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                'error' => 'Trigger owner lacks explicit ai.triggers.view permission.',
            ];
        }
        if (!$this->schemaInspector->canUserViewTable($owner, $trigger->target_table)) {
            return [
                'ok' => false,
                'trigger_id' => $trigger->id,
                'matched' => false,
                'notified' => false,
                'permission_denied' => true,
                'error' => 'Trigger owner lacks permission for target table.',
            ];
        }

        $currentValue = $this->computeMetricValue($trigger);
        $threshold = (float) $trigger->threshold;
        $matched = $this->compareValue($currentValue, $trigger->operator, $threshold);
        $periodKey = $this->getPeriodKey($trigger->scope);

        $trigger->last_value = $currentValue;
        $trigger->last_evaluated_at = now();

        if (!$matched) {
            $trigger->save();
            return [
                'ok' => true,
                'trigger_id' => $trigger->id,
                'matched' => false,
                'notified' => false,
                'measured_value' => $currentValue,
                'threshold' => $threshold,
                'period_key' => $periodKey,
            ];
        }

        // Deduplication within same period key or active cooldown unless $forceNotify is true
        $samePeriodFired = ($trigger->scope !== 'all_time')
            && $trigger->last_fired_period_key === $periodKey;

        $inCooldown = ($trigger->cooldown_minutes > 0)
            && $trigger->last_triggered_at !== null
            && $trigger->last_triggered_at->gt(now()->subMinutes((int) $trigger->cooldown_minutes));

        if (!$forceNotify && ($samePeriodFired || $inCooldown)) {
            $trigger->save();
            return [
                'ok' => true,
                'trigger_id' => $trigger->id,
                'matched' => true,
                'notified' => false,
                'deduplicated' => true,
                'reason' => $samePeriodFired ? 'already_fired_in_period' : 'cooldown_active',
                'measured_value' => $currentValue,
                'threshold' => $threshold,
                'period_key' => $periodKey,
            ];
        }

        $unit = $this->resolveUnit(null, $trigger->metric_type, $trigger->metric_column);
        $formattedVal = number_format($currentValue, 2, '.', ' ');
        $formattedThreshold = number_format($threshold, 2, '.', ' ');
        $unitSuffix = $unit !== '' ? " {$unit}" : '';
        $message = "{$trigger->title}: {$formattedVal}{$unitSuffix} ({$trigger->operator} {$formattedThreshold}{$unitSuffix}) [{$trigger->scope}]";
        $routePath = $trigger->route_path ?: $this->resolveRoutePath(null, $trigger->target_table, $owner);
        $permKey = $trigger->permission_key ?: AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW;

        $notifData = [
            'trigger_id' => (int) $trigger->id,
            'title' => $trigger->title,
            'message' => $message,
            'current_value' => round($currentValue, 4),
            'threshold' => round($threshold, 4),
            'operator' => $trigger->operator,
            'metric_type' => $trigger->metric_type,
            'metric_column' => $trigger->metric_column,
            'target_table' => $trigger->target_table,
            'scope' => $trigger->scope,
            'unit' => $unit,
            'route_path' => $routePath,
        ];

        $notification = Notification::create([
            'user_id' => $trigger->user_id,
            'type' => 'AiTriggerAlert',
            'action' => 'triggered',
            'record_id' => (int) $trigger->id,
            'data' => $notifData,
            'actor_name' => 'AI Assistant',
            'actor_id' => null,
            'permission_key' => $permKey,
            'read_at' => null,
        ]);

        $log = AiTriggerLog::create([
            'ai_trigger_id' => $trigger->id,
            'user_id' => $trigger->user_id,
            'measured_value' => round($currentValue, 4),
            'threshold' => round($threshold, 4),
            'matched' => true,
            'notification_id' => $notification->id,
            'message' => $message,
            'triggered_at' => now(),
        ]);

        $trigger->last_triggered_at = now();
        $trigger->last_fired_period_key = $periodKey;
        $trigger->trigger_count = (int) ($trigger->trigger_count ?? 0) + 1;
        $trigger->save();

        try {
            broadcast(new ModelChanged(
                'AiTriggerAlert',
                'triggered',
                (int) $trigger->id,
                'AI Assistant',
                $notifData,
                null,
                AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW,
                ['App.Models.User.' . $trigger->user_id]
            ));
        } catch (Throwable $e) {
            Log::warning('[AiTriggerEvaluatorService] ModelChanged broadcast failed: ' . $e->getMessage());
        }

        return [
            'ok' => true,
            'trigger_id' => $trigger->id,
            'matched' => true,
            'notified' => true,
            'measured_value' => $currentValue,
            'threshold' => $threshold,
            'period_key' => $periodKey,
            'notification_id' => $notification->id,
            'log_id' => $log->id,
            'message' => $message,
        ];
    }

    /**
     * Evaluate all active triggers watching a specific ERP table (safe to call from observers/commands).
     *
     * @return array<int, array<string, mixed>>
     */
    public function evaluateForTable(string $table): array
    {
        $cleanTable = strtolower(trim($table));
        if ($cleanTable === '' || !empty(self::$evaluatingTables[$cleanTable]) || !Schema::hasTable('ai_triggers')) {
            return [];
        }

        self::$evaluatingTables[$cleanTable] = true;
        try {
            $targetTables = [$cleanTable];
            $childParentMap = [
                'detail_charges' => 'charges',
                'detail_productions' => 'productions',
                'detail_shippings' => 'shippings',
                'detail_inventories' => 'inventories',
                'detail_warehouse_transfers' => 'warehouse_transfers',
                'spare_part_movements' => 'spare_parts',
            ];
            if (isset($childParentMap[$cleanTable])) {
                $targetTables[] = $childParentMap[$cleanTable];
            }

            $triggers = AiTrigger::with('user.role')
                ->where('is_active', true)
                ->whereIn('target_table', $targetTables)
                ->get();

            if ($triggers->isEmpty()) {
                return [];
            }

            $results = [];
            foreach ($triggers as $trigger) {
                try {
                    $results[] = $this->evaluateTrigger($trigger, false);
                } catch (Throwable $e) {
                    Log::warning("[AiTriggerEvaluatorService] Trigger #{$trigger->id} evaluation failed: " . $e->getMessage());
                }
            }

            return $results;
        } finally {
            unset(self::$evaluatingTables[$cleanTable]);
        }
    }

    /**
     * Evaluate every active AI trigger across the system (used by `ai:evaluate-triggers`).
     *
     * @return array{evaluated: int, matched: int, notified: int, results: array<int, array<string, mixed>>}
     */
    public function evaluateAllActive(): array
    {
        if (!Schema::hasTable('ai_triggers')) {
            return ['evaluated' => 0, 'matched' => 0, 'notified' => 0, 'results' => []];
        }

        $triggers = AiTrigger::with('user.role')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $results = [];
        $matched = 0;
        $notified = 0;

        foreach ($triggers as $trigger) {
            try {
                $res = $this->evaluateTrigger($trigger, false);
                $results[] = $res;
                if (!empty($res['matched'])) {
                    $matched++;
                }
                if (!empty($res['notified'])) {
                    $notified++;
                }
            } catch (Throwable $e) {
                Log::warning("[AiTriggerEvaluatorService] Scheduled trigger #{$trigger->id} failed: " . $e->getMessage());
            }
        }

        return [
            'evaluated' => count($results),
            'matched' => $matched,
            'notified' => $notified,
            'results' => $results,
        ];
    }

    /**
     * Format an AiTrigger model cleanly with computed unit & percentage progress for UI cards.
     *
     * @return array<string, mixed>
     */
    public function formatTriggerPayload(AiTrigger $trigger): array
    {
        $unit = $this->resolveUnit(null, $trigger->metric_type, $trigger->metric_column);
        $current = $trigger->last_value !== null ? (float) $trigger->last_value : 0.0;
        $threshold = (float) $trigger->threshold;
        $progress = $threshold > 0 ? min(100.0, round(($current / $threshold) * 100, 1)) : 0.0;

        return array_merge($trigger->toArray(), [
            'unit' => $unit,
            'progress_percent' => $progress,
            'is_matched_now' => $trigger->last_value !== null && $this->compareValue($current, $trigger->operator, $threshold),
        ]);
    }

    /**
     * Compute aggregate metric safely via parameterized Query Builder across MySQL & SQLite.
     */
    public function computeMetricValue(AiTrigger $trigger): float
    {
        $table = $trigger->target_table;
        $columns = Schema::getColumnListing($table);
        $query = DB::table($table);

        if (in_array('deleted_at', $columns, true)) {
            $query->whereNull('deleted_at');
        }

        $dateCol = $trigger->date_column;
        if ($trigger->scope !== 'all_time' && $dateCol && in_array($dateCol, $columns, true)) {
            $now = Carbon::now();
            if ($trigger->scope === 'daily') {
                $query->whereDate($dateCol, $now->toDateString());
            } elseif ($trigger->scope === 'monthly') {
                $query->whereDate($dateCol, '>=', $now->copy()->startOfMonth()->toDateString())
                    ->whereDate($dateCol, '<=', $now->copy()->endOfMonth()->toDateString());
            } elseif ($trigger->scope === 'yearly') {
                $query->whereDate($dateCol, '>=', $now->copy()->startOfYear()->toDateString())
                    ->whereDate($dateCol, '<=', $now->copy()->endOfYear()->toDateString());
            }
        }

        if (!empty($trigger->filters) && is_array($trigger->filters)) {
            foreach ($trigger->filters as $col => $val) {
                if (!is_string($col) || !in_array($col, $columns, true)) {
                    continue;
                }
                if ($val === null) {
                    $query->whereNull($col);
                } elseif (is_array($val)) {
                    $query->whereIn($col, $val);
                } else {
                    $query->where($col, '=', $val);
                }
            }
        }

        $metricType = $this->normalizeMetricType($trigger->metric_type);
        $metricCol = $trigger->metric_column;

        if ($metricType === 'count' || $metricCol === '*') {
            return (float) $query->count();
        }

        if (!in_array($metricCol, $columns, true)) {
            return 0.0;
        }

        $val = match ($metricType) {
            'sum' => $query->sum($metricCol),
            'avg' => $query->avg($metricCol),
            'min' => $query->min($metricCol),
            'max' => $query->max($metricCol),
            default => $query->sum($metricCol),
        };

        return round((float) ($val ?? 0), 4);
    }

    public function compareValue(float $current, string $operator, float $threshold): bool
    {
        return match ($this->normalizeOperator($operator)) {
            '>=' => $current >= $threshold,
            '>' => $current > $threshold,
            '<=' => $current <= $threshold,
            '<' => $current < $threshold,
            '==' => abs($current - $threshold) < 0.0001,
            default => $current >= $threshold,
        };
    }

    public function getPeriodKey(string $scope): string
    {
        return match ($this->normalizeScope($scope)) {
            'daily' => date('Y-m-d'),
            'monthly' => date('Y-m'),
            'yearly' => date('Y'),
            default => 'all_time',
        };
    }

    private function buildSqlPreview(
        string $table,
        string $metricType,
        string $metricColumn,
        string $scope,
        ?string $dateColumn,
        array $filters,
        bool $hasSoftDeletes
    ): string {
        $expr = ($metricType === 'count' || $metricColumn === '*')
            ? 'COUNT(*)'
            : 'COALESCE(' . strtoupper($metricType) . "({$metricColumn}), 0)";

        $where = [];
        if ($hasSoftDeletes) {
            $where[] = 'deleted_at IS NULL';
        }
        if ($scope !== 'all_time' && $dateColumn) {
            $where[] = match ($scope) {
                'daily' => "DATE({$dateColumn}) = CURRENT_DATE",
                'monthly' => "{$dateColumn} BETWEEN '" . date('Y-m-01') . "' AND '" . date('Y-m-t') . "'",
                'yearly' => "{$dateColumn} BETWEEN '" . date('Y-01-01') . "' AND '" . date('Y-12-31') . "'",
                default => '',
            };
        }
        foreach ($filters as $col => $val) {
            $quoted = is_numeric($val) ? $val : "'" . addslashes((string) $val) . "'";
            $where[] = "{$col} = {$quoted}";
        }
        $where = array_values(array_filter($where));
        $whereSql = !empty($where) ? ' WHERE ' . implode(' AND ', $where) : '';

        return "SELECT {$expr} AS metric_value FROM {$table}{$whereSql}";
    }

    private function resolveRoutePath(?string $requested, string $table, User $user): string
    {
        if ($requested && $this->routeCatalog->isRoutePermittedForUser($user, $requested)) {
            return $requested;
        }

        return self::TABLE_ROUTE_MAP[$table] ?? '/';
    }

    private function resolvePermissionKey(string $table): string
    {
        $perms = $this->schemaInspector->getRequiredPermissionsForTable($table);
        return $perms[0] ?? AiSegmentPermissionGuard::PERM_TRIGGERS_VIEW;
    }

    private function resolveModelName(string $table): string
    {
        $schema = $this->schemaInspector->getSchema();
        if (!empty($schema[$table]['model'])) {
            return (string) $schema[$table]['model'];
        }

        return str_replace(' ', '', ucwords(str_replace('_', ' ', rtrim($table, 's'))));
    }

    private function resolveUnit(?string $explicit, string $metricType, string $metricColumn): string
    {
        if ($explicit !== null && trim($explicit) !== '') {
            return trim($explicit);
        }
        if ($metricType === 'count' || $metricColumn === '*') {
            return 'count';
        }
        $colLower = strtolower($metricColumn);
        if (str_contains($colLower, 'weight')) {
            return 'kg';
        }
        if (preg_match('/(?:price|ttc|tva|amount|cost|balance)/', $colLower)) {
            return 'MAD';
        }
        if (str_contains($colLower, 'rate') || str_contains($colLower, 'percent')) {
            return '%';
        }

        return '';
    }

    private function normalizeMetricType(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === 'total') {
            $clean = 'sum';
        } elseif ($clean === 'average') {
            $clean = 'avg';
        }

        return in_array($clean, self::VALID_METRICS, true) ? $clean : 'sum';
    }

    private function normalizeOperator(string $raw): string
    {
        $clean = strtolower(trim($raw));
        $map = [
            'gte' => '>=',
            'at_least' => '>=',
            'gt' => '>',
            'above' => '>',
            'lte' => '<=',
            'at_most' => '<=',
            'lt' => '<',
            'below' => '<',
            'eq' => '==',
            '=' => '==',
        ];
        $normalized = $map[$clean] ?? $clean;

        return in_array($normalized, self::VALID_OPERATORS, true) ? $normalized : '>=';
    }

    private function normalizeScope(string $raw): string
    {
        $clean = strtolower(trim($raw));
        $map = [
            'today' => 'daily',
            'day' => 'daily',
            'month' => 'monthly',
            'this_month' => 'monthly',
            'year' => 'yearly',
            'this_year' => 'yearly',
            'all' => 'all_time',
            'total' => 'all_time',
        ];
        $normalized = $map[$clean] ?? $clean;

        return in_array($normalized, self::VALID_SCOPES, true) ? $normalized : 'daily';
    }
}
