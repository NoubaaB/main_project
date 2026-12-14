<?php

namespace App\GraphQL;

use App\Models\ClientInvoice;
use App\Models\SupplierInvoice;
use App\Services\InvoiceSettlementService;

class InvoiceGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    supplierInvoices(date_start: String, date_end: String): [SupplierInvoice]
    supplierInvoice(id: ID!): SupplierInvoice
    clientInvoices(date_start: String, date_end: String): [ClientInvoice]
    clientInvoice(id: ID!): ClientInvoice
}

type SparePartSummary {
    id: ID!
    reference: String
    oem_reference: String
    name: String
    unit: String
    brand: String
    unit_price: Float
    current_stock: Float
}

type SparePartInvoiceItem {
    id: ID!
    supplier_invoice_id: Int
    client_invoice_id: Int
    spare_part_id: Int
    spare_part_movement_id: Int
    date: String
    reference: String
    part_reference: String
    designation: String
    unit: String
    quantity: Float
    unit_price: Float
    total_price: Float
    notes: String
    spare_part: SparePartSummary
    created_at: String
    updated_at: String
}

type SupplierInvoice {
    id: ID!
    date: String
    due_date: String
    payment_delay_days: Int
    effective_payment_delay_days: Int
    effective_due_date: String
    effective_total_amount: Float
    paid_amount: Float
    remaining_amount: Float
    settlement_status: String
    days_overdue: Int
    days_until_due: Int
    payment_orders_count: Int
    type_invoice: String
    tracking_numbers: [String]
    supplier_id: Int
    supplier: Supplier
    total_price: Float
    total_weight: Float
    tax_percentage: Float
    tva_amount: Float
    subtotal_ht: Float
    total_ttc: Float
    print_counter: Int
    charges: [Charge]
    productions: [Production]
    spare_part_items: [SparePartInvoiceItem]
    created_at: String
    updated_at: String
}

type ClientInvoice {
    id: ID!
    date: String
    due_date: String
    payment_delay_days: Int
    effective_payment_delay_days: Int
    effective_due_date: String
    effective_total_amount: Float
    paid_amount: Float
    remaining_amount: Float
    settlement_status: String
    days_overdue: Int
    days_until_due: Int
    payment_orders_count: Int
    type_invoice: String
    tracking_numbers: [String]
    client_id: Int
    client: Client
    total_price: Float
    total_weight: Float
    tax_percentage: Float
    tva_amount: Float
    subtotal_ht: Float
    total_ttc: Float
    print_counter: Int
    incoterm: String
    currency: String
    shippings: [Shipping]
    productions: [Production]
    spare_part_items: [SparePartInvoiceItem]
    created_at: String
    updated_at: String
}
GQL;
    }

    public static function getResolvers(): array
    {
        return [
            'supplierInvoices' => function ($root, array $args, $context) {
                $query = SupplierInvoice::with([
                    'charges.supplier',
                    'charges.trucks',
                    'charges.chargeCategory',
                    'charges.fishery',
                    'charges.ship',
                    'charges.origin',
                    'charges.detailCharges.stockable',
                    'productions.productionCategory',
                    'productions.supplier',
                    'productions.detailProductions.stockable',
                    'sparePartItems.sparePart',
                    'supplier',
                ])->orderBy('date', 'desc');

                if (!empty($args['date_start']) && !empty($args['date_end'])) {
                    $query->whereBetween('date', [$args['date_start'], $args['date_end']]);
                }

                $invoices = $query->get();
                app(InvoiceSettlementService::class)->enrichSupplierInvoices($invoices);

                return $invoices->toArray();
            },
            'supplierInvoice' => function ($root, array $args, $context) {
                $inv = SupplierInvoice::with([
                    'charges.supplier',
                    'charges.trucks',
                    'charges.chargeCategory',
                    'charges.fishery',
                    'charges.ship',
                    'charges.origin',
                    'charges.detailCharges.stockable',
                    'productions.productionCategory',
                    'productions.supplier',
                    'productions.detailProductions.stockable',
                    'sparePartItems.sparePart',
                    'supplier',
                ])->find($args['id'] ?? null);

                if (!$inv) {
                    return null;
                }

                app(InvoiceSettlementService::class)->enrichSupplierInvoice($inv);

                return $inv->toArray();
            },
            'clientInvoices' => function ($root, array $args, $context) {
                $query = ClientInvoice::with([
                    'client',
                    'shippings.client',
                    'shippings.trucks',
                    'shippings.shippingCategory',
                    'shippings.detailShippings.stockable',
                    'productions.client',
                    'productions.productionCategory',
                    'productions.detailProductions.stockable',
                    'sparePartItems.sparePart',
                ])->orderBy('date', 'desc');

                if (!empty($args['date_start']) && !empty($args['date_end'])) {
                    $query->whereBetween('date', [$args['date_start'], $args['date_end']]);
                }

                $invoices = $query->get();
                app(InvoiceSettlementService::class)->enrichClientInvoices($invoices);

                return $invoices->toArray();
            },
            'clientInvoice' => function ($root, array $args, $context) {
                $inv = ClientInvoice::with([
                    'client',
                    'shippings.client',
                    'shippings.trucks',
                    'shippings.shippingCategory',
                    'shippings.detailShippings.stockable',
                    'productions.client',
                    'productions.productionCategory',
                    'productions.detailProductions.stockable',
                    'sparePartItems.sparePart',
                ])->find($args['id'] ?? null);

                if (!$inv) {
                    return null;
                }

                app(InvoiceSettlementService::class)->enrichClientInvoice($inv);

                return $inv->toArray();
            },
        ];
    }
}

