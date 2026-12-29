<?php

namespace App\GraphQL;

use App\Http\Controllers\ProductionController;
use App\Models\Production;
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
    fresh_reception_weight: Float
    frozen_production_weight: Float
    guano_production_weight: Float
    equilibrium: Float
    equilibrium_status: String
    detail_productions: [DetailProduction]
    detail_production_packages: [DetailProductionPackage]
    quality_controls: [QualityControlSummary]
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
    secondary_packaging_cost: Float
    temperature: Float
    is_rejected: Boolean
}

type DetailProductionCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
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
                return $data['productions'] ?? [];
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
                    'charge',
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

                return $prod ? $prod->toArray() : null;
            },
            'productionAnalytics' => function ($root, array $args, $context) {
                $controller = app(ProductionController::class);
                $resp = $controller->analytics(new Request($args));
                return $resp->getData(true);
            },
        ];
    }
}

