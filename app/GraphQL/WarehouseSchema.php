<?php

namespace App\GraphQL;

use GraphQL\Type\Schema;
use GraphQL\Utils\BuildSchema;

class WarehouseSchema
{
    public static function getSDL(): string
    {
        return <<<GQL
type Query {
    hierarchicalStock(
        date: String,
        valuation_mode: String,
        warehouse_ids: [Int],
        stock_type: String,
        stock_regime: String,
        ownership_type: String,
        article_type: String,
        client_id: Int,
        supplier_id: Int,
        search: String,
        include_lots: Boolean
    ): HierarchicalStockResponse
    chamberLots(
        warehouse_id: Int!,
        stockable_type: String,
        stockable_id: Int,
        package_type_id: Int,
        date: String,
        valuation_mode: String,
        search: String,
        status: String,
        page: Int,
        per_page: Int
    ): ChamberLotsResponse
    partnerChambersSummary(
        date: String,
        valuation_mode: String,
        search: String,
        status: String,
        partner_id: Int,
        partner_type: String,
        client_id: Int,
        supplier_id: Int,
        sort_by: String,
        sort_dir: String,
        page: Int,
        per_page: Int
    ): PartnerChambersSummaryResponse
    lotArticleOperations(balance_id: Int!): LotArticleOperationsResponse
    warehouses(
        stock_type: String,
        stock_regime: String,
        client_id: Int,
        supplier_id: Int
    ): [Warehouse]
    warehouse(id: ID!): Warehouse
    warehouseCategories: [WarehouseCategory]
    chambersOverview(
        date: String,
        valuation_mode: String,
        warehouse_ids: [Int],
        stock_type: String,
        stock_regime: String,
        client_id: Int,
        supplier_id: Int,
        search: String
    ): [ChamberOverview]
    speciesOverview(
        warehouse_ids: [Int],
        date: String,
        valuation_mode: String,
        stock_type: String,
        stock_regime: String,
        article_type: String,
        client_id: Int,
        supplier_id: Int,
        search: String
    ): [SpeciesOverview]
    stockParLot(
        warehouse_ids: [Int],
        stockable_types: [String],
        stock_type: String,
        stock_regime: String,
        client_id: Int,
        supplier_id: Int,
        date: String,
        valuation_mode: String,
        status: String,
        date_from: String,
        date_to: String,
        search: String,
        page: Int,
        per_page: Int,
        sort_by: String,
        sort_dir: String,
        include_operations: Boolean
    ): StockParLotResponse
    stockMovementsJournal(
        warehouse_ids: [Int],
        warehouse_id: Int,
        stockable_types: [String],
        article_type: String,
        stock_regime: String,
        stock_type: String,
        client_id: Int,
        supplier_id: Int,
        movement_type: String,
        type: String,
        operation_type: String,
        date_from: String,
        date_to: String,
        search: String,
        page: Int,
        per_page: Int,
        limit: Int,
        no_pagination: Boolean
    ): JournalResponse
    warehouseAnalytics(
        warehouse_ids: [Int],
        stockable_types: [String],
        article_type: String,
        stock_regime: String,
        stock_type: String,
        client_id: Int,
        supplier_id: Int,
        date_from: String,
        date_to: String,
        granularity: String
    ): WarehouseAnalytics
    traceabilityVouchers(
        tracking_numbers: [String],
        status: String,
        date_from: String,
        date_to: String
    ): [TraceabilityVoucher]
    traceabilityVoucherArticles(balance_ids: [Int]!): [TraceabilityArticle]
    traceabilityPedigreeTimeline(balance_ids: [Int]!): TraceabilityPedigreeResponse
    lotTraceability(lot_number: String!): LotPedigreeResponse
}

type Mutation {
    createWarehouse(
        name: String!,
        capacity: Float,
        warehouse_category_id: Int,
        warehouse_type: String,
        stock_type: String,
        client_id: Int,
        supplier_id: Int,
        has_sejour: Boolean,
        operation_service_fee: Float,
        description: String
    ): Warehouse
    updateWarehouse(
        id: ID!,
        name: String,
        capacity: Float,
        warehouse_category_id: Int,
        warehouse_type: String,
        stock_type: String,
        client_id: Int,
        supplier_id: Int,
        has_sejour: Boolean,
        operation_service_fee: Float,
        description: String
    ): Warehouse
    deleteWarehouse(id: ID!): Boolean
}

type PartnerRef {
    id: ID!
    name: String
}

type SejourRateInfo {
    id: ID!
    warehouse_id: Int
    start_date: String
    end_date: String
    daily_rate_per_kg: Float
    service_unit_price: Float
    weight_unit: Int
    status: String
}

type Warehouse {
    id: ID!
    name: String
    description: String
    capacity: Float
    warehouse_category_id: Int
    warehouse_type: String
    stock_type: String
    client_id: Int
    supplier_id: Int
    has_sejour: Boolean
    operation_service_fee: Float
    allow_production_effect: Boolean
    total_weight: Float
    category: WarehouseCategory
    client: PartnerRef
    supplier: PartnerRef
    sejour_rates: [SejourRateInfo]
    sejourRates: [SejourRateInfo]
    active_sejour_rate: SejourRateInfo
    created_at: String
    updated_at: String
}

type WarehouseCategory {
    id: ID!
    name: String
    description: String
}

type ChamberOverview {
    id: ID!
    name: String
    category_name: String
    warehouse_type: String
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    client_name: String
    supplier_name: String
    partner_name: String
    partner_type: String
    client: PartnerRef
    supplier: PartnerRef
    allow_production_effect: Boolean
    has_sejour: Boolean
    operation_service_fee: Float
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    sejour_rate_start: String
    sejour_rate_end: String
    sejour_amount: Float
    sejour_manipulation_fee: Float
    avg_stay_days: Float
    wap_configured_pct: Float
    active_lots: Int
    lots_count: Int
    active_articles: Int
    total_weight: Float
    total_boxes: Float
    valuation: Float
    total_value: Float
    historical_valuation: Float
    valuation_delta: Float
    is_empty: Boolean
}

type SpeciesOverview {
    stockable_id: ID
    stockable_type: String
    article_name: String
    species_name: String
    family_name: String
    process_name: String
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    total_value: Float
    historical_valuation: Float
    valuation_delta: Float
    company_weight: Float
    third_party_weight: Float
    company_valuation: Float
    third_party_valuation: Float
    sejour_amount: Float
    wap: Float
    configured_wap: Float
    wap_source: String
    wap_scope: String
    wap_date_start: String
    wap_date_end: String
    lots_count: Int
    active_lots_preview: [String]
}

type StockLotArticleOperation {
    id: ID
    date: String
    source_type: String
    source_id: Int
    weight: Float
    package_count: Float
    client_name: String
    unit_price: Float
    total_price: Float
}

type StockLotArticle {
    id: ID!
    warehouse_id: Int
    warehouse_name: String
    stockable_id: Int
    stockable_type: String
    package_type_id: Int
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    client_name: String
    article_name: String
    clean_type: String
    clean_source: String
    fish_family: String
    process: String
    date: String
    initial_weight: Float
    remaining_weight: Float
    exited_weight: Float
    initial_boxes: Float
    remaining_boxes: Float
    package_type_name: String
    unit_price: Float
    historical_unit_price: Float
    historical_valuation: Float
    valuation_delta: Float
    wap: Float
    configured_wap: Float
    wap_source: String
    wap_scope: String
    wap_date_start: String
    wap_date_end: String
    total_price: Float
    has_sejour: Boolean
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    sejour_days: Int
    sejour_amount: Float
    is_depleted: Boolean
    operations_count: Int
    operations: [StockLotArticleOperation]
}

type StockLotWarehouse {
    id: ID
    name: String
    stock_type: String
    client_id: Int
    supplier_id: Int
    client_name: String
    supplier_name: String
}

type StockLot {
    lot_number: String
    raw_lot: String
    first_date: String
    last_date: String
    age_days: Float
    sejour_days: Int
    sejour_amount: Float
    stock_types: [String]
    partners: [String]
    supplier_name: String
    fishery_name: String
    origin_name: String
    contained_types: [String]
    warehouses: [StockLotWarehouse]
    primary_warehouse: String
    initial_weight: Float
    remaining_weight: Float
    exited_weight: Float
    consumption_pct: Float
    initial_boxes: Float
    remaining_boxes: Float
    exited_boxes: Float
    total_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    avg_unit_price: Float
    status: String
    articles_count: Int
    species_list: [String]
    articles: [StockLotArticle]
    operations_count: Int
}

type StockParLotSummary {
    total_lots: Int
    in_stock_lots: Int
    depleted_lots: Int
    total_initial_weight: Float
    total_remaining_weight: Float
    total_exited_weight: Float
    total_initial_boxes: Float
    total_remaining_boxes: Float
    total_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    occupied_chambers: Int
    company_weight: Float
    third_party_weight: Float
    company_valuation: Float
    company_historical_valuation: Float
    third_party_valuation: Float
    client_valuation: Float
    company_sejour_amount: Float
    client_sejour_amount: Float
    total_sejour_amount: Float
    avg_stay_days: Float
    wap_configured_pct: Float
    historical_fallback_pct: Float
}

type StockParLotPagination {
    current_page: Int
    per_page: Int
    total: Int
    last_page: Int
}

type StockParLotResponse {
    lots: [StockLot]
    summary: StockParLotSummary
    pagination: StockParLotPagination
    balances: [WarehouseBalance]
    total_weight: Float
    total_boxes: Float
    total_value: Float
    total_count: Int
}

type WarehouseBalance {
    id: ID!
    warehouse_id: Int
    warehouse_name: String
    stockable_id: Int
    clean_stockable_type: String
    article_name: String
    family_name: String
    process_name: String
    reception_tracking_number: String
    clean_lot_number: String
    date: String
    total_weight: Float
    remaining_weight: Float
    package_count: Float
    remaining_boxes: Float
    price_per_kg: Float
    total_price: Float
    status: String
    age_days: Int
    source_type: String
    source_id: Int
    clean_source: String
    supplier_name: String
}

type JournalTotals {
    total_count: Int
    total_in_weight: Float
    total_out_weight: Float
    net_weight: Float
    total_in_boxes: Float
    total_out_boxes: Float
}

type StockMovement {
    id: ID!
    date: String
    type: String
    action_label: String
    direction: String
    source_type: String
    source_id: Int
    clean_source: String
    reference_number: String
    warehouse_id: Int
    warehouse_name: String
    stockable_id: Int
    clean_stockable_type: String
    article_name: String
    reception_tracking_number: String
    clean_lot_number: String
    lot_number: String
    raw_lot: String
    weight: Float
    boxes: Float
    unit_price: Float
    total_price: Float
    partner_name: String
    notes: String
}

type JournalResponse {
    totals: JournalTotals
    pagination: StockParLotPagination
    movements: [StockMovement]
}

type WarehouseAnalytics {
    date_range: AnalyticsDateRange
    granularity: String
    summary: AnalyticsSummary
    ratios: AnalyticsRatios
    aging: AnalyticsAging
    timeline: [AnalyticsTimelinePoint]
    species: [AnalyticsSpeciesItem]
    families: [AnalyticsCategoryItem]
    chambers: [AnalyticsCategoryItem]
    partners: AnalyticsPartnersGroup
    tracking_numbers: [AnalyticsCategoryItem]
}

type AnalyticsDateRange {
    from: String
    to: String
    days_count: Int
}

type AnalyticsSummary {
    in_weight: Float
    out_weight: Float
    net_weight: Float
    in_boxes: Float
    out_boxes: Float
    net_boxes: Float
    in_valuation: Float
    out_valuation: Float
    net_valuation: Float
    movements_count: Int
    in_count: Int
    out_count: Int
    active_lots_count: Int
}

type AnalyticsRatios {
    turnover_ratio_weight: Float
    turnover_ratio_value: Float
    out_to_in_weight_pct: Float
    destocking_rate: Float
    daily_avg_in: Float
    daily_avg_out: Float
    avg_in_price: Float
    avg_out_price: Float
}

type AnalyticsAging {
    total_lots: Int
    total_items: Int
    total_weight: Float
    total_valuation: Float
    avg_age_days: Float
    buckets: AnalyticsAgingBuckets
    fresh: AgingBucket
    optimal: AgingBucket
    warning: AgingBucket
    alert: AgingBucket
    critical: AgingBucket
}

type AnalyticsAgingBuckets {
    fresh: AgingBucket
    optimal: AgingBucket
    warning: AgingBucket
    alert: AgingBucket
}

type AgingBucket {
    key: String
    label: String
    weight: Float
    valuation: Float
    lots: Int
    lots_count: Int
    pct: Float
    color: String
}

type AnalyticsTimelinePoint {
    date: String
    label: String
    in_weight: Float
    out_weight: Float
    net_weight: Float
    in_boxes: Float
    out_boxes: Float
    in_valuation: Float
    out_valuation: Float
    cumulative_net_weight: Float
    movements_count: Int
}

type AnalyticsSpeciesItem {
    name: String
    article_name: String
    stockable_type: String
    in_weight: Float
    out_weight: Float
    net_weight: Float
    total_flow: Float
    total_boxes: Float
    total_valuation: Float
    share_pct: Float
    weight: Float
    boxes: Float
    valuation: Float
    pct_weight: Float
    pct_valuation: Float
}

type AnalyticsCategoryItem {
    name: String
    label: String
    stockable_type: String
    color: String
    in_weight: Float
    out_weight: Float
    net_weight: Float
    total_flow: Float
    total_boxes: Float
    total_valuation: Float
    share_pct: Float
    warehouse_id: Int
    current_stock: Float
    activity_pct: Float
    movements_count: Int
    lot_number: String
    raw_lot: String
    weight: Float
    boxes: Float
    valuation: Float
    pct_weight: Float
}

type AnalyticsPartnerItem {
    partner_name: String
    name: String
    movements_count: Int
    total_weight: Float
    weight: Float
    total_boxes: Float
    boxes: Float
    total_valuation: Float
    valuation: Float
}

type AnalyticsPartnersGroup {
    suppliers: [AnalyticsPartnerItem]
    clients: [AnalyticsPartnerItem]
}

type TraceabilityVoucher {
    key: String!
    source_type: String
    parent_id: Int
    voucher_id: Int
    voucher_type: String
    voucher_number: String
    date: String
    supplier_name: String
    fishery_name: String
    boat_name: String
    total_weight: Float
    remaining_weight: Float
    exited_weight: Float
    total_boxes: Float
    remaining_boxes: Float
    status: String
    consumption_pct: Float
    articles_count: Int
    articles_preview: [String]
    article_types: [String]
    tracking_numbers: [String]
    chambers: [String]
    balance_ids: [Int]
}

type TraceabilityArticle {
    id: ID!
    article_name: String
    clean_type: String
    warehouse_name: String
    initial_weight: Float
    remaining_weight: Float
    remaining_boxes: Float
    status: String
    wap: Float
    total_price: Float
}

type TraceabilityTimelineSummary {
    tracking_numbers: [String]
    first_date: String
    last_date: String
    age_days: Int
    initial_weight: Float
    remaining_weight: Float
    exited_weight: Float
    consumption_pct: Float
    total_boxes: Float
    suppliers: [String]
    fisheries: [String]
    origins: [String]
    chambers: [String]
}

type TraceabilityTimelineEvent {
    event_id: String
    event_action: String
    title: String
    type: String
    date: String
    weight: Float
    boxes: Float
    unit_price: Float
    total_price: Float
    warehouse: String
    partner: String
    lot_number: String
    article: String
    clean_type: String
    source_type: String
    source_id: Int
    color: String
    icon: String
    is_inflow: Boolean
}

type TraceabilityPedigreeResponse {
    status: String
    summary: TraceabilityTimelineSummary
    timeline: [TraceabilityTimelineEvent]
}

type LotPedigreeResponse {
    status: String
    lot_number: String
    balances: [WarehouseBalance]
    articles: [TraceabilityArticle]
    timeline: [TraceabilityTimelineEvent]
    summary: TraceabilityTimelineSummary
}

type HierarchicalStockResponse {
    date: String
    is_historical: Boolean
    valuation_mode: String
    summary: HierarchicalStockSummary
    fefo_alerts: [HierarchicalFefoAlert]
    chambers: [HierarchicalChamber]
    emballages: [EmballageStockItem]
}

type HierarchicalStockSummary {
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    total_historical_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    chambers_count: Int
    species_count: Int
    aged_lots_count: Int
    company_chambers_count: Int
    third_party_chambers_count: Int
    company_weight: Float
    third_party_weight: Float
    company_boxes: Float
    third_party_boxes: Float
    company_valuation: Float
    company_historical_valuation: Float
    company_valuation_delta: Float
    third_party_valuation: Float
    client_valuation: Float
    wap_configured_weight: Float
    wap_configured_valuation: Float
    wap_configured_pct: Float
    historical_fallback_pct: Float
    sejour_chambers_count: Int
    company_sejour_amount: Float
    client_sejour_amount: Float
    total_sejour_amount: Float
    total_manipulation_fee: Float
    avg_stay_days: Float
}

type HierarchicalFefoAlert {
    id: ID
    date: String
    storage_age_days: Int
    sejour_days: Int
    age_category: String
    reception_tracking_number: String
    supplier_name: String
    chamber_name: String
    chamber_id: Int
    species_name: String
    package_count: Float
    remaining_weight: Float
    total_price: Float
    stock_type: String
    stock_regime: String
    partner_name: String
    sejour_amount: Float
    is_critical: Boolean
}

type HierarchicalChamber {
    id: ID
    name: String
    num_chambre: String
    category_name: String
    warehouse_type: String
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    client_name: String
    supplier_name: String
    partner_name: String
    partner_type: String
    client: PartnerRef
    supplier: PartnerRef
    has_sejour: Boolean
    operation_service_fee: Float
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    sejour_rate_start: String
    sejour_rate_end: String
    sejour_amount: Float
    sejour_manipulation_fee: Float
    avg_stay_days: Float
    wap_configured_pct: Float
    target_temperature: Float
    temperature_status: String
    zone_type: String
    max_capacity_kg: Float
    occupancy_percentage: Float
    floorplan_x: Float
    floorplan_y: Float
    floorplan_width: Float
    floorplan_height: Float
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    species_count: Int
    lots_count: Int
    species: [HierarchicalSpecies]
}

type HierarchicalSpecies {
    stockable_id: ID
    stockable_type: String
    name: String
    family_name: String
    family_color: String
    package_type_id: Int
    package_name: String
    package_size: Float
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    avg_unit_price: Float
    configured_wap: Float
    wap_source: String
    wap_scope: String
    wap_date_start: String
    wap_date_end: String
    sejour_amount: Float
    chamber_percentage: Float
    lots_count: Int
    lots: [HierarchicalLot]
}

type HierarchicalLot {
    id: ID
    warehouse_id: Int
    stockable_id: Int
    stockable_type: String
    article_name: String
    date: String
    storage_age_days: Int
    sejour_days: Int
    age_category: String
    reception_tracking_number: String
    lot_number: String
    supplier_name: String
    origin_name: String
    fishery_name: String
    package_type_id: Int
    package_type_name: String
    package_size: Float
    package_count: Float
    initial_weight: Float
    remaining_weight: Float
    exited_weight: Float
    unit_price: Float
    historical_unit_price: Float
    historical_valuation: Float
    valuation_delta: Float
    configured_wap: Float
    wap_source: String
    wap_scope: String
    wap_date_start: String
    wap_date_end: String
    is_wap_configured: Boolean
    total_price: Float
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    supplier_owner_id: Int
    client_name: String
    partner_name: String
    has_sejour: Boolean
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    sejour_amount: Float
    sejour_manipulation_fee: Float
    status: String
}

type ChamberLotsMeta {
    total: Int
    page: Int
    per_page: Int
    last_page: Int
}

type ChamberLotsChamber {
    id: ID
    name: String
    category_id: Int
    category_name: String
    warehouse_type: String
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    client_name: String
    supplier_name: String
    partner_name: String
    partner_type: String
    client: PartnerRef
    supplier: PartnerRef
    has_sejour: Boolean
    operation_service_fee: Float
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    sejour_rate_start: String
    sejour_rate_end: String
}

type ChamberLotsResponse {
    date: String
    valuation_mode: String
    lots: [HierarchicalLot]
    meta: ChamberLotsMeta
    chamber: ChamberLotsChamber
}

type PartnerChambersSummaryStats {
    partners_count: Int
    active_partners_count: Int
    chambers_count: Int
    occupied_chambers_count: Int
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    total_sejour_amount: Float
    total_manipulation_fee: Float
    avg_stay_days: Float
}

type PartnerChamberItem {
    id: ID
    name: String
    category_id: Int
    category_name: String
    stock_type: String
    stock_regime: String
    client_id: Int
    supplier_id: Int
    client_name: String
    supplier_name: String
    partner_name: String
    partner_type: String
    has_sejour: Boolean
    sejour_status: String
    sejour_daily_rate: Float
    sejour_service_fee: Float
    sejour_weight_unit: Int
    total_weight: Float
    total_boxes: Float
    species_count: Int
    lots_count: Int
    total_valuation: Float
    historical_valuation: Float
    valuation_delta: Float
    sejour_amount: Float
    manipulation_fee: Float
    sejour_manipulation_fee: Float
    avg_stay_days: Float
}

type PartnerDirectoryGroup {
    partner_key: String
    partner_type: String
    partner_id: Int
    partner_name: String
    chambers_count: Int
    occupied_chambers_count: Int
    total_weight: Float
    total_boxes: Float
    total_valuation: Float
    total_sejour_amount: Float
    total_manipulation_fee: Float
    avg_stay_days: Float
    has_sejour: Boolean
    chambers: [PartnerChamberItem]
}

type PartnerChambersSummaryResponse {
    date: String
    valuation_mode: String
    summary: PartnerChambersSummaryStats
    partners: [PartnerDirectoryGroup]
    meta: ChamberLotsMeta
}

type LotArticleOperationsResponse {
    balance_id: Int
    operations: [StockLotArticleOperation]
}

type EmballageStockItem {
    type: String
    name: String
    total_quantity: Float
    unit: String
}
GQL;
    }

    public static function build(): Schema
    {
        return AppSchema::build();
    }
}
