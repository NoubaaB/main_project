<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;

/**
 * Authoritative allowlist catalog for Stage 5A AI Data Entry Engine (`data_entry`).
 *
 * All writes route strictly through `AiDataEntryExecutionService` + `DataEntryTableRegistry`
 * adapters; arbitrary tables, raw SQL, and hard deletes are strictly prohibited.
 */
final class DataEntryMutationCatalog
{
    public const MODULE_KEY = 'data_entry';
    public const DOMAIN_SERVICE = AiDataEntryExecutionService::class;

    /**
     * Allowlisted actions mapped to authoritative metadata.
     *
     * @var array<string, array{
     *   operation_type: string,
     *   required_permissions: array<int, string>,
     *   default_risk: string,
     *   is_bulk: bool,
     *   atomicity_mode: string,
     *   allowed_duplicate_policies: array<int, string>
     * }>
     */
    public const ACTIONS = [
        'data_entry.batch' => [
            'operation_type' => 'insert',
            'required_permissions' => [],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'per_chunk',
            'allowed_duplicate_policies' => ['reject', 'skip', 'update'],
        ],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function allActions(): array
    {
        return self::ACTIONS;
    }

    /**
     * @return array<int, string>
     */
    public static function actionNames(): array
    {
        return array_keys(self::ACTIONS);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getAction(string $actionName): ?array
    {
        $clean = trim($actionName);

        return self::ACTIONS[$clean] ?? null;
    }

    public static function isAllowlistedAction(string $moduleKey, string $actionName): bool
    {
        return trim($moduleKey) === self::MODULE_KEY && isset(self::ACTIONS[trim($actionName)]);
    }

    public static function isAllowlistedProposal(string $moduleKey, string $actionName, string $domainService): bool
    {
        return self::isAllowlistedAction($moduleKey, $actionName)
            && trim($domainService) === self::DOMAIN_SERVICE;
    }

    /**
     * Domain table permissions for `data_entry` use OR semantics within each adapter's
     * permission list and are enforced authoritatively via `DataEntryTableRegistry::canUserMutateTable()`
     * on proposal staging, pre-execution, and every chunk.
     *
     * @param array<string, mixed> $normalizedPayload
     * @return array<int, string>
     */
    public static function resolveRequiredPermissions(string $actionName, array $normalizedPayload = []): array
    {
        return [];
    }
}
