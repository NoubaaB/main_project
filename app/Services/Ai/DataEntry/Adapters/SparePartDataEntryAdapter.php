<?php

namespace App\Services\Ai\DataEntry\Adapters;

use App\Exceptions\SparePartConflictException;
use App\Models\AiDataEntryBatch;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Rules\WarehouseStockScopeRule;
use App\Services\Ai\DataEntry\DataEntryAdapterInterface;
use App\Services\SpareParts\SparePartsDomainService;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Domain-aware Data Entry adapter for `spare_parts`.
 *
 * Enforces:
 * - SKU (`reference`) / `barcode` / `oem_reference` uniqueness & duplicate detection
 * - Spare-parts-scoped warehouse check (WarehouseStockScopeRule::SCOPE_SPARE_PARTS)
 * - Category & Supplier FK existence checks
 * - Non-negative stock/price bounds & allowed unit/condition enums
 * - Direct `current_stock` edit block on update (stock changes must use movements)
 * - SoftDelete + catalog snapshot compensation
 */
class SparePartDataEntryAdapter implements DataEntryAdapterInterface
{
    public function __construct(
        private readonly ?SparePartsDomainService $domainService = null
    ) {}

    public function tableName(): string
    {
        return 'spare_parts';
    }

    public function modelName(): string
    {
        return 'SparePart';
    }

    public function moduleKey(): string
    {
        return 'spare_parts';
    }

    public function requiredPermissions(string $operation = 'insert'): array
    {
        return match ($operation) {
            AiDataEntryBatch::OP_UPDATE => ['spare_parts.edit'],
            AiDataEntryBatch::OP_UPSERT => ['spare_parts.create', 'spare_parts.edit'],
            default => ['spare_parts.create'],
        };
    }

    public function requiredMutationPermissions(string $operation = 'insert', int $rowCount = 1): array
    {
        $perms = ['ai.mutations.propose', 'ai.mutations.execute'];

        if ($rowCount > 1) {
            $perms[] = 'ai.mutations.bulk';
        }

        $highImpactThreshold = max(1, (int) config('ai_mutations.high_impact_row_threshold', 10));
        if ($rowCount >= $highImpactThreshold) {
            $perms[] = 'ai.mutations.high_impact';
        }

        return $perms;
    }

    public function allowedOperations(): array
    {
        return [
            AiDataEntryBatch::OP_INSERT,
            AiDataEntryBatch::OP_UPSERT,
            AiDataEntryBatch::OP_UPDATE,
        ];
    }

    public function writableFieldsMetadata(): array
    {
        return [
            'reference' => [
                'type' => 'string',
                'max' => 60,
                'required' => false,
                'unique' => true,
                'aliases' => ['sku', 'ref'],
                'description' => 'Unique SKU reference (auto-generated PR-XXXX if omitted on insert)',
            ],
            'oem_reference' => ['type' => 'string', 'max' => 100, 'required' => false],
            'barcode' => ['type' => 'string', 'max' => 100, 'required' => false],
            'name' => ['type' => 'string', 'max' => 255, 'required' => true],
            'spare_part_category_id' => [
                'type' => 'integer',
                'required' => false,
                'fk' => 'spare_part_categories.id',
                'aliases' => ['category_id', 'category_name'],
            ],
            'supplier_id' => [
                'type' => 'integer',
                'required' => false,
                'fk' => 'suppliers.id',
                'aliases' => ['supplier_name'],
            ],
            'warehouse_id' => [
                'type' => 'integer',
                'required' => false,
                'fk' => 'warehouses.id',
                'scope' => WarehouseStockScopeRule::SCOPE_SPARE_PARTS,
                'aliases' => ['warehouse_name'],
            ],
            'bin_location' => ['type' => 'string', 'max' => 100, 'required' => false],
            'brand' => ['type' => 'string', 'max' => 120, 'required' => false],
            'machine_compatibility' => ['type' => 'string', 'max' => 255, 'required' => false],
            'unit' => ['type' => 'enum', 'required' => false, 'values' => SparePart::UNITS, 'default' => 'pcs'],
            'current_stock' => [
                'type' => 'decimal',
                'required' => false,
                'min' => 0,
                'insert_only' => true,
                'description' => 'Opening stock on insert only (updates must use spare_part_movements)',
            ],
            'min_stock' => ['type' => 'decimal', 'required' => false, 'min' => 0, 'default' => 0],
            'max_stock' => ['type' => 'decimal', 'required' => false, 'min' => 0],
            'unit_price' => ['type' => 'decimal', 'required' => false, 'min' => 0, 'default' => 0],
            'condition' => ['type' => 'enum', 'required' => false, 'values' => SparePart::CONDITIONS, 'default' => 'new'],
            'is_active' => ['type' => 'boolean', 'required' => false, 'default' => true],
            'notes' => ['type' => 'string', 'max' => 2000, 'required' => false],
        ];
    }

    public function uniqueKeyFields(): array
    {
        return ['reference'];
    }

    public function supportsSynthetic(): bool
    {
        return true;
    }

    public function validateAndNormalizeRow(array $row, int $rowNumber, array $context = []): array
    {
        $errors = [];
        $warnings = [];
        $operation = strtolower((string) ($context['operation_type'] ?? AiDataEntryBatch::OP_INSERT));

        $reference = trim((string) ($row['reference'] ?? $row['sku'] ?? $row['ref'] ?? ''));
        $name = trim((string) ($row['name'] ?? ''));

        if ($operation !== AiDataEntryBatch::OP_UPDATE && $name === '') {
            $errors['name'][] = "Row {$rowNumber}: 'name' is required.";
        }
        if ($name !== '' && mb_strlen($name, 'UTF-8') > 255) {
            $errors['name'][] = "Row {$rowNumber}: 'name' exceeds 255 characters.";
        }

        if ($reference !== '' && mb_strlen($reference, 'UTF-8') > 60) {
            $errors['reference'][] = "Row {$rowNumber}: 'reference' exceeds 60 characters.";
        }

        // Reject direct current_stock edits on explicit update
        if ($operation === AiDataEntryBatch::OP_UPDATE && array_key_exists('current_stock', $row) && $row['current_stock'] !== null && $row['current_stock'] !== '') {
            $errors['current_stock'][] = "Row {$rowNumber}: Direct edits to 'current_stock' are prohibited on update; use spare_part_movements.";
        }

        // Resolve Category FK
        $categoryId = $this->resolveCategoryId($row, $rowNumber, $errors);

        // Resolve Supplier FK
        $supplierId = $this->resolveSupplierId($row, $rowNumber, $errors);

        // Resolve & scope-check Warehouse FK
        $warehouseId = $this->resolveWarehouseId($row, $rowNumber, $errors);

        // Unit & condition enums
        $unit = isset($row['unit']) && trim((string) $row['unit']) !== '' ? trim((string) $row['unit']) : 'pcs';
        if (!in_array($unit, SparePart::UNITS, true)) {
            $errors['unit'][] = "Row {$rowNumber}: Invalid unit '{$unit}'. Allowed: " . implode(', ', SparePart::UNITS) . '.';
        }

        $condition = isset($row['condition']) && trim((string) $row['condition']) !== '' ? trim((string) $row['condition']) : 'new';
        if (!in_array($condition, SparePart::CONDITIONS, true)) {
            $errors['condition'][] = "Row {$rowNumber}: Invalid condition '{$condition}'. Allowed: " . implode(', ', SparePart::CONDITIONS) . '.';
        }

        $currentStock = $this->validateNonNegativeNumeric($row['current_stock'] ?? 0, 'current_stock', $rowNumber, $errors, 0.0);
        $minStock = $this->validateNonNegativeNumeric($row['min_stock'] ?? 0, 'min_stock', $rowNumber, $errors, 0.0);
        $maxStock = isset($row['max_stock']) && $row['max_stock'] !== '' && $row['max_stock'] !== null
            ? $this->validateNonNegativeNumeric($row['max_stock'], 'max_stock', $rowNumber, $errors, null)
            : null;
        $unitPrice = $this->validateNonNegativeNumeric($row['unit_price'] ?? 0, 'unit_price', $rowNumber, $errors, 0.0);

        if ($maxStock !== null && $minStock !== null && $maxStock < $minStock) {
            $warnings[] = "Row {$rowNumber}: max_stock ({$maxStock}) is lower than min_stock ({$minStock}).";
        }

        $isActive = true;
        if (array_key_exists('is_active', $row) && $row['is_active'] !== null && $row['is_active'] !== '') {
            $parsedBool = filter_var($row['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedBool === null) {
                $errors['is_active'][] = "Row {$rowNumber}: Invalid boolean for 'is_active'.";
            } else {
                $isActive = $parsedBool;
            }
        }

        if (!empty($errors)) {
            return [
                'valid' => false,
                'normalized' => [],
                'errors' => $errors,
                'warnings' => $warnings,
            ];
        }

        $normalized = [
            'reference' => $reference !== '' ? $reference : null,
            'oem_reference' => $this->nullableTrimmed($row['oem_reference'] ?? null, 100),
            'barcode' => $this->nullableTrimmed($row['barcode'] ?? null, 100),
            'name' => $name,
            'spare_part_category_id' => $categoryId,
            'supplier_id' => $supplierId,
            'warehouse_id' => $warehouseId,
            'bin_location' => $this->nullableTrimmed($row['bin_location'] ?? null, 100),
            'brand' => $this->nullableTrimmed($row['brand'] ?? null, 120),
            'machine_compatibility' => $this->nullableTrimmed($row['machine_compatibility'] ?? null, 255),
            'unit' => $unit,
            'min_stock' => round((float) $minStock, 2),
            'max_stock' => $maxStock !== null ? round((float) $maxStock, 2) : null,
            'unit_price' => round((float) $unitPrice, 2),
            'condition' => $condition,
            'is_active' => $isActive,
            'notes' => $this->nullableTrimmed($row['notes'] ?? null, 2000),
        ];

        if ($operation !== AiDataEntryBatch::OP_UPDATE) {
            $normalized['current_stock'] = round((float) $currentStock, 2);
        }

        return [
            'valid' => true,
            'normalized' => $normalized,
            'errors' => [],
            'warnings' => $warnings,
        ];
    }

    public function findDuplicate(array $normalized, array $context = []): ?Model
    {
        $reference = trim((string) ($normalized['reference'] ?? ''));
        if ($reference !== '') {
            $byRef = SparePart::query()
                ->whereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($reference, 'UTF-8')])
                ->first();
            if ($byRef) {
                return $byRef;
            }
        }

        $barcode = trim((string) ($normalized['barcode'] ?? ''));
        if ($barcode !== '') {
            $byBarcode = SparePart::query()
                ->whereNotNull('barcode')
                ->whereRaw('LOWER(TRIM(barcode)) = ?', [mb_strtolower($barcode, 'UTF-8')])
                ->first();
            if ($byBarcode) {
                return $byBarcode;
            }
        }

        $oem = trim((string) ($normalized['oem_reference'] ?? ''));
        if ($oem !== '') {
            $byOem = SparePart::query()
                ->whereNotNull('oem_reference')
                ->whereRaw('LOWER(TRIM(oem_reference)) = ?', [mb_strtolower($oem, 'UTF-8')])
                ->first();
            if ($byOem) {
                return $byOem;
            }
        }

        $name = trim((string) ($normalized['name'] ?? ''));
        if ($name !== '') {
            $q = SparePart::query()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name, 'UTF-8')]);
            if (!empty($normalized['spare_part_category_id'])) {
                $q->where('spare_part_category_id', (int) $normalized['spare_part_category_id']);
            } else {
                $q->whereNull('spare_part_category_id');
            }
            if (!empty($normalized['warehouse_id'])) {
                $q->where('warehouse_id', (int) $normalized['warehouse_id']);
            } else {
                $q->whereNull('warehouse_id');
            }

            return $q->first();
        }

        return null;
    }

    public function insertRow(array $normalized, array $context = []): Model
    {
        $actor = $this->resolveActor($context);
        $svc = $this->domainService ?? app(SparePartsDomainService::class);

        if ($actor !== null) {
            $result = $svc->createPart($normalized, $actor, [
                'suppress_broadcast' => true,
                'enforce_duplicate_guard' => false,
                'use_transaction' => false,
            ]);

            return $result['spare_part'];
        }

        $payload = $normalized;
        if (empty($payload['reference'])) {
            $payload['reference'] = SparePart::generateNextReference();
        }

        $part = SparePart::create($payload);
        $initialStock = (float) ($payload['current_stock'] ?? 0);
        if ($initialStock > 0) {
            $today = now()->toDateString();
            SparePartMovement::create([
                'reference' => SparePartMovement::generateNextReference('stock_in', $today),
                'spare_part_id' => $part->id,
                'type' => 'stock_in',
                'quantity' => $initialStock,
                'quantity_delta' => $initialStock,
                'stock_before' => 0.0,
                'stock_after' => $initialStock,
                'unit_cost' => (float) ($payload['unit_price'] ?? 0),
                'total_cost' => round($initialStock * (float) ($payload['unit_price'] ?? 0), 2),
                'date' => $today,
                'supplier_id' => $part->supplier_id,
                'reason' => 'Initial stock',
            ]);
        }

        return $part;
    }

    public function updateRow(Model $existing, array $normalized, array $context = []): Model
    {
        /** @var SparePart $existing */
        $updatePayload = array_intersect_key(
            $normalized,
            array_flip(SparePartsDomainService::CATALOG_UPDATE_ALLOWLIST)
        );
        if (empty($updatePayload['reference'])) {
            $updatePayload['reference'] = $existing->reference;
        }
        if (($updatePayload['name'] ?? '') === '') {
            unset($updatePayload['name']);
        }

        $actor = $this->resolveActor($context);
        $svc = $this->domainService ?? app(SparePartsDomainService::class);

        if ($actor !== null) {
            $result = $svc->updatePart($existing, $updatePayload, $actor, [
                'suppress_broadcast' => true,
                'strict_allowlist' => false,
                'use_transaction' => false,
            ]);

            return $result['spare_part'];
        }

        $existing->fill($updatePayload);
        $existing->save();

        return $existing->fresh() ?? $existing;
    }

    public function captureBeforeSnapshot(Model $existing): array
    {
        /** @var SparePart $existing */
        $before = [];
        foreach (SparePartsDomainService::CATALOG_UPDATE_ALLOWLIST as $field) {
            $before[$field] = $this->normalizeSnapshotAttribute($field, $existing->getAttribute($field));
        }

        return [
            'id' => (int) $existing->id,
            'before' => $before,
        ];
    }

    public function computeRecordFingerprint(Model $record): string
    {
        /** @var SparePart $record */
        $snap = $this->captureBeforeSnapshot($record);
        $fields = $snap['before'];
        $fields['current_stock'] = round((float) ($record->getAttribute('current_stock') ?? 0), 2);

        $payload = [
            'table' => $this->tableName(),
            'id' => (int) $record->getKey(),
            'fields' => $fields,
            'updated_at' => $this->formatTimestampIso($record->getAttribute('updated_at')),
            'deleted_at' => $this->formatTimestampIso($record->getAttribute('deleted_at')),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function captureInsertedVersion(Model $created, string $batchUuid): array
    {
        /** @var SparePart $fresh */
        $fresh = $created->fresh() ?? $created;

        return [
            'kind' => 'inserted',
            'id' => (int) $fresh->getKey(),
            'batch_uuid' => $batchUuid,
            'initial_stock' => round((float) ($fresh->current_stock ?? 0), 2),
            'after_updated_at' => $this->formatTimestampIso($fresh->getAttribute('updated_at')),
            'after_fingerprint' => $this->computeRecordFingerprint($fresh),
        ];
    }

    public function captureUpdateCompensation(array $beforeSnapshot, Model $updated, string $batchUuid): array
    {
        $fresh = $updated->fresh() ?? $updated;
        $before = is_array($beforeSnapshot['before'] ?? null) ? $beforeSnapshot['before'] : [];
        $afterState = $this->captureBeforeSnapshot($fresh)['before'];

        $changedFields = [];
        $afterValues = [];
        foreach ($before as $field => $beforeVal) {
            $afterVal = $afterState[$field] ?? null;
            if (!$this->valuesEqual($beforeVal, $afterVal)) {
                $changedFields[] = (string) $field;
                $afterValues[(string) $field] = $afterVal;
            }
        }

        return [
            'kind' => 'updated',
            'id' => (int) ($beforeSnapshot['id'] ?? $fresh->getKey()),
            'batch_uuid' => $batchUuid,
            'before' => $before,
            'changed_fields' => $changedFields,
            'after_values' => $afterValues,
            'after_updated_at' => $this->formatTimestampIso($fresh->getAttribute('updated_at')),
            'after_fingerprint' => $this->computeRecordFingerprint($fresh),
        ];
    }

    public function compensateInsertedIds(array $ids, array $insertedMetaById = [], array $context = []): array
    {
        $reverted = 0;
        $skipped = [];
        $conflicts = [];
        $records = [];
        $errors = [];

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($v) => $v > 0)));
        if (empty($cleanIds)) {
            return [
                'reverted_count' => 0,
                'skipped_ids' => [],
                'conflicts' => [],
                'records' => [],
                'errors' => [],
            ];
        }

        $parts = SparePart::withTrashed()
            ->whereIn('id', $cleanIds)
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (SparePart $p): int => (int) $p->id);

        $expectedBatchUuid = isset($context['batch_uuid']) ? (string) $context['batch_uuid'] : null;

        foreach ($cleanIds as $id) {
            /** @var SparePart|null $part */
            $part = $parts->get($id);
            if (!$part || $part->trashed()) {
                $skipped[] = $id;
                $records[] = [
                    'id' => $id,
                    'kind' => 'inserted',
                    'status' => 'skipped',
                    'reason' => $part ? 'already_deleted' : 'not_found',
                ];
                continue;
            }

            $meta = is_array($insertedMetaById[$id] ?? null) ? $insertedMetaById[$id] : null;
            if ($meta !== null && $expectedBatchUuid !== null && !empty($meta['batch_uuid']) && (string) $meta['batch_uuid'] !== $expectedBatchUuid) {
                $msg = "Skipped rollback of SparePart #{$id} ({$part->reference}): record belongs to a different batch.";
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'batch_scope_mismatch', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'batch_scope_mismatch'];
                continue;
            }

            // Block rollback if non-opening movements or invoiced movements exist
            $hasExternalMovements = SparePartMovement::where('spare_part_id', $part->id)
                ->where(function ($q) {
                    $q->where('reason', '!=', 'Initial stock')
                        ->orWhereNull('reason');
                })
                ->exists();

            if ($hasExternalMovements) {
                $msg = "Skipped rollback of SparePart #{$part->id} ({$part->reference}): subsequent stock movements exist.";
                $skipped[] = (int) $part->id;
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'external_stock_movements', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'external_stock_movements'];
                continue;
            }

            $openingMovements = SparePartMovement::where('spare_part_id', $part->id)
                ->where('reason', 'Initial stock')
                ->lockForUpdate()
                ->get();

            if ($openingMovements->count() > 1) {
                $msg = "Skipped rollback of SparePart #{$part->id} ({$part->reference}): multiple stock movements detected.";
                $skipped[] = $id;
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'external_stock_movements', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'external_stock_movements'];
                continue;
            }

            $expectedInitialStock = $meta !== null && array_key_exists('initial_stock', $meta)
                ? round((float) $meta['initial_stock'], 2)
                : round((float) $openingMovements->sum('quantity_delta'), 2);

            if (abs(round((float) ($part->current_stock ?? 0), 2) - $expectedInitialStock) > 0.0001) {
                $msg = "Refused rollback of SparePart #{$part->id} ({$part->reference}): current_stock drifted after batch insertion.";
                $skipped[] = $id;
                $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'current_stock_drift', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'current_stock_drift'];
                continue;
            }

            if ($meta !== null && !empty($meta['after_fingerprint'])) {
                $liveFingerprint = $this->computeRecordFingerprint($part);
                if (!hash_equals((string) $meta['after_fingerprint'], $liveFingerprint)) {
                    $msg = "Refused rollback of SparePart #{$part->id} ({$part->reference}): record was modified after batch insertion.";
                    $conflicts[] = ['id' => $id, 'kind' => 'inserted', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            SparePartMovement::where('spare_part_id', $part->id)->delete();
            $part->delete();
            $reverted++;
            $records[] = ['id' => $id, 'kind' => 'inserted', 'status' => 'reverted'];
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'conflicts' => $conflicts,
            'records' => $records,
            'errors' => $errors,
        ];
    }

    public function compensateUpdatedSnapshots(array $snapshots, array $context = []): array
    {
        $reverted = 0;
        $skipped = [];
        $conflicts = [];
        $records = [];
        $errors = [];

        $actor = $this->resolveActor($context);
        $svc = $this->domainService ?? app(SparePartsDomainService::class);
        $expectedBatchUuid = isset($context['batch_uuid']) ? (string) $context['batch_uuid'] : null;

        foreach ($snapshots as $snap) {
            if (!is_array($snap) || (($snap['kind'] ?? 'updated') !== 'updated')) {
                continue;
            }

            $id = (int) ($snap['id'] ?? 0);
            $before = is_array($snap['before'] ?? null) ? $snap['before'] : null;
            if ($id <= 0 || $before === null) {
                continue;
            }

            if ($expectedBatchUuid !== null && !empty($snap['batch_uuid']) && (string) $snap['batch_uuid'] !== $expectedBatchUuid) {
                $msg = "Skipped restoring SparePart #{$id}: snapshot belongs to a different batch.";
                $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'batch_scope_mismatch', 'message' => $msg];
                $errors[] = $msg;
                $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'batch_scope_mismatch'];
                continue;
            }

            /** @var SparePart|null $part */
            $part = SparePart::withTrashed()->whereKey($id)->lockForUpdate()->first();
            if (!$part || $part->trashed()) {
                $skipped[] = $id;
                $records[] = [
                    'id' => $id,
                    'kind' => 'updated',
                    'status' => 'skipped',
                    'reason' => $part ? 'already_deleted' : 'not_found',
                ];
                continue;
            }

            if (!empty($snap['after_fingerprint'])) {
                $liveFingerprint = $this->computeRecordFingerprint($part);
                if (!hash_equals((string) $snap['after_fingerprint'], $liveFingerprint)) {
                    $msg = "Refused restoring SparePart #{$id} ({$part->reference}): record was modified by another process after batch update.";
                    $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            if (!empty($snap['after_values']) && is_array($snap['after_values'])) {
                $liveState = $this->captureBeforeSnapshot($part)['before'];
                $valuesMismatch = false;
                foreach ($snap['after_values'] as $k => $expectedAfterVal) {
                    if (!$this->valuesEqual($liveState[$k] ?? null, $expectedAfterVal)) {
                        $valuesMismatch = true;
                        break;
                    }
                }
                if ($valuesMismatch) {
                    $msg = "Refused restoring SparePart #{$id} ({$part->reference}): live values no longer match batch after_values.";
                    $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'concurrent_modification', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'concurrent_modification'];
                    continue;
                }
            }

            $fieldsToRestore = (!empty($snap['changed_fields']) && is_array($snap['changed_fields']))
                ? array_values(array_intersect(SparePartsDomainService::CATALOG_UPDATE_ALLOWLIST, array_map('strval', $snap['changed_fields'])))
                : array_values(array_intersect(SparePartsDomainService::CATALOG_UPDATE_ALLOWLIST, array_keys($before)));

            $safeBefore = [];
            foreach ($fieldsToRestore as $field) {
                if (array_key_exists($field, $before)) {
                    $safeBefore[$field] = $before[$field];
                }
            }

            if (!empty($safeBefore)) {
                try {
                    if ($actor !== null) {
                        $svc->updatePart($part, $safeBefore, $actor, [
                            'suppress_broadcast' => true,
                            'strict_allowlist' => false,
                            'use_transaction' => false,
                        ]);
                    } else {
                        $part->fill($safeBefore);
                        $part->save();
                    }
                } catch (ValidationException|SparePartConflictException $e) {
                    $msg = "Refused restoring SparePart #{$id} ({$part->reference}): " . $e->getMessage();
                    $conflicts[] = ['id' => $id, 'kind' => 'updated', 'reason' => 'domain_rule_violation', 'message' => $msg];
                    $errors[] = $msg;
                    $records[] = ['id' => $id, 'kind' => 'updated', 'status' => 'conflict', 'reason' => 'domain_rule_violation'];
                    continue;
                }
            }

            $reverted++;
            $records[] = [
                'id' => $id,
                'kind' => 'updated',
                'status' => 'reverted',
                'restored_fields' => array_keys($safeBefore),
            ];
        }

        return [
            'reverted_count' => $reverted,
            'skipped_ids' => $skipped,
            'conflicts' => $conflicts,
            'records' => $records,
            'errors' => $errors,
        ];
    }

    private function normalizeSnapshotAttribute(string $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($field) {
            'spare_part_category_id', 'supplier_id', 'warehouse_id' => (int) $value,
            'min_stock', 'max_stock', 'unit_price' => round((float) $value, 2),
            'is_active' => (bool) $value,
            default => (string) $value,
        };
    }

    private function formatTimestampIso(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->utc()->setMicrosecond(0)->toIso8601String();
        }
        if ($value !== null && trim((string) $value) !== '') {
            try {
                return Carbon::parse((string) $value)->utc()->setMicrosecond(0)->toIso8601String();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return abs((float) $a - (float) $b) < 0.0001;
        }

        return $a === $b;
    }

    private function resolveActor(array $context): ?User
    {
        if (($context['actor'] ?? null) instanceof User) {
            return $context['actor'];
        }
        if (!empty($context['user_id'])) {
            $u = User::find((int) $context['user_id']);
            if ($u) {
                return $u;
            }
        }
        $auth = Auth::user();

        return $auth instanceof User ? $auth : null;
    }

    private function resolveCategoryId(array $row, int $rowNumber, array &$errors): ?int
    {
        $rawId = $row['spare_part_category_id'] ?? $row['category_id'] ?? null;
        if ($rawId !== null && $rawId !== '') {
            if (!is_numeric($rawId) || (int) $rawId <= 0) {
                $errors['spare_part_category_id'][] = "Row {$rowNumber}: spare_part_category_id must be a positive integer.";
                return null;
            }
            $cat = SparePartCategory::whereNull('deleted_at')->find((int) $rawId);
            if (!$cat) {
                $errors['spare_part_category_id'][] = "Row {$rowNumber}: SparePartCategory #{$rawId} does not exist.";
                return null;
            }
            return (int) $cat->id;
        }

        $catName = trim((string) ($row['category_name'] ?? ''));
        if ($catName !== '') {
            $lower = mb_strtolower($catName, 'UTF-8');
            $cat = SparePartCategory::whereNull('deleted_at')
                ->where(function ($q) use ($lower) {
                    $q->whereRaw('LOWER(TRIM(name)) = ?', [$lower])
                        ->orWhereRaw('LOWER(TRIM(name_fr)) = ?', [$lower])
                        ->orWhereRaw('LOWER(TRIM(name_en)) = ?', [$lower])
                        ->orWhereRaw('LOWER(TRIM(code)) = ?', [$lower]);
                })
                ->first();
            if (!$cat) {
                $errors['spare_part_category_id'][] = "Row {$rowNumber}: SparePartCategory '{$catName}' not found.";
                return null;
            }
            return (int) $cat->id;
        }

        return null;
    }

    private function resolveSupplierId(array $row, int $rowNumber, array &$errors): ?int
    {
        $rawId = $row['supplier_id'] ?? null;
        if ($rawId !== null && $rawId !== '') {
            if (!is_numeric($rawId) || (int) $rawId <= 0) {
                $errors['supplier_id'][] = "Row {$rowNumber}: supplier_id must be a positive integer.";
                return null;
            }
            $sup = Supplier::whereNull('deleted_at')->find((int) $rawId);
            if (!$sup) {
                $errors['supplier_id'][] = "Row {$rowNumber}: Supplier #{$rawId} does not exist.";
                return null;
            }
            return (int) $sup->id;
        }

        $supName = trim((string) ($row['supplier_name'] ?? ''));
        if ($supName !== '') {
            $sup = Supplier::whereNull('deleted_at')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($supName, 'UTF-8')])
                ->first();
            if (!$sup) {
                $errors['supplier_id'][] = "Row {$rowNumber}: Supplier '{$supName}' not found.";
                return null;
            }
            return (int) $sup->id;
        }

        return null;
    }

    private function resolveWarehouseId(array $row, int $rowNumber, array &$errors): ?int
    {
        $rawId = $row['warehouse_id'] ?? null;
        $warehouse = null;

        if ($rawId !== null && $rawId !== '') {
            if (!is_numeric($rawId) || (int) $rawId <= 0) {
                $errors['warehouse_id'][] = "Row {$rowNumber}: warehouse_id must be a positive integer.";
                return null;
            }
            $warehouse = Warehouse::whereNull('deleted_at')->find((int) $rawId);
            if (!$warehouse) {
                $errors['warehouse_id'][] = "Row {$rowNumber}: Warehouse #{$rawId} does not exist.";
                return null;
            }
        } else {
            $whName = trim((string) ($row['warehouse_name'] ?? ''));
            if ($whName !== '') {
                $warehouse = Warehouse::whereNull('deleted_at')
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($whName, 'UTF-8')])
                    ->first();
                if (!$warehouse) {
                    $errors['warehouse_id'][] = "Row {$rowNumber}: Warehouse '{$whName}' not found.";
                    return null;
                }
            }
        }

        if ($warehouse === null) {
            return null;
        }

        if (!$warehouse->isSparePartsStock()) {
            $errors['warehouse_id'][] = "Row {$rowNumber}: Warehouse '{$warehouse->name}' is not a Spare Parts storekeeper warehouse (stock_type='spare_parts').";
            return null;
        }

        return (int) $warehouse->id;
    }

    private function validateNonNegativeNumeric(
        mixed $raw,
        string $field,
        int $rowNumber,
        array &$errors,
        ?float $default
    ): ?float {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (!is_numeric($raw)) {
            $errors[$field][] = "Row {$rowNumber}: '{$field}' must be numeric.";
            return $default;
        }
        $val = (float) $raw;
        if (!is_finite($val) || $val < 0) {
            $errors[$field][] = "Row {$rowNumber}: '{$field}' must be >= 0.";
            return $default;
        }

        return $val;
    }

    private function nullableTrimmed(mixed $raw, int $max): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }

        return mb_substr($s, 0, $max, 'UTF-8');
    }
}
