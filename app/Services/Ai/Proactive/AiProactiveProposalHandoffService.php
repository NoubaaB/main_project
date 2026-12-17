<?php

namespace App\Services\Ai\Proactive;

use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\SparePartsProposalBuilder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Bridges proactive alerts into the existing Stage 4A–4C confirmation workflow.
 *
 * Security invariants:
 * - Respects config('ai_mutations.enabled') strictly (403 mutations_disabled).
 * - Never calls confirmProposal() or execute() automatically.
 * - Only `spare_parts` may stage Stage 4B executable-on-confirmation proposals.
 * - `charges` and `inventory` strictly stage non-executable Stage 4A drafts (`executable = false`).
 */
class AiProactiveProposalHandoffService
{
    public function __construct(
        private AiProactivePermissionGuard $permissionGuard,
        private AiProactiveMonitorService $monitorService,
        private AiMutationPermissionGuard $mutationGuard,
        private AiMutationProposalService $proposalService,
        private SparePartsProposalBuilder $sparePartsProposalBuilder
    ) {}

    /**
     * Stage a mutation proposal (never confirming or executing) for a proactive alert.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function prepareForAlert(
        User $user,
        AiProactiveAlert $alert,
        ?Request $request = null,
        array $overrides = []
    ): array {
        if (!$this->mutationGuard->isKillSwitchEnabled()) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'mutations_disabled',
                'message' => 'AI mutations are disabled by the global kill switch (AI_MUTATIONS_ENABLED=false).',
            ];
        }

        $permCheck = $this->permissionGuard->canPrepareProposalForAlert($user, $alert);
        if (empty($permCheck['allowed'])) {
            return [
                'ok' => false,
                'status' => 403,
                'code' => 'permission_denied',
                'message' => (string) ($permCheck['reason'] ?? 'Missing required permission to stage proposal.'),
                'required_permissions' => $permCheck['required_permissions'] ?? [],
            ];
        }

        $recommended = is_array($alert->recommended_action) ? $alert->recommended_action : [];
        $prefill = is_array($recommended['prefill'] ?? null) ? $recommended['prefill'] : [];
        $targetModule = (string) ($permCheck['module'] ?? $alert->module_key);

        try {
            if ($targetModule === 'spare_parts') {
                $proposal = $this->stageSparePartsProposal($user, $alert, $recommended, $prefill, $overrides, $request);
            } elseif (in_array($targetModule, ['charges', 'inventory'], true)) {
                $modulePerms = array_values(array_filter(
                    (array) ($permCheck['required_permissions'] ?? []),
                    static fn (string $p): bool => !Role::isExplicitOptInPermission($p)
                ));
                $proposal = $this->stageNonExecutableDraft(
                    $user,
                    $alert,
                    $targetModule,
                    $recommended,
                    $prefill,
                    $modulePerms,
                    $overrides,
                    $request
                );
            } else {
                return [
                    'ok' => false,
                    'status' => 422,
                    'code' => 'unsupported_module',
                    'message' => "Module '{$targetModule}' does not support proactive proposal handoff.",
                ];
            }

            $alert->update(['proposal_id' => $proposal->id]);

            $state = AiProactiveAlertState::query()->updateOrCreate(
                [
                    'alert_id' => $alert->id,
                    'user_id' => $user->id,
                ],
                [
                    'read_at' => now(),
                    'action_taken_at' => now(),
                    'action_note' => "Proposal staged: {$proposal->uuid}",
                ]
            );

            $this->monitorService->createStateAudit($user, $alert, 'proposal_prepared', [
                'proposal_id' => (int) $proposal->id,
                'proposal_uuid' => (string) $proposal->uuid,
                'module_key' => (string) $proposal->module_key,
                'action_name' => (string) $proposal->action_name,
                'executable' => (bool) $proposal->executable,
            ]);

            $this->monitorService->broadcastAlertStateToUser($user, $alert, 'proposal_prepared', [
                'proposal_id' => (int) $proposal->id,
                'proposal_uuid' => (string) $proposal->uuid,
                'action_taken_at' => $state->action_taken_at?->toIso8601String(),
            ]);

            return [
                'ok' => true,
                'status' => 201,
                'proposal' => $proposal->toClientPayload(true),
                'alert' => $this->monitorService->formatAlertForUser($alert->fresh() ?? $alert, $user, $state),
            ];
        } catch (HttpException $e) {
            $statusCode = $e->getStatusCode();
            $code = $statusCode === 423 ? 'mutations_disabled' : ($statusCode === 403 ? 'permission_denied' : 'proposal_blocked');

            return [
                'ok' => false,
                'status' => $statusCode === 423 ? 403 : $statusCode,
                'code' => $code,
                'message' => $e->getMessage(),
            ];
        } catch (ValidationException $e) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'validation_failed',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ];
        } catch (InvalidArgumentException $e) {
            return [
                'ok' => false,
                'status' => 422,
                'code' => 'invalid_proposal_input',
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * Stage a Stage 4B allowlisted Spare Parts proposal (executable ONLY after explicit human confirmation).
     *
     * @param array<string, mixed> $recommended
     * @param array<string, mixed> $prefill
     * @param array<string, mixed> $overrides
     */
    private function stageSparePartsProposal(
        User $user,
        AiProactiveAlert $alert,
        array $recommended,
        array $prefill,
        array $overrides,
        ?Request $request
    ): AiMutationProposal {
        $sparePartId = (int) ($overrides['spare_part_id'] ?? $prefill['spare_part_id'] ?? $alert->entity_id ?? 0);
        $quantity = (float) ($overrides['quantity'] ?? $prefill['suggested_quantity'] ?? 1);
        if ($quantity <= 0) {
            $quantity = 1.0;
        }

        $actionType = strtolower(trim((string) ($recommended['action_type'] ?? 'spare_parts.stock_in')));
        $actionName = str_contains($actionType, 'stock_out') ? 'stock_out' : 'stock_in';

        $payload = [
            'spare_part_id' => $sparePartId,
            'quantity' => $quantity,
            'date' => now()->toDateString(),
            'reason' => (string) ($overrides['reason'] ?? "Proactive alert #{$alert->id}: {$alert->title}"),
            'notes' => (string) ($overrides['notes'] ?? "Staged from proactive alert {$alert->alert_uuid}"),
        ];

        return $this->sparePartsProposalBuilder->propose($user, [
            'module_key' => 'spare_parts',
            'action_name' => $actionName,
            'payload' => $payload,
            'summary' => "Proactive stock replenishment for {$alert->title}",
        ], $request);
    }

    /**
     * Stage a Stage 4A non-executable draft for Charges or Inventory (`executable = false`).
     *
     * @param array<string, mixed> $recommended
     * @param array<string, mixed> $prefill
     * @param array<int, string> $modulePermissions
     * @param array<string, mixed> $overrides
     */
    private function stageNonExecutableDraft(
        User $user,
        AiProactiveAlert $alert,
        string $targetModule,
        array $recommended,
        array $prefill,
        array $modulePermissions,
        array $overrides,
        ?Request $request
    ): AiMutationProposal {
        $isCharges = $targetModule === 'charges';
        $actionName = $isCharges ? 'review_settlement' : 'reconcile_draft';
        $operationType = $isCharges ? 'create' : 'update';
        $domainService = $isCharges
            ? 'App\\Services\\Charges\\ChargeDraftService'
            : 'App\\Services\\Inventory\\InventoryReconciliationDraftService';

        $entityId = (int) ($alert->entity_id ?? 0);
        $targetIdentifiers = [[
            'table' => $alert->entity_type ?: $targetModule,
            'id' => $entityId,
            'alert_uuid' => (string) $alert->alert_uuid,
        ]];

        $normalizedPayload = array_merge($prefill, $overrides, [
            'proactive_alert_id' => (int) $alert->id,
            'proactive_alert_uuid' => (string) $alert->alert_uuid,
            'action_type' => (string) ($recommended['action_type'] ?? ($isCharges ? 'charges.review_settlement' : 'inventory.reconcile_draft')),
            'advisory_only' => true,
            'executable' => false,
        ]);

        $previewData = [
            'summary_text' => $isCharges
                ? "Non-executable settlement/charge draft from alert: {$alert->title}"
                : "Non-executable inventory reconciliation draft from alert: {$alert->title}",
            'executable' => false,
            'advisory_only' => true,
            'proactive_alert_id' => (int) $alert->id,
            'proactive_alert_uuid' => (string) $alert->alert_uuid,
            'module_key' => $targetModule,
            'action_name' => $actionName,
            'domain_service' => $domainService,
            'prefill' => $prefill,
            'warnings' => [
                'Stage 4A advisory draft only: autonomous or API execution is blocked for this module.',
            ],
        ];

        $proposal = $this->proposalService->proposeAndStage($user, [
            'module_key' => $targetModule,
            'action_name' => $actionName,
            'operation_type' => $operationType,
            'domain_service' => $domainService,
            'risk_level' => 'medium',
            'is_bulk' => false,
            'executable' => false,
            'target_count' => 1,
            'target_identifiers' => $targetIdentifiers,
            'normalized_payload' => $normalizedPayload,
            'required_permissions' => $modulePermissions,
        ], $previewData, $request);

        if ((bool) $proposal->executable) {
            throw new LogicException("Non-pilot proactive draft for '{$targetModule}' must remain non-executable.");
        }

        return $proposal;
    }
}
