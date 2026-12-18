<?php

namespace App\Services\Ai\Agent;

use App\Models\User;
use LogicException;

/**
 * Registry of native read-only AI tools with per-user RBAC filtering and OpenAI schema export.
 */
class AiToolRegistry
{
    /** @var array<string, AiToolInterface> */
    private array $tools = [];

    private AiPermissionGuard $permissionGuard;

    public function __construct(?AiPermissionGuard $permissionGuard = null)
    {
        $this->permissionGuard = $permissionGuard ?? app(AiPermissionGuard::class);
    }

    public function register(AiToolInterface $tool): void
    {
        if (!$tool->isReadOnly()) {
            throw new LogicException(
                "Tool '{$tool->name()}' is not read-only and cannot be registered in Phase 2."
            );
        }

        $name = trim($tool->name());
        if ($name === '') {
            throw new \InvalidArgumentException('AI tool name cannot be empty.');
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
     * Return all registered tools the user is currently permitted to execute.
     *
     * @return array<string, AiToolInterface>
     */
    public function getAuthorizedTools(User $user): array
    {
        $authorized = [];

        foreach ($this->tools as $name => $tool) {
            $check = $this->permissionGuard->canExecuteTool($user, $tool);
            if (!empty($check['allowed'])) {
                $authorized[$name] = $tool;
            }
        }

        return $authorized;
    }

    /**
     * Return authorized tool names for the given user.
     *
     * @return array<int, string>
     */
    public function getAuthorizedToolNames(User $user): array
    {
        return array_values(array_map(
            static fn (AiToolInterface $tool): string => $tool->name(),
            $this->getAuthorizedTools($user)
        ));
    }

    /**
     * Export OpenAI-compatible function tool definitions scoped to the user's permissions.
     *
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
