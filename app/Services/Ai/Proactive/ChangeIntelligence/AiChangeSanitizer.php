<?php

namespace App\Services\Ai\Proactive\ChangeIntelligence;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Strict per-table allowlist sanitizer and diff/delta extractor for ERP model changes.
 *
 * Ensures secrets, credentials, push keys, PII (emails/phones/CIN/IBAN/RIB), and
 * unallowlisted columns NEVER enter sanitized_payload or Unsloth prompts.
 */
class AiChangeSanitizer
{
    public const VALID_OPERATIONS = [
        'created',
        'updated',
        'soft_deleted',
        'hard_deleted',
        'reference_deleted',
        'cancelled',
        'status_removed',
    ];

    private const MAX_STRING_LENGTH = 240;
    private const MAX_ARRAY_ITEMS = 30;
    private const MAX_NESTED_DEPTH = 3;

    private const SENSITIVE_KEY_PATTERN = '/(?:^|_)(password|passwd|pwd|token|secret|key|hash|salt|pin|otp|cookie|authorization|endpoint|auth_token|public_key|private_key|api_key|encryption_key|iban|rib|swift|cni|cin|cnss|email|phone|mobile|whatsapp)(?:$|_)/i';

    private const COMPANY_SETTING_SENSITIVE_PATTERN = '/(mail|smtp|password|secret|token|api_key|private_key|webhook|dsn|encryption|username|from_address|support_email|support_phone|support_whatsapp|recovery_)/i';

    private const WEIGHT_FIELDS = [
        'total_weight',
        'weight',
        'weight_invoice',
        'remaining_weight',
        'quantity_kg',
        'fresh_reception_weight',
        'frozen_production_weight',
        'guano_production_weight',
        'total_stock_in_kg',
        'total_stock_out_kg',
        'total_weight_cleared',
    ];

    private const QUANTITY_FIELDS = [
        'current_stock',
        'min_stock',
        'max_stock',
        'quantity',
        'quantity_delta',
        'stock_before',
        'stock_after',
        'nbr_box',
        'package_count',
        'days_count',
        'articles_count',
        'balances_affected_count',
    ];

    private const AMOUNT_FIELDS = [
        'total_ttc',
        'total_amount',
        'total_price',
        'subtotal_ht',
        'total_ht',
        'amount',
        'effective_amount',
        'manual_amount',
        'auto_amount',
        'total_cost',
        'unit_price',
        'unit_cost',
        'price',
        'daily_price',
        'fixed_daily_pay',
        'plafond_amount',
        'allocated_amount',
        'balance',
        'net_profit',
        'gross_profit',
        'total_price_cleared',
    ];

    private const STATUS_FIELDS = [
        'status',
        'approval_status',
        'decision',
        'equilibrium_status',
        'is_active',
        'active_status',
        'is_closed',
        'is_paid',
        'is_finished',
        'mode',
        'role_id',
        'is_super_admin',
    ];

    private const REFERENCE_FIELDS = [
        'invoice_id',
        'supplier_invoice_id',
        'client_invoice_id',
        'allow_invoice',
        'charge_id',
        'production_id',
        'reception_tracking_number',
        'production_tracking_number',
        'shipping_tracking_number',
        'inventory_tracking_number',
        'transfer_tracking_number',
        'tracking_numbers',
        'order_number',
        'invoice_number',
        'transfer_number',
        'reference',
        'oem_reference',
        'bon_reference',
        'lot_id',
        'name',
        'full_name',
        'key',
        'year',
        'date',
        'due_date',
        'warehouse_id',
        'source_warehouse_id',
        'destination_warehouse_id',
        'warehouse_type',
        'stock_type',
    ];

    public function __construct(
        private AiChangeModuleRegistry $registry
    ) {}

    /**
     * Sanitize a single raw change event strictly through the module allowlist.
     *
     * @param array<string, mixed> $rawEvent
     * @return array<string, mixed>
     */
    public function sanitize(array $rawEvent): array
    {
        $rawTable = (string) ($rawEvent['table'] ?? '');
        $modelClass = (string) ($rawEvent['model_class'] ?? '');
        $recordId = $this->normalizeRecordId($rawEvent['record_id'] ?? null);
        $meta = is_array($rawEvent['meta'] ?? null) ? $rawEvent['meta'] : [];

        $rawBefore = is_array($rawEvent['before'] ?? null) ? $rawEvent['before'] : [];
        $rawAfter = is_array($rawEvent['after'] ?? null) ? $rawEvent['after'] : [];
        $rawDirtyKeys = is_array($rawEvent['dirty_keys'] ?? null) ? $rawEvent['dirty_keys'] : [];

        $operation = $this->normalizeOperation(
            (string) ($rawEvent['operation'] ?? 'updated'),
            $rawBefore,
            $rawAfter,
            $meta
        );

        $lookupKey = $rawTable !== '' ? $rawTable : $modelClass;
        $table = $this->registry->normalizeTableName($lookupKey);
        $isExcluded = $this->registry->isExcluded($lookupKey);
        $moduleMeta = $isExcluded ? null : $this->registry->resolve($lookupKey);

        if ($isExcluded || $moduleMeta === null) {
            return [
                'mapped' => false,
                'excluded' => $isExcluded,
                'table' => $table,
                'model_name' => $modelClass !== '' ? class_basename($modelClass) : null,
                'module' => null,
                'permissions' => [],
                'target_route' => '/main-dashboard',
                'sensitivity' => 'low',
                'is_financial_or_stock_critical' => false,
                'is_security_table' => false,
                'header_table' => null,
                'record_id' => $recordId,
                'operation' => $operation,
                'dirty_keys' => [],
                'changed_fields' => [],
                'before' => [],
                'after' => [],
                'deltas' => $this->emptyDeltas(),
                'pre_delete_snapshot' => [],
                'scope_context' => [],
                'sanitized_summary' => [
                    'mapped' => false,
                    'excluded' => $isExcluded,
                    'table' => $table,
                    'record_id' => $recordId,
                    'operation' => $operation,
                ],
                'meta' => $this->sanitizeMeta($meta),
            ];
        }

        $allowlist = $this->registry->allowlistedFieldsFor($table);
        $before = $this->filterAllowlisted($table, $rawBefore, $allowlist);
        $after = $this->filterAllowlisted($table, $rawAfter, $allowlist);

        if ($table === 'company_settings') {
            $before = $this->redactCompanySettingRow($before);
            $after = $this->redactCompanySettingRow($after);
        }

        $dirtyKeys = $this->filterDirtyKeys($rawDirtyKeys, $allowlist, $before, $after, $operation);
        $changedFields = $this->buildChangedFields($before, $after, $dirtyKeys, $operation);
        $deltas = $this->computeDeltas($before, $after, $operation);
        $preDeleteSnapshot = $this->extractPreDeleteSnapshot($before, $after, $operation);
        $scopeContext = $this->extractScopeContext(
            $this->registry->scopeFieldsFor($table),
            $before,
            $after,
            $meta
        );

        $safeMeta = $this->sanitizeMeta($meta);
        $targetRoute = $this->registry->targetRouteFor($table, $recordId, $scopeContext);

        $sanitizedSummary = [
            'table' => $table,
            'model_name' => $moduleMeta['model_name'],
            'module' => $moduleMeta['module'],
            'record_id' => $recordId,
            'operation' => $operation,
            'dirty_keys' => $dirtyKeys,
            'changed_fields' => $changedFields,
            'deltas' => $deltas,
            'pre_delete_snapshot' => $preDeleteSnapshot,
            'scope_context' => $scopeContext,
            'meta' => $safeMeta,
        ];

        return [
            'mapped' => true,
            'excluded' => false,
            'table' => $table,
            'model_name' => (string) $moduleMeta['model_name'],
            'module' => (string) $moduleMeta['module'],
            'permissions' => array_values((array) $moduleMeta['permissions']),
            'target_route' => $targetRoute,
            'sensitivity' => (string) $moduleMeta['sensitivity'],
            'is_financial_or_stock_critical' => (bool) $moduleMeta['is_financial_or_stock_critical'],
            'is_security_table' => (bool) ($moduleMeta['is_security_table'] ?? false),
            'header_table' => $moduleMeta['header_table'] ?? null,
            'record_id' => $recordId,
            'operation' => $operation,
            'dirty_keys' => $dirtyKeys,
            'changed_fields' => $changedFields,
            'before' => $before,
            'after' => $after,
            'deltas' => $deltas,
            'pre_delete_snapshot' => $preDeleteSnapshot,
            'scope_context' => $scopeContext,
            'sanitized_summary' => $sanitizedSummary,
            'meta' => $safeMeta,
        ];
    }

    /**
     * Sanitize a batch of raw change events.
     *
     * @param array<int, array<string, mixed>> $rawEvents
     * @return array<int, array<string, mixed>>
     */
    public function sanitizeBatch(array $rawEvents): array
    {
        $out = [];
        foreach ($rawEvents as $event) {
            if (is_array($event)) {
                $out[] = $this->sanitize($event);
            }
        }

        return $out;
    }

    /**
     * Recursively scrub any sensitive key patterns, secret-like strings, or oversized values.
     */
    public function scrubRecursive(mixed $value, ?string $parentKey = null, int $depth = 0, string $table = ''): mixed
    {
        if ($depth > self::MAX_NESTED_DEPTH) {
            return '[TRUNCATED]';
        }

        if ($parentKey !== null && $this->isSensitiveKey($parentKey, $table)) {
            return '[REDACTED]';
        }

        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        if (is_string($value)) {
            return $this->sanitizeString($value);
        }

        if (is_array($value)) {
            $out = [];
            $count = 0;
            foreach ($value as $k => $v) {
                if ($count >= self::MAX_ARRAY_ITEMS) {
                    $out['_truncated_items'] = count($value) - self::MAX_ARRAY_ITEMS;
                    break;
                }
                $keyStr = is_string($k) ? $k : (string) $k;
                if ($this->isSensitiveKey($keyStr, $table)) {
                    $out[$k] = '[REDACTED]';
                } else {
                    $out[$k] = $this->scrubRecursive($v, $keyStr, $depth + 1, $table);
                }
                $count++;
            }

            return $out;
        }

        if (is_object($value)) {
            if (method_exists($value, '__toString')) {
                return $this->sanitizeString((string) $value);
            }

            return '[OBJECT:' . class_basename($value) . ']';
        }

        return null;
    }

    private function normalizeRecordId(mixed $id): int|string|null
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            return (int) $id;
        }
        if (is_string($id)) {
            return Str::limit(trim($id), 64, '');
        }

        return null;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $meta
     */
    private function normalizeOperation(string $operation, array $before, array $after, array $meta): string
    {
        $op = strtolower(trim($operation));
        if ($op !== 'updated' && in_array($op, self::VALID_OPERATIONS, true)) {
            return $op;
        }

        if ($op === 'deleted' || $op === 'delete') {
            if (!empty($meta['hard_delete']) || !empty($meta['force_delete'])) {
                return 'hard_deleted';
            }
            if (!empty($after['deleted_at']) || !empty($meta['soft_delete'])) {
                return 'soft_deleted';
            }

            return array_key_exists('deleted_at', $before) || array_key_exists('deleted_at', $after)
                ? 'soft_deleted'
                : 'hard_deleted';
        }

        if ($op === 'restored') {
            return 'updated';
        }

        // Detect status-removal or cancellation disguised as update
        $prevStatus = strtolower(trim((string) ($before['status'] ?? $before['approval_status'] ?? '')));
        $nextStatus = strtolower(trim((string) ($after['status'] ?? $after['approval_status'] ?? '')));
        if ($op === 'updated' || $op === 'update') {
            $hasStatusKeyInAfter = array_key_exists('status', $after) || array_key_exists('approval_status', $after);
            if ($hasStatusKeyInAfter && $prevStatus !== '' && $nextStatus === '') {
                return 'status_removed';
            }
            if (in_array($nextStatus, ['cancelled', 'canceled', 'void', 'voided', 'annulled'], true) && $prevStatus !== $nextStatus) {
                return 'cancelled';
            }

            return 'updated';
        }

        return match ($op) {
            'create', 'insert', 'inserted' => 'created',
            default => 'updated',
        };
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<int, string> $allowlist
     * @return array<string, mixed>
     */
    private function filterAllowlisted(string $table, array $attributes, array $allowlist): array
    {
        if (empty($attributes) || empty($allowlist)) {
            return [];
        }

        $allowedSet = array_flip($allowlist);
        $filtered = [];

        foreach ($attributes as $key => $val) {
            if (!is_string($key) || !isset($allowedSet[$key])) {
                continue;
            }
            $filtered[$key] = $this->scrubRecursive($val, $key, 0, $table);
        }

        return $filtered;
    }

    /**
     * Redact sensitive company_settings values (SMTP passwords, support emails/phones, webhooks, recovery secrets).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function redactCompanySettingRow(array $row): array
    {
        if (empty($row)) {
            return $row;
        }

        $settingKey = (string) ($row['key'] ?? '');
        if ($settingKey !== '' && preg_match(self::COMPANY_SETTING_SENSITIVE_PATTERN, $settingKey)) {
            if (array_key_exists('value', $row) && $row['value'] !== null && $row['value'] !== '') {
                $row['value'] = '[REDACTED_SETTING]';
            }
        }

        return $row;
    }

    /**
     * @param array<int, mixed> $rawDirtyKeys
     * @param array<int, string> $allowlist
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<int, string>
     */
    private function filterDirtyKeys(
        array $rawDirtyKeys,
        array $allowlist,
        array $before,
        array $after,
        string $operation
    ): array {
        $allowedSet = array_flip($allowlist);
        $keys = [];

        foreach ($rawDirtyKeys as $k) {
            if (is_string($k) && isset($allowedSet[$k])) {
                $keys[] = $k;
            }
        }

        if ($operation === 'updated') {
            $allKeys = array_unique(array_merge(array_keys($before), array_keys($after)));
            foreach ($allKeys as $k) {
                if (!isset($allowedSet[$k])) {
                    continue;
                }
                $bExists = array_key_exists($k, $before);
                $aExists = array_key_exists($k, $after);
                if ($bExists && $aExists && !$this->valuesEqual($before[$k], $after[$k])) {
                    $keys[] = $k;
                }
            }
        } elseif ($operation === 'created' && empty($keys)) {
            $keys = array_keys($after);
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<int, string> $dirtyKeys
     * @return array<string, array{before: mixed, after: mixed}>
     */
    private function buildChangedFields(array $before, array $after, array $dirtyKeys, string $operation): array
    {
        $changed = [];

        if ($operation === 'created') {
            foreach ($after as $k => $v) {
                if (in_array($k, ['id', 'created_at', 'updated_at', 'deleted_at'], true)) {
                    continue;
                }
                if ($v === null || $v === '') {
                    continue;
                }
                $changed[$k] = ['before' => null, 'after' => $v];
            }

            return $changed;
        }

        if (in_array($operation, ['soft_deleted', 'hard_deleted', 'reference_deleted'], true)) {
            $keys = !empty($dirtyKeys) ? $dirtyKeys : array_keys($before);
            foreach ($keys as $k) {
                if (in_array($k, ['created_at', 'updated_at'], true)) {
                    continue;
                }
                $changed[$k] = [
                    'before' => $before[$k] ?? null,
                    'after' => $after[$k] ?? null,
                ];
            }

            return $changed;
        }

        foreach ($dirtyKeys as $k) {
            $bVal = $before[$k] ?? null;
            $aVal = $after[$k] ?? null;
            if (!$this->valuesEqual($bVal, $aVal)) {
                $changed[$k] = [
                    'before' => $bVal,
                    'after' => $aVal,
                ];
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    private function computeDeltas(array $before, array $after, string $operation): array
    {
        [$weightDelta, $weightPct] = $this->computePrimaryNumericDelta(self::WEIGHT_FIELDS, $before, $after, $operation);
        [$amountDelta, $amountPct] = $this->computePrimaryNumericDelta(self::AMOUNT_FIELDS, $before, $after, $operation);
        [$qtyDelta, $qtyPct] = $this->computePrimaryNumericDelta(self::QUANTITY_FIELDS, $before, $after, $operation);

        $prevStatus = null;
        $newStatus = null;
        foreach (self::STATUS_FIELDS as $field) {
            $bHas = array_key_exists($field, $before);
            $aHas = array_key_exists($field, $after);
            if (!$bHas && !$aHas) {
                continue;
            }
            $bVal = $before[$field] ?? null;
            $aVal = $after[$field] ?? null;
            if ($operation === 'updated' && $this->valuesEqual($bVal, $aVal)) {
                continue;
            }
            $prevStatus = $this->stringifyScalar($bVal);
            $newStatus = $this->stringifyScalar($aVal);
            break;
        }

        return [
            'weight_delta' => $weightDelta,
            'weight_pct_change' => $weightPct,
            'amount_delta' => $amountDelta,
            'amount_pct_change' => $amountPct,
            'quantity_delta' => $qtyDelta,
            'quantity_pct_change' => $qtyPct,
            'previous_status' => $prevStatus,
            'new_status' => $newStatus,
        ];
    }

    /**
     * @param array<int, string> $candidateFields
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array{0: ?float, 1: ?float}
     */
    private function computePrimaryNumericDelta(array $candidateFields, array $before, array $after, string $operation): array
    {
        foreach ($candidateFields as $field) {
            $bRaw = $before[$field] ?? null;
            $aRaw = $after[$field] ?? null;

            $bNum = is_numeric($bRaw) ? (float) $bRaw : null;
            $aNum = is_numeric($aRaw) ? (float) $aRaw : null;

            if ($operation === 'created') {
                if ($aNum !== null) {
                    return [round($aNum, 4), null];
                }
                continue;
            }

            if (in_array($operation, ['soft_deleted', 'hard_deleted', 'reference_deleted'], true)) {
                if ($bNum !== null) {
                    return [round(-$bNum, 4), $bNum != 0.0 ? -100.0 : null];
                }
                continue;
            }

            if ($bNum !== null && $aNum !== null && abs($aNum - $bNum) > 0.00001) {
                $delta = round($aNum - $bNum, 4);
                $pct = abs($bNum) > 0.00001 ? round(($delta / abs($bNum)) * 100, 2) : null;

                return [$delta, $pct];
            }

            if ($bNum === null && $aNum !== null && abs($aNum) > 0.00001) {
                return [round($aNum, 4), null];
            }

            if ($bNum !== null && $aNum === null && abs($bNum) > 0.00001) {
                return [round(-$bNum, 4), -100.0];
            }
        }

        return [null, null];
    }

    /**
     * Extract safe pre-delete / pre-change operational snapshot context.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    private function extractPreDeleteSnapshot(array $before, array $after, string $operation): array
    {
        $source = !empty($before) ? $before : $after;
        if (empty($source)) {
            return [];
        }

        $snapshotKeys = array_unique(array_merge(
            self::WEIGHT_FIELDS,
            self::QUANTITY_FIELDS,
            self::AMOUNT_FIELDS,
            self::STATUS_FIELDS,
            self::REFERENCE_FIELDS
        ));

        $snapshot = [];
        foreach ($snapshotKeys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null && $source[$key] !== '') {
                $snapshot[$key] = $source[$key];
            }
        }

        if ($operation === 'created' && empty($before)) {
            return $snapshot;
        }

        return $snapshot;
    }

    /**
     * @param array<int, string> $scopeFields
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function extractScopeContext(array $scopeFields, array $before, array $after, array $meta): array
    {
        $scope = [];
        $metaScope = is_array($meta['scope_context'] ?? null) ? $meta['scope_context'] : [];

        foreach ($scopeFields as $field) {
            $val = $after[$field] ?? $before[$field] ?? $metaScope[$field] ?? null;
            if ($val === null || $val === '') {
                continue;
            }
            if (is_int($val) || is_bool($val)) {
                $scope[$field] = $val;
            } elseif (is_string($val)) {
                $scope[$field] = ctype_digit($val) ? (int) $val : Str::limit($this->sanitizeString($val), 64, '');
            } elseif (is_float($val)) {
                $scope[$field] = $val;
            }
        }

        return $scope;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function sanitizeMeta(array $meta): array
    {
        $allowedMetaKeys = [
            'actor_user_id',
            'actor_name',
            'correlation_id',
            'batch_key',
            'bulk_batch_id',
            'record_count',
            'source',
            'occurred_at',
            'soft_delete',
            'hard_delete',
            'is_bulk',
        ];

        $out = [];
        foreach ($allowedMetaKeys as $k) {
            if (!array_key_exists($k, $meta)) {
                continue;
            }
            $val = $meta[$k];
            if ($val instanceof CarbonInterface) {
                $out[$k] = $val->toIso8601String();
            } elseif (is_scalar($val) || $val === null) {
                $out[$k] = is_string($val) ? $this->sanitizeString($val) : $val;
            }
        }

        return $out;
    }

    private function isSensitiveKey(string $key, string $table = ''): bool
    {
        if ($table === 'company_settings' && $key === 'key') {
            return false;
        }

        return (bool) preg_match(self::SENSITIVE_KEY_PATTERN, $key);
    }

    private function sanitizeString(string $value): string
    {
        $clean = trim($value);
        if ($clean === '') {
            return '';
        }

        // Scrub bearer/API tokens and email addresses inside free text
        $clean = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i', 'Bearer [REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i', '[REDACTED_EMAIL]', $clean) ?? $clean;
        $clean = preg_replace('/\b(sk-[A-Za-z0-9]{16,}|ghp_[A-Za-z0-9]{20,}|AIza[A-Za-z0-9\-_]{20,})\b/', '[REDACTED_SECRET]', $clean) ?? $clean;
        if (!str_contains($clean, ' ') && strlen($clean) >= 48 && preg_match('/^[A-Za-z0-9+\/_=\-]+$/', $clean)) {
            return '[REDACTED_TOKEN]';
        }

        if (mb_strlen($clean) > self::MAX_STRING_LENGTH) {
            return mb_substr($clean, 0, self::MAX_STRING_LENGTH) . '…';
        }

        return $clean;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.00001;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b && ($a !== null && $b !== null);
        }

        return false;
    }

    private function stringifyScalar(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if (is_scalar($val)) {
            return (string) $val;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDeltas(): array
    {
        return [
            'weight_delta' => null,
            'weight_pct_change' => null,
            'amount_delta' => null,
            'amount_pct_change' => null,
            'quantity_delta' => null,
            'quantity_pct_change' => null,
            'previous_status' => null,
            'new_status' => null,
        ];
    }
}
