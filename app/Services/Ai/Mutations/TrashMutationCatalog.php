<?php

namespace App\Services\Ai\Mutations;

use App\Models\AiMutationProposal;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\Corporal;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Fishery;
use App\Models\FortnightActivity;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\Section;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\StaticCharge;
use App\Models\Supplier;
use App\Models\Team;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseCategory;
use App\Models\Workforce;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Authoritative allowlist catalog for governed Soft Delete & Trash Restore (`trash` module).
 *
 * Security invariants:
 * - Strictly SoftDelete (`deleted_at`) & Restore ONLY — `hard_delete` / `forceDelete` is NEVER allowlisted.
 * - Strictly excludes sensitive/auth/AI/financial-settlement tables (`users`, `roles`, `ai_*`,
 *   `supplier_invoices`, `client_invoices`, `supplier_payments`, `client_payments`, `fiscal_year_closings`, etc.).
 * - Every entity defines explicit view & mutate/delete RBAC permissions.
 */
final class TrashMutationCatalog
{
    public const MODULE_KEY = 'trash';
    public const DOMAIN_SERVICE = TrashDomainService::class;

    public const ACTION_SOFT_DELETE = 'trash.soft_delete';
    public const ACTION_RESTORE = 'trash.restore';

    /**
     * Allowlisted actions mapped to authoritative metadata.
     *
     * @var array<string, array{
     *   operation_type: string,
     *   required_permissions: array<int, string>,
     *   default_risk: string,
     *   is_bulk: bool,
     *   atomicity_mode: string
     * }>
     */
    public const ACTIONS = [
        self::ACTION_SOFT_DELETE => [
            'operation_type' => 'soft_delete',
            'required_permissions' => ['ai.mutations.delete'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
        ],
        self::ACTION_RESTORE => [
            'operation_type' => 'restore',
            'required_permissions' => ['ai.mutations.delete'],
            'default_risk' => AiMutationProposal::RISK_MEDIUM,
            'is_bulk' => false,
            'atomicity_mode' => 'all_or_nothing',
        ],
    ];

    /**
     * Allowlisted SoftDeletes ERP entities.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function entities(): array
    {
        return [
            'fortnight_activities' => [
                'entity' => 'fortnight_activities',
                'label' => 'Fortnight Activities',
                'model_class' => FortnightActivity::class,
                'model_name' => 'FortnightActivity',
                'table' => 'fortnight_activities',
                'view_permissions' => ['workforce.fortnight', 'workforce.view', 'workforce.manage'],
                'delete_permissions' => ['workforce.fortnight', 'workforce.delete', 'workforce.manage'],
                'permission_key' => 'workforce.view',
                'date_column' => 'date',
                'amount_column' => 'price',
                'currency' => 'MAD',
                'relations' => ['workforce:id,full_name', 'section:id,name', 'corporal:id,full_name'],
                'search_columns' => ['fortnight_period'],
                'aliases' => [
                    'fortnight', 'fortnight_activity', 'fortnight_activities', 'fortnight_management',
                    'workforce_activities', 'workforce_activity', 'quinzaine', 'activites_quinzaine',
                    'activite_quinzaine', 'quincena', 'actividades_quincena',
                ],
            ],
            'charges' => [
                'entity' => 'charges',
                'label' => 'Charges',
                'model_class' => Charge::class,
                'model_name' => 'Charge',
                'table' => 'charges',
                'view_permissions' => ['charges.view', 'charges.manage'],
                'delete_permissions' => ['charges.delete', 'charges.manage'],
                'permission_key' => 'charges.view',
                'date_column' => 'date',
                'amount_column' => 'total_price',
                'currency' => 'MAD',
                'relations' => ['supplier:id,name', 'chargeCategory:id,name'],
                'search_columns' => ['description', 'reception_tracking_number'],
                'aliases' => ['charge', 'charges', 'achat', 'achats', 'purchase', 'purchases', 'gastos', 'compras'],
            ],
            'production' => [
                'entity' => 'production',
                'label' => 'Production',
                'model_class' => Production::class,
                'model_name' => 'Production',
                'table' => 'productions',
                'view_permissions' => ['production.view', 'production.manage'],
                'delete_permissions' => ['production.delete', 'production.manage'],
                'permission_key' => 'production.view',
                'date_column' => 'date',
                'amount_column' => 'total_price',
                'currency' => 'MAD',
                'relations' => ['productionCategory:id,name'],
                'search_columns' => ['description', 'production_tracking_number', 'reception_tracking_number'],
                'aliases' => ['production', 'productions', 'produccion'],
            ],
            'shippings' => [
                'entity' => 'shippings',
                'label' => 'Shippings',
                'model_class' => Shipping::class,
                'model_name' => 'Shipping',
                'table' => 'shippings',
                'view_permissions' => ['shippings.view', 'shippings.manage'],
                'delete_permissions' => ['shippings.delete', 'shippings.manage'],
                'permission_key' => 'shippings.view',
                'date_column' => 'date',
                'amount_column' => 'total_price',
                'currency' => 'MAD',
                'relations' => ['client:id,name', 'shippingCategory:id,name'],
                'search_columns' => ['description', 'reception_tracking_number'],
                'aliases' => ['shipping', 'shippings', 'vente', 'ventes', 'sale', 'sales', 'expedition', 'expeditions', 'envios'],
            ],
            'spare_parts' => [
                'entity' => 'spare_parts',
                'label' => 'Spare Parts',
                'model_class' => SparePart::class,
                'model_name' => 'SparePart',
                'table' => 'spare_parts',
                'view_permissions' => ['spare_parts.view', 'spare_parts.manage'],
                'delete_permissions' => ['spare_parts.delete', 'spare_parts.manage'],
                'permission_key' => 'spare_parts.view',
                'date_column' => null,
                'amount_column' => 'unit_price',
                'currency' => 'MAD',
                'relations' => ['category:id,name'],
                'search_columns' => ['name', 'code', 'reference', 'notes'],
                'aliases' => ['spare_part', 'spare_parts', 'pieces', 'pieces_rechange', 'repuestos'],
            ],
            'static_charges' => [
                'entity' => 'static_charges',
                'label' => 'Static Charges',
                'model_class' => StaticCharge::class,
                'model_name' => 'StaticCharge',
                'table' => 'static_charges',
                'view_permissions' => ['settings.static_charges', 'charges.view', 'settings.manage'],
                'delete_permissions' => ['settings.static_charges', 'settings.manage'],
                'permission_key' => 'settings.static_charges',
                'date_column' => null,
                'amount_column' => 'price',
                'currency' => 'MAD',
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['static_charge', 'static_charges', 'charges_fixes'],
            ],
            'quality_controls' => [
                'entity' => 'quality_controls',
                'label' => 'Quality Controls',
                'model_class' => QualityControl::class,
                'model_name' => 'QualityControl',
                'table' => 'quality_controls',
                'view_permissions' => ['quality_control.view', 'production.view'],
                'delete_permissions' => ['quality_control.delete', 'quality_control.manage'],
                'permission_key' => 'quality_control.view',
                'date_column' => 'date',
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['notes', 'lot_number'],
                'aliases' => ['quality_control', 'quality_controls', 'qc', 'controle_qualite'],
            ],
            'clients' => [
                'entity' => 'clients',
                'label' => 'Clients',
                'model_class' => Client::class,
                'model_name' => 'Client',
                'table' => 'clients',
                'view_permissions' => ['shippings.view', 'client_invoices.view', 'settings.manage'],
                'delete_permissions' => ['shippings.delete', 'shippings.manage', 'settings.manage'],
                'permission_key' => 'shippings.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['client', 'clients', 'clientes'],
            ],
            'suppliers' => [
                'entity' => 'suppliers',
                'label' => 'Suppliers',
                'model_class' => Supplier::class,
                'model_name' => 'Supplier',
                'table' => 'suppliers',
                'view_permissions' => ['charges.view', 'supplier_invoices.view', 'settings.manage'],
                'delete_permissions' => ['charges.delete', 'charges.manage', 'settings.manage'],
                'permission_key' => 'charges.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['supplier', 'suppliers', 'fournisseur', 'fournisseurs', 'proveedores'],
            ],
            'warehouses' => [
                'entity' => 'warehouses',
                'label' => 'Warehouses',
                'model_class' => Warehouse::class,
                'model_name' => 'Warehouse',
                'table' => 'warehouses',
                'view_permissions' => ['warehouses.view', 'settings.warehouses'],
                'delete_permissions' => ['warehouses.delete', 'warehouses.manage', 'settings.warehouses', 'settings.manage'],
                'permission_key' => 'warehouses.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['warehouse', 'warehouses', 'entrepot', 'entrepots', 'chambre', 'almacenes'],
            ],
            'fish_types' => [
                'entity' => 'fish_types',
                'label' => 'Fish Types',
                'model_class' => FishType::class,
                'model_name' => 'FishType',
                'table' => 'fish_types',
                'view_permissions' => ['settings.fish', 'warehouses.view', 'production.view', 'charges.view'],
                'delete_permissions' => ['settings.fish', 'settings.manage'],
                'permission_key' => 'settings.fish',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name_en', 'name_fr', 'name_es', 'name_in_invoice'],
                'aliases' => ['fish_type', 'fish_types', 'species', 'espece', 'especes', 'poissons', 'especies'],
            ],
            'fish_families' => [
                'entity' => 'fish_families',
                'label' => 'Fish Families',
                'model_class' => FishFamily::class,
                'model_name' => 'FishFamily',
                'table' => 'fish_families',
                'view_permissions' => ['settings.fish', 'warehouses.view'],
                'delete_permissions' => ['settings.fish', 'settings.manage'],
                'permission_key' => 'settings.fish',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['fish_family', 'fish_families', 'familles_poisson'],
            ],
            'workforces' => [
                'entity' => 'workforces',
                'label' => 'Workforce',
                'model_class' => Workforce::class,
                'model_name' => 'Workforce',
                'table' => 'workforces',
                'view_permissions' => ['workforce.view', 'workforce.manage'],
                'delete_permissions' => ['workforce.delete', 'workforce.manage'],
                'permission_key' => 'workforce.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['full_name', 'cni'],
                'aliases' => ['workforce', 'workforces', 'worker', 'workers', 'ouvrier', 'ouvriers', 'personnel'],
            ],
            'sections' => [
                'entity' => 'sections',
                'label' => 'Sections',
                'model_class' => Section::class,
                'model_name' => 'Section',
                'table' => 'sections',
                'view_permissions' => ['workforce.sections', 'workforce.view'],
                'delete_permissions' => ['workforce.sections', 'workforce.manage'],
                'permission_key' => 'workforce.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['section', 'sections'],
            ],
            'corporals' => [
                'entity' => 'corporals',
                'label' => 'Corporals',
                'model_class' => Corporal::class,
                'model_name' => 'Corporal',
                'table' => 'corporals',
                'view_permissions' => ['workforce.corporals', 'workforce.view'],
                'delete_permissions' => ['workforce.corporals', 'workforce.manage'],
                'permission_key' => 'workforce.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['full_name', 'cni'],
                'aliases' => ['corporal', 'corporals', 'caporal', 'caporaux'],
            ],
            'teams' => [
                'entity' => 'teams',
                'label' => 'Teams',
                'model_class' => Team::class,
                'model_name' => 'Team',
                'table' => 'teams',
                'view_permissions' => ['workforce.teams', 'workforce.view'],
                'delete_permissions' => ['workforce.teams', 'workforce.manage'],
                'permission_key' => 'workforce.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['team', 'teams', 'equipe', 'equipes'],
            ],
            'charge_categories' => [
                'entity' => 'charge_categories',
                'label' => 'Charge Categories',
                'model_class' => ChargeCategory::class,
                'model_name' => 'ChargeCategory',
                'table' => 'charge_categories',
                'view_permissions' => ['charges.view', 'settings.charges'],
                'delete_permissions' => ['settings.charges', 'settings.manage'],
                'permission_key' => 'settings.charges',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['charge_category', 'charge_categories', 'categories', 'category'],
            ],
            'production_categories' => [
                'entity' => 'production_categories',
                'label' => 'Production Categories',
                'model_class' => ProductionCategory::class,
                'model_name' => 'ProductionCategory',
                'table' => 'production_categories',
                'view_permissions' => ['production.view', 'settings.production'],
                'delete_permissions' => ['settings.production', 'settings.manage'],
                'permission_key' => 'settings.production',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['production_category', 'production_categories'],
            ],
            'shipping_categories' => [
                'entity' => 'shipping_categories',
                'label' => 'Shipping Categories',
                'model_class' => ShippingCategory::class,
                'model_name' => 'ShippingCategory',
                'table' => 'shipping_categories',
                'view_permissions' => ['shippings.view', 'settings.shippings'],
                'delete_permissions' => ['settings.shippings', 'settings.manage'],
                'permission_key' => 'settings.shippings',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['shipping_category', 'shipping_categories'],
            ],
            'spare_part_categories' => [
                'entity' => 'spare_part_categories',
                'label' => 'Spare Part Categories',
                'model_class' => SparePartCategory::class,
                'model_name' => 'SparePartCategory',
                'table' => 'spare_part_categories',
                'view_permissions' => ['spare_parts.view'],
                'delete_permissions' => ['spare_parts.delete', 'spare_parts.manage'],
                'permission_key' => 'spare_parts.view',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['spare_part_category', 'spare_part_categories'],
            ],
            'warehouse_categories' => [
                'entity' => 'warehouse_categories',
                'label' => 'Warehouse Categories',
                'model_class' => WarehouseCategory::class,
                'model_name' => 'WarehouseCategory',
                'table' => 'warehouse_categories',
                'view_permissions' => ['warehouses.view', 'settings.warehouses'],
                'delete_permissions' => ['settings.warehouses', 'settings.manage'],
                'permission_key' => 'settings.warehouses',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['warehouse_category', 'warehouse_categories'],
            ],
            'origins' => [
                'entity' => 'origins',
                'label' => 'Origins',
                'model_class' => Origin::class,
                'model_name' => 'Origin',
                'table' => 'origins',
                'view_permissions' => ['settings.manage', 'charges.view'],
                'delete_permissions' => ['settings.manage'],
                'permission_key' => 'settings.manage',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['origin', 'origins'],
            ],
            'fisheries' => [
                'entity' => 'fisheries',
                'label' => 'Fisheries',
                'model_class' => Fishery::class,
                'model_name' => 'Fishery',
                'table' => 'fisheries',
                'view_permissions' => ['settings.manage', 'charges.view'],
                'delete_permissions' => ['settings.manage'],
                'permission_key' => 'settings.manage',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['fishery', 'fisheries'],
            ],
            'ships' => [
                'entity' => 'ships',
                'label' => 'Ships',
                'model_class' => Ship::class,
                'model_name' => 'Ship',
                'table' => 'ships',
                'view_permissions' => ['settings.manage', 'charges.view', 'shippings.view'],
                'delete_permissions' => ['settings.manage'],
                'permission_key' => 'settings.manage',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['ship', 'ships', 'bateau', 'bateaux'],
            ],
            'trucks' => [
                'entity' => 'trucks',
                'label' => 'Trucks',
                'model_class' => Truck::class,
                'model_name' => 'Truck',
                'table' => 'trucks',
                'view_permissions' => ['settings.manage', 'charges.view', 'shippings.view'],
                'delete_permissions' => ['settings.manage'],
                'permission_key' => 'settings.manage',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name', 'plate_number'],
                'aliases' => ['truck', 'trucks', 'camion', 'camions'],
            ],
            'package_types' => [
                'entity' => 'package_types',
                'label' => 'Package Types',
                'model_class' => PackageType::class,
                'model_name' => 'PackageType',
                'table' => 'package_types',
                'view_permissions' => ['settings.packages', 'warehouses.view'],
                'delete_permissions' => ['settings.packages', 'settings.manage'],
                'permission_key' => 'settings.packages',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['package_type', 'package_types', 'emballage', 'emballages'],
            ],
            'guano_types' => [
                'entity' => 'guano_types',
                'label' => 'Guano Types',
                'model_class' => GuanoType::class,
                'model_name' => 'GuanoType',
                'table' => 'guano_types',
                'view_permissions' => ['settings.guano', 'production.view'],
                'delete_permissions' => ['settings.guano', 'settings.manage'],
                'permission_key' => 'settings.guano',
                'date_column' => null,
                'amount_column' => null,
                'currency' => null,
                'relations' => [],
                'search_columns' => ['name'],
                'aliases' => ['guano_type', 'guano_types', 'guano'],
            ],
        ];
    }

    /**
     * Resolve an entity key or friendly alias into its authoritative metadata entry.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveEntity(?string $raw): ?array
    {
        $clean = strtolower(trim((string) ($raw ?? '')));
        if ($clean === '') {
            return null;
        }

        $normalized = preg_replace('/[\s\-]+/', '_', $clean) ?? $clean;
        $entities = self::entities();

        if (isset($entities[$normalized])) {
            return $entities[$normalized];
        }

        foreach ($entities as $meta) {
            if (strtolower((string) $meta['model_name']) === $normalized
                || strtolower((string) $meta['table']) === $normalized
            ) {
                return $meta;
            }
            foreach ($meta['aliases'] ?? [] as $alias) {
                if (strtolower((string) $alias) === $normalized) {
                    return $meta;
                }
            }
        }

        return null;
    }

    /**
     * Check whether a user holds at least one view permission for an allowlisted entity.
     *
     * @param array<string, mixed> $entityMeta
     */
    public static function userCanViewEntity(User $user, array $entityMeta): bool
    {
        foreach ((array) ($entityMeta['view_permissions'] ?? []) as $perm) {
            if (is_string($perm) && trim($perm) !== '' && $user->hasPermission($perm)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the single module permission satisfied by the user for soft-delete/restore on an entity,
     * or null if the user lacks every allowed module permission for that entity.
     *
     * @param array<string, mixed> $entityMeta
     */
    public static function resolveSatisfiedDeletePermission(User $user, array $entityMeta): ?string
    {
        foreach ((array) ($entityMeta['delete_permissions'] ?? []) as $perm) {
            if (is_string($perm) && trim($perm) !== '' && $user->hasPermission($perm)) {
                return $perm;
            }
        }

        return null;
    }

    /**
     * Normalize flexible user dates (`2026/12/20`, `2026-12-20`, `20/12/2026`, ISO) to `YYYY-MM-DD`.
     */
    public static function normalizeDate(?string $raw): ?string
    {
        $clean = trim((string) ($raw ?? ''));
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})(?:\b|T|\s)/', $clean, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $clean, $m)) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        try {
            return Carbon::parse($clean)->format('Y-m-d');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Build a consistent, client-safe preview/listing row summary for any allowlisted SoftDeletes model.
     *
     * @param array<string, mixed> $entityMeta
     * @return array<string, mixed>
     */
    public static function formatRecordSummary(array $entityMeta, Model $record): array
    {
        $entity = (string) $entityMeta['entity'];
        $dateCol = $entityMeta['date_column'] ?? null;
        $amountCol = $entityMeta['amount_column'] ?? null;
        $currency = $entityMeta['currency'] ?? null;

        $dateStr = null;
        if (is_string($dateCol) && $dateCol !== '' && isset($record->{$dateCol}) && $record->{$dateCol} !== null) {
            $rawDate = $record->{$dateCol};
            $dateStr = $rawDate instanceof \DateTimeInterface
                ? $rawDate->format('Y-m-d')
                : self::normalizeDate((string) $rawDate);
        }

        $amount = null;
        if (is_string($amountCol) && $amountCol !== '' && isset($record->{$amountCol}) && is_numeric($record->{$amountCol})) {
            $amount = round((float) $record->{$amountCol}, 2);
        }

        $deletedAt = null;
        if (isset($record->deleted_at) && $record->deleted_at !== null) {
            $deletedAt = $record->deleted_at instanceof \DateTimeInterface
                ? $record->deleted_at->format(DATE_ATOM)
                : (string) $record->deleted_at;
        }

        $label = self::buildRecordLabel($entity, $record, $dateStr);

        $row = [
            'id' => (int) $record->getKey(),
            'entity' => $entity,
            'model_name' => (string) $entityMeta['model_name'],
            'date' => $dateStr,
            'label' => $label,
            'amount' => $amount,
            'price' => $amount,
            'currency' => $currency,
            'status' => $deletedAt !== null ? 'trashed' : 'active',
            'deleted_at' => $deletedAt,
        ];

        if ($entity === 'fortnight_activities') {
            $wfName = $record->relationLoaded('workforce') ? ($record->workforce?->full_name ?? $record->workforce?->name ?? null) : null;
            $secName = $record->relationLoaded('section') ? ($record->section?->name ?? null) : null;
            $corpName = $record->relationLoaded('corporal') ? ($record->corporal?->full_name ?? $record->corporal?->name ?? null) : null;
            $row['workforce_id'] = $record->workforce_id ? (int) $record->workforce_id : null;
            $row['workforce_name'] = $wfName ?: ($record->workforce_id ? ('Workforce #' . $record->workforce_id) : null);
            $row['section_name'] = $secName;
            $row['corporal_name'] = $corpName;
            $row['fortnight_period'] = (string) ($record->fortnight_period ?? '');
            $row['is_fixed_price'] = (bool) ($record->is_fixed_price ?? false);
        }

        return $row;
    }

    private static function buildRecordLabel(string $entity, Model $record, ?string $dateStr): string
    {
        $id = (int) $record->getKey();

        if ($entity === 'fortnight_activities') {
            $wfResolved = $record->relationLoaded('workforce') ? ($record->workforce?->full_name ?? $record->workforce?->name ?? null) : null;
            $wf = $wfResolved ? (string) $wfResolved : ('Workforce #' . ($record->workforce_id ?? $id));
            $unit = null;
            if ($record->relationLoaded('section') && $record->section?->name) {
                $unit = (string) $record->section->name;
            } elseif ($record->relationLoaded('corporal') && ($record->corporal?->full_name ?? $record->corporal?->name)) {
                $unit = (string) ($record->corporal->full_name ?? $record->corporal->name);
            }
            $period = trim((string) ($record->fortnight_period ?? ''));
            $parts = array_filter([$wf, $unit, $period !== '' ? "({$period})" : null]);

            return implode(' · ', $parts);
        }

        if ($entity === 'charges') {
            $supplier = $record->relationLoaded('supplier') ? ($record->supplier?->name ?? null) : null;
            $cat = $record->relationLoaded('chargeCategory') ? ($record->chargeCategory?->name ?? null) : null;
            $parts = array_filter(["Charge #{$id}", $supplier, $cat]);

            return implode(' · ', $parts);
        }

        if ($entity === 'production') {
            $cat = $record->relationLoaded('productionCategory') ? ($record->productionCategory?->name ?? null) : null;
            $lot = trim((string) ($record->lot_number ?? ''));
            $parts = array_filter(["Production #{$id}", $cat, $lot !== '' ? "Lot {$lot}" : null]);

            return implode(' · ', $parts);
        }

        if ($entity === 'shippings') {
            $client = $record->relationLoaded('client') ? ($record->client?->name ?? null) : null;
            $cat = $record->relationLoaded('shippingCategory') ? ($record->shippingCategory?->name ?? null) : null;
            $parts = array_filter(["Shipping #{$id}", $client, $cat]);

            return implode(' · ', $parts);
        }

        if ($entity === 'spare_parts') {
            $code = trim((string) ($record->code ?? $record->reference ?? ''));
            $name = trim((string) ($record->name ?? ''));
            $parts = array_filter([$code !== '' ? "[{$code}]" : null, $name !== '' ? $name : "SparePart #{$id}"]);

            return implode(' ', $parts);
        }

        $name = trim((string) ($record->full_name ?? $record->name ?? $record->name_en ?? $record->name_fr ?? $record->name_es ?? $record->title ?? ''));
        if ($name !== '') {
            return $name;
        }

        return "#{$id}" . ($dateStr ? " ({$dateStr})" : '');
    }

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
        return self::ACTIONS[trim($actionName)] ?? null;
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
     * Resolve authoritative required permissions for a `trash` proposal.
     *
     * @param array<string, mixed> $normalizedPayload
     * @return array<int, string>
     */
    public static function resolveRequiredPermissions(string $actionName, array $normalizedPayload = []): array
    {
        $action = self::getAction($actionName);
        if (!$action) {
            return [];
        }

        $perms = array_values((array) ($action['required_permissions'] ?? ['ai.mutations.delete']));

        $modulePerm = trim((string) ($normalizedPayload['module_permission'] ?? ''));
        if ($modulePerm !== '') {
            $perms[] = $modulePerm;
        }

        return array_values(array_unique($perms));
    }
}
