<?php

namespace App\Services\Ai\Mutations;

use App\Models\Role;
use App\Models\User;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\Agent\AiToolInterface;
use InvalidArgumentException;
use LogicException;

/**
 * Isolated Stage 4B/4D/4E/4F registry for proposal-only mutation tools.
 *
 * Kept strictly separate from `AiToolRegistry` (which remains 100% read-only).
 * Exposes `propose_spare_part_mutation` / `propose_charge_mutation` / `propose_production_mutation` / `propose_shipping_mutation`
 * ONLY when `AI_MUTATIONS_ENABLED=true` AND the user holds `ai.mutations.propose` AND the
 * tool's required module permission(s) (e.g. `spare_parts.view`, `charges.view`, `production.view`, `shippings.view`).
 */
class AiProposalToolRegistry
{
    private const ALLOWED_PROPOSAL_TOOLS = [
        'propose_spare_part_mutation',
        'propose_charge_mutation',
        'propose_production_mutation',
        'propose_shipping_mutation',
        'propose_data_entry_batch',
        'propose_trash_mutation',
    ];

    /** @var array<string, AiToolInterface> */
    private array $tools = [];

    public function __construct(
        private AiMutationPermissionGuard $mutationGuard,
        private AiPermissionGuard $aiGuard
    ) {}

    public function register(AiToolInterface $tool): void
    {
        $name = trim($tool->name());
        if ($name === '') {
            throw new InvalidArgumentException('Proposal tool name cannot be empty.');
        }

        if (!in_array($name, self::ALLOWED_PROPOSAL_TOOLS, true)) {
            throw new LogicException(
                "Tool '{$name}' is not allowlisted for Stage 4B AiProposalToolRegistry."
            );
        }

        $this->tools[$name] = $tool;
    }

    /**
     * @return array<string, AiToolInterface>
     */
    public function all(): array
    {
        return $this->tools;
    }

    public function get(string $name): ?AiToolInterface
    {
        return $this->tools[trim($name)] ?? null;
    }

    /**
     * Check whether at least one registered proposal tool can be exposed to this user.
     */
    public function canExposeTools(User $user): bool
    {
        if (!$this->mutationGuard->isKillSwitchEnabled()) {
            return false;
        }

        // hasMutationPermission() refreshes $user and $user->role from DB so active/role/permission checks stay fresh.
        if (!$this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose')) {
            return false;
        }

        if ($user->is_active === false || !$this->aiGuard->canAccessAssistant($user)) {
            return false;
        }

        foreach ($this->tools as $tool) {
            $check = $this->canExecuteProposalTool($user, $tool);
            if (!empty($check['allowed'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate whether the user is permitted to invoke a registered proposal tool.
     *
     * @return array{allowed: bool, required_permissions: array<int, string>, reason: ?string}
     */
    public function canExecuteProposalTool(User $user, AiToolInterface $tool): array
    {
        $toolPermissions = array_values(array_unique(array_filter(
            array_map('strval', $tool->requiredPermissions()),
            static fn (string $p): bool => trim($p) !== ''
        )));
        $required = array_values(array_unique(array_merge(
            ['ai.mutations.propose'],
            $toolPermissions
        )));

        if (!$this->mutationGuard->isKillSwitchEnabled()) {
            return [
                'allowed' => false,
                'required_permissions' => $required,
                'reason' => 'AI mutations are disabled by the global kill switch.',
            ];
        }

        // Call hasMutationPermission() FIRST so $user and $user->role are refreshed from DB
        // before evaluating is_active, ai_prompt.view, and module permissions.
        $hasProposePermission = $this->mutationGuard->hasMutationPermission($user, 'ai.mutations.propose');

        if ($user->is_active === false) {
            return [
                'allowed' => false,
                'required_permissions' => $required,
                'reason' => 'User account is inactive.',
            ];
        }

        if (!$this->aiGuard->canAccessAssistant($user)) {
            return [
                'allowed' => false,
                'required_permissions' => array_values(array_unique(array_merge(['ai_prompt.view'], $required))),
                'reason' => 'Missing ai_prompt.view permission.',
            ];
        }

        if (!$hasProposePermission) {
            return [
                'allowed' => false,
                'required_permissions' => $required,
                'reason' => 'Missing required explicit opt-in permission: ai.mutations.propose.',
            ];
        }

        foreach ($toolPermissions as $perm) {
            if (Role::isExplicitOptInPermission($perm)) {
                if (!$this->mutationGuard->hasMutationPermission($user, $perm)) {
                    return [
                        'allowed' => false,
                        'required_permissions' => $required,
                        'reason' => "Missing required explicit opt-in permission: {$perm}.",
                    ];
                }
                continue;
            }

            if (!$user->hasPermission($perm)) {
                return [
                    'allowed' => false,
                    'required_permissions' => $required,
                    'reason' => "Missing required module permission: {$perm}.",
                ];
            }
        }

        return [
            'allowed' => true,
            'required_permissions' => $required,
            'reason' => null,
        ];
    }

    /**
     * @return array<string, AiToolInterface>
     */
    public function getAuthorizedTools(User $user): array
    {
        if (!$this->canExposeTools($user)) {
            return [];
        }

        $authorized = [];
        foreach ($this->tools as $name => $tool) {
            $check = $this->canExecuteProposalTool($user, $tool);
            if (!empty($check['allowed'])) {
                $authorized[$name] = $tool;
            }
        }

        return $authorized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getOpenAiToolDefinitions(User $user): array
    {
        $definitions = [];

        foreach ($this->getAuthorizedTools($user) as $tool) {
            $parameters = $tool->parametersSchema();
            if (empty($parameters)) {
                $parameters = [
                    'type' => 'object',
                    'properties' => (object) [],
                ];
            }

            $definitions[] = [
                'type' => 'function',
                'function' => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                    'parameters' => $parameters,
                ],
            ];
        }

        return $definitions;
    }
}
