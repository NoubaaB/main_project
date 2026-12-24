<?php

namespace App\Http\Controllers;

use App\Models\FiscalYearClosing;
use App\Models\RapportANouveau;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Services\InvoiceSettlementService;
use App\Services\RapportANouveauService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierPaymentController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List all payments for a given year.
     */
    public function index(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        $payments = SupplierPayment::with(['supplierInvoice', 'supplier'])
            ->whereYear('date', $year)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['payments' => $payments]);
    }

    /**
     * Create a new payment.
     */
    public function store(Request $request)
    {
        $data = $this->validatePaymentPayload($request);

        // Check fiscal year is not closed
        $year = (int) date('Y', strtotime($data['date']));
        if (FiscalYearClosing::where('year', $year)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$year} is closed. Cannot add payments."], 403);
        }

        $payment = DB::transaction(function () use ($data) {
            return $this->withoutObserverBroadcast(['SupplierPayment'], function () use ($data) {
                return SupplierPayment::create($data);
            });
        });

        // Stage 8B FEC: Non-fatal automatic draft entry generation (BQ/CA/OD journal) when FY mappings are confirmed
        try {
            $freshPayment = $payment->fresh();
            if ($freshPayment) {
                $postResult = app(\App\Services\Accounting\AccountingAutoPostingService::class)
                    ->postSupplierPayment($freshPayment, $request->user());
                if (($postResult['status'] ?? null) === 'created' && !empty($postResult['entry'])) {
                    $entry = $postResult['entry'];
                    $entryNumber = (int) ($entry['entry_number'] ?? 0);
                    $actorName = $request->user()?->name ?? 'System';
                    $actorId = $request->user()?->id;
                    $entryData = [
                        'fiscal_year' => (int) ($entry['fiscal_year'] ?? date('Y')),
                        'entry_number' => $entryNumber,
                        'journal_code' => $entry['journal_code'] ?? 'BQ',
                        'status' => $entry['status'] ?? 'draft',
                    ];

                    \App\Support\TransactionAfterCommit::run(null, function () use ($entryNumber, $actorName, $entryData, $actorId): void {
                        try {
                            broadcast(new \App\Events\ModelChanged(
                                'AccountingEntry',
                                'created',
                                $entryNumber,
                                $actorName,
                                $entryData,
                                $actorId,
                                \App\Services\Accounting\AccountingFecPermissionGuard::PERM_VIEW
                            ))->toOthers();
                        } catch (\Throwable $be) {
                            \Illuminate\Support\Facades\Log::warning('[FEC AutoPost] AccountingEntry broadcast failed: ' . $be->getMessage());
                        }
                    });
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC AutoPost] SupplierPayment #' . $payment->id . ' skipped/failed: ' . $e->getMessage());
        }

        $payment->load(['supplierInvoice', 'supplier']);

        app(InvoiceSettlementService::class)->resolveSettledNotifications();
        $this->broadcastChange(
            'SupplierPayment',
            'created',
            $payment->id,
            $this->attachSettlementData(
                $payment->toArray(),
                array_filter([$payment->supplier_invoice_id]),
                array_filter([(int) $payment->supplier_id]),
                $payment->supplier_invoice_id
            )
        );

        return response()->json(['payment' => $payment], 201);
    }

    /**
     * Update a payment.
     */
    public function update(Request $request, SupplierPayment $supplierPayment)
    {
        $data = $this->validatePaymentPayload($request);

        // Check BOTH existing payment year and target date year are open
        $existingYear = $supplierPayment->date ? (int) $supplierPayment->date->format('Y') : null;
        if ($existingYear !== null && FiscalYearClosing::where('year', $existingYear)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$existingYear} is closed. Cannot edit payments."], 403);
        }

        $newYear = (int) date('Y', strtotime($data['date']));
        if ($newYear !== $existingYear && FiscalYearClosing::where('year', $newYear)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$newYear} is closed. Cannot move payments to a closed year."], 403);
        }

        $oldData = $supplierPayment->toArray();
        $oldInvoiceId = $supplierPayment->supplier_invoice_id;
        $oldSupplierId = $supplierPayment->supplier_id;

        DB::transaction(function () use ($supplierPayment, $data) {
            $this->withoutObserverBroadcast(['SupplierPayment'], function () use ($supplierPayment, $data) {
                $supplierPayment->update($data);
            });
        });

        // Stage 8B FEC Safeguard #5: Validated accounting entries remain 100% immutable (require OD extourne)
        try {
            $hasValidatedEntry = \App\Models\AccountingEntry::query()
                ->where('source_type', \App\Models\AccountingEntry::SOURCE_SUPPLIER_PAYMENT)
                ->where('source_id', (int) $supplierPayment->id)
                ->where('status', \App\Models\AccountingEntry::STATUS_VALIDATED)
                ->exists();
            if ($hasValidatedEntry) {
                \Illuminate\Support\Facades\Log::warning("[FEC Immutability] SupplierPayment #{$supplierPayment->id} updated while a validated accounting entry exists; validated ledger entry left untouched (OD extourne required).");
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC Immutability] Check failed on SupplierPayment #' . $supplierPayment->id . ': ' . $e->getMessage());
        }

        $supplierPayment->load(['supplierInvoice', 'supplier']);

        app(InvoiceSettlementService::class)->resolveSettledNotifications();
        $affectedInvoiceIds = array_values(array_unique(array_filter([
            $oldInvoiceId,
            $supplierPayment->supplier_invoice_id,
        ])));
        $affectedSupplierIds = array_values(array_unique(array_filter([
            (int) $oldSupplierId,
            (int) $supplierPayment->supplier_id,
        ])));
        $broadcastPayload = $this->attachSettlementData(
            $supplierPayment->toArray(),
            $affectedInvoiceIds,
            $affectedSupplierIds,
            $supplierPayment->supplier_invoice_id
        );
        $this->broadcastChange('SupplierPayment', 'updated', $supplierPayment->id, $broadcastPayload, $oldData);

        return response()->json(['payment' => $supplierPayment]);
    }

    /**
     * Delete payments by IDs.
     */
    public function destroy(Request $request)
    {
        $rawIds = $request->input('ids', []);
        if (is_string($rawIds)) {
            $rawIds = array_filter(explode(',', trim($rawIds, '[] ')), fn ($v) => $v !== '');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $rawIds), fn ($id) => $id > 0)));
        if (empty($ids)) {
            return response()->json(['message' => 'No IDs provided'], 400);
        }

        $payments = SupplierPayment::whereIn('id', $ids)->get();
        if ($payments->isEmpty()) {
            return response()->json(['message' => 'Payments not found.'], 404);
        }

        // Check none belong to a closed year
        $years = $payments
            ->map(fn ($p) => $p->date ? (int) $p->date->format('Y') : null)
            ->filter()
            ->unique()
            ->values()
            ->all();
        if (!empty($years)) {
            $closed = FiscalYearClosing::whereIn('year', $years)->where('is_closed', true)->orderBy('year')->first();
            if ($closed) {
                return response()->json(['message' => "Cannot delete payments from closed year {$closed->year}."], 403);
            }
        }

        $foundIds = $payments->pluck('id')->all();

        // Stage 8B FEC Safeguard #5: Validated accounting entries remain 100% immutable (require OD extourne)
        try {
            $validatedPaymentIds = \App\Models\AccountingEntry::query()
                ->where('source_type', \App\Models\AccountingEntry::SOURCE_SUPPLIER_PAYMENT)
                ->whereIn('source_id', $foundIds)
                ->where('status', \App\Models\AccountingEntry::STATUS_VALIDATED)
                ->distinct()
                ->pluck('source_id')
                ->all();
            if (!empty($validatedPaymentIds)) {
                \Illuminate\Support\Facades\Log::warning('[FEC Immutability] SupplierPayment(s) #' . implode(', #', $validatedPaymentIds) . ' deleted while validated accounting entries exist; validated ledger entries left untouched (OD extourne required).');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC Immutability] Delete check failed on SupplierPayment: ' . $e->getMessage());
        }

        DB::transaction(function () use ($foundIds) {
            $this->withoutObserverBroadcast(['SupplierPayment'], function () use ($foundIds) {
                SupplierPayment::whereIn('id', $foundIds)->delete();
            });
        });

        app(InvoiceSettlementService::class)->resolveSettledNotifications();

        foreach ($payments as $p) {
            $deletePayload = $this->attachSettlementData([
                'id' => (int) $p->id,
                'date' => $p->date ? $p->date->format('Y-m-d') : null,
                'supplier_id' => $p->supplier_id ? (int) $p->supplier_id : null,
                'supplier_invoice_id' => $p->supplier_invoice_id ? (int) $p->supplier_invoice_id : null,
            ], array_filter([$p->supplier_invoice_id]), array_filter([(int) $p->supplier_id]), $p->supplier_invoice_id);
            $this->broadcastChange('SupplierPayment', 'deleted', (int) $p->id, $deletePayload, $p->toArray());
        }

        return response()->json(['message' => 'Deleted', 'count' => count($foundIds)]);
    }

    private function resolveValidatedYear(Request $request): int
    {
        $validated = $request->validate([
            'year' => 'nullable|integer|min:2000|max:2100',
        ]);

        return (int) ($validated['year'] ?? date('Y'));
    }

    private function validatePaymentPayload(Request $request): array
    {
        $data = $request->validate([
            'date' => 'required|date',
            'supplier_invoice_id' => [
                'nullable',
                'integer',
                Rule::exists('supplier_invoices', 'id')->whereNull('deleted_at'),
            ],
            'supplier_id' => [
                'required',
                'integer',
                Rule::exists('suppliers', 'id')->whereNull('deleted_at'),
            ],
            'payment_type' => 'required|in:cash,check,bank_transfer,bill_of_exchange,offset',
            'amount' => 'required|numeric|min:0.01',
            'reference' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        if (!empty($data['supplier_invoice_id'])) {
            $invoice = SupplierInvoice::with(RapportANouveauService::SUPPLIER_INVOICE_PARTNER_RELATIONS)
                ->find($data['supplier_invoice_id']);
            if ($invoice) {
                $allowedIds = app(RapportANouveauService::class)->resolveSupplierIdsForInvoice($invoice);
                if (!empty($allowedIds) && !in_array((int) $data['supplier_id'], $allowedIds, true)) {
                    throw ValidationException::withMessages([
                        'supplier_invoice_id' => ['The selected invoice does not belong to the selected supplier.'],
                    ]);
                }
            }
        }

        return $data;
    }

    private function attachSettlementData(array $payload, array $invoiceIds, array $supplierIds = [], ?int $primaryInvoiceId = null): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        $supplierIds = array_values(array_unique(array_filter(array_map('intval', $supplierIds))));
        $invoices = collect();

        if (!empty($invoiceIds)) {
            $invoices = SupplierInvoice::whereIn('id', $invoiceIds)->get();
        } elseif (!empty($supplierIds)) {
            $invoices = SupplierInvoice::whereIn('supplier_id', $supplierIds)->get();
        }

        if ($invoices->isEmpty()) {
            return $payload;
        }

        app(InvoiceSettlementService::class)->enrichSupplierInvoices($invoices);

        $settlements = [];
        foreach ($invoices as $inv) {
            $entry = [
                'id' => (int) $inv->id,
                'paid_amount' => (float) $inv->paid_amount,
                'remaining_amount' => (float) $inv->remaining_amount,
                'settlement_status' => $inv->settlement_status,
                'days_overdue' => (int) $inv->days_overdue,
                'days_until_due' => $inv->days_until_due,
                'payment_orders_count' => (int) ($inv->payment_orders_count ?? 0),
            ];
            $settlements[] = $entry;
            if ($primaryInvoiceId !== null && (int) $inv->id === (int) $primaryInvoiceId) {
                $payload['invoice_settlement'] = $entry;
            }
        }

        if (!isset($payload['invoice_settlement']) && count($settlements) === 1) {
            $payload['invoice_settlement'] = $settlements[0];
        }
        $payload['invoice_settlements'] = $settlements;

        return $payload;
    }

    /**
     * Monthly supplier balance for a year.
     * Returns per-supplier, per-month: invoice total, payment total, running balance.
     * Includes carry-forward from previous year closing.
     */
    public function supplierBalance(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        // Get carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $ranService = app(RapportANouveauService::class);
        $resolvedRan = $ranService->getResolvedEntriesMap(RapportANouveau::PARTNER_SUPPLIER, $year);
        $carryForwardLines = [];
        foreach ($resolvedRan as $sidKey => $meta) {
            $eff = (float) ($meta['effective_amount'] ?? 0);
            if ($eff != 0.0 || !empty($meta['is_configured'])) {
                $carryForwardLines[(int) $sidKey] = round($eff, 2);
            }
        }

        // Get all invoices for the year (direct supplier_id FK + fallback via charges/detailCharges/productions)
        $yearInvoices = SupplierInvoice::whereYear('date', $year)
            ->with(RapportANouveauService::SUPPLIER_INVOICE_PARTNER_RELATIONS)
            ->get();

        // Build monthly invoices per supplier [supplier_id][month] => total
        $invoiceMap = $ranService->aggregateSupplierInvoicesByMonth($yearInvoices);

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $monthExpr = $isSqlite ? "CAST(strftime('%m', date) AS INTEGER)" : "MONTH(date)";

        // Monthly payments per supplier (exclude soft-deleted)
        $payments = DB::table('supplier_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->select('supplier_id', DB::raw("{$monthExpr} as month"), DB::raw('SUM(amount) as total'))
            ->groupBy('supplier_id', DB::raw($monthExpr))
            ->get();

        $paymentMap = [];
        foreach ($payments as $p) {
            $sid = (int) $p->supplier_id;
            $month = (int) $p->month;
            if ($sid > 0 && $month >= 1 && $month <= 12) {
                $paymentMap[$sid][$month] = (float) $p->total;
            }
        }

        // Build balance matrix
        $supplierIds = collect(array_keys($invoiceMap))
            ->merge(array_keys($paymentMap))
            ->merge(array_keys($carryForwardLines))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $balance = [];
        foreach ($supplierIds as $sid) {
            $ranMeta = $resolvedRan[$sid] ?? null;
            $cf = round((float) ($carryForwardLines[$sid] ?? 0), 2);
            $row = [
                'supplier_id' => $sid,
                'carry_forward' => $cf,
                'rapport_mode' => $ranMeta['mode'] ?? RapportANouveau::MODE_AUTOMATIC,
                'rapport_label' => $ranMeta['label'] ?? RapportANouveau::AUTOMATIC_LABEL,
                'rapport_color' => $ranMeta['color'] ?? RapportANouveau::AUTOMATIC_COLOR,
                'rapport_configured' => (bool) ($ranMeta['is_configured'] ?? false),
                'months' => [],
            ];
            $running = $cf;
            for ($m = 1; $m <= 12; $m++) {
                $invTotal = (float) ($invoiceMap[$sid][$m] ?? 0);
                $payTotal = (float) ($paymentMap[$sid][$m] ?? 0);
                $running += $invTotal - $payTotal;
                $row['months'][$m] = [
                    'invoices' => round($invTotal, 2),
                    'payments' => round($payTotal, 2),
                    'balance' => round($running, 2),
                ];
            }
            $balance[] = $row;
        }

        // Get supplier names
        $suppliers = DB::table('suppliers')->whereIn('id', $supplierIds)->pluck('name', 'id');

        return response()->json([
            'balance' => $balance,
            'suppliers' => $suppliers,
            'carry_forward_total' => round(array_sum($carryForwardLines), 2),
        ]);
    }

    /**
     * Year summary aggregates per supplier.
     */
    public function yearSummary(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        $ranService = app(RapportANouveauService::class);

        // Resolve invoices per supplier (direct FK + fallback via charges/detailCharges/productions)
        $yearInvoices = SupplierInvoice::whereYear('date', $year)
            ->with(RapportANouveauService::SUPPLIER_INVOICE_PARTNER_RELATIONS)
            ->get();

        $invoiceStats = $ranService->aggregateSupplierInvoiceStats($yearInvoices);

        $payments = DB::table('supplier_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->select('supplier_id', DB::raw('SUM(amount) as total_payments'), DB::raw('COUNT(*) as payment_count'))
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        // Carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $resolvedRan = $ranService->getResolvedEntriesMap(RapportANouveau::PARTNER_SUPPLIER, $year);
        $carryForward = [];
        foreach ($resolvedRan as $sidKey => $meta) {
            $eff = (float) ($meta['effective_amount'] ?? 0);
            if ($eff != 0.0 || !empty($meta['is_configured'])) {
                $carryForward[(int) $sidKey] = round($eff, 2);
            }
        }

        $supplierIds = collect(array_keys($invoiceStats))
            ->merge($payments->keys())
            ->merge(array_keys($carryForward))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        $suppliersData = DB::table('suppliers')->whereIn('id', $supplierIds)
            ->select('id', 'name', 'enable_plafond', 'plafond_amount', 'block_on_plafond', 'plafond_mode')
            ->get()
            ->keyBy('id');

        $summary = [];
        foreach ($supplierIds as $sid) {
            $invData = $invoiceStats[$sid] ?? null;
            $payData = $payments[$sid] ?? null;
            $invTotal = $invData ? (float) $invData['total'] : 0.0;
            $invCount = $invData ? (int) $invData['count'] : 0;
            $payTotal = $payData ? (float) $payData->total_payments : 0.0;
            $payCount = $payData ? (int) $payData->payment_count : 0;
            $cf = (float) ($carryForward[$sid] ?? 0);
            $sData = $suppliersData[$sid] ?? null;
            $ranMeta = $resolvedRan[$sid] ?? null;
            $summary[] = [
                'supplier_id' => $sid,
                'supplier_name' => $sData->name ?? '—',
                'enable_plafond' => (bool) ($sData->enable_plafond ?? false),
                'plafond_amount' => $sData && $sData->plafond_amount !== null ? (float) $sData->plafond_amount : null,
                'block_on_plafond' => (bool) ($sData->block_on_plafond ?? false),
                'plafond_mode' => $sData->plafond_mode ?? 'monthly',
                'carry_forward' => round($cf, 2),
                'rapport_mode' => $ranMeta['mode'] ?? RapportANouveau::MODE_AUTOMATIC,
                'rapport_label' => $ranMeta['label'] ?? RapportANouveau::AUTOMATIC_LABEL,
                'rapport_color' => $ranMeta['color'] ?? RapportANouveau::AUTOMATIC_COLOR,
                'rapport_configured' => (bool) ($ranMeta['is_configured'] ?? false),
                'total_invoices' => round($invTotal, 2),
                'total_payments' => round($payTotal, 2),
                'balance' => round($cf + $invTotal - $payTotal, 2),
                'invoice_count' => $invCount,
                'payment_count' => $payCount,
            ];
        }

        // Current year closing status
        $closing = FiscalYearClosing::where('year', $year)->first();

        return response()->json([
            'summary' => $summary,
            'closing' => $closing,
        ]);
    }
}
