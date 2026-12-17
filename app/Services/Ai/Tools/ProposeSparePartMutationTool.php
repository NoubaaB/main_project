<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\SparePartsMutationCatalog;
use App\Services\Ai\Mutations\SparePartsProposalBuilder;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Proposal-only AI tool for Stage 4B Spare Parts mutations.
 *
 * Strictly stages an `awaiting_confirmation` proposal via `SparePartsProposalBuilder`
 * and NEVER modifies business records directly.
 */
class ProposeSparePartMutationTool implements AiToolInterface
{
    public function __construct(
        private SparePartsProposalBuilder $proposalBuilder,
        private AiMutationPermissionGuard $guard
    ) {}

    public function name(): string
    {
        return 'propose_spare_part_mutation';
    }

    public function description(): string
    {
        return 'Stage a server-validated Spare Parts mutation proposal (create_spare_part, update_spare_part, stock_in, stock_out, return_spare_part, adjust_spare_part_stock, reverse_spare_part_movement, bulk_create_spare_parts, or bulk_spare_part_movements) awaiting explicit operator confirmation. NEVER executes writes directly.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action_name' => [
                    'type' => 'string',
                    'enum' => SparePartsMutationCatalog::actionNames(),
                    'description' => 'Allowlisted Spare Parts mutation action to stage.',
                ],
                'payload' => [
                    'type' => 'object',
                    'description' => 'Action-specific validated arguments (e.g. spare_part_id or part_reference, quantity, name, changes, movement_id, or items array for bulk actions). Never include current_stock in update_spare_part.',
                    'additionalProperties' => true,
                ],
                'duplicate_policy' => [
                    'type' => 'string',
                    'enum' => ['reject', 'skip'],
                    'description' => 'Optional duplicate handling policy. Default "reject"; "skip" is only supported for bulk_create_spare_parts.',
                ],
                'summary' => [
                    'type' => 'string',
                    'description' => 'Optional short human-readable description of the proposed change.',
                ],
            ],
            'required' => ['action_name', 'payload'],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai.mutations.propose', 'spare_parts.view'];
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $actionName = trim((string) ($arguments['action_name'] ?? ''));
        if ($actionName === '' || SparePartsMutationCatalog::getAction($actionName) === null) {
            $errors[] = 'Invalid action_name. Allowed: ' . implode(', ', SparePartsMutationCatalog::actionNames()) . '.';
        }

        $payload = $arguments['payload'] ?? null;
        if (!is_array($payload) || empty($payload)) {
            $errors[] = 'payload must be a non-empty object.';
        }

        $duplicatePolicy = strtolower(trim((string) ($arguments['duplicate_policy'] ?? 'reject')));
        if (!in_array($duplicatePolicy, ['reject', 'skip'], true)) {
            $errors[] = 'duplicate_policy must be "reject" or "skip".';
        }

        $summary = isset($arguments['summary']) ? trim((string) $arguments['summary']) : null;

        return [
            'valid' => empty($errors),
            'arguments' => [
                'action_name' => $actionName,
                'payload' => is_array($payload) ? $payload : [],
                'duplicate_policy' => $duplicatePolicy,
                'summary' => $summary !== '' ? $summary : null,
            ],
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

        // Call hasMutationPermission() FIRST so $user and $user->role are refreshed from DB
        // before checking spare_parts.view.
        if (
            !$this->guard->hasMutationPermission($user, 'ai.mutations.propose')
            || !$user->hasPermission('spare_parts.view')
        ) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => 'Missing required permission (ai.mutations.propose and spare_parts.view) to stage Spare Parts proposals.',
            ];
        }

        try {
            $proposal = $this->proposalBuilder->propose($user, [
                'module_key' => SparePartsMutationCatalog::MODULE_KEY,
                'action_name' => $validatedArguments['action_name'],
                'payload' => $validatedArguments['payload'],
                'duplicate_policy' => $validatedArguments['duplicate_policy'],
                'summary' => $validatedArguments['summary'] ?? null,
            ], null, [
                'conversation_id' => $context['conversation_id'] ?? null,
                'ai_message_id' => $context['ai_message_id'] ?? null,
                'agent_run_id' => $context['agent_run_id'] ?? null,
            ]);

            $payload = $proposal->toClientPayload(true);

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
                'proposal' => $payload,
                'message' => 'Proposal staged and awaiting user confirmation. Do NOT claim the change was executed.',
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
