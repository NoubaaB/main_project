<?php

namespace App\Services\Ai\Agent;

use App\Models\User;

/**
 * Contract for native AI agent tools callable by the LLM orchestrator.
 */
interface AiToolInterface
{
    public function name(): string;

    public function description(): string;

    /**
     * OpenAI JSON Schema describing the tool's input parameters.
     *
     * @return array<string, mixed>
     */
    public function parametersSchema(): array;

    /**
     * Role permissions authorizing this tool (OR semantics when non-empty).
     *
     * @return array<int, string>
     */
    public function requiredPermissions(): array;

    public function isReadOnly(): bool;

    public function timeoutSeconds(): int;

    /**
     * Validate and normalize raw tool arguments prior to execution.
     *
     * @param array<string, mixed> $arguments
     * @return array{valid: bool, arguments: array<string, mixed>, errors: array<int, string>}
     */
    public function validateArguments(array $arguments): array;

    /**
     * Execute the tool strictly within the authenticated user's RBAC scope.
     *
     * @param array<string, mixed> $validatedArguments
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function execute(User $user, array $validatedArguments, array $context = []): array;
}
