<?php

namespace App\Services\Ai\Proactive;

use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\ChargesMutationCatalog;
use App\Services\Ai\Mutations\ChargesProposalBuilder;
use App\Services\Ai\Mutations\ProductionMutationCatalog;
use App\Services\Ai\Mutations\ProductionProposalBuilder;
use App\Services\Ai\Mutations\ShippingsMutationCatalog;
use App\Services\Ai\Mutations\ShippingsProposalBuilder;
use App\Services\Ai\Mutations\SparePartsProposalBuilder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Bridges proactive alerts into the existing Stage 4A–4F confirmation workflow.
 *
 * Security invariants:
 * - Respects config('ai_mutations.enabled') strictly (403 mutations_disabled).
 * - Never calls confirmProposal() or execute() automatically.
 * - `spare_parts` and allowlisted executable `charges` / `production` / `shippings` actions stage executable-on-confirmation proposals.
 * - Advisory `charges` / `production` / `shippings` drafts and `inventory` strictly stage non-executable Stage 4A drafts (`executable = false`).
 */
class AiProactiveProposalHandoffService
{
    private ChargesProposalBuilder $chargesProposalBuilder;
    private ProductionProposalBuilder $productionProposalBuilder;
    private ShippingsProposalBuilder $shippingsProposalBuilder;

    public function __construct(
        private AiProactivePermissionGuard $permissionGuard,
        private AiProactiveMonitorService $monitorService,
        private AiMutationPermissionGuard $mutationGuard,
        private AiMutationProposalService $proposalService,
        private SparePartsProposalBuilder $sparePartsProposalBuilder,
        ?ChargesProposalBuilder $chargesProposalBuilder = null,
        ?ProductionProposalBuilder $productionProposalBuilder = null,
        ?ShippingsProposalBuilder $shippingsProposalBuilder = null
    ) {
        $this->chargesProposalBuilder = $chargesProposalBuilder ?? app(ChargesProposalBuilder::class);
        $this->productionProposalBuilder = $productionProposalBuilder ?? app(ProductionProposalBuilder::class);
        $this->shippingsProposalBuilder = $shippingsProposalBuilder ?? app(ShippingsProposalBuilder::class);
    }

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
        $recommended = is_array($alert->recommended_action) ? $alert->recommended_action : [];
        $prefill = is_array($recommended['prefill'] ?? null) ? $recommended['prefill'] : [];
        $targetModule = (string) ($permCheck['module'] ?? ($recommended['module'] ?? $alert->module_key));

        if (empty($permCheck['allowed'])) {
            if ($targetModule === 'production') {
                $modulePermCheck = $this->checkProductionAlertProposalPermissions($user, $alert, $recommended);
            } elseif ($targetModule === 'shippings') {
                $modulePermCheck = $this->checkShippingsAlertProposalPermissions($user, $alert, $recommended);
            } else {
                return [
                    'ok' => false,
                    'status' => 403,
                    'code' => 'permission_denied',
                    'message' => (string) ($permCheck['reason'] ?? 'Missing required permission to stage proposal.'),
                    'required_permissions' => $permCheck['required_permissions'] ?? [],
                ];
            }

            if (empty($modulePermCheck['allowed'])) {
                return [
                    'ok' => false,
                    'status' => 403,
                    'code' => 'permission_denied',
                    'message' => (string) ($modulePermCheck['reason'] ?? 'Missing required permission to stage proposal.'),
                    'required_permissions' => $modulePermCheck['required_permissions'] ?? [],
                ];
            }
            $permCheck = $modulePermCheck;
        }

        try {
            if ($targetModule === 'spare_parts') {
                $proposal = $this->stageSparePartsProposal($user, $alert, $recommended, $prefill, $overrides, $request);
            } elseif ($targetModule === 'charges') {
                $chargesAction = $this->resolveAllowlistedChargesAction($recommended);
                if (!empty($recommended['executable']) && $chargesAction !== null) {
                    $proposal = $this->stageChargesProposal(
                        $user,
                        $alert,
                        $chargesAction,
                        $recommended,
                        $prefill,
                        $overrides,
                        $request
                    );
                } else {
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
                }
            } elseif ($targetModule === 'production') {
                $productionAction = $this->resolveAllowlistedProductionAction($recommended);
                if (!empty($recommended['executable']) && $productionAction !== null) {
                    $proposal = $this->stageProductionProposal(
                        $user,
                        $alert,
                        $productionAction,
                        $recommended,
                        $prefill,
                        $overrides,
                        $request
                    );
                } else {
                    $modulePerms = array_values(array_filter(
                        (array) ($permCheck['required_permissions'] ?? ['production.edit']),
                        static fn (string $p): bool => !Role::isExplicitOptInPermission($p)
                    ));
                    if (empty($modulePerms)) {
                        $modulePerms = ['production.edit'];
                    }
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
                }
            } elseif ($targetModule === 'shippings') {
                $shippingsAction = $this->resolveAllowlistedShippingsAction($recommended);
                if (!empty($recommended['executable']) && $shippingsAction !== null) {
                    $proposal = $this->stageShippingsProposal(
                        $user,
                        $alert,
                        $shippingsAction,
                        $recommended,
                        $prefill,
                        $overrides,
                        $request
                    );
                } else {
                    $modulePerms = array_values(array_filter(
                        (array) ($permCheck['required_permissions'] ?? ['shippings.edit']),
                        static fn (string $p): bool => !Role::isExplicitOptInPermission($p)
                    ));
                    if (empty($modulePerms)) {
                        $modulePerms = ['shippings.edit'];
                    }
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
                }
            } elseif ($targetModule === 'inventory') {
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
     * @param array<string, mixed> $recommended
     */
    private function resolveAllowlistedChargesAction(array $recommended): ?string
    {
        $candidate = trim((string) ($recommended['action_name'] ?? ''));
        if ($candidate === '' && !empty($recommended['action_type'])) {
            $actionType = trim((string) $recommended['action_type']);
            $candidate = str_starts_with($actionType, 'charges.')
                ? substr($actionType, strlen('charges.'))
                : $actionType;
        }

        if ($candidate === '' || ChargesMutationCatalog::getAction($candidate) === null) {
            return null;
        }

        return $candidate;
    }

    /**
     * Stage a Stage 4D allowlisted Charges proposal (executable ONLY after explicit human confirmation).
     *
     * @param array<string, mixed> $recommended
     * @param array<string, mixed> $prefill
     * @param array<string, mixed> $overrides
     */
    private function stageChargesProposal(
        User $user,
        AiProactiveAlert $alert,
        string $actionName,
        array $recommended,
        array $prefill,
        array $overrides,
        ?Request $request
    ): AiMutationProposal {
        $actionMeta = ChargesMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted for Charges proposals.");
        }

        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            throw new HttpException(403, 'Missing explicit opt-in permission: ai.mutations.propose.', null, [], 403);
        }

        foreach ((array) ($actionMeta['required_permissions'] ?? []) as $perm) {
            if (!$user->hasPermission((string) $perm)) {
                throw new HttpException(
                    403,
                    "Missing required Charges permission ({$perm}) for '{$actionName}'.",
                    null,
                    [],
                    403
                );
            }
        }

        $overridePayload = is_array($overrides['payload'] ?? null) ? $overrides['payload'] : $overrides;
        unset($overridePayload['summary'], $overridePayload['duplicate_policy'], $overridePayload['atomicity_mode']);
        $payload = array_merge($prefill, $overridePayload);

        if (
            in_array($actionName, ['update_draft_charge', 'submit_draft_charge', 'cancel_draft_charge'], true)
            && !isset($payload['charge_id'])
            && !isset($payload['id'])
            && !empty($alert->entity_id)
        ) {
            $payload['charge_id'] = (int) $alert->entity_id;
        }

        return $this->chargesProposalBuilder->propose($user, [
            'module_key' => ChargesMutationCatalog::MODULE_KEY,
            'action_name' => $actionName,
            'payload' => $payload,
            'duplicate_policy' => (string) ($overrides['duplicate_policy'] ?? ($recommended['duplicate_policy'] ?? 'reject')),
            'summary' => (string) ($overrides['summary'] ?? $recommended['summary'] ?? "Proactive charges proposal for {$alert->title}"),
        ], $request);
    }

    /**
     * Evaluate Production alert proposal staging permissions when AiProactivePermissionGuard
     * has not yet registered a dedicated `production` branch.
     *
     * @param array<string, mixed> $recommended
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   module: string,
     *   executable: bool,
     *   required_permissions: array<int, string>
     * }
     */
    private function checkProductionAlertProposalPermissions(
        User $user,
        AiProactiveAlert $alert,
        array $recommended
    ): array {
        if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
            return [
                'allowed' => false,
                'reason' => 'You do not have permission to access this proactive alert.',
                'module' => 'production',
                'executable' => false,
                'required_permissions' => [],
            ];
        }

        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            return [
                'allowed' => false,
                'reason' => 'Missing explicit opt-in permission: ai.mutations.propose.',
                'module' => 'production',
                'executable' => false,
                'required_permissions' => ['ai.mutations.propose'],
            ];
        }

        $productionAction = $this->resolveAllowlistedProductionAction($recommended);
        if (!empty($recommended['executable']) && $productionAction !== null) {
            $actionMeta = ProductionMutationCatalog::getAction($productionAction);
            $actionPerms = (array) ($actionMeta['required_permissions'] ?? []);
            $requiredPerms = array_values(array_unique(array_merge(['ai.mutations.propose'], $actionPerms)));

            foreach ($actionPerms as $perm) {
                if (!$user->hasPermission((string) $perm)) {
                    return [
                        'allowed' => false,
                        'reason' => "Missing required Production permission ({$perm}) for '{$productionAction}'.",
                        'module' => 'production',
                        'executable' => true,
                        'required_permissions' => $requiredPerms,
                    ];
                }
            }

            return [
                'allowed' => true,
                'reason' => null,
                'module' => 'production',
                'executable' => true,
                'required_permissions' => $requiredPerms,
            ];
        }

        foreach (['production.create', 'production.edit'] as $candidate) {
            if ($this->permissionGuard->hasExplicitPermissionOrAny($user, $candidate)) {
                return [
                    'allowed' => true,
                    'reason' => null,
                    'module' => 'production',
                    'executable' => false,
                    'required_permissions' => ['ai.mutations.propose', $candidate],
                ];
            }
        }

        return [
            'allowed' => false,
            'reason' => 'Missing permission to prepare a production draft proposal.',
            'module' => 'production',
            'executable' => false,
            'required_permissions' => ['ai.mutations.propose', 'production.edit'],
        ];
    }

    /**
     * @param array<string, mixed> $recommended
     */
    private function resolveAllowlistedProductionAction(array $recommended): ?string
    {
        $candidate = trim((string) ($recommended['action_name'] ?? ''));
        if ($candidate === '' && !empty($recommended['action_type'])) {
            $actionType = trim((string) $recommended['action_type']);
            $candidate = str_starts_with($actionType, 'production.')
                ? substr($actionType, strlen('production.'))
                : $actionType;
        }

        if ($candidate === '' || ProductionMutationCatalog::getAction($candidate) === null) {
            return null;
        }

        return $candidate;
    }

    /**
     * Stage a Stage 4E allowlisted Production proposal (executable ONLY after explicit human confirmation).
     *
     * @param array<string, mixed> $recommended
     * @param array<string, mixed> $prefill
     * @param array<string, mixed> $overrides
     */
    private function stageProductionProposal(
        User $user,
        AiProactiveAlert $alert,
        string $actionName,
        array $recommended,
        array $prefill,
        array $overrides,
        ?Request $request
    ): AiMutationProposal {
        $actionMeta = ProductionMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted for Production proposals.");
        }

        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            throw new HttpException(403, 'Missing explicit opt-in permission: ai.mutations.propose.', null, [], 403);
        }

        foreach ((array) ($actionMeta['required_permissions'] ?? []) as $perm) {
            if (!$user->hasPermission((string) $perm)) {
                throw new HttpException(
                    403,
                    "Missing required Production permission ({$perm}) for '{$actionName}'.",
                    null,
                    [],
                    403
                );
            }
        }

        $overridePayload = is_array($overrides['payload'] ?? null) ? $overrides['payload'] : $overrides;
        unset($overridePayload['summary'], $overridePayload['duplicate_policy'], $overridePayload['atomicity_mode']);
        $payload = array_merge($prefill, $overridePayload);

        if (
            in_array($actionName, ['update_draft_production', 'submit_draft_production', 'cancel_draft_production'], true)
            && !isset($payload['production_id'])
            && !isset($payload['id'])
            && !empty($alert->entity_id)
        ) {
            $payload['production_id'] = (int) $alert->entity_id;
        }

        return $this->productionProposalBuilder->propose($user, [
            'module_key' => ProductionMutationCatalog::MODULE_KEY,
            'action_name' => $actionName,
            'payload' => $payload,
            'duplicate_policy' => (string) ($overrides['duplicate_policy'] ?? ($recommended['duplicate_policy'] ?? 'reject')),
            'summary' => (string) ($overrides['summary'] ?? $recommended['summary'] ?? "Proactive production proposal for {$alert->title}"),
        ], $request);
    }

    /**
     * Evaluate Shippings alert proposal staging permissions when AiProactivePermissionGuard
     * has not yet registered a dedicated `shippings` branch.
     *
     * @param array<string, mixed> $recommended
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   module: string,
     *   executable: bool,
     *   required_permissions: array<int, string>
     * }
     */
    private function checkShippingsAlertProposalPermissions(
        User $user,
        AiProactiveAlert $alert,
        array $recommended
    ): array {
        if (!$this->permissionGuard->canAccessAlert($user, $alert)) {
            return [
                'allowed' => false,
                'reason' => 'You do not have permission to access this proactive alert.',
                'module' => 'shippings',
                'executable' => false,
                'required_permissions' => [],
            ];
        }

        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            return [
                'allowed' => false,
                'reason' => 'Missing explicit opt-in permission: ai.mutations.propose.',
                'module' => 'shippings',
                'executable' => false,
                'required_permissions' => ['ai.mutations.propose'],
            ];
        }

        $shippingsAction = $this->resolveAllowlistedShippingsAction($recommended);
        if (!empty($recommended['executable']) && $shippingsAction !== null) {
            $actionMeta = ShippingsMutationCatalog::getAction($shippingsAction);
            $actionPerms = (array) ($actionMeta['required_permissions'] ?? []);
            $requiredPerms = array_values(array_unique(array_merge(['ai.mutations.propose'], $actionPerms)));

            foreach ($actionPerms as $perm) {
                if (!$user->hasPermission((string) $perm)) {
                    return [
                        'allowed' => false,
                        'reason' => "Missing required Shippings permission ({$perm}) for '{$shippingsAction}'.",
                        'module' => 'shippings',
                        'executable' => true,
                        'required_permissions' => $requiredPerms,
                    ];
                }
            }

            return [
                'allowed' => true,
                'reason' => null,
                'module' => 'shippings',
                'executable' => true,
                'required_permissions' => $requiredPerms,
            ];
        }

        foreach (['shippings.create', 'shippings.edit'] as $candidate) {
            if ($this->permissionGuard->hasExplicitPermissionOrAny($user, $candidate)) {
                return [
                    'allowed' => true,
                    'reason' => null,
                    'module' => 'shippings',
                    'executable' => false,
                    'required_permissions' => ['ai.mutations.propose', $candidate],
                ];
            }
        }

        return [
            'allowed' => false,
            'reason' => 'Missing permission to prepare a shipping draft proposal.',
            'module' => 'shippings',
            'executable' => false,
            'required_permissions' => ['ai.mutations.propose', 'shippings.edit'],
        ];
    }

    /**
     * @param array<string, mixed> $recommended
     */
    private function resolveAllowlistedShippingsAction(array $recommended): ?string
    {
        $candidate = trim((string) ($recommended['action_name'] ?? ''));
        if ($candidate === '' && !empty($recommended['action_type'])) {
            $actionType = trim((string) $recommended['action_type']);
            if (str_starts_with($actionType, 'shippings.')) {
                $candidate = substr($actionType, strlen('shippings.'));
            } elseif (str_starts_with($actionType, 'shipping.')) {
                $candidate = substr($actionType, strlen('shipping.'));
            } else {
                $candidate = $actionType;
            }
        }

        if ($candidate === '' || ShippingsMutationCatalog::getAction($candidate) === null) {
            return null;
        }

        return $candidate;
    }

    /**
     * Stage a Stage 4F allowlisted Shippings proposal (executable ONLY after explicit human confirmation).
     *
     * @param array<string, mixed> $recommended
     * @param array<string, mixed> $prefill
     * @param array<string, mixed> $overrides
     */
    private function stageShippingsProposal(
        User $user,
        AiProactiveAlert $alert,
        string $actionName,
        array $recommended,
        array $prefill,
        array $overrides,
        ?Request $request
    ): AiMutationProposal {
        $actionMeta = ShippingsMutationCatalog::getAction($actionName);
        if ($actionMeta === null) {
            throw new InvalidArgumentException("Action '{$actionName}' is not allowlisted for Shippings proposals.");
        }

        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            throw new HttpException(403, 'Missing explicit opt-in permission: ai.mutations.propose.', null, [], 403);
        }

        foreach ((array) ($actionMeta['required_permissions'] ?? []) as $perm) {
            if (!$user->hasPermission((string) $perm)) {
                throw new HttpException(
                    403,
                    "Missing required Shippings permission ({$perm}) for '{$actionName}'.",
                    null,
                    [],
                    403
                );
            }
        }

        $overridePayload = is_array($overrides['payload'] ?? null) ? $overrides['payload'] : $overrides;
        unset($overridePayload['summary'], $overridePayload['duplicate_policy'], $overridePayload['atomicity_mode']);
        $payload = array_merge($prefill, $overridePayload);

        if (
            in_array($actionName, ['update_draft_shipping', 'submit_draft_shipping', 'cancel_draft_shipping'], true)
            && !isset($payload['shipping_id'])
            && !isset($payload['id'])
            && !empty($alert->entity_id)
        ) {
            $payload['shipping_id'] = (int) $alert->entity_id;
        }

        return $this->shippingsProposalBuilder->propose($user, [
            'module_key' => ShippingsMutationCatalog::MODULE_KEY,
            'action_name' => $actionName,
            'payload' => $payload,
            'duplicate_policy' => (string) ($overrides['duplicate_policy'] ?? ($recommended['duplicate_policy'] ?? 'reject')),
            'summary' => (string) ($overrides['summary'] ?? $recommended['summary'] ?? "Proactive shipping proposal for {$alert->title}"),
        ], $request);
    }

    /**
     * Stage a Stage 4A non-executable draft for Charges, Production, or Inventory (`executable = false`).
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
        $actionName = match ($targetModule) {
            'charges' => 'review_settlement',
            'production' => 'review_production',
            'shippings' => 'review_shipping',
            default => 'reconcile_draft',
        };
        $operationType = match ($targetModule) {
            'charges', 'production', 'shippings' => 'create',
            default => 'update',
        };
        $domainService = match ($targetModule) {
            'charges' => 'App\\Services\\Charges\\ChargeDraftService',
            'production' => 'App\\Services\\Production\\ProductionDraftService',
            'shippings' => 'App\\Services\\Shippings\\ShippingDraftService',
            default => 'App\\Services\\Inventory\\InventoryReconciliationDraftService',
        };
        $defaultActionType = match ($targetModule) {
            'charges' => 'charges.review_settlement',
            'production' => 'production.review_production',
            'shippings' => 'shippings.review_shipping',
            default => 'inventory.reconcile_draft',
        };
        $summaryText = match ($targetModule) {
            'charges' => "Non-executable settlement/charge draft from alert: {$alert->title}",
            'production' => "Non-executable production draft from alert: {$alert->title}",
            'shippings' => "Non-executable shipping draft from alert: {$alert->title}",
            default => "Non-executable inventory reconciliation draft from alert: {$alert->title}",
        };

        $entityId = (int) ($alert->entity_id ?? 0);
        $targetIdentifiers = [[
            'table' => $alert->entity_type ?: $targetModule,
            'id' => $entityId,
            'alert_uuid' => (string) $alert->alert_uuid,
        ]];

        $normalizedPayload = array_merge($prefill, $overrides, [
            'proactive_alert_id' => (int) $alert->id,
            'proactive_alert_uuid' => (string) $alert->alert_uuid,
            'action_type' => (string) ($recommended['action_type'] ?? $defaultActionType),
            'advisory_only' => true,
            'executable' => false,
        ]);

        $previewData = [
            'summary_text' => $summaryText,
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
