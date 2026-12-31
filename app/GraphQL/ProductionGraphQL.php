<?php

namespace App\GraphQL;

use App\Http\Controllers\ProductionController;
use App\Models\Production;
use App\Services\FishPriceService;
use App\Services\SecondaryPackagingService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\FishProcessTypeFilterHelper;
use GraphQL\Error\UserError;
use Illuminate\Http\Request;

class ProductionGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    productions(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): [Production]
    productionsDetailSummary(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): ListDetailSummary
    production(id: ID!): Production
    productionAnalytics(
        date_start: String
        date_end: String
        mode: String
    ): ProductionAnalytics
}

extend type PackageType {
    size: Float
    type_emballage: String
}

type Production {
    id: ID!
    date: String
    production_category_id: Int
    production_category: ProductionCategory
    reception_tracking_number: [String]
    tracking_onp_numbers: [String]
    production_tracking_number: [String]
    production_type: String
    fishery_id: Int
    fishery: Fishery
    ship_id: Int
    ship: Ship
    origin_id: Int
    origin: Origin
    charge_id: Int
    supplier_id: Int
    client_id: Int
    supplier_invoice_id: Int
    client_invoice_id: Int
    supplier: Supplier
    client: Client
    charge: ChargeSummary
    supplier_invoice: InvoiceSummary
    client_invoice: InvoiceSummary
    observation: String
    description: String
    allow_invoice: Boolean
    total_weight: Float
    total_price: Float
    total_secondary_packaging_cost: Float
    total_packaging_consumed: Float
    secondary_packaging_mode: String
    secondary_packaging_breakdown: String
    fresh_reception_weight: Float
    frozen_production_weight: Float
    guano_production_weight: Float
    equilibrium: Float
    equilibrium_status: String
    detail_productions: [DetailProduction]
    detail_production_packages: [DetailProductionPackage]
    quality_controls: [QualityControlSummary]
    has_price_mismatch: Boolean
    price_mismatch_count: Int
    has_fish_price_mismatch: Boolean
    fish_price_mismatch_count: Int
    has_guano_price_mismatch: Boolean
    guano_price_mismatch_count: Int
    created_at: String
    updated_at: String
}

type ProductionCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    description: String
    enable_detail_package: Boolean
    enable_quality_control: Boolean
}

type DetailProductionPackage {
    id: ID!
    production_id: Int
    package_type_id: Int
    package_type: PackageType
    nbr_box: Float
    multiplier: Float
    consumed_quantity: Float
    unit_price: Float
    total_cost: Float
    warehouse_id: Int
    warehouse: Warehouse
    notes: String
}

type DetailProduction {
    id: ID!
    production_id: Int
    detail_production_category_id: Int
    detail_production_category: DetailProductionCategory
    article_description: String
    stockable_id: Int
    stockable_type: String
    stockable: StockableItem
    warehouse_id: Int
    warehouse: Warehouse
    warehouse_operation: String
    truck_id: Int
    truck: Truck
    package_type_id: Int
    package_type: PackageType
    nbr_box: Float
    weight: Float
    package_count: Float
    unit_price: Float
    total_price: Float
    expected_unit_price: Float
    price_mismatch: Boolean
    price_difference: Float
    price_mismatch_direction: String
    price_rule_id: Int
    price_rule_source: String
    price_rule_is_readonly: Boolean
    secondary_packaging_cost: Float
    secondary_packaging_details: String
    temperature: Float
    is_rejected: Boolean
}

type DetailProductionCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    article_type: String
    allow_secondary_packaging: Boolean
    allow_package_type: Boolean
    allow_nbr_box: Boolean
    allowed_stock_regimes: [String]
}

type ProductionYieldSeries {
    name: String
    color: String
    data: [Point2D]
}

type ProductionAnalytics {
    fresh_reception: [Point2D]
    frozen_production: [Point2D]
    guano_production: [Point2D]
    equilibrium: [Point2D]
    yield_series: [ProductionYieldSeries]
}
GQL;
    }

    public static function getResolvers(): array
    {
        return [
            'productions' => function ($root, array $args, $context) {
                $controller = app(ProductionController::class);
                $resp = $controller->index(FishProcessTypeFilterHelper::graphqlListRequest($args));
                $data = $resp->getData(true);
                $rows = $data['productions'] ?? [];

                return self::hydrateAndFormatProductionsForGraphQL($rows);
            },
            'productionsDetailSummary' => function ($root, array $args, $context) {
                $user = $context['user'] ?? auth()->user();
                if (!$user || !$user->hasPermission('production.view')) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $request = FishProcessTypeFilterHelper::graphqlListRequest($args);
                $controller = app(ProductionController::class);
                $resp = $controller->index($request);
                $data = $resp->getData(true);

                return $data['summary'] ?? DetailTotalsSummaryHelper::emptySummary(
                    !empty(FishProcessTypeFilterHelper::parseProcessTypeIds($request))
                );
            },
            'production' => function ($root, array $args, $context) {
                $prod = Production::with([
                    'productionCategory',
                    'supplier',
                    'client',
                    'fishery',
                    'ship',
                    'origin',
                    'charge.supplier',
                    'supplierInvoice',
                    'clientInvoice',
                    'detailProductions.detailProductionCategory',
                    'detailProductions.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
                    'detailProductions.warehouse',
                    'detailProductions.packageType',
                    'detailProductions.truck',
                    'detailProductionPackages.packageType',
                    'detailProductionPackages.warehouse',
                    'qualityControls',
                ])->find($args['id'] ?? null);

                if (!$prod) {
                    return null;
                }

                SecondaryPackagingService::attachBreakdownToProductions([$prod]);
                FishPriceService::attachProductionMismatches($prod);
                $row = $prod->toArray();

                return self::encodeProductionJsonFields($row);
            },
            'productionAnalytics' => function ($root, array $args, $context) {
                $controller = app(ProductionController::class);
                $resp = $controller->analytics(new Request($args));
                return $resp->getData(true);
            },
        ];
    }

    /**
     * Ensure every production row has authoritative secondary_packaging_mode,
     * JSON-encoded secondary_packaging_breakdown, and JSON-encoded detail
     * secondary_packaging_details without N+1 queries.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private static function hydrateAndFormatProductionsForGraphQL(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }

        $missingIds = [];
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['id'])) {
                continue;
            }
            $needsPkgPricing = false;
            if (!empty($row['detail_production_packages']) && is_array($row['detail_production_packages'])) {
                foreach ($row['detail_production_packages'] as $pkg) {
                    if (is_array($pkg) && (!array_key_exists('unit_price', $pkg) || !array_key_exists('total_cost', $pkg))) {
                        $needsPkgPricing = true;
                        break;
                    }
                }
            }
            if ($needsPkgPricing || !array_key_exists('secondary_packaging_mode', $row) || !array_key_exists('secondary_packaging_breakdown', $row)) {
                $missingIds[] = (int) $row['id'];
            }
        }

        $modelsById = collect();

        if (!empty($missingIds)) {
            $modelsById = Production::with([
                'productionCategory',
                'detailProductions.detailProductionCategory',
                'detailProductionPackages.packageType',
                'detailProductionPackages.warehouse',
            ])->whereIn('id', array_values(array_unique($missingIds)))->get()->keyBy('id');

            SecondaryPackagingService::attachBreakdownToProductions($modelsById->values());
        }

        $formatted = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                $formatted[] = $row;
                continue;
            }

            $prodId = (int) ($row['id'] ?? 0);
            if ($prodId > 0 && $modelsById->has($prodId)) {
                /** @var Production $model */
                $model = $modelsById->get($prodId);
                if (!array_key_exists('secondary_packaging_mode', $row) || $row['secondary_packaging_mode'] === null) {
                    $row['secondary_packaging_mode'] = $model->secondary_packaging_mode;
                }
                if (!array_key_exists('secondary_packaging_breakdown', $row) || $row['secondary_packaging_breakdown'] === null) {
                    $row['secondary_packaging_breakdown'] = $model->secondary_packaging_breakdown;
                }
                if (!empty($row['detail_production_packages']) && is_array($row['detail_production_packages'])) {
                    $hydratedById = $model->detailProductionPackages->keyBy('id');
                    foreach ($row['detail_production_packages'] as $pIdx => $pkgRow) {
                        $pkgId = (int) ($pkgRow['id'] ?? 0);
                        if ($pkgId > 0 && $hydratedById->has($pkgId)) {
                            $pkgModel = $hydratedById->get($pkgId);
                            $row['detail_production_packages'][$pIdx]['unit_price'] = $pkgModel->unit_price;
                            $row['detail_production_packages'][$pIdx]['total_cost'] = $pkgModel->total_cost;
                        }
                    }
                }
            }

            $formatted[] = self::encodeProductionJsonFields($row);
        }

        return $formatted;
    }

    /**
     * Encode array JSON fields into strings for GraphQL String scalar serialization.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function encodeProductionJsonFields(array $row): array
    {
        if (array_key_exists('secondary_packaging_breakdown', $row)) {
            $bd = $row['secondary_packaging_breakdown'];
            if (is_array($bd)) {
                $row['secondary_packaging_breakdown'] = json_encode($bd, JSON_UNESCAPED_UNICODE);
            } elseif ($bd !== null && !is_string($bd)) {
                $row['secondary_packaging_breakdown'] = json_encode($bd, JSON_UNESCAPED_UNICODE);
            }
        }

        if (!empty($row['detail_productions']) && is_array($row['detail_productions'])) {
            foreach ($row['detail_productions'] as $idx => $dp) {
                if (is_array($dp) && array_key_exists('secondary_packaging_details', $dp)) {
                    $v = $dp['secondary_packaging_details'];
                    if (is_array($v)) {
                        $row['detail_productions'][$idx]['secondary_packaging_details'] = json_encode($v, JSON_UNESCAPED_UNICODE);
                    } elseif ($v !== null && !is_string($v)) {
                        $row['detail_productions'][$idx]['secondary_packaging_details'] = json_encode($v, JSON_UNESCAPED_UNICODE);
                    }
                }
            }
        }

        return $row;
    }
}

