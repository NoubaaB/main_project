<?php

namespace App\Support;

/**
 * Normalizes and compacts WebSocket ModelChanged wire payloads so every
 * Reverb event stays safely beneath the 10KB max_message_size ceiling.
 */
class BroadcastPayloadHelper
{
    /**
     * Target wire JSON budget (leaves headroom for ModelChanged envelope + Pusher escaping inside 10KB Reverb limit).
     */
    public const MAX_WIRE_BYTES = 8200;

    private const DATE_KEYS = [
        'date',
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

    private const BULK_METADATA_KEYS = [
        '_is_bulk_part',
        'is_bulk_summary',
        'updated_ids',
        'updated_count',
        'changed_fields',
        'detail_updated_count',
        'detail_added_count',
        'warehouse_touched',
    ];

    /**
     * Compact a record payload for WebSocket broadcasting ONLY.
     * Audit logs and notification snapshots keep the full uncompacted data.
     */
    public static function compact(string $model, array $recordData): array
    {
        if (empty($recordData)) {
            return [];
        }

        $modelName = class_basename($model);
        $bulkMeta = array_intersect_key($recordData, array_flip(self::BULK_METADATA_KEYS));
        $payload = self::normalizeDatesRecursive($recordData);

        if ($modelName === 'SupplierInvoice' || $modelName === 'ClientInvoice') {
            $payload = self::slimInvoicePayload($modelName, $payload);
        }

        if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
            return array_merge($payload, $bulkMeta);
        }

        // Pass 1: strip created_at / updated_at / deleted_at inside nested relations (and deleted_at at root)
        $payload = self::stripNestedTimestamps($payload, true);
        if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
            return array_merge($payload, $bulkMeta);
        }

        // Pass 2: strip top-level timestamps and nested verbose descriptive fields
        unset($payload['created_at'], $payload['updated_at'], $payload['deleted_at']);
        $payload = self::stripNestedKeys($payload, self::NESTED_VERBOSE_KEYS, true);
        if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
            return array_merge($payload, $bulkMeta);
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
        if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
            return array_merge($payload, $bulkMeta);
        }

        // Pass 4: emergency trim of huge array/string fields so frame never breaches Reverb max_message_size
        $payload['_ws_details_omitted'] = true;
        foreach (['export_details', 'description', 'notes', 'motif', 'trucks', 'sections', 'corporals', 'warehouses'] as $heavyKey) {
            if (array_key_exists($heavyKey, $payload)) {
                unset($payload[$heavyKey]);
                if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
                    return array_merge($payload, $bulkMeta);
                }
            }
        }

        foreach ($payload as $key => $val) {
            if (is_array($val) && !in_array($key, [
                'tracking_numbers', 'reception_tracking_number', 'production_tracking_number',
                'shipping_tracking_number', 'inventory_tracking_number', 'transfer_tracking_number',
                'charge_ids', 'shipping_ids', 'production_ids', 'invoice_settlement', 'invoice_settlements',
                'updated_ids', 'changed_fields', 'skipped_invoiced_ids',
            ], true)) {
                unset($payload[$key]);
                if (self::encodedBytes($payload) <= self::MAX_WIRE_BYTES) {
                    return array_merge($payload, $bulkMeta);
                }
            }
        }

        return array_merge($payload, $bulkMeta);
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
}
