<?php

namespace App\Services\Ai\DataEntry;

use App\Models\AiAttachment;
use App\Models\AiDataEntryBatch;
use App\Models\AiDataEntryChunk;
use App\Models\AiMutationProposal;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\DataEntryMutationCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Streaming, bounded-memory Proposal Builder for the Stage 5A AI Data Entry Engine.
 *
 * Accepts inline chat rows, uploaded/attached CSV/Excel/ODS spreadsheets, or explicitly
 * labeled non-production synthetic test data generators. Validates schema/FKs/domain rules
 * via `DataEntryTableRegistry`, stages chunk payloads on private local disk (never bloating
 * `ai_mutation_proposals.normalized_payload`), creates `AiDataEntryBatch` + `AiDataEntryChunk`,
 * and stages a hash-bound `AiMutationProposal` awaiting single-step operator confirmation.
 */
class AiDataEntryProposalBuilder
{
    public function __construct(
        private DataEntryTableRegistry $tableRegistry,
        private AiDataEntryImportParser $importParser,
        private AiMutationProposalService $proposalService,
        private AiMutationPermissionGuard $guard,
        private AiMutationAuditService $auditService
    ) {}

    /**
     * Validate, stage on private disk, and create an awaiting_confirmation proposal + batch.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $context
     */
    public function propose(
        User $user,
        array $input,
        ?Request $request = null,
        array $context = []
    ): AiMutationProposal {
        $targetTable = strtolower(trim((string) ($input['target_table'] ?? $input['table'] ?? '')));
        $operationType = strtolower(trim((string) ($input['operation_type'] ?? $input['operation'] ?? AiDataEntryBatch::OP_INSERT)));
        $duplicatePolicy = strtolower(trim((string) ($input['duplicate_policy'] ?? AiDataEntryBatch::DUPLICATE_REJECT)));
        $requestedSource = strtolower(trim((string) ($input['source_type'] ?? '')));

        if (!$this->guard->isKillSwitchEnabled()) {
            $this->auditService->record('kill_switch_blocked', $user, [
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => 'AI mutations are disabled by the global kill switch.',
                'request' => $request,
            ]);
            throw new HttpException(423, 'AI mutations are disabled by the global kill switch.', null, [], 423);
        }

        if ($this->guard->isProhibitedOperation($operationType) || $this->tableRegistry->isProhibitedOperation($operationType)) {
            $this->recordScopeViolation(
                $user,
                "Operation '{$operationType}' is strictly prohibited in AI Data Entry.",
                $request,
                'prohibited_operation_blocked'
            );
            throw new InvalidArgumentException("Operation '{$operationType}' is strictly prohibited in AI Data Entry.");
        }

        if ($targetTable === '' || $this->tableRegistry->isExplicitlyDenied($targetTable) || !$this->tableRegistry->isAllowlisted($targetTable)) {
            $this->recordScopeViolation(
                $user,
                "Table '{$targetTable}' is not allowlisted or is strictly protected from AI Data Entry.",
                $request
            );
            throw new InvalidArgumentException("Table '{$targetTable}' is not allowlisted for AI Data Entry.");
        }

        $adapter = $this->tableRegistry->resolve($targetTable);

        if (!in_array($operationType, $adapter->allowedOperations(), true)) {
            throw ValidationException::withMessages([
                'operation_type' => [
                    "Operation '{$operationType}' is not allowed on '{$targetTable}'. Allowed: "
                    . implode(', ', $adapter->allowedOperations()) . '.',
                ],
            ]);
        }

        if (!in_array($duplicatePolicy, AiDataEntryBatch::ALLOWED_DUPLICATE_POLICIES, true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => [
                    "Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: "
                    . implode(', ', AiDataEntryBatch::ALLOWED_DUPLICATE_POLICIES) . '.',
                ],
            ]);
        }

        $isSynthetic = !empty($input['is_synthetic'])
            || $requestedSource === AiDataEntryBatch::SOURCE_SYNTHETIC
            || (!empty($input['generator']) && is_array($input['generator']));

        if ($isSynthetic && app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)) {
            $this->recordScopeViolation(
                $user,
                'Synthetic test data generation is strictly disabled in production environments.',
                $request
            );
            throw new HttpException(403, 'Synthetic test data generation is strictly disabled in production environments.', null, [], 403);
        }

        // Pre-check base proposal permissions (ai.mutations.propose + domain table permissions)
        $this->assertCanProposeTable($user, $targetTable, $operationType, 1, $request);

        $stagingDisk = (string) config('ai_mutations.data_entry.staging_disk', 'local');
        $stagingBaseDir = trim((string) config('ai_mutations.data_entry.staging_directory', 'private/ai_data_entry_batches'), '/');
        $chunkSize = max(1, (int) config('ai_mutations.data_entry.chunk_size', 100));
        $previewLimit = max(1, (int) config('ai_mutations.data_entry.preview_rows', 20));
        $maxBulkItems = max(0, (int) config('ai_mutations.data_entry.max_bulk_items', 0)); // 0 or negative = unlimited

        $batchUuid = (string) Str::uuid();
        $batchDir = "{$stagingBaseDir}/{$batchUuid}";

        $sourceType = AiDataEntryBatch::SOURCE_MANUAL;
        $syntheticLabel = null;
        $warnings = [];
        $defaults = is_array($input['defaults'] ?? null) ? $input['defaults'] : [];
        $columnMapping = is_array($input['column_mapping'] ?? null) ? $input['column_mapping'] : [];
        $sheetName = isset($input['sheet']) ? (string) $input['sheet'] : null;

        $totalRows = 0;
        $validRows = 0;
        $invalidRows = 0;
        $potentialInserts = 0;
        $potentialUpdates = 0;
        $potentialSkips = 0;

        $previewSample = [];
        $validationErrors = [];
        $seenUniqueKeys = [];
        $chunkBuffer = [];
        $chunkMetaList = [];
        $chunkIndex = 0;
        $chunkStartRow = 1;

        $adapterContext = [
            'actor' => $user,
            'user_id' => (int) $user->id,
            'operation_type' => $operationType,
            'duplicate_policy' => $duplicatePolicy,
        ];

        $flushChunk = function () use (
            &$chunkBuffer,
            &$chunkMetaList,
            &$chunkIndex,
            &$chunkStartRow,
            $stagingDisk,
            $batchDir
        ): void {
            if (empty($chunkBuffer)) {
                return;
            }

            $chunkPath = "{$batchDir}/chunk_{$chunkIndex}.json";
            $json = json_encode($chunkBuffer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            Storage::disk($stagingDisk)->put($chunkPath, $json);

            $rowCount = count($chunkBuffer);
            $firstRowNum = (int) ($chunkBuffer[0]['row_number'] ?? $chunkStartRow);
            $lastRowNum = (int) ($chunkBuffer[$rowCount - 1]['row_number'] ?? ($firstRowNum + $rowCount - 1));

            $chunkMetaList[] = [
                'chunk_index' => $chunkIndex,
                'start_row' => $firstRowNum,
                'end_row' => $lastRowNum,
                'row_count' => $rowCount,
                'checksum' => hash('sha256', $json),
                'payload_length' => strlen($json),
                'chunk_payload_path' => $chunkPath,
            ];

            $chunkIndex++;
            $chunkStartRow = $lastRowNum + 1;
            $chunkBuffer = [];
        };

        $processRow = function (array $rawRow) use (
            &$totalRows,
            &$validRows,
            &$invalidRows,
            &$potentialInserts,
            &$potentialUpdates,
            &$potentialSkips,
            &$previewSample,
            &$validationErrors,
            &$seenUniqueKeys,
            &$warnings,
            &$chunkBuffer,
            $maxBulkItems,
            $defaults,
            $adapter,
            $adapterContext,
            $operationType,
            $duplicatePolicy,
            $previewLimit,
            $chunkSize,
            $flushChunk
        ): void {
            $totalRows++;
            if ($maxBulkItems > 0 && $totalRows > $maxBulkItems) {
                throw ValidationException::withMessages([
                    'rows' => ["Data entry batch cannot exceed configured cap of {$maxBulkItems} rows."],
                ]);
            }

            $mergedRow = !empty($defaults) ? array_merge($defaults, $rawRow) : $rawRow;
            $result = $adapter->validateAndNormalizeRow($mergedRow, $totalRows, $adapterContext);

            $rowErrors = is_array($result['errors'] ?? null) ? $result['errors'] : [];
            $rowWarnings = is_array($result['warnings'] ?? null) ? $result['warnings'] : [];
            foreach ($rowWarnings as $w) {
                if (count($warnings) < 30 && is_string($w) && $w !== '' && !in_array($w, $warnings, true)) {
                    $warnings[] = $w;
                }
            }

            $isValid = !empty($result['valid']);
            $normalized = is_array($result['normalized'] ?? null) ? $result['normalized'] : [];

            if ($isValid) {
                $uniqueKeyHash = $this->buildUniqueKeyFingerprint($adapter->uniqueKeyFields(), $normalized);
                $inBatchDup = $uniqueKeyHash !== null && isset($seenUniqueKeys[$uniqueKeyHash]);
                $existingDb = $adapter->findDuplicate($normalized, $adapterContext);

                if ($uniqueKeyHash !== null) {
                    $seenUniqueKeys[$uniqueKeyHash] = true;
                }

                if ($operationType === AiDataEntryBatch::OP_UPDATE) {
                    if ($existingDb === null) {
                        if ($duplicatePolicy === AiDataEntryBatch::DUPLICATE_SKIP) {
                            $potentialSkips++;
                        } else {
                            $isValid = false;
                            $rowErrors['record'][] = "Row {$totalRows}: Target record not found for update.";
                        }
                    } else {
                        $potentialUpdates++;
                    }
                } elseif ($existingDb !== null || $inBatchDup) {
                    if ($duplicatePolicy === AiDataEntryBatch::DUPLICATE_REJECT && $operationType === AiDataEntryBatch::OP_INSERT) {
                        $isValid = false;
                        $rowErrors['duplicate'][] = $inBatchDup
                            ? "Row {$totalRows}: Duplicate unique key within this batch."
                            : "Row {$totalRows}: Duplicate record already exists in '{$adapter->tableName()}'.";
                    } elseif ($duplicatePolicy === AiDataEntryBatch::DUPLICATE_SKIP && $operationType === AiDataEntryBatch::OP_INSERT) {
                        $potentialSkips++;
                    } else {
                        $potentialUpdates++;
                    }
                } else {
                    $potentialInserts++;
                }
            }

            if ($isValid) {
                $validRows++;
                $chunkBuffer[] = [
                    'row_number' => $totalRows,
                    'data' => $normalized,
                ];

                if (count($chunkBuffer) >= $chunkSize) {
                    $flushChunk();
                }
            } else {
                $invalidRows++;
                if (count($validationErrors) < 50) {
                    $validationErrors[] = [
                        'row_number' => $totalRows,
                        'errors' => $this->flattenRowErrors($rowErrors),
                    ];
                }
            }

            if (count($previewSample) < $previewLimit) {
                $previewSample[] = [
                    'row_number' => $totalRows,
                    'values' => $isValid ? $normalized : $this->sanitizePreviewRow($mergedRow),
                    'valid' => $isValid,
                    'errors' => $this->flattenRowErrors($rowErrors),
                ];
            }
        };

        try {
            if (!empty($input['uploaded_file']) && $input['uploaded_file'] instanceof UploadedFile) {
                /** @var UploadedFile $file */
                $file = $input['uploaded_file'];
                $ext = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));
                $sourceType = $ext === 'csv' ? AiDataEntryBatch::SOURCE_CSV : AiDataEntryBatch::SOURCE_EXCEL;
                $realPath = $file->getRealPath();
                if (!$realPath || !is_file($realPath)) {
                    throw new InvalidArgumentException('Uploaded file could not be read on server.');
                }

                $meta = $this->importParser->streamRowsFromPath($realPath, $ext, function (array $row) use ($processRow): void {
                    $processRow($row);
                }, [
                    'column_mapping' => $columnMapping,
                    'sheet' => $sheetName,
                ]);
                $warnings = array_values(array_unique(array_merge($warnings, $meta['warnings'] ?? [])));
            } elseif (!empty($input['attachment_uuid'])) {
                $attUuid = trim((string) $input['attachment_uuid']);
                /** @var AiAttachment|null $attachment */
                $attachment = AiAttachment::forUser($user)->ready()->where('uuid', $attUuid)->first();
                if (!$attachment) {
                    throw new InvalidArgumentException("Attachment '{$attUuid}' was not found or is not accessible.");
                }

                $disk = (string) ($attachment->storage_disk ?: 'local');
                $path = Storage::disk($disk)->path((string) $attachment->storage_path);
                if (!is_file($path)) {
                    throw new InvalidArgumentException("Attachment file '{$attUuid}' is missing from storage.");
                }

                $ext = strtolower((string) ($attachment->extension ?: pathinfo((string) $attachment->original_name, PATHINFO_EXTENSION)));
                $sourceType = $ext === 'csv' ? AiDataEntryBatch::SOURCE_CSV : AiDataEntryBatch::SOURCE_EXCEL;

                $meta = $this->importParser->streamRowsFromPath($path, $ext, function (array $row) use ($processRow): void {
                    $processRow($row);
                }, [
                    'column_mapping' => $columnMapping,
                    'sheet' => $sheetName,
                ]);
                $warnings = array_values(array_unique(array_merge($warnings, $meta['warnings'] ?? [])));
            } elseif (isset($input['csv_content']) && is_string($input['csv_content']) && trim($input['csv_content']) !== '') {
                $sourceType = AiDataEntryBatch::SOURCE_CSV;
                $parsed = $this->importParser->parseCsvString($input['csv_content'], [
                    'column_mapping' => $columnMapping,
                ]);
                $warnings = array_values(array_unique(array_merge($warnings, $parsed['warnings'] ?? [])));
                foreach ($parsed['rows'] as $row) {
                    $processRow($row);
                }
            } elseif (!empty($input['generator']) && is_array($input['generator'])) {
                $sourceType = AiDataEntryBatch::SOURCE_SYNTHETIC;
                $isSynthetic = true;
                $genOpts = $input['generator'];
                $genCount = max(1, (int) ($genOpts['count'] ?? ($input['count'] ?? 10)));
                if (isset($input['synthetic_label']) && empty($genOpts['synthetic_label'])) {
                    $genOpts['synthetic_label'] = $input['synthetic_label'];
                }

                $generated = $this->importParser->generateSyntheticRows($adapter, $genCount, $genOpts);
                $syntheticLabel = (string) ($generated['synthetic_label'] ?? 'SYNTHETIC_TEST_DATA');
                $warnings = array_values(array_unique(array_merge($warnings, $generated['warnings'] ?? [])));

                foreach ($generated['rows'] as $row) {
                    $processRow($row);
                }
            } else {
                $rawRows = $input['rows'] ?? $input['records'] ?? $input['items'] ?? null;
                if (!is_array($rawRows)) {
                    throw ValidationException::withMessages([
                        'rows' => ['Provide rows, attachment_uuid, csv_content, or generator options for data entry.'],
                    ]);
                }

                $sourceType = $isSynthetic ? AiDataEntryBatch::SOURCE_SYNTHETIC : AiDataEntryBatch::SOURCE_MANUAL;
                foreach ($rawRows as $row) {
                    if (!is_array($row)) {
                        throw ValidationException::withMessages([
                            'rows' => ['Each data-entry row must be an associative object/map.'],
                        ]);
                    }
                    $processRow($row);
                }
            }

            if ($isSynthetic && ($syntheticLabel === null || $syntheticLabel === '')) {
                $syntheticLabel = trim((string) ($input['synthetic_label'] ?? 'SYNTHETIC_TEST_DATA')) ?: 'SYNTHETIC_TEST_DATA';
                $warnings[] = "Batch contains explicitly labeled synthetic test records [{$syntheticLabel}].";
            }

            if ($totalRows === 0) {
                throw ValidationException::withMessages([
                    'rows' => ['Data entry batch cannot be empty (0 rows found).'],
                ]);
            }

            // Re-check RBAC with exact row count (enforces ai.mutations.bulk > 1 and ai.mutations.high_impact >= threshold)
            $this->assertCanProposeTable($user, $targetTable, $operationType, $totalRows, $request);

            // Flush final partial chunk
            $flushChunk();

            if ($validRows === 0) {
                $firstErr = $validationErrors[0]['errors'][0] ?? 'All rows failed validation.';
                throw ValidationException::withMessages([
                    'rows' => [$firstErr],
                    'validation_errors' => $validationErrors,
                ]);
            }

            if ($invalidRows > 0) {
                $warnings[] = "{$invalidRows} row(s) failed validation and were excluded from execution chunks.";
            }

            $totalChunks = count($chunkMetaList);
            $chunkChecksums = array_map(static fn (array $c): string => (string) $c['checksum'], $chunkMetaList);
            $stagedDigest = hash('sha256', implode('|', $chunkChecksums));

            $highImpactThreshold = max(1, (int) config('ai_mutations.high_impact_row_threshold', 10));
            $isBulk = $validRows > 1;
            $riskLevel = ($isBulk || $validRows >= $highImpactThreshold || $operationType === AiDataEntryBatch::OP_UPDATE)
                ? AiMutationProposal::RISK_HIGH
                : AiMutationProposal::RISK_MEDIUM;
            $environment = app()->environment();

            $previewDigest = AiDataEntryBatch::computeBindingHash($previewSample);
            $validationErrorsDigest = AiDataEntryBatch::computeBindingHash($validationErrors);
            $warningsDigest = AiDataEntryBatch::computeBindingHash(array_values($warnings));

            $canonicalPayload = [
                'batch_uuid' => $batchUuid,
                'user_id' => (int) $user->id,
                'target_table' => $targetTable,
                'module' => $adapter->moduleKey(),
                'operation_type' => $operationType,
                'duplicate_policy' => $duplicatePolicy,
                'source_type' => $sourceType,
                'is_synthetic' => $isSynthetic,
                'total_rows' => $totalRows,
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidRows,
                'estimated_inserts' => $potentialInserts,
                'estimated_updates' => $potentialUpdates,
                'estimated_skips' => $potentialSkips,
                'total_chunks' => $totalChunks,
                'staged_digest' => $stagedDigest,
                'environment' => $environment,
                'risk_level' => $riskLevel,
                'preview_digest' => $previewDigest,
                'validation_errors_digest' => $validationErrorsDigest,
                'warnings_digest' => $warningsDigest,
            ];
            $canonicalHash = AiDataEntryBatch::computeBindingHash($canonicalPayload);

            $manifestPath = "{$batchDir}/manifest.json";
            $manifest = array_merge($canonicalPayload, [
                'canonical_hash' => $canonicalHash,
                'chunk_size' => $chunkSize,
                'chunks' => $chunkMetaList,
                'created_at' => now()->utc()->setMicrosecond(0)->toIso8601String(),
            ]);
            Storage::disk($stagingDisk)->put(
                $manifestPath,
                json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            );

            $satisfiedTablePermissions = $this->resolveSatisfiedDomainPermissions($user, $adapter->requiredPermissions($operationType));

            $previewSummary = [
                'stage' => (string) config('ai_mutations.stage', '5a_data_entry_enabled'),
                'executable' => true,
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'target_table' => $targetTable,
                'module' => $adapter->moduleKey(),
                'operation_type' => $operationType,
                'source_type' => $sourceType,
                'is_synthetic' => $isSynthetic,
                'synthetic_label' => $syntheticLabel,
                'duplicate_policy' => $duplicatePolicy,
                'atomicity_mode' => 'per_chunk',
                'total_rows' => $totalRows,
                'valid_rows' => $validRows,
                'invalid_rows' => $invalidRows,
                'estimated_inserts' => $potentialInserts,
                'estimated_updates' => $potentialUpdates,
                'estimated_skips' => $potentialSkips,
                'chunk_size' => $chunkSize,
                'estimated_chunks' => $totalChunks,
                'total_chunks' => $totalChunks,
                'preview_rows' => $previewSample,
                'validation_errors' => $validationErrors,
                'warnings' => array_values($warnings),
                'batch_uuid' => $batchUuid,
                'canonical_hash' => $canonicalHash,
                'environment' => $environment,
                'confirmation_requirements' => [
                    'owner_only' => true,
                    'checkbox_acknowledgment' => true,
                    'requires_challenge' => $riskLevel === AiMutationProposal::RISK_HIGH || $isBulk || $validRows > $highImpactThreshold,
                    'duplicate_policy' => $duplicatePolicy,
                    'atomicity_mode' => 'per_chunk',
                    'required_permissions' => $satisfiedTablePermissions,
                ],
            ];
            if (!empty($input['summary']) && is_string($input['summary'])) {
                $previewSummary['operator_note'] = trim($input['summary']);
            }

            $proposalInput = [
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'operation_type' => $operationType,
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'risk_level' => $riskLevel,
                'is_bulk' => $isBulk,
                'atomicity_mode' => 'per_chunk',
                'duplicate_policy' => $duplicatePolicy,
                'executable' => true,
                'target_count' => $validRows,
                'target_identifiers' => [
                    'target_table' => $targetTable,
                    'batch_uuid' => $batchUuid,
                    'total_rows' => $totalRows,
                    'valid_rows' => $validRows,
                    'total_chunks' => $totalChunks,
                ],
                'target_versions' => null,
                'normalized_payload' => [
                    'target_table' => $targetTable,
                    'module' => $adapter->moduleKey(),
                    'operation_type' => $operationType,
                    'duplicate_policy' => $duplicatePolicy,
                    'source_type' => $sourceType,
                    'is_synthetic' => $isSynthetic,
                    'synthetic_label' => $syntheticLabel,
                    'batch_uuid' => $batchUuid,
                    'canonical_hash' => $canonicalHash,
                    'staged_digest' => $stagedDigest,
                    'storage_path' => $manifestPath,
                    'total_rows' => $totalRows,
                    'valid_rows' => $validRows,
                    'invalid_rows' => $invalidRows,
                    'estimated_inserts' => $potentialInserts,
                    'estimated_updates' => $potentialUpdates,
                    'estimated_skips' => $potentialSkips,
                    'total_chunks' => $totalChunks,
                    'chunk_size' => $chunkSize,
                    'environment' => $environment,
                    'risk_level' => $riskLevel,
                    'preview_digest' => $previewDigest,
                    'validation_errors_digest' => $validationErrorsDigest,
                    'warnings_digest' => $warningsDigest,
                ],
                'required_permissions' => $satisfiedTablePermissions,
                'conversation_id' => $context['conversation_id'] ?? ($input['conversation_id'] ?? null),
                'ai_message_id' => $context['ai_message_id'] ?? ($input['ai_message_id'] ?? null),
                'agent_run_id' => $context['agent_run_id'] ?? ($input['agent_run_id'] ?? null),
                'idempotency_key' => $input['idempotency_key'] ?? null,
                'expires_at' => $request !== null
                    ? null
                    : ($context['expires_at'] ?? ($input['expires_at'] ?? null)),
            ];

            return DB::transaction(function () use (
                $user,
                $proposalInput,
                $previewSummary,
                $request,
                $batchUuid,
                $targetTable,
                $adapter,
                $operationType,
                $sourceType,
                $isSynthetic,
                $syntheticLabel,
                $duplicatePolicy,
                $totalRows,
                $validRows,
                $invalidRows,
                $totalChunks,
                $canonicalHash,
                $manifestPath,
                $previewSample,
                $validationErrors,
                $warnings,
                $chunkMetaList,
                $chunkSize
            ): AiMutationProposal {
                $proposal = $this->proposalService->proposeAndStage($user, $proposalInput, $previewSummary, $request);

                /** @var AiDataEntryBatch $batch */
                $batch = AiDataEntryBatch::create([
                    'uuid' => $batchUuid,
                    'user_id' => (int) $user->id,
                    'proposal_id' => (int) $proposal->id,
                    'target_table' => $targetTable,
                    'module' => $adapter->moduleKey(),
                    'operation_type' => $operationType,
                    'source_type' => $sourceType,
                    'is_synthetic' => $isSynthetic,
                    'synthetic_label' => $syntheticLabel,
                    'duplicate_policy' => $duplicatePolicy,
                    'status' => AiDataEntryBatch::STATUS_READY,
                    'total_rows' => $totalRows,
                    'valid_rows' => $validRows,
                    'invalid_rows' => $invalidRows,
                    'total_chunks' => $totalChunks,
                    'processed_chunks' => 0,
                    'canonical_hash' => $canonicalHash,
                    'storage_path' => $manifestPath,
                    'preview_sample_json' => $previewSample,
                    'validation_summary_json' => $validationErrors,
                    'warnings_json' => array_values($warnings),
                ]);

                $now = now()->utc()->setMicrosecond(0);
                $chunkRows = [];
                foreach ($chunkMetaList as $cm) {
                    $chunkRows[] = [
                        'batch_id' => (int) $batch->id,
                        'chunk_index' => (int) $cm['chunk_index'],
                        'start_row' => (int) $cm['start_row'],
                        'end_row' => (int) $cm['end_row'],
                        'row_count' => (int) $cm['row_count'],
                        'status' => AiDataEntryChunk::STATUS_PENDING,
                        'checksum' => (string) $cm['checksum'],
                        'payload_offset' => 0,
                        'payload_length' => (int) $cm['payload_length'],
                        'chunk_payload_path' => (string) $cm['chunk_payload_path'],
                        'inserted_count' => 0,
                        'updated_count' => 0,
                        'skipped_count' => 0,
                        'failed_count' => 0,
                        'attempts' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                foreach (array_chunk($chunkRows, 500) as $insertSlice) {
                    AiDataEntryChunk::insert($insertSlice);
                }

                $updatedPreview = is_array($proposal->preview_summary) ? $proposal->preview_summary : [];
                $updatedPreview['batch_id'] = (int) $batch->id;
                $updatedPreview['batch_uuid'] = $batch->uuid;
                $updatedPreview['data_entry_batch'] = array_merge($batch->toStatusPayload(), [
                    'chunk_size' => $chunkSize,
                    'estimated_chunks' => $totalChunks,
                    'chunk_errors' => [],
                ]);
                $proposal->preview_summary = $updatedPreview;
                $proposal->save();

                return $proposal->fresh(['dataEntryBatch']) ?? $proposal;
            });
        } catch (Throwable $e) {
            // Clean up staged files on failure
            try {
                Storage::disk($stagingDisk)->deleteDirectory($batchDir);
            } catch (Throwable) {
                // Ignore cleanup error
            }

            if ($e instanceof ValidationException || $e instanceof InvalidArgumentException) {
                try {
                    $this->auditService->record('proposal_validation_failed', $user, [
                        'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                        'action_name' => 'data_entry.batch',
                        'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                        'permission_granted' => true,
                        'result_status' => 'validation_failed',
                        'error_message' => $e->getMessage(),
                        'request' => $request,
                    ]);
                } catch (Throwable) {
                    // Never mask original validation error
                }
            }

            throw $e;
        }
    }

    /**
     * Assert that the user holds `ai.mutations.propose` (+ bulk/high_impact if applicable)
     * and domain table permissions. At proposal stage, missing `ai.mutations.execute` alone
     * does not block staging; execution will still require `ai.mutations.execute`.
     */
    private function assertCanProposeTable(
        User $user,
        string $targetTable,
        string $operationType,
        int $rowCount,
        ?Request $request
    ): void {
        $check = $this->tableRegistry->canUserMutateTable($user, $targetTable, $operationType, $rowCount);
        if (!empty($check['allowed'])) {
            return;
        }

        $missing = is_array($check['missing_permissions'] ?? null) ? $check['missing_permissions'] : [];
        if (
            ($check['code'] ?? '') === 'missing_ai_mutation_permission'
            && $missing === ['ai.mutations.execute']
        ) {
            return;
        }

        $this->auditService->record('proposal_denied', $user, [
            'module_key' => DataEntryMutationCatalog::MODULE_KEY,
            'action_name' => 'data_entry.batch',
            'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
            'permissions_checked' => array_values(array_unique(array_merge(
                $check['required_mutation_permissions'] ?? [],
                $check['required_table_permissions'] ?? []
            ))),
            'permission_granted' => false,
            'result_status' => 'denied',
            'error_message' => (string) ($check['reason'] ?? 'Permission denied for AI Data Entry.'),
            'request' => $request,
        ]);

        throw new HttpException(403, (string) ($check['reason'] ?? 'Permission denied for AI Data Entry.'), null, [], 403);
    }

    /**
     * Return the subset of adapter domain permissions satisfied by the user so
     * AiMutationPermissionGuard enforces revocation without falsely failing OR-alternatives.
     *
     * @param array<int, string> $adapterPerms
     * @return array<int, string>
     */
    private function resolveSatisfiedDomainPermissions(User $user, array $adapterPerms): array
    {
        $satisfied = [];
        foreach ($adapterPerms as $perm) {
            if ($user->hasPermission($perm)) {
                $satisfied[] = $perm;
            }
        }

        return array_values(array_unique($satisfied));
    }

    /**
     * @param array<int, string> $uniqueKeyFields
     * @param array<string, mixed> $normalized
     */
    private function buildUniqueKeyFingerprint(array $uniqueKeyFields, array $normalized): ?string
    {
        if (empty($uniqueKeyFields)) {
            return null;
        }

        $parts = [];
        foreach ($uniqueKeyFields as $field) {
            $val = $normalized[$field] ?? null;
            if ($val === null || $val === '') {
                return null;
            }
            $parts[$field] = is_string($val) ? mb_strtolower(trim($val)) : $val;
        }

        return hash('sha256', json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param array<string, array<int, string>> $rowErrors
     * @return array<int, string>
     */
    private function flattenRowErrors(array $rowErrors): array
    {
        $flat = [];
        foreach ($rowErrors as $messages) {
            foreach ((array) $messages as $msg) {
                $flat[] = (string) $msg;
            }
        }

        return $flat;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sanitizePreviewRow(array $row): array
    {
        $out = [];
        foreach ($row as $k => $v) {
            $key = (string) $k;
            if (is_string($v) && mb_strlen($v) > 120) {
                $out[$key] = mb_substr($v, 0, 117) . '...';
            } elseif (is_scalar($v) || $v === null) {
                $out[$key] = $v;
            }
        }

        return $out;
    }

    private function recordScopeViolation(
        User $user,
        string $reason,
        ?Request $request,
        string $eventType = 'scope_violation_blocked'
    ): void {
        try {
            $this->auditService->record($eventType, $user, [
                'module_key' => DataEntryMutationCatalog::MODULE_KEY,
                'action_name' => 'data_entry.batch',
                'domain_service' => DataEntryMutationCatalog::DOMAIN_SERVICE,
                'permission_granted' => false,
                'result_status' => 'blocked',
                'error_message' => $reason,
                'request' => $request,
            ]);
        } catch (Throwable) {
            // Never mask caller exception
        }
    }
}
