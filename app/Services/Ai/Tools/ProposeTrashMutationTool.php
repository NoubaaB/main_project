<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\TrashMutationCatalog;
use App\Services\Ai\Mutations\TrashProposalBuilder;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Proposal-only AI staging tool for governed Soft Delete (move to trash) and Restore from Trash.
 *
 * Strictly gated on `ai.mutations.propose` + `ai.mutations.delete` + target entity permission.
 * NEVER hard-deletes and NEVER mutates ERP records until the user reviews, confirms, and executes.
 *
 * Register ONLY in `AiProposalToolRegistry` (never in read-only `AiToolRegistry`).
 */
class ProposeTrashMutationTool implements AiToolInterface
{
    public function __construct(
        private TrashProposalBuilder $proposalBuilder,
        private AiMutationPermissionGuard $guard
    ) {}

    public function name(): string
    {
        return 'propose_trash_mutation';
    }

    public function description(): string
    {
        return 'Stage a governed Soft Delete (`operation: "soft_delete"`, moves matching active records to trash — recoverable, NEVER hard delete) or Restore (`operation: "restore"`, recovers soft-deleted records from trash) proposal for allowlisted ERP entities (`fortnight_activities`, `charges`, `production`, `shippings`, `spare_parts`, `clients`, `suppliers`, `warehouses`, `fish_types`, `workforces`, `sections`, `corporals`, categories, etc.). Supports flexible targeting by `date` (accepts YYYY/MM/DD or YYYY-MM-DD), `date_from`/`date_to`, `record_ids`, `workforce_id`/`workforce_name`, or `search`. Returns a confirmation proposal card; NEVER mutates rows directly until the user confirms and executes.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'operation' => [
                    'type' => 'string',
                    'enum' => ['soft_delete', 'restore'],
                    'description' => 'Use "soft_delete" to move matching active records to trash (recoverable), or "restore" to recover soft-deleted records from trash. Hard delete is strictly forbidden.',
                ],
                'entity' => [
                    'type' => 'string',
                    'description' => 'Target allowlisted ERP entity or alias (e.g. "fortnight_activities", "charges", "production", "shippings", "spare_parts", "clients", "suppliers", "warehouses", "fish_types", "workforces", "sections", "corporals").',
                ],
                'record_ids' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Optional specific record IDs to soft-delete or restore.',
                ],
                'date' => [
                    'type' => 'string',
                    'description' => 'Optional exact business date filter (accepts YYYY-MM-DD or YYYY/MM/DD, e.g. "2026-12-20").',
                ],
                'date_from' => [
                    'type' => 'string',
                    'description' => 'Optional inclusive start date filter (YYYY-MM-DD or YYYY/MM/DD).',
                ],
                'date_to' => [
                    'type' => 'string',
                    'description' => 'Optional inclusive end date filter (YYYY-MM-DD or YYYY/MM/DD).',
                ],
                'workforce_id' => [
                    'type' => 'integer',
                    'description' => 'Optional workforce ID filter (for fortnight_activities).',
                ],
                'workforce_name' => [
                    'type' => 'string',
                    'description' => 'Optional partial workforce name filter (for fortnight_activities).',
                ],
                'search' => [
                    'type' => 'string',
                    'description' => 'Optional free-text search filter.',
                ],
                'reason' => [
                    'type' => 'string',
                    'description' => 'Short audit reason explaining why the user requested this soft delete or restore.',
                ],
            ],
            'required' => ['operation', 'entity'],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai.mutations.propose', 'ai.mutations.delete'];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function timeoutSeconds(): int
    {
        return 30;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $rawOp = strtolower(trim((string) ($arguments['operation'] ?? $arguments['operation_type'] ?? '')));
        if (in_array($rawOp, ['hard_delete', 'force_delete', 'permanent_delete', 'purge'], true)) {
            $errors[] = 'Permanent/hard delete is strictly prohibited. Use operation="soft_delete" (moves to trash) or "restore".';
        }

        $operation = match ($rawOp) {
            'soft_delete', 'delete', 'trash', 'move_to_trash', 'remove' => 'soft_delete',
            'restore', 'undelete', 'recover', 'untrash' => 'restore',
            default => '',
        };

        if ($operation === '' && empty($errors)) {
            $errors[] = 'operation must be "soft_delete" or "restore".';
        }

        $entity = trim((string) ($arguments['entity'] ?? $arguments['table'] ?? $arguments['target_table'] ?? ''));
        if ($entity === '') {
            $errors[] = 'entity is required (e.g. "fortnight_activities", "charges", "production", "shippings", "spare_parts").';
        } elseif (TrashMutationCatalog::resolveEntity($entity) === null) {
            $errors[] = "Unsupported entity '{$entity}'.";
        }

        $cleaned = $arguments;
        $cleaned['operation'] = $operation;
        $cleaned['entity'] = $entity;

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

        if (!$this->guard->hasMutationPermission($user, 'ai.mutations.propose')
            || !$this->guard->hasMutationPermission($user, 'ai.mutations.delete')
        ) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => 'Missing required explicit opt-in permissions (ai.mutations.propose, ai.mutations.delete) for governed soft delete / restore.',
            ];
        }

        try {
            $proposal = $this->proposalBuilder->propose($user, $validatedArguments, null, [
                'conversation_id' => $context['conversation_id'] ?? null,
                'ai_message_id' => $context['ai_message_id'] ?? null,
                'agent_run_id' => $context['agent_run_id'] ?? null,
            ]);

            $proposalPayload = $proposal->toClientPayload(true);
            $opLabel = $proposal->operation_type === 'restore' ? 'Restore from Trash' : 'Soft Delete (Move to Trash)';

            return [
                'ok' => true,
                'tool_kind' => 'mutation_proposal',
                'executed' => false,
                'awaiting_confirmation' => true,
                'proposal_uuid' => $proposal->uuid,
                'proposal_hash' => $proposal->proposal_hash,
                'module_key' => $proposal->module_key,
                'action_name' => $proposal->action_name,
                'operation_type' => $proposal->operation_type,
                'risk_level' => $proposal->risk_level,
                'target_count' => (int) $proposal->target_count,
                'requires_challenge' => (bool) $proposal->requires_challenge,
                'proposal' => $proposalPayload,
                'message' => "{$opLabel} proposal staged ({$proposal->target_count} record(s)) and awaiting user confirmation in the UI. Do NOT claim records were already deleted or restored until confirmed and executed.",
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
