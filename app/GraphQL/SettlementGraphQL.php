<?php

namespace App\GraphQL;

use App\Http\Controllers\ClientPaymentController;
use App\Http\Controllers\SupplierPaymentController;
use Illuminate\Http\Request;

class SettlementGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    supplierPayments(year: Int): [SupplierPayment]
    supplierBalance(year: Int): SupplierBalanceResponse
    supplierYearSummary(year: Int): SupplierYearSummaryResponse
    clientPayments(year: Int): [ClientPayment]
    clientBalance(year: Int): ClientBalanceResponse
    clientYearSummary(year: Int): ClientYearSummaryResponse
}

type SupplierPayment {
    id: ID!
    date: String
    supplier_id: Int
    supplier: Supplier
    supplier_invoice_id: Int
    supplier_invoice: InvoiceSummary
    payment_type: String
    amount: Float
    reference: String
    bank_name: String
    due_date: String
    notes: String
    created_at: String
    updated_at: String
}

type ClientPayment {
    id: ID!
    date: String
    client_id: Int
    client: Client
    client_invoice_id: Int
    client_invoice: InvoiceSummary
    payment_type: String
    amount: Float
    reference: String
    bank_name: String
    due_date: String
    notes: String
    created_at: String
    updated_at: String
}

type SettlementMonthData {
    month: Int
    invoices: Float
    payments: Float
    balance: Float
}

type SettlementBalanceRow {
    id: ID
    supplier_id: Int
    client_id: Int
    name: String
    carry_forward: Float
    rapport_mode: String
    rapport_label: String
    rapport_color: String
    rapport_configured: Boolean
    months: [SettlementMonthData]
}

type SupplierBalanceResponse {
    balance: [SettlementBalanceRow]
    carry_forward_total: Float
}

type ClientBalanceResponse {
    balance: [SettlementBalanceRow]
    carry_forward_total: Float
}

type FiscalYearClosingSummary {
    id: ID
    year: Int
    is_closed: Boolean
    closing_date: String
    total_invoices: Float
    total_payments: Float
    carried_forward: Float
    closed_at: String
    closed_by: String
    notes: String
}

type SettlementSummaryItem {
    id: ID
    supplier_id: Int
    client_id: Int
    name: String
    supplier_name: String
    client_name: String
    enable_plafond: Boolean
    plafond_amount: Float
    block_on_plafond: Boolean
    plafond_mode: String
    carry_forward: Float
    rapport_mode: String
    rapport_label: String
    rapport_color: String
    rapport_configured: Boolean
    total_invoices: Float
    total_payments: Float
    balance: Float
    invoice_count: Int
    payment_count: Int
}

type SupplierYearSummaryResponse {
    summary: [SettlementSummaryItem]
    closing: FiscalYearClosingSummary
}

type ClientYearSummaryResponse {
    summary: [SettlementSummaryItem]
    closing: FiscalYearClosingSummary
}
GQL;
    }

    private static function buildYearRequest(array $args): Request
    {
        if (array_key_exists('year', $args) && $args['year'] === null) {
            unset($args['year']);
        }

        return new Request($args);
    }

    private static function normalizeClosing(?array $closing): ?array
    {
        if (!$closing) {
            return null;
        }
        $closing['closed_at'] = $closing['closed_at'] ?? ($closing['closing_date'] ?? null);

        return $closing;
    }

    private static function buildBalanceResponse(array $data, string $idKey, string $partnersKey, string $fallbackPrefix): array
    {
        $partners = $data[$partnersKey] ?? [];
        $rows = [];
        foreach ($data['balance'] ?? [] as $row) {
            $pid = isset($row[$idKey]) ? (int) $row[$idKey] : null;
            $monthsList = [];
            foreach ($row['months'] ?? [] as $m => $mdata) {
                $monthsList[] = [
                    'month' => (int) $m,
                    'invoices' => (float) ($mdata['invoices'] ?? 0),
                    'payments' => (float) ($mdata['payments'] ?? 0),
                    'balance' => (float) ($mdata['balance'] ?? 0),
                ];
            }
            $rows[] = [
                'id' => $pid,
                $idKey => $pid,
                'name' => $partners[$pid] ?? $partners[(string) $pid] ?? ($fallbackPrefix . $pid),
                'carry_forward' => (float) ($row['carry_forward'] ?? 0),
                'rapport_mode' => $row['rapport_mode'] ?? 'automatic',
                'rapport_label' => $row['rapport_label'] ?? 'Automatique',
                'rapport_color' => $row['rapport_color'] ?? '#2E7D32',
                'rapport_configured' => (bool) ($row['rapport_configured'] ?? false),
                'months' => $monthsList,
            ];
        }

        return [
            'balance' => $rows,
            'carry_forward_total' => (float) ($data['carry_forward_total'] ?? 0),
        ];
    }

    private static function buildYearSummaryResponse(array $data, string $idKey, string $nameKey): array
    {
        $summary = [];
        foreach ($data['summary'] ?? [] as $s) {
            $pid = $s[$idKey] ?? null;
            $name = $s[$nameKey] ?? '';
            $summary[] = [
                'id' => $pid,
                $idKey => $pid,
                'name' => $name,
                $nameKey => $name,
                'enable_plafond' => (bool) ($s['enable_plafond'] ?? false),
                'plafond_amount' => isset($s['plafond_amount']) && $s['plafond_amount'] !== null ? (float) $s['plafond_amount'] : null,
                'block_on_plafond' => (bool) ($s['block_on_plafond'] ?? false),
                'plafond_mode' => $s['plafond_mode'] ?? 'monthly',
                'carry_forward' => (float) ($s['carry_forward'] ?? 0),
                'rapport_mode' => $s['rapport_mode'] ?? 'automatic',
                'rapport_label' => $s['rapport_label'] ?? 'Automatique',
                'rapport_color' => $s['rapport_color'] ?? '#2E7D32',
                'rapport_configured' => (bool) ($s['rapport_configured'] ?? false),
                'total_invoices' => (float) ($s['total_invoices'] ?? 0),
                'total_payments' => (float) ($s['total_payments'] ?? 0),
                'balance' => (float) ($s['balance'] ?? 0),
                'invoice_count' => (int) ($s['invoice_count'] ?? 0),
                'payment_count' => (int) ($s['payment_count'] ?? 0),
            ];
        }

        return [
            'summary' => $summary,
            'closing' => self::normalizeClosing($data['closing'] ?? null),
        ];
    }

    public static function getResolvers(): array
    {
        return [
            'supplierPayments' => function ($root, array $args, $context) {
                $resp = app(SupplierPaymentController::class)->index(self::buildYearRequest($args));
                $data = $resp->getData(true);
                return $data['payments'] ?? [];
            },
            'supplierBalance' => function ($root, array $args, $context) {
                $resp = app(SupplierPaymentController::class)->supplierBalance(self::buildYearRequest($args));
                return self::buildBalanceResponse($resp->getData(true), 'supplier_id', 'suppliers', 'Supplier #');
            },
            'supplierYearSummary' => function ($root, array $args, $context) {
                $resp = app(SupplierPaymentController::class)->yearSummary(self::buildYearRequest($args));
                return self::buildYearSummaryResponse($resp->getData(true), 'supplier_id', 'supplier_name');
            },
            'clientPayments' => function ($root, array $args, $context) {
                $resp = app(ClientPaymentController::class)->index(self::buildYearRequest($args));
                $data = $resp->getData(true);
                return $data['payments'] ?? [];
            },
            'clientBalance' => function ($root, array $args, $context) {
                $resp = app(ClientPaymentController::class)->clientBalance(self::buildYearRequest($args));
                return self::buildBalanceResponse($resp->getData(true), 'client_id', 'clients', 'Client #');
            },
            'clientYearSummary' => function ($root, array $args, $context) {
                $resp = app(ClientPaymentController::class)->yearSummary(self::buildYearRequest($args));
                return self::buildYearSummaryResponse($resp->getData(true), 'client_id', 'client_name');
            },
        ];
    }
}

