<?php

namespace App\GraphQL;

class CommonGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
type Point2D {
    x: String
    y: Float
    label: String
}

type FishProcessType {
    id: ID!
    name: String
    productivity_color: String
}

type StockableItem {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    name_in_invoice: String
    type: String
    fish_family_id: Int
    fish_process_type_id: Int
    fish_process_type: FishProcessType
}

type PackageType {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
    weight: Float
}

type Supplier {
    id: ID!
    name: String
    phone: String
    email: String
    ice: String
    address: String
    city: String
    bank_name: String
    bank_agency: String
    bank_account_holder: String
    rib: String
    iban: String
    swift_code: String
    payment_delay_days: Int
    balance: Float
}

type Client {
    id: ID!
    name: String
    phone: String
    email: String
    ice: String
    address: String
    city: String
    bank_name: String
    bank_agency: String
    bank_account_holder: String
    rib: String
    iban: String
    swift_code: String
    payment_delay_days: Int
    balance: Float
}

type Fishery {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
}

type Ship {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
}

type Origin {
    id: ID!
    name: String
    name_fr: String
    name_en: String
    name_es: String
}

type Truck {
    id: ID!
    registration_plate: String
    name: String
    name_fr: String
    name_en: String
    name_es: String
}

type QualityControlSummary {
    id: ID
    reference_code: String
    source_type: String
    production_id: Int
    charge_id: Int
    shipping_id: Int
    inspection_date: String
    overall_grade: String
    decision: String
    approval_status: String
    conformity_status: String
    conformity_score: Float
    critical_failed: Boolean
    reinspection_required: Boolean
    status: String
    overall_score: Float
}

type InvoiceSummary {
    id: ID
    date: String
    tracking_numbers: [String]
    total_price: Float
    total_weight: Float
    status: String
}

type ChargeSummary {
    id: ID
    date: String
    reception_tracking_number: [String]
    total_weight: Float
}

type UserSummary {
    id: ID
    name: String
    email: String
}

type ListDetailSummary {
    record_count: Int!
    detail_count: Int!
    total_weight: Float!
    total_weight_invoice: Float!
    total_price: Float!
    total_secondary_packaging_cost: Float!
    total_boxes: Float!
    is_detail_filtered: Boolean!
}
GQL;
    }
}

