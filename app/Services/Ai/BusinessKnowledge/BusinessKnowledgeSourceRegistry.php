<?php

namespace App\Services\Ai\BusinessKnowledge;

use App\Models\AiBusinessRuleVersion;
use App\Models\User;

/**
 * Whitelisted server-side registry of ERP data sources, aggregates, fields,
 * and filter operators available to the Business Knowledge & Rules Center.
 *
 * Any source_key, aggregate, field, or filter operator outside this registry
 * is rejected at validation and execution time (zero dynamic SQL interpolation).
 */
class BusinessKnowledgeSourceRegistry
{
    public const AGG_SUM = 'SUM';
    public const AGG_AVG = 'AVG';
    public const AGG_COUNT = 'COUNT';

    public const ALLOWED_AGGREGATES = [
        self::AGG_SUM,
        self::AGG_AVG,
        self::AGG_COUNT,
    ];

    public const OP_EQ = '=';
    public const OP_NEQ = '!=';
    public const OP_EQ_CI = 'eq_ci';
    public const OP_CONTAINS_CI = 'contains_ci';
    public const OP_IN = 'in';
    public const OP_NOT_IN = 'not_in';
    public const OP_IS_NULL = 'is_null';
    public const OP_IS_NOT_NULL = 'is_not_null';

    public const ALLOWED_FILTER_OPERATORS = [
        self::OP_EQ,
        self::OP_NEQ,
        self::OP_EQ_CI,
        self::OP_CONTAINS_CI,
        self::OP_IN,
        self::OP_NOT_IN,
        self::OP_IS_NULL,
        self::OP_IS_NOT_NULL,
    ];

    public const ALLOWED_RUNTIME_FILTERS = [
        'date_from',
        'date_to',
        'fish_type_id',
        'guano_type_id',
        'fish_process_type_id',
        'supplier_id',
        'client_id',
        'warehouse_id',
        'production_category_id',
        'charge_category_id',
        'shipping_category_id',
    ];

    /**
     * Authoritative source definitions matching SPEC.md Section 4.3.
     *
     * @var array<string, array<string, mixed>>
     */
    private const SOURCES = [
        'production_details' => [
            'source_key' => 'production_details',
            'label_en' => 'Production Details',
            'label_fr' => 'Détails de Production',
            'label_es' => 'Detalles de Producción',
            'base_table' => 'detail_productions',
            'date_field' => 'productions.date',
            'required_permissions' => ['production.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => ['weight', 'total_price', 'nbr_box', 'secondary_packaging_cost'],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'stockable_type',
                'fish_process_type_name',
                'fish_process_type_id',
                'fish_process_legacy',
                'fish_type_type',
                'fish_type_id',
                'fish_family_id',
                'guano_type_name',
                'guano_type_id',
                'guano_process',
                'production_category_id',
                'detail_production_category_id',
                'production_type',
                'warehouse_id',
                'warehouse_operation',
                'supplier_id',
                'client_id',
                'production_has_hgt_fish',
                'production_only_hgt_fish',
                'production_linked_to_eligible_hgt_charge',
            ],
        ],
        'productions_header' => [
            'source_key' => 'productions_header',
            'label_en' => 'Productions (Header)',
            'label_fr' => 'Productions (En-tête)',
            'label_es' => 'Producciones (Cabecera)',
            'base_table' => 'productions',
            'date_field' => 'productions.date',
            'required_permissions' => ['production.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => [
                'total_weight',
                'total_price',
                'fresh_reception_weight',
                'frozen_production_weight',
                'guano_production_weight',
                'equilibrium',
            ],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'production_category_id',
                'production_type',
                'supplier_id',
                'client_id',
                'fishery_id',
                'ship_id',
                'origin_id',
            ],
        ],
        'charge_details' => [
            'source_key' => 'charge_details',
            'label_en' => 'Charge / Reception Details',
            'label_fr' => 'Détails de Charges / Réceptions',
            'label_es' => 'Detalles de Cargas / Recepciones',
            'base_table' => 'detail_charges',
            'date_field' => 'charges.date',
            'required_permissions' => ['charges.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => ['weight', 'weight_invoice', 'total_price', 'nbr_box'],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'stockable_type',
                'fish_process_type_name',
                'fish_process_type_id',
                'fish_process_legacy',
                'fish_type_type',
                'fish_type_id',
                'fish_family_id',
                'guano_type_name',
                'guano_type_id',
                'guano_process',
                'charge_category_id',
                'charge_is_production',
                'detail_charge_category_id',
                'warehouse_id',
                'warehouse_operation',
                'supplier_id',
                'linked_to_hgt_production',
                'linked_to_pure_hgt_production',
            ],
        ],
        'charges_header' => [
            'source_key' => 'charges_header',
            'label_en' => 'Charges / Receptions (Header)',
            'label_fr' => 'Charges / Réceptions (En-tête)',
            'label_es' => 'Cargas / Recepciones (Cabecera)',
            'base_table' => 'charges',
            'date_field' => 'charges.date',
            'required_permissions' => ['charges.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => ['total_weight', 'total_weight_invoice', 'total_price', 'tva_amount', 'total_ttc'],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'charge_category_id',
                'charge_is_production',
                'supplier_id',
                'fishery_id',
                'ship_id',
                'origin_id',
            ],
        ],
        'shipping_details' => [
            'source_key' => 'shipping_details',
            'label_en' => 'Shipping Details',
            'label_fr' => 'Détails d’Expéditions',
            'label_es' => 'Detalles de Envíos',
            'base_table' => 'detail_shippings',
            'date_field' => 'shippings.date',
            'required_permissions' => ['shippings.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => ['weight', 'total_price', 'nbr_box'],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'stockable_type',
                'fish_process_type_name',
                'fish_process_legacy',
                'fish_type_id',
                'guano_type_id',
                'guano_process',
                'shipping_category_id',
                'direction',
                'client_id',
                'warehouse_id',
            ],
        ],
        'warehouse_balances' => [
            'source_key' => 'warehouse_balances',
            'label_en' => 'Warehouse Balances',
            'label_fr' => 'Soldes d’Entrepôts',
            'label_es' => 'Saldos de Almacenes',
            'base_table' => 'warehouse_balances',
            'date_field' => 'warehouse_balances.date',
            'required_permissions' => ['warehouses.view'],
            'allowed_aggregates' => [self::AGG_SUM, self::AGG_AVG, self::AGG_COUNT],
            'numeric_fields' => ['total_weight', 'remaining_weight', 'total_price', 'package_count'],
            'count_only_fields' => ['id'],
            'allowed_filter_fields' => [
                'stockable_type',
                'fish_process_type_name',
                'fish_process_legacy',
                'fish_type_id',
                'guano_type_id',
                'guano_process',
                'warehouse_id',
                'is_finished',
            ],
        ],
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        return self::SOURCES;
    }

    /**
     * @return array<int, string>
     */
    public function sourceKeys(): array
    {
        return array_keys(self::SOURCES);
    }

    public function hasSource(string $sourceKey): bool
    {
        return array_key_exists(trim($sourceKey), self::SOURCES);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSource(string $sourceKey): ?array
    {
        $clean = trim($sourceKey);

        return self::SOURCES[$clean] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function allowedAggregates(): array
    {
        return self::ALLOWED_AGGREGATES;
    }

    /**
     * @return array<int, string>
     */
    public function allowedFilterOperators(): array
    {
        return self::ALLOWED_FILTER_OPERATORS;
    }

    /**
     * @return array<int, string>
     */
    public function allowedRuntimeFilters(): array
    {
        return self::ALLOWED_RUNTIME_FILTERS;
    }

    /**
     * @return array<int, string>
     */
    public function requiredPermissionsForSource(string $sourceKey): array
    {
        $source = $this->getSource($sourceKey);
        if ($source === null) {
            return [];
        }

        return array_values($source['required_permissions'] ?? []);
    }

    public function isAggregateAllowed(string $sourceKey, string $aggregate): bool
    {
        $source = $this->getSource($sourceKey);
        if ($source === null) {
            return false;
        }

        $agg = strtoupper(trim($aggregate));

        return in_array($agg, $source['allowed_aggregates'] ?? [], true);
    }

    public function isFieldAllowedForAggregate(string $sourceKey, string $field, string $aggregate): bool
    {
        $source = $this->getSource($sourceKey);
        if ($source === null) {
            return false;
        }

        $agg = strtoupper(trim($aggregate));
        if (!in_array($agg, $source['allowed_aggregates'] ?? [], true)) {
            return false;
        }

        $cleanField = trim($field);
        $numericFields = $source['numeric_fields'] ?? [];
        $countOnlyFields = $source['count_only_fields'] ?? [];

        if (in_array($agg, [self::AGG_SUM, self::AGG_AVG], true)) {
            return in_array($cleanField, $numericFields, true);
        }

        if ($agg === self::AGG_COUNT) {
            return in_array($cleanField, $numericFields, true)
                || in_array($cleanField, $countOnlyFields, true);
        }

        return false;
    }

    public function isFilterFieldAllowed(string $sourceKey, string $field): bool
    {
        $source = $this->getSource($sourceKey);
        if ($source === null) {
            return false;
        }

        return in_array(trim($field), $source['allowed_filter_fields'] ?? [], true);
    }

    public function isFilterOperatorAllowed(string $operator): bool
    {
        return in_array(trim($operator), self::ALLOWED_FILTER_OPERATORS, true);
    }

    /**
     * Return UI-safe source, field, aggregate, and operator metadata (zero raw SQL/table internals),
     * annotated with whether the user explicitly holds each source's required permissions.
     *
     * @return array<string, mixed>
     */
    public function catalogForUi(User $user, ?BusinessKnowledgePermissionGuard $guard = null): array
    {
        $guard = $guard ?? app(BusinessKnowledgePermissionGuard::class);
        $sourcesOut = [];

        foreach (self::SOURCES as $sourceKey => $meta) {
            $requiredPerms = array_values($meta['required_permissions'] ?? []);
            $hasPermission = $guard->hasAllExplicitPermissions($user, $requiredPerms);

            $numericFields = array_values($meta['numeric_fields'] ?? []);
            $countOnlyFields = array_values($meta['count_only_fields'] ?? []);

            $sourcesOut[] = [
                'source_key' => $sourceKey,
                'label_en' => $meta['label_en'],
                'label_fr' => $meta['label_fr'],
                'label_es' => $meta['label_es'],
                'allowed_aggregates' => array_values($meta['allowed_aggregates'] ?? []),
                'numeric_fields' => $numericFields,
                'count_only_fields' => $countOnlyFields,
                'all_aggregate_fields' => array_values(array_unique(array_merge($numericFields, $countOnlyFields))),
                'allowed_filter_fields' => array_values($meta['allowed_filter_fields'] ?? []),
                'required_permissions' => $requiredPerms,
                'has_permission' => $hasPermission,
            ];
        }

        return [
            'sources' => $sourcesOut,
            'aggregates' => self::ALLOWED_AGGREGATES,
            'operators' => self::ALLOWED_FILTER_OPERATORS,
            'runtime_filters' => self::ALLOWED_RUNTIME_FILTERS,
            'rounding_modes' => AiBusinessRuleVersion::ROUNDING_MODES,
            'zero_denominator_policies' => AiBusinessRuleVersion::ZERO_DENOMINATOR_POLICIES,
            'null_policies' => AiBusinessRuleVersion::NULL_POLICIES,
        ];
    }
}
