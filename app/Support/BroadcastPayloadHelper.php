<?php

namespace App\Support;

/**
 * Normalizes and compacts WebSocket ModelChanged wire payloads so every
 * Reverb event stays safely beneath the 10KB max_message_size ceiling.
 */
class BroadcastPayloadHelper
{
    /**
     * Target wire JSON budget for record_data (leaves headroom for ModelChanged envelope
     * + Pusher double-JSON escaping inside Reverb's 10KB max_message_size ceiling).
     */
    public const MAX_WIRE_BYTES = 7800;

    /**
     * Maximum JSON-escaped byte length for record_data inside Pusher's `"data":"..."` string
     * so the full HTTP/WS frame (envelope + channels + escaped data) NEVER breaches 10,000 bytes.
     */
    public const MAX_ESCAPED_WIRE_BYTES = 8500;

    private const DATE_KEYS = [
        'date',
        'old_date',
        'due_date',
        'effective_due_date',
        'execution_date',
        'catch_date',
        'inspection_date',
        'start_date',
        'end_date',
        'departure_date',
        'return_date',
    ];

    private const TIMESTAMP_NOISE_KEYS = [
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    private const NESTED_VERBOSE_KEYS = [
        'description',
        'notes',
        'image',
        'pivot',
        'secondary_packaging_details',
        'article_description',
        'previous_team_ids',
    ];

    private const DETAIL_COLLECTION_KEYS = [
        'detail_charges',
        'detail_productions',
        'detail_production_packages',
        'detail_shippings',
        'detail_inventories',
        'detail_warehouse_transfers',
        'lines',
        'invoice_items',
        'invoices',
        'beneficiaries',
        'charges',
        'shippings',
        'productions',
        'quality_controls',
        'workforces',
        'operations',
    ];

    private const PARTNER_SUMMARY_KEYS = [
        'id',
        'name',
        'ice',
        'city',
        'rib',
        'iban',
        'swift_code',
        'bank_name',
        'bank_agency',
        'bank_account_holder',
        'payment_delay_days',
    ];

    private const CATEGORY_SUMMARY_KEYS = [
        'id',
        'name',
        'name_fr',
        'name_en',
        'name_es',
        'is_production',
    ];

    private const SCALAR_BULK_METADATA_KEYS = [
        '_is_bulk_part',
        'is_bulk_summary',
        'requires_refresh',
        'source',
        'ai_mutation',
        'batch_uuid',
        'proposal_uuid',
        'target_table',
        'operation',
        'date',
        'old_date',
        'workforce_id',
        'price',
        'inserted_count',
        'updated_count',
        'deleted_count',
        'rolled_back_count',
        'delta_reverted',
        'affected_count',
        'affected_dates_truncated',
        'detail_updated_count',
        'detail_added_count',
        'warehouse_touched',
    ];

    private const AI_PROPOSAL_SCALAR_KEYS = [
        'id',
        'uuid',
        'user_id',
        'actor_role',
        'conversation_id',
        'ai_message_id',
        'agent_run_id',
        'module_key',
        'action_name',
        'operation_type',
        'domain_service',
        'risk_level',
        'is_bulk',
        'atomicity_mode',
        'duplicate_policy',
        'status',
        'executable',
        'target_count',
        'proposal_hash',
        'requires_challenge',
        'challenge_phrase',
        'acknowledgment_text',
        'acknowledged_at',
        'idempotency_key',
        'expires_at',
        'is_expired',
        'validated_at',
        'previewed_at',
        'confirmed_at',
        'cancelled_at',
        'cancellation_reason',
        'created_at',
        'updated_at',
    ];

    private const AI_BATCH_SCALAR_KEYS = [
        'id',
        'uuid',
        'user_id',
        'proposal_id',
        'target_table',
        'module',
        'operation_type',
        'source_type',
        'is_synthetic',
        'synthetic_label',
        'duplicate_policy',
        'status',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'total_chunks',
        'processed_chunks',
        'progress_percentage',
        'inserted_count',
        'updated_count',
        'skipped_count',
        'failed_count',
        'rolled_back_count',
        'canonical_hash',
        'error_summary',
        'can_rollback',
        'is_resumable',
        'chunk_size',
        'estimated_chunks',
        'started_at',
        'finished_at',
        'rolled_back_at',
        'created_at',
        'updated_at',
    ];

    private const AI_BUSINESS_KNOWLEDGE_SCALAR_KEYS = [
        'id',
        'code',
        'category',
        'scope',
        'status',
        'version_number',
        'name_en',
        'name_fr',
        'name_es',
        'title_en',
        'title_fr',
        'title_es',
        'is_archived',
        'action',
        'updated_at',
    ];

    private const EMERGENCY_STUB_KEYS = [
        'id',
        'uuid',
        'status',
        'target_table',
        'module',
        'module_key',
        'action_name',
        'operation',
        'operation_type',
        'date',
        'old_date',
        'workforce_id',
        'price',
        'is_bulk_summary',
        'requires_refresh',
        'source',
        'ai_mutation',
        'batch_uuid',
        'proposal_uuid',
        'inserted_count',
        'updated_count',
        'deleted_count',
        'rolled_back_count',
        'delta_reverted',
        'affected_count',
        'affected_dates_truncated',
        'warehouse_touched',
        '_is_bulk_part',
    ];

    /**
     * Compact a record payload for WebSocket broadcasting ONLY.
     * Audit logs and notification snapshots keep the full uncompacted data.
     */
    public static function compact(string $model, array $recordData, ?int $maxRawBytes = null, ?int $maxEscapedBytes = null): array
    {
        if (empty($recordData)) {
            return [];
        }

        $rawBudget = max(400, $maxRawBytes ?? self::MAX_WIRE_BYTES);
        $escapedBudget = max(450, $maxEscapedBytes ?? self::MAX_ESCAPED_WIRE_BYTES);

        $modelName = class_basename($model);
        $payload = self::normalizeDatesRecursive($recordData);

        $scalarBulkMeta = [];
        foreach (self::SCALAR_BULK_METADATA_KEYS as $metaKey) {
            if (array_key_exists($metaKey, $payload) && (is_scalar($payload[$metaKey]) || $payload[$metaKey] === null)) {
                $scalarBulkMeta[$metaKey] = $payload[$metaKey];
            }
        }

        if ($modelName === 'SupplierInvoice' || $modelName === 'ClientInvoice') {
            $payload = self::slimInvoicePayload($modelName, $payload);
        } elseif ($modelName === 'AiMutationProposal') {
            $payload = self::slimAiMutationProposalPayload($payload);
        } elseif ($modelName === 'AiDataEntryBatch') {
            $payload = self::slimAiDataEntryBatchPayload($payload);
        } elseif ($modelName === 'AiBusinessRule' || $modelName === 'AiBusinessKnowledgeNote') {
            return self::slimAiBusinessKnowledgePayload($payload);
        }

        $candidate = array_merge($payload, $scalarBulkMeta);
        if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
            return $candidate;
        }

        // Pass 1: strip created_at / updated_at / deleted_at inside nested relations (and deleted_at at root)
        $payload = self::stripNestedTimestamps($payload, true);
        $candidate = array_merge($payload, $scalarBulkMeta);
        if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
            return $candidate;
        }

        // Pass 2: strip top-level timestamps and nested verbose descriptive fields
        unset($payload['created_at'], $payload['updated_at'], $payload['deleted_at']);
        $payload = self::stripNestedKeys($payload, self::NESTED_VERBOSE_KEYS, true);
        $candidate = array_merge($payload, $scalarBulkMeta);
        if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
            return $candidate;
        }

        // Pass 3: drop verbose detail/line collection arrays ONLY from wire payload & flag _ws_details_omitted
        $omitted = false;
        foreach (self::DETAIL_COLLECTION_KEYS as $detailKey) {
            if (array_key_exists($detailKey, $payload)) {
                if (is_array($payload[$detailKey]) && !empty($payload[$detailKey])) {
                    $omitted = true;
                }
                unset($payload[$detailKey]);
            }
        }
        if ($omitted) {
            $payload['_ws_details_omitted'] = true;
        }
        $candidate = array_merge($payload, $scalarBulkMeta);
        if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
            return $candidate;
        }

        // Pass 4: emergency trim of huge non-essential array/string fields
        $payload['_ws_details_omitted'] = true;
        foreach (['export_details', 'description', 'notes', 'motif', 'trucks', 'sections', 'corporals', 'warehouses', 'preview_summary', 'normalized_payload', 'chunks', 'preview_sample', 'chunk_errors', 'validation_summary', 'compensation_log'] as $heavyKey) {
            if (array_key_exists($heavyKey, $payload)) {
                unset($payload[$heavyKey]);
                $candidate = array_merge($payload, $scalarBulkMeta);
                if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
                    return $candidate;
                }
            }
        }

        foreach ($payload as $key => $val) {
            if (is_array($val) && !in_array($key, [
                'tracking_numbers', 'reception_tracking_number', 'production_tracking_number',
                'shipping_tracking_number', 'inventory_tracking_number', 'transfer_tracking_number',
                'charge_ids', 'shipping_ids', 'production_ids', 'invoice_settlement', 'invoice_settlements',
                'updated_ids', 'changed_fields', 'skipped_invoiced_ids', 'affected_ids', 'affected_dates', 'affected_months', 'workforce_ids',
            ], true)) {
                unset($payload[$key]);
                $candidate = array_merge($payload, $scalarBulkMeta);
                if (self::fitsWireBudget($candidate, $rawBudget, $escapedBudget)) {
                    return $candidate;
                }
            }
        }

        // Pass 5: hard byte-cap guarantee — drop largest remaining arrays (keeping small positional
        // affected_dates / workforce_ids as last resort), then truncate long strings, then minimal stub.
        $payload = array_merge($payload, $scalarBulkMeta);
        $payload['_ws_details_omitted'] = true;
        $payload['_truncated'] = true;

        $arraySizes = [];
        foreach ($payload as $key => $val) {
            if (is_array($val)) {
                $arraySizes[$key] = self::encodedBytes([$key => $val]);
            }
        }
        arsort($arraySizes, SORT_NUMERIC);
        // Drop non-positional arrays first before ever touching affected_dates / workforce_ids
        $positionalKeys = ['affected_dates', 'affected_months', 'workforce_ids'];
        $orderedDropKeys = array_merge(
            array_values(array_diff(array_keys($arraySizes), $positionalKeys)),
            array_values(array_intersect(array_keys($arraySizes), $positionalKeys))
        );
        foreach ($orderedDropKeys as $key) {
            unset($payload[$key]);
            if (self::fitsWireBudget($payload, $rawBudget, $escapedBudget)) {
                return $payload;
            }
        }

        $stringSizes = [];
        foreach ($payload as $key => $val) {
            if (is_string($val) && strlen($val) > 200) {
                $stringSizes[$key] = strlen($val);
            }
        }
        arsort($stringSizes, SORT_NUMERIC);
        foreach (array_keys($stringSizes) as $key) {
            $payload[$key] = mb_strcut((string) $payload[$key], 0, 200, 'UTF-8');
            if (self::fitsWireBudget($payload, $rawBudget, $escapedBudget)) {
                return $payload;
            }
        }

        if (self::fitsWireBudget($payload, $rawBudget, $escapedBudget)) {
            return $payload;
        }

        // Final fail-safe stub: mathematically guaranteed to fit Reverb's 10KB frame ceiling
        $stub = [];
        foreach (self::EMERGENCY_STUB_KEYS as $stubKey) {
            if (array_key_exists($stubKey, $payload) && (is_scalar($payload[$stubKey]) || $payload[$stubKey] === null)) {
                $val = $payload[$stubKey];
                $stub[$stubKey] = is_string($val) && strlen($val) > 120
                    ? mb_strcut($val, 0, 120, 'UTF-8')
                    : $val;
            }
        }
        $stub['_ws_details_omitted'] = true;
        $stub['_truncated'] = true;

        return $stub;
    }

    /**
     * Slim AiMutationProposal payloads for WebSocket transport while preserving lifecycle metadata
     * and compact execution/batch status summaries.
     */
    private static function slimAiMutationProposalPayload(array $payload): array
    {
        $slim = self::pickKeys($payload, self::AI_PROPOSAL_SCALAR_KEYS);
        $omitted = false;

        if (isset($slim['acknowledgment_text']) && is_string($slim['acknowledgment_text']) && strlen($slim['acknowledgment_text']) > 160) {
            $slim['acknowledgment_text'] = mb_strcut($slim['acknowledgment_text'], 0, 160, 'UTF-8');
            $omitted = true;
        }
        if (isset($slim['cancellation_reason']) && is_string($slim['cancellation_reason']) && strlen($slim['cancellation_reason']) > 160) {
            $slim['cancellation_reason'] = mb_strcut($slim['cancellation_reason'], 0, 160, 'UTF-8');
            $omitted = true;
        }

        if (isset($payload['required_permissions']) && is_array($payload['required_permissions'])) {
            $slim['required_permissions'] = array_values(array_slice($payload['required_permissions'], 0, 12));
            if (count($payload['required_permissions']) > 12) {
                $omitted = true;
            }
        }

        if (isset($payload['target_identifiers']) && is_array($payload['target_identifiers'])) {
            $slim['target_identifiers'] = array_values(array_slice($payload['target_identifiers'], 0, 10));
            if (count($payload['target_identifiers']) > 10) {
                $omitted = true;
            }
        }

        if (!empty($payload['normalized_payload']) && is_array($payload['normalized_payload'])) {
            $np = $payload['normalized_payload'];
            $slimNp = self::pickKeys($np, [
                'batch_uuid', 'target_table', 'module', 'operation_type', 'duplicate_policy',
                'total_rows', 'valid_rows', 'invalid_rows', 'total_chunks',
            ]);
            if (!empty($slimNp)) {
                $slim['normalized_payload'] = $slimNp;
            }
            if (count($np) > count($slimNp)) {
                $omitted = true;
            }
        }

        if (!empty($payload['preview_summary']) && is_array($payload['preview_summary'])) {
            $ps = $payload['preview_summary'];
            $slimPs = [];
            foreach (['stage', 'executable', 'operation_type', 'target_count', 'summary', 'target_table', 'module', 'batch_uuid', 'estimated_inserts', 'estimated_updates', 'estimated_skips'] as $k) {
                if (array_key_exists($k, $ps) && (is_scalar($ps[$k]) || $ps[$k] === null)) {
                    $slimPs[$k] = is_string($ps[$k]) && strlen($ps[$k]) > 240
                        ? mb_strcut($ps[$k], 0, 240, 'UTF-8')
                        : $ps[$k];
                }
            }
            if (!empty($ps['execution_result']) && is_array($ps['execution_result'])) {
                $slimExec = [];
                foreach ($ps['execution_result'] as $ek => $ev) {
                    if (is_scalar($ev) || $ev === null) {
                        $slimExec[$ek] = is_string($ev) && strlen($ev) > 240
                            ? mb_strcut($ev, 0, 240, 'UTF-8')
                            : $ev;
                    }
                }
                if (!empty($slimExec)) {
                    $slimPs['execution_result'] = $slimExec;
                }
            }
            if (!empty($slimPs)) {
                $slim['preview_summary'] = $slimPs;
            }
            $omitted = true;
        }

        if (!empty($payload['data_entry_batch']) && is_array($payload['data_entry_batch'])) {
            $slim['data_entry_batch'] = self::slimAiDataEntryBatchPayload($payload['data_entry_batch']);
            $omitted = true;
        }

        if (isset($payload['target_versions'])) {
            $omitted = true;
        }

        if ($omitted) {
            $slim['_ws_details_omitted'] = true;
        }

        return $slim;
    }

    /**
     * Slim AiDataEntryBatch payloads so progress/status broadcasts stay ~1KB regardless of chunk/row count.
     */
    private static function slimAiDataEntryBatchPayload(array $payload): array
    {
        $slim = self::pickKeys($payload, self::AI_BATCH_SCALAR_KEYS);
        $omitted = false;

        if (isset($slim['error_summary']) && is_string($slim['error_summary']) && strlen($slim['error_summary']) > 300) {
            $slim['error_summary'] = mb_strcut($slim['error_summary'], 0, 300, 'UTF-8');
            $omitted = true;
        }

        if (!empty($payload['reconciliation']) && is_array($payload['reconciliation'])) {
            $slimRec = [];
            foreach ($payload['reconciliation'] as $rk => $rv) {
                if (is_scalar($rv) || $rv === null) {
                    $slimRec[$rk] = $rv;
                }
            }
            if (!empty($slimRec)) {
                $slim['reconciliation'] = $slimRec;
            }
        }

        foreach (['chunks' => 'chunks_count', 'chunk_errors' => 'chunk_errors_count', 'warnings' => 'warnings_count', 'preview_sample' => 'preview_sample_count'] as $arrKey => $countKey) {
            if (array_key_exists($arrKey, $payload) && is_array($payload[$arrKey])) {
                $slim[$countKey] = count($payload[$arrKey]);
                if (!empty($payload[$arrKey])) {
                    $omitted = true;
                }
            }
        }

        foreach (['validation_summary', 'compensation_log'] as $heavyArr) {
            if (!empty($payload[$heavyArr])) {
                $omitted = true;
            }
        }

        if ($omitted) {
            $slim['_ws_details_omitted'] = true;
        }

        return $slim;
    }

    /**
     * Compact AiBusinessRule & AiBusinessKnowledgeNote payloads strictly to safe scalar metadata
     * (never leaking formula_ast, variables, note contents, mock_inputs, or rejection reasons).
     */
    private static function slimAiBusinessKnowledgePayload(array $payload): array
    {
        $slim = [];
        foreach (self::AI_BUSINESS_KNOWLEDGE_SCALAR_KEYS as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }
            $val = $payload[$key];
            if ($val === null || is_bool($val) || is_int($val) || is_float($val)) {
                $slim[$key] = $val;
            } elseif (is_string($val)) {
                $slim[$key] = strlen($val) > 240 ? mb_strcut($val, 0, 240, 'UTF-8') : $val;
            }
        }

        return $slim;
    }

    /**
     * Normalize ISO-8601 date/due_date strings (YYYY-MM-DDT...) to 'Y-m-d'.
     */
    private static function normalizeDatesRecursive(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::normalizeDatesRecursive($value);
            } elseif (
                is_string($key)
                && in_array($key, self::DATE_KEYS, true)
                && is_string($value)
                && preg_match('/^\d{4}-\d{2}-\d{2}T/', $value) === 1
            ) {
                $data[$key] = substr($value, 0, 10);
            }
        }

        return $data;
    }

    /**
     * Slim SupplierInvoice / ClientInvoice nested relations while keeping all header,
     * settlement, partner summary, and linked ID arrays intact.
     */
    private static function slimInvoicePayload(string $modelName, array $payload): array
    {
        $isSupplier = $modelName === 'SupplierInvoice';
        $partnerKey = $isSupplier ? 'supplier' : 'client';

        if (!empty($payload[$partnerKey]) && is_array($payload[$partnerKey])) {
            $payload[$partnerKey] = self::pickKeys($payload[$partnerKey], self::PARTNER_SUMMARY_KEYS);
        }

        if ($isSupplier) {
            if (!isset($payload['charge_ids']) && isset($payload['charges']) && is_array($payload['charges'])) {
                $payload['charge_ids'] = self::extractIds($payload['charges']);
            }
            if (!empty($payload['charges']) && is_array($payload['charges'])) {
                $payload['charges'] = array_map([self::class, 'slimChargeSummary'], $payload['charges']);
            }
        } else {
            if (!isset($payload['shipping_ids']) && isset($payload['shippings']) && is_array($payload['shippings'])) {
                $payload['shipping_ids'] = self::extractIds($payload['shippings']);
            }
            if (!empty($payload['shippings']) && is_array($payload['shippings'])) {
                $payload['shippings'] = array_map([self::class, 'slimShippingSummary'], $payload['shippings']);
            }
        }

        if (!isset($payload['production_ids']) && isset($payload['productions']) && is_array($payload['productions'])) {
            $payload['production_ids'] = self::extractIds($payload['productions']);
        }
        if (!empty($payload['productions']) && is_array($payload['productions'])) {
            $payload['productions'] = array_map([self::class, 'slimProductionSummary'], $payload['productions']);
        }

        return $payload;
    }

    private static function slimChargeSummary(mixed $charge): mixed
    {
        if (!is_array($charge)) {
            return $charge;
        }

        $slim = self::pickKeys($charge, [
            'id',
            'date',
            'charge_category_id',
            'supplier_id',
            'total_weight',
            'total_weight_invoice',
            'total_price',
            'tva_rate',
            'tva_amount',
            'total_ttc',
            'reception_tracking_number',
            'tracking_onp_numbers',
            'invoice_id',
        ]);

        if (!empty($charge['charge_category']) && is_array($charge['charge_category'])) {
            $slim['charge_category'] = self::pickKeys($charge['charge_category'], self::CATEGORY_SUMMARY_KEYS);
        }
        if (!empty($charge['supplier']) && is_array($charge['supplier'])) {
            $slim['supplier'] = self::pickKeys($charge['supplier'], ['id', 'name']);
        }

        return $slim;
    }

    private static function slimShippingSummary(mixed $shipping): mixed
    {
        if (!is_array($shipping)) {
            return $shipping;
        }

        $slim = self::pickKeys($shipping, [
            'id',
            'date',
            'shipping_category_id',
            'client_id',
            'total_weight',
            'total_price',
            'tva_rate',
            'tva_amount',
            'total_ttc',
            'shipping_tracking_number',
            'tracking_onp_numbers',
            'direction',
            'invoice_id',
        ]);

        if (!empty($shipping['shipping_category']) && is_array($shipping['shipping_category'])) {
            $slim['shipping_category'] = self::pickKeys($shipping['shipping_category'], self::CATEGORY_SUMMARY_KEYS);
        }
        if (!empty($shipping['client']) && is_array($shipping['client'])) {
            $slim['client'] = self::pickKeys($shipping['client'], ['id', 'name']);
        }

        return $slim;
    }

    private static function slimProductionSummary(mixed $prod): mixed
    {
        if (!is_array($prod)) {
            return $prod;
        }

        $slim = self::pickKeys($prod, [
            'id',
            'date',
            'production_category_id',
            'production_type',
            'supplier_id',
            'client_id',
            'total_weight',
            'total_price',
            'total_secondary_packaging_cost',
            'total_packaging_consumed',
            'secondary_packaging_mode',
            'production_tracking_number',
            'reception_tracking_number',
            'supplier_invoice_id',
            'client_invoice_id',
        ]);

        if (!empty($prod['production_category']) && is_array($prod['production_category'])) {
            $slim['production_category'] = self::pickKeys($prod['production_category'], self::CATEGORY_SUMMARY_KEYS);
        }
        if (!empty($prod['supplier']) && is_array($prod['supplier'])) {
            $slim['supplier'] = self::pickKeys($prod['supplier'], ['id', 'name']);
        }
        if (!empty($prod['client']) && is_array($prod['client'])) {
            $slim['client'] = self::pickKeys($prod['client'], ['id', 'name']);
        }

        return $slim;
    }

    private static function stripNestedTimestamps(array $data, bool $isRoot = false): array
    {
        if ($isRoot) {
            unset($data['deleted_at']);
        }

        foreach ($data as $key => $value) {
            if (!$isRoot && is_string($key) && in_array($key, self::TIMESTAMP_NOISE_KEYS, true)) {
                unset($data[$key]);
                continue;
            }
            if (is_array($value)) {
                $data[$key] = self::stripNestedTimestamps($value, false);
            }
        }

        return $data;
    }

    private static function stripNestedKeys(array $data, array $keys, bool $isRoot = false): array
    {
        foreach ($data as $key => $value) {
            if (!$isRoot && is_string($key) && in_array($key, $keys, true)) {
                unset($data[$key]);
                continue;
            }
            if (is_array($value)) {
                $data[$key] = self::stripNestedKeys($value, $keys, false);
            }
        }

        return $data;
    }

    private static function pickKeys(array $source, array $allowedKeys): array
    {
        return array_intersect_key($source, array_flip($allowedKeys));
    }

    private static function extractIds(array $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['id'])) {
                $ids[] = (int) $item['id'];
            }
        }
        return array_values(array_unique($ids));
    }

    public static function encodedBytes(array $payload): int
    {
        $json = json_encode($payload);
        return $json === false ? PHP_INT_MAX : strlen($json);
    }

    /**
     * Byte size of `$payload` after Pusher's double-JSON encoding (`"data":"<json>"`).
     */
    public static function wireEscapedBytes(array $payload): int
    {
        $json = json_encode($payload);
        if ($json === false) {
            return PHP_INT_MAX;
        }
        $escaped = json_encode($json);

        return $escaped === false ? PHP_INT_MAX : strlen($escaped);
    }

    /**
     * Check whether `$payload` fits both raw and Pusher-escaped wire budgets.
     */
    public static function fitsWireBudget(array $payload, ?int $maxRawBytes = null, ?int $maxEscapedBytes = null): bool
    {
        $rawBudget = $maxRawBytes ?? self::MAX_WIRE_BYTES;
        $escapedBudget = $maxEscapedBytes ?? self::MAX_ESCAPED_WIRE_BYTES;

        return self::encodedBytes($payload) <= $rawBudget
            && self::wireEscapedBytes($payload) <= $escapedBudget;
    }
}
