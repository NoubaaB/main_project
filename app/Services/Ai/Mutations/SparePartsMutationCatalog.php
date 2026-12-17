<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Services\SpareParts\SparePartsDomainService;

/**
 * Strict Stage 4B allowlist of permitted Spare Parts domain-service mutations.
 *
 * Any module, table, domain service, or action outside this catalog is strictly rejected.
 */
final class SparePartsMutationCatalog
{
    public const MODULE_KEY = 'spare_parts';
    public const DOMAIN_SERVICE = SparePartsDomainService::class;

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
        'create_spare_part' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.create'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'update_spare_part' => [
            'operation_type' => 'update',
            'required_permissions' => ['spare_parts.view', 'spare_parts.edit'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'stock_in' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.stock_in'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'stock_out' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.stock_out'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'return_spare_part' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.stock_in'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'adjust_spare_part_stock' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.edit'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'reverse_spare_part_movement' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.edit'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
        ],
        'bulk_create_spare_parts' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view', 'spare_parts.create'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => true,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject', 'skip'],
        ],
        'bulk_spare_part_movements' => [
            'operation_type' => 'create',
            'required_permissions' => ['spare_parts.view'],
            'default_risk' => AiMutationProposal::RISK_HIGH,
            'is_bulk' => true,
            'atomicity_mode' => 'all_or_nothing',
            'allowed_duplicate_policies' => ['reject'],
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

        $permissions = $meta['required_permissions'];

        if (trim($actionName) === 'reverse_spare_part_movement') {
            $rawDelta = $normalizedPayload['inverse_delta'] ?? null;
            if (is_numeric($rawDelta)) {
                $inverseDelta = (float) $rawDelta;
                if ($inverseDelta < 0) {
                    $permissions[] = 'spare_parts.stock_out';
                } elseif ($inverseDelta > 0) {
                    $permissions[] = 'spare_parts.stock_in';
                }
            }
        }

        if (trim($actionName) === 'bulk_spare_part_movements') {
            $items = is_array($normalizedPayload['items'] ?? null)
                ? $normalizedPayload['items']
                : [];

            if (empty($items)) {
                $permissions[] = 'spare_parts.edit';
            }

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $type = strtolower(trim((string) ($item['type'] ?? '')));
                $permissions[] = match ($type) {
                    'stock_in', 'return' => 'spare_parts.stock_in',
                    'stock_out' => 'spare_parts.stock_out',
                    default => 'spare_parts.edit',
                };
            }
        }

        return array_values(array_unique($permissions));
    }

    public static function resolveMovementTypePermission(string $movementType): string
    {
        return match (strtolower(trim($movementType))) {
            'stock_in', 'return' => 'spare_parts.stock_in',
            'stock_out' => 'spare_parts.stock_out',
            default => 'spare_parts.edit',
        };
    }
}
