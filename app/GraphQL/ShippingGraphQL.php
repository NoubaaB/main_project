<?php

namespace App\GraphQL;

use App\Http\Controllers\ShippingController;
use App\Models\Shipping;
use App\Services\PackagePriceService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\FishProcessTypeFilterHelper;
use GraphQL\Error\UserError;

class ShippingGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    shippings(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): [Shipping]
    shippingsDetailSummary(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): ListDetailSummary
    shipping(id: ID!): Shipping
}

type Shipping {
    id: ID!
    date: String
    total_weight: Float
    total_price: Float
    shipping_category_id: Int
    shipping_category: ShippingCategory
    client_id: Int
    client: Client
    fishery_id: Int
    fishery: Fishery
    ship_id: Int
    ship: Ship
    origin_id: Int
    origin: Origin
    direction: String
    tva_rate: Float
    tva_amount: Float
    total_ttc: Float
    allow_invoice: Boolean
    invoice_id: Int
    client_invoice_id: Int
    client_invoice: InvoiceSummary
    shipping_tracking_number: [String]
    tracking_onp_numbers: [String]
    trucks: [Truck]
    detail_shippings: [DetailShipping]
    quality_controls: [QualityControlSummary]
    observation: String
    description: String
    has_price_mismatch: Boolean
    price_mismatch_count: Int
    has_package_price_mismatch: Boolean
    package_price_mismatch_count: Int
    has_fish_price_mismatch: Boolean
    fish_price_mismatch_count: Int
    has_guano_price_mismatch: Boolean
    guano_price_mismatch_count: Int
    created_at: String
    updated_at: String
}

type ShippingCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    enable_quality_control: Boolean
    description: String
}

type DetailShipping {
    id: ID!
    shipping_id: Int
    detail_shipping_category_id: Int
    detail_shipping_category: DetailShippingCategory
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
    temperature: Float
}

type DetailShippingCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    allowed_stock_regimes: [String]
}
GQL;
    }

    public static function getResolvers(): array
    {
        return [
            'shippings' => function ($root, array $args, $context) {
                $controller = app(ShippingController::class);
                $resp = $controller->get_shippings(FishProcessTypeFilterHelper::graphqlListRequest($args));
                $data = $resp->getData(true);
                return $data['shippings'] ?? [];
            },
            'shippingsDetailSummary' => function ($root, array $args, $context) {
                $user = $context['user'] ?? auth()->user();
                if (!$user || !$user->hasPermission('shippings.view')) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $request = FishProcessTypeFilterHelper::graphqlListRequest($args);
                $controller = app(ShippingController::class);
                $resp = $controller->get_shippings($request);
                $data = $resp->getData(true);

                return $data['summary'] ?? DetailTotalsSummaryHelper::emptySummary(
                    !empty(FishProcessTypeFilterHelper::parseProcessTypeIds($request))
                );
            },
            'shipping' => function ($root, array $args, $context) {
                $shipping = Shipping::with([
                    'shippingCategory',
                    'client',
                    'trucks',
                    'fishery',
                    'ship',
                    'origin',
                    'clientInvoice',
                    'detailShippings.detailShippingCategory',
                    'detailShippings.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
                    'detailShippings.warehouse',
                    'detailShippings.packageType',
                    'detailShippings.truck',
                    'qualityControls',
                ])->find($args['id'] ?? null);

                if ($shipping) {
                    PackagePriceService::attachShippingMismatches($shipping);
                }

                return $shipping ? $shipping->toArray() : null;
            },
        ];
    }
}

