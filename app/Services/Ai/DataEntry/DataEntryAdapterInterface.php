<?php

namespace App\Services\Ai\DataEntry;

use Illuminate\Database\Eloquent\Model;

/**
 * Contract for allowlisted AI Data Entry table adapters.
 *
 * Every adapter enforces strict schema validation, domain invariants,
 * duplicate lookup, soft-delete/snapshot compensation, and RBAC metadata.
 */
interface DataEntryAdapterInterface
{
    /**
     * Target database table name.
     */
    public function tableName(): string;

    /**
     * Canonical PascalCase Eloquent model basename used for ModelChanged real-time sync.
     */
    public function modelName(): string;

    /**
     * Domain module key for authorization and audit attribution.
     */
    public function moduleKey(): string;

    /**
     * ERP module permissions required (OR semantics within the returned list).
     *
     * @return array<int, string>
     */
    public function requiredPermissions(string $operation = 'insert'): array;

    /**
     * Explicit opt-in AI mutation permissions required (AND semantics).
     *
     * @return array<int, string>
     */
    public function requiredMutationPermissions(string $operation = 'insert', int $rowCount = 1): array;

    /**
     * Supported data-entry operations for this table (subset of: insert, upsert, update).
     *
     * @return array<int, string>
     */
    public function allowedOperations(): array;

    /**
     * Allowlisted writable fields with type, nullability, and validation hints.
     *
     * @return array<string, array<string, mixed>>
     */
    public function writableFieldsMetadata(): array;

    /**
     * Fields that uniquely identify a logical record for duplicate detection.
     *
     * @return array<int, string>
     */
    public function uniqueKeyFields(): array;

    /**
     * Whether synthetic test data generation is supported for this table (never in production).
     */
    public function supportsSynthetic(): bool;

    /**
     * Validate and normalize a single raw input row against schema + domain rules.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $context
     * @return array{
     *   valid: bool,
     *   normalized: array<string, mixed>,
     *   errors: array<string, array<int, string>>,
     *   warnings?: array<int, string>
     * }
     */
    public function validateAndNormalizeRow(array $row, int $rowNumber, array $context = []): array;

    /**
     * Locate an existing active record matching the normalized row's duplicate key.
     *
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $context
     */
    public function findDuplicate(array $normalized, array $context = []): ?Model;

    /**
     * Persist a newly validated and normalized row.
     *
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $context
     */
    public function insertRow(array $normalized, array $context = []): Model;

    /**
     * Update an existing record using allowlisted normalized fields.
     *
     * @param array<string, mixed> $normalized
     * @param array<string, mixed> $context
     */
    public function updateRow(Model $existing, array $normalized, array $context = []): Model;

    /**
     * Capture a compensation snapshot of the record before an update.
     *
     * @return array<string, mixed>
     */
    public function captureBeforeSnapshot(Model $existing): array;

    /**
     * Compute a deterministic SHA-256 fingerprint over relevant writable fields and updated_at.
     */
    public function computeRecordFingerprint(Model $record): string;

    /**
     * Capture optimistic version metadata for a newly inserted record scoped to a batch.
     *
     * @return array<string, mixed>
     */
    public function captureInsertedVersion(Model $created, string $batchUuid): array;

    /**
     * Capture batch-scoped update compensation metadata (changed fields, after values, fingerprint).
     *
     * @param array<string, mixed> $beforeSnapshot
     * @return array<string, mixed>
     */
    public function captureUpdateCompensation(array $beforeSnapshot, Model $updated, string $batchUuid): array;

    /**
     * Compensate inserted rows via SoftDelete (never hard delete).
     *
     * @param array<int, int|string> $ids
     * @param array<int|string, array<string, mixed>> $insertedMetaById
     * @param array<string, mixed> $context
     * @return array{
     *   reverted_count: int,
     *   skipped_ids: array<int, int|string>,
     *   conflicts: array<int, array<string, mixed>>,
     *   records: array<int, array<string, mixed>>,
     *   errors: array<int, string>
     * }
     */
    public function compensateInsertedIds(array $ids, array $insertedMetaById = [], array $context = []): array;

    /**
     * Compensate updated rows by restoring prior values from before-snapshots.
     *
     * @param array<int, array<string, mixed>> $snapshots
     * @param array<string, mixed> $context
     * @return array{
     *   reverted_count: int,
     *   skipped_ids: array<int, int|string>,
     *   conflicts: array<int, array<string, mixed>>,
     *   records: array<int, array<string, mixed>>,
     *   errors: array<int, string>
     * }
     */
    public function compensateUpdatedSnapshots(array $snapshots, array $context = []): array;
}
