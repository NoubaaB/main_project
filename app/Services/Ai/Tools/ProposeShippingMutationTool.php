<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\ShippingsMutationCatalog;
use App\Services\Ai\Mutations\ShippingsProposalBuilder;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Proposal-only AI tool for Stage 4F Shippings mutations.
 *
 * Strictly stages an `awaiting_confirmation` proposal via `ShippingsProposalBuilder`
 * and NEVER modifies business records or creates client invoices/payments directly.
 */
class ProposeShippingMutationTool implements AiToolInterface
{
    public function __construct(
        private ShippingsProposalBuilder $proposalBuilder,
        private AiMutationPermissionGuard $guard
    ) {}

    public function name(): string
    {
        return 'propose_shipping_mutation';
    }

    public function description(): string
    {
        return 'Stage a server-validated Shipping mutation proposal (create_draft_shipping, update_draft_shipping, submit_draft_shipping, cancel_draft_shipping, or bulk_create_draft_shippings) awaiting explicit operator confirmation. NEVER executes writes or creates client invoices/payments directly.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action_name' => [
                    'type' => 'string',
                    'enum' => ShippingsMutationCatalog::actionNames(),
                    'description' => 'Allowlisted Shipping mutation action to stage.',
                ],
                'payload' => [
                    'type' => 'object',
                    'description' => 'Action-specific validated arguments (e.g. date, shipping_category_id, client_id, direction, truck_ids, details array for create_draft_shipping; shipping_id and changes for update_draft_shipping; shipping_id for submit_draft_shipping/cancel_draft_shipping; or items array for bulk_create_draft_shippings). Never include client_invoice_id, supplier_invoice_id, invoice_id, payment_id, or allow_invoice.',
                    'additionalProperties' => true,
                ],
                'duplicate_policy' => [
                    'type' => 'string',
                    'enum' => ['reject', 'skip'],
                    'description' => 'Optional duplicate tracking number handling policy. Default "reject"; "skip" is only supported for bulk_create_draft_shippings.',
                ],
                'summary' => [
                    'type' => 'string',
                    'description' => 'Optional short human-readable description of the proposed shipping change.',
                ],
            ],
            'required' => ['action_name', 'payload'],
        ];
    }

    public function requiredPermissions(): array
    {
        return ['ai.mutations.propose', 'shippings.view'];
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
        if ($actionName === '' || ShippingsMutationCatalog::getAction($actionName) === null) {
            $errors[] = 'Invalid action_name. Allowed: ' . implode(', ', ShippingsMutationCatalog::actionNames()) . '.';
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
        // before checking shippings.view.
        if (
            !$this->guard->hasMutationPermission($user, 'ai.mutations.propose')
            || !$user->hasPermission('shippings.view')
        ) {
            return [
                'ok' => false,
                'permission_denied' => true,
                'error' => 'Missing required permission (ai.mutations.propose and shippings.view) to stage Shipping proposals.',
            ];
        }

        try {
            $proposal = $this->proposalBuilder->propose($user, [
                'module_key' => ShippingsMutationCatalog::MODULE_KEY,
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
