<?php

namespace App\Services\Ai\Mutations;

/**
 * Central allowlist dispatcher across Stage 4B (spare_parts), Stage 4D (charges),
 * Stage 4E (production), Stage 4F (shippings), and Stage 5A (data_entry).
 *
 * Strictly rejects any other module (`supplier_invoices`, `client_invoices`,
 * `payments`, `inventory`, `warehouse_transfers`, `users`, `roles`, `settings`, etc.).
 */
final class AiMutationCatalogRegistry
{
    /**
     * Map of allowlisted module keys to their authoritative catalog classes.
     *
     * @var array<string, class-string>
     */
    private const MODULE_CATALOGS = [
        SparePartsMutationCatalog::MODULE_KEY => SparePartsMutationCatalog::class,
        ChargesMutationCatalog::MODULE_KEY => ChargesMutationCatalog::class,
        ProductionMutationCatalog::MODULE_KEY => ProductionMutationCatalog::class,
        ShippingsMutationCatalog::MODULE_KEY => ShippingsMutationCatalog::class,
        DataEntryMutationCatalog::MODULE_KEY => DataEntryMutationCatalog::class,
        TrashMutationCatalog::MODULE_KEY => TrashMutationCatalog::class,
    ];

    /**
     * @return array<int, string>
     */
    public static function allowedModules(): array
    {
        return array_keys(self::MODULE_CATALOGS);
    }

    public static function isAllowlistedModule(string $moduleKey): bool
    {
        return isset(self::MODULE_CATALOGS[trim($moduleKey)]);
    }

    public static function isAllowlistedAction(string $moduleKey, string $actionName): bool
    {
        $module = trim($moduleKey);
        if (!isset(self::MODULE_CATALOGS[$module])) {
            return false;
        }

        $catalog = self::MODULE_CATALOGS[$module];

        return $catalog::isAllowlistedAction($module, trim($actionName));
    }

    public static function isAllowlistedProposal(string $moduleKey, string $actionName, string $domainService): bool
    {
        $module = trim($moduleKey);
        if (!isset(self::MODULE_CATALOGS[$module])) {
            return false;
        }

        $catalog = self::MODULE_CATALOGS[$module];

        return $catalog::isAllowlistedProposal($module, trim($actionName), trim($domainService));
    }

    /**
     * @param array<string, mixed> $normalizedPayload
     * @return array<int, string>
     */
    public static function resolveRequiredPermissions(
        string $moduleKey,
        string $actionName,
        array $normalizedPayload = []
    ): array {
        $module = trim($moduleKey);
        if (!isset(self::MODULE_CATALOGS[$module])) {
            return [];
        }

        $catalog = self::MODULE_CATALOGS[$module];

        return $catalog::resolveRequiredPermissions(trim($actionName), $normalizedPayload);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getAction(string $moduleKey, string $actionName): ?array
    {
        $module = trim($moduleKey);
        if (!isset(self::MODULE_CATALOGS[$module])) {
            return null;
        }

        $catalog = self::MODULE_CATALOGS[$module];

        return $catalog::getAction(trim($actionName));
    }

    public static function domainServiceForModule(string $moduleKey): ?string
    {
        $module = trim($moduleKey);
        if (!isset(self::MODULE_CATALOGS[$module])) {
            return null;
        }

        $catalog = self::MODULE_CATALOGS[$module];

        return $catalog::DOMAIN_SERVICE;
    }
}
