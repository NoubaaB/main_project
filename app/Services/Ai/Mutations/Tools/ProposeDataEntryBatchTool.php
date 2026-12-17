<?php

namespace App\Services\Ai\Mutations\Tools;

use App\Models\AiDataEntryBatch;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Ai\DataEntry\AiDataEntryProposalBuilder;
use App\Services\Ai\DataEntry\DataEntryTableRegistry;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Proposal-only AI staging tool for the Stage 5A AI Data Entry Engine.
 *
 * Strictly read-only on target ERP business tables: it validates, stages chunk payloads on
 * private local disk, creates `AiDataEntryBatch` + `AiDataEntryChunk` + `AiMutationProposal`,
 * and awaits explicit operator confirmation before any ERP insert/update occurs.
 *
 * NEVER register this tool in `AiToolRegistry`; only in `AiProposalToolRegistry`.
 */
class ProposeDataEntryBatchTool implements AiToolInterface
{
    public function __construct(
        private AiDataEntryProposalBuilder $proposalBuilder,
        private AiDataEntryExecutionService $executionService,
        private DataEntryTableRegistry $tableRegistry,
        private AiMutationPermissionGuard $guard
    ) {}

    public function name(): string
    {
        return 'propose_data_entry_batch';
    }

    public function description(): string
    {
        return 'Stage and preview a server-validated ERP data-entry batch (single record or UNLIMITED bulk rows) for allowlisted tables (`fortnight_activities`, `spare_parts`, and allowlisted reference tables) from inline `rows`, an uploaded `attachment_uuid` (CSV/Excel/ODS), `csv_content`, or explicitly labeled non-production `generator` test data. Use `mode: "list_tables"` to discover authorized tables and writable fields. NEVER writes to ERP tables directly; returns a preview card awaiting explicit user confirmation.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'mode' => [
                    'type' => 'string',
                    'enum' => ['propose', 'list_tables'],
                    'description' => 'Use "list_tables" to inspect allowlisted tables & writable fields authorized for the current user, or "propose" (default) to validate and stage a batch proposal.',
                ],
                'target_table' => [
                    'type' => 'string',
                    'description' => 'Target allowlisted ERP table name (e.g. "fortnight_activities", "spare_parts", "fish_types", "fish_families", "sections", "corporals", "warehouses"; call mode "list_tables" for the full authorized list). Required when mode is "propose".',
                ],
                'operation_type' => [
                    'type' => 'string',
                    'enum' => AiDataEntryBatch::ALLOWED_OPERATIONS,
                    'description' => 'Data-entry operation: "insert" (default), "upsert", or "update".',
                ],
                'duplicate_policy' => [
                    'type' => 'string',
                    'enum' => AiDataEntryBatch::ALLOWED_DUPLICATE_POLICIES,
                    'description' => 'Duplicate handling policy: "reject" (default), "skip", or "update".',
                ],
                'source_type' => [
                    'type' => 'string',
                    'enum' => AiDataEntryBatch::ALLOWED_SOURCES,
                    'description' => 'Optional source hint: "manual", "csv", "excel", or "synthetic".',
                ],
                'rows' => [
                    'type' => 'array',
                    'description' => 'Inline row objects to validate and stage (no arbitrary record-count limit).',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                ],
                'attachment_uuid' => [
                    'type' => 'string',
                    'description' => 'UUID of a user-owned CSV/Excel/ODS attachment to stream and stage into chunks.',
                ],
                'csv_content' => [
                    'type' => 'string',
                    'description' => 'Optional raw CSV text content pasted in chat.',
                ],
                'column_mapping' => [
                    'type' => 'object',
                    'description' => 'Optional header-to-column mapping object for CSV/Excel imports.',
                    'additionalProperties' => ['type' => 'string'],
                ],
                'sheet' => [
                    'type' => 'string',
                    'description' => 'Optional worksheet name when importing an Excel/ODS workbook.',
                ],
                'defaults' => [
                    'type' => 'object',
                    'description' => 'Optional default field values applied to every row when omitted.',
                    'additionalProperties' => true,
                ],
                'generator' => [
                    'type' => 'object',
                    'description' => 'NON-PRODUCTION ONLY synthetic test data generator options (e.g. { "count": 1500, "workforce_ids": [1,2], "section_id": 1, "start_date": "2026-12-01", "synthetic_label": "TEST_BATCH" }). Strictly blocked in production.',
                    'properties' => [
                        'count' => ['type' => 'integer', 'minimum' => 1],
                        'workforce_ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                        'section_id' => ['type' => 'integer'],
                        'corporal_id' => ['type' => 'integer'],
                        'start_date' => ['type' => 'string'],
                        'synthetic_label' => ['type' => 'string'],
                    ],
                    'additionalProperties' => true,
                ],
                'is_synthetic' => [
                    'type' => 'boolean',
                    'description' => 'Set true when staging explicitly labeled non-production synthetic test rows.',
                ],
                'synthetic_label' => [
                    'type' => 'string',
                    'description' => 'Explicit synthetic label tag (default SYNTHETIC_TEST_DATA).',
                ],
                'summary' => [
                    'type' => 'string',
                    'description' => 'Short human-readable summary of this data entry batch.',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai.mutations.propose'];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function timeoutSeconds(): int
    {
        return 45;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];
        $mode = strtolower(trim((string) ($arguments['mode'] ?? 'propose')));
        if (!in_array($mode, ['propose', 'list_tables'], true)) {
            $errors[] = 'mode must be "propose" or "list_tables".';
        }

        if ($mode === 'list_tables') {
            return [
                'valid' => empty($errors),
                'arguments' => ['mode' => 'list_tables'],
                'errors' => $errors,
            ];
        }

        $targetTable = strtolower(trim((string) ($arguments['target_table'] ?? $arguments['table'] ?? '')));
        if ($targetTable === '') {
            $errors[] = 'target_table is required when mode is "propose".';
        }

        $operationType = strtolower(trim((string) ($arguments['operation_type'] ?? $arguments['operation'] ?? AiDataEntryBatch::OP_INSERT)));
        if (!in_array($operationType, AiDataEntryBatch::ALLOWED_OPERATIONS, true)) {
            $errors[] = 'operation_type must be one of: ' . implode(', ', AiDataEntryBatch::ALLOWED_OPERATIONS) . '.';
        }

        $duplicatePolicy = strtolower(trim((string) ($arguments['duplicate_policy'] ?? AiDataEntryBatch::DUPLICATE_REJECT)));
        if (!in_array($duplicatePolicy, AiDataEntryBatch::ALLOWED_DUPLICATE_POLICIES, true)) {
            $errors[] = 'duplicate_policy must be one of: ' . implode(', ', AiDataEntryBatch::ALLOWED_DUPLICATE_POLICIES) . '.';
        }

        $hasRows = is_array($arguments['rows'] ?? null) && !empty($arguments['rows']);
        $hasAttachment = !empty($arguments['attachment_uuid']) && is_string($arguments['attachment_uuid']);
        $hasCsv = !empty($arguments['csv_content']) && is_string($arguments['csv_content']);
        $hasGenerator = is_array($arguments['generator'] ?? null) && !empty($arguments['generator']);

        if (!$hasRows && !$hasAttachment && !$hasCsv && !$hasGenerator) {
            $errors[] = 'Provide at least one data source: rows, attachment_uuid, csv_content, or generator.';
        }

        $cleaned = $arguments;
        $cleaned['mode'] = 'propose';
        $cleaned['target_table'] = $targetTable;
        $cleaned['operation_type'] = $operationType;
        $cleaned['duplicate_policy'] = $duplicatePolicy;

        return [
            'valid' => empty($errors),
            'arguments' => $cleaned,
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        if (!$this->guard->isKillSwitchEnabled()) {
            return [
                'ok' => false,
                'error' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        if (!$this->guard->hasMutationPermission($user, 'ai.mutations.propose')) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => 'Missing required explicit opt-in permission (ai.mutations.propose) to stage Data Entry batches.',
            ];
        }

        if (($validatedArguments['mode'] ?? 'propose') === 'list_tables') {
            $tables = $this->tableRegistry->listAuthorizedTables($user);

            return [
                'ok' => true,
                'mode' => 'list_tables',
                'authorized_table_count' => count($tables),
                'tables' => $tables,
                'synthetic_allowed_in_current_env' => !(app()->environment('production') && !config('ai_mutations.data_entry.allow_synthetic_in_production', false)),
            ];
        }

        try {
            $proposal = $this->proposalBuilder->propose($user, $validatedArguments, null, [
                'conversation_id' => $context['conversation_id'] ?? null,
                'ai_message_id' => $context['ai_message_id'] ?? null,
                'agent_run_id' => $context['agent_run_id'] ?? null,
            ]);

            $batch = $proposal->dataEntryBatch;
            $batchPayload = $batch ? $this->executionService->buildBatchStatusPayload($batch) : null;
            $proposalPayload = $proposal->toClientPayload(true);
            if ($batchPayload !== null) {
                $proposalPayload['data_entry_batch'] = $batchPayload;
            }

            return [
                'ok' => true,
                'tool_kind' => 'mutation_proposal',
                'executed' => false,
                'awaiting_confirmation' => true,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'risk_level' => $proposal->risk_level,
                'target_count' => (int) $proposal->target_count,
                'requires_challenge' => (bool) $proposal->requires_challenge,
                'batch_uuid' => $batch?->uuid,
                'data_entry_batch' => $batchPayload,
                'proposal' => $proposalPayload,
                'message' => 'Data entry batch validated and staged for user confirmation. Do NOT claim rows were written until confirmed and executed.',
            ];
        } catch (ValidationException $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'validation_errors' => $e->errors(),
            ];
        } catch (HttpException $e) {
            return [
                'ok' => false,
                'permission_denied' => $e->getStatusCode() === 403,
                'error' => $e->getMessage(),
            ];
        } catch (InvalidArgumentException $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
