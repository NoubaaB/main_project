<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Services\Shippings\ShippingsDomainService;

/**
 * Strict Stage 4F allowlist of permitted Shippings domain-service mutations.
 *
 * Any module, table, domain service, or action outside this catalog is strictly rejected.
 */
final class ShippingsMutationCatalog
{
    public const MODULE_KEY = 'shippings';
    public const DOMAIN_SERVICE = ShippingsDomainService::class;

    /**
     * Allowlisted actions mapped to authoritative metadata and base permissions.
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
        'create_draft_shipping' => [
            'operation_type' => 'create',
            'required_permissions' => ['shippings.view', 'shippings.create'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'update_draft_shipping' => [
            'operation_type' => 'update',
            'required_permissions' => ['shippings.view', 'shippings.edit'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'submit_draft_shipping' => [
            'operation_type' => 'update',
            'required_permissions' => ['shippings.view', 'shippings.edit'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'cancel_draft_shipping' => [
            'operation_type' => 'soft_delete',
            'required_permissions' => ['shippings.view', 'shippings.delete'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'bulk_create_draft_shippings' => [
            'operation_type' => 'create',
            'required_permissions' => ['shippings.view', 'shippings.create'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => true,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject', 'skip'],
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
     * Authoritatively compute required module permissions from action + normalized payload
     * so client-submitted or tampered stored permission lists are never blindly trusted.
     *
     * @param array<string, mixed> $normalizedPayload
     * @return array<int, string>
     */
    public static function resolveRequiredPermissions(string $actionName, array $normalizedPayload = []): array
    {
        $meta = self::getAction($actionName);
        if ($meta === null) {
            return [];
        }

        return array_values(array_unique($meta['required_permissions']));
    }
}
