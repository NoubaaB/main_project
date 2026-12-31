<?php

namespace App\GraphQL;

use App\Http\Controllers\ChargeController;
use App\Models\Charge;
use App\Services\PackagePriceService;
use App\Support\DetailTotalsSummaryHelper;
use App\Support\FishProcessTypeFilterHelper;
use GraphQL\Error\UserError;

class ChargeGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    charges(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): [Charge]
    chargesDetailSummary(
        date_start: String
        date_end: String
        per_page: Int
        page: Int
        all: Boolean
        fish_process_type_id: Int
        fish_process_type_ids: [Int]
    ): ListDetailSummary
    charge(id: ID!): Charge
}

type Charge {
    id: ID!
    date: String
    total_price: Float
    total_weight: Float
    total_weight_invoice: Float
    charge_category_id: Int
    charge_category: ChargeCategory
    supplier_id: Int
    supplier: Supplier
    fishery_id: Int
    fishery: Fishery
    ship_id: Int
    ship: Ship
    origin_id: Int
    origin: Origin
    production_id: Int
    invoice_id: Int
    supplier_invoice_id: Int
    supplier_invoice: InvoiceSummary
    reception_tracking_number: [String]
    tracking_onp_numbers: [String]
    trucks: [Truck]
    detail_charges: [DetailCharge]
    quality_control: QualityControlSummary
    quality_controls: [QualityControlSummary]
    observation: String
    description: String
    tva_rate: Float
    tva_amount: Float
    total_ttc: Float
    allow_invoice: Boolean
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

type ChargeCategory {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    is_production: Boolean
    enable_quality_control: Boolean
    description: String
}

type DetailCharge {
    id: ID!
    charge_id: Int
    detail_charge_category_id: Int
    detail_charge_category: DetailChargeCategory
    article_description: String
    stockable_id: Int
    stockable_type: String
    stockable: StockableItem
    warehouse_id: Int
    warehouse: Warehouse
    warehouse_operation: String
    truck_id: Int
    truck: Truck
    supplier_id: Int
    supplier: Supplier
    package_type_id: Int
    package_type: PackageType
    nbr_box: Float
    weight: Float
    weight_invoice: Float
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
    is_rejected: Boolean
}

type DetailChargeCategory {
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
            'charges' => function ($root, array $args, $context) {
                $controller = app(ChargeController::class);
                $resp = $controller->get_charges(FishProcessTypeFilterHelper::graphqlListRequest($args));
                $data = $resp->getData(true);
                return $data['charges'] ?? [];
            },
            'chargesDetailSummary' => function ($root, array $args, $context) {
                $user = $context['user'] ?? auth()->user();
                if (!$user || !$user->hasPermission('charges.view')) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $request = FishProcessTypeFilterHelper::graphqlListRequest($args);
                $controller = app(ChargeController::class);
                $resp = $controller->get_charges($request);
                $data = $resp->getData(true);

                return $data['summary'] ?? DetailTotalsSummaryHelper::emptySummary(
                    !empty(FishProcessTypeFilterHelper::parseProcessTypeIds($request))
                );
            },
            'charge' => function ($root, array $args, $context) {
                $relations = [
                    'chargeCategory',
                    'supplier',
                    'trucks',
                    'fishery',
                    'ship',
                    'origin',
                    'production',
                    'supplierInvoice',
                    'detailCharges.detailChargeCategory',
                    'detailCharges.stockable' => FishProcessTypeFilterHelper::stockableMorphWith(),
                    'detailCharges.warehouse',
                    'detailCharges.packageType',
                    'detailCharges.truck',
                    'detailCharges.supplier',
                ];
                if (method_exists(Charge::class, 'qualityControl')) {
                    $relations[] = 'qualityControl';
                }
                if (method_exists(Charge::class, 'qualityControls')) {
                    $relations[] = 'qualityControls';
                }

                $charge = Charge::with($relations)->find($args['id'] ?? null);
                if ($charge) {
                    PackagePriceService::attachChargeMismatches($charge);
                }

                return $charge ? $charge->toArray() : null;
            },
        ];
    }
}

