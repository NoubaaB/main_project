<?php

namespace App\Http\Controllers;

use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\RapportANouveau;
use App\Services\InvoiceSettlementService;
use App\Services\RapportANouveauService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClientPaymentController extends Controller
{
    use BroadcastsModelChanges;

    private const PAYMENT_RELATIONS = [
        'clientInvoice.shippings:id,invoice_id',
        'clientInvoice.productions:id,client_invoice_id',
        'client',
    ];

    /**
     * List all client payments for a given year.
     */
    public function index(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        $payments = ClientPayment::with(self::PAYMENT_RELATIONS)
            ->whereYear('date', $year)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['payments' => $payments]);
    }

    /**
     * Create a new client payment.
     */
    public function store(Request $request)
    {
        $data = $this->validatePaymentPayload($request);

        // Check fiscal year is not closed
        $year = (int) date('Y', strtotime($data['date']));
        if (ClientFiscalYearClosing::where('year', $year)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$year} is closed. Cannot add payments."], 403);
        }

        $payment = DB::transaction(function () use ($data) {
            return $this->withoutObserverBroadcast(['ClientPayment'], function () use ($data) {
                return ClientPayment::create($data);
            });
        });

        // Stage 8B FEC: Non-fatal automatic draft entry generation (BQ/CA/OD journal) when FY mappings are confirmed
        try {
            $freshPayment = $payment->fresh();
            if ($freshPayment) {
                $postResult = app(\App\Services\Accounting\AccountingAutoPostingService::class)
                    ->postClientPayment($freshPayment, $request->user());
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
            \Illuminate\Support\Facades\Log::warning('[FEC AutoPost] ClientPayment #' . $payment->id . ' skipped/failed: ' . $e->getMessage());
        }

        $payment->load(self::PAYMENT_RELATIONS);

        app(InvoiceSettlementService::class)->resolveSettledNotifications();
        $this->broadcastChange(
            'ClientPayment',
            'created',
            $payment->id,
            $this->attachSettlementData(
                $payment->toArray(),
                array_filter([$payment->client_invoice_id]),
                array_filter([(int) $payment->client_id]),
                $payment->client_invoice_id
            )
        );

        return response()->json(['payment' => $payment], 201);
    }

    /**
     * Update a client payment.
     */
    public function update(Request $request, ClientPayment $clientPayment)
    {
        $data = $this->validatePaymentPayload($request);

        // Check BOTH existing payment year and target date year are open
        $existingYear = $clientPayment->date ? (int) $clientPayment->date->format('Y') : null;
        if ($existingYear !== null && ClientFiscalYearClosing::where('year', $existingYear)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$existingYear} is closed. Cannot edit payments."], 403);
        }

        $newYear = (int) date('Y', strtotime($data['date']));
        if ($newYear !== $existingYear && ClientFiscalYearClosing::where('year', $newYear)->where('is_closed', true)->exists()) {
            return response()->json(['message' => "Fiscal year {$newYear} is closed. Cannot move payments to a closed year."], 403);
        }

        $oldData = $clientPayment->toArray();
        $oldInvoiceId = $clientPayment->client_invoice_id;
        $oldClientId = $clientPayment->client_id;

        DB::transaction(function () use ($clientPayment, $data) {
            $this->withoutObserverBroadcast(['ClientPayment'], function () use ($clientPayment, $data) {
                $clientPayment->update($data);
            });
        });

        // Stage 8B FEC Safeguard #5: Validated accounting entries remain 100% immutable (require OD extourne)
        try {
            $hasValidatedEntry = \App\Models\AccountingEntry::query()
                ->where('source_type', \App\Models\AccountingEntry::SOURCE_CLIENT_PAYMENT)
                ->where('source_id', (int) $clientPayment->id)
                ->where('status', \App\Models\AccountingEntry::STATUS_VALIDATED)
                ->exists();
            if ($hasValidatedEntry) {
                \Illuminate\Support\Facades\Log::warning("[FEC Immutability] ClientPayment #{$clientPayment->id} updated while a validated accounting entry exists; validated ledger entry left untouched (OD extourne required).");
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC Immutability] Check failed on ClientPayment #' . $clientPayment->id . ': ' . $e->getMessage());
        }

        $clientPayment->load(self::PAYMENT_RELATIONS);

        app(InvoiceSettlementService::class)->resolveSettledNotifications();
        $affectedInvoiceIds = array_values(array_unique(array_filter([
            $oldInvoiceId,
            $clientPayment->client_invoice_id,
        ])));
        $affectedClientIds = array_values(array_unique(array_filter([
            (int) $oldClientId,
            (int) $clientPayment->client_id,
        ])));
        $broadcastPayload = $this->attachSettlementData(
            $clientPayment->toArray(),
            $affectedInvoiceIds,
            $affectedClientIds,
            $clientPayment->client_invoice_id
        );
        $this->broadcastChange('ClientPayment', 'updated', $clientPayment->id, $broadcastPayload, $oldData);

        return response()->json(['payment' => $clientPayment]);
    }

    /**
     * Delete client payments by IDs.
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

        $payments = ClientPayment::whereIn('id', $ids)->get();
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
            $closed = ClientFiscalYearClosing::whereIn('year', $years)->where('is_closed', true)->orderBy('year')->first();
            if ($closed) {
                return response()->json(['message' => "Cannot delete payments from closed year {$closed->year}."], 403);
            }
        }

        $foundIds = $payments->pluck('id')->all();

        // Stage 8B FEC Safeguard #5: Validated accounting entries remain 100% immutable (require OD extourne)
        try {
            $validatedPaymentIds = \App\Models\AccountingEntry::query()
                ->where('source_type', \App\Models\AccountingEntry::SOURCE_CLIENT_PAYMENT)
                ->whereIn('source_id', $foundIds)
                ->where('status', \App\Models\AccountingEntry::STATUS_VALIDATED)
                ->distinct()
                ->pluck('source_id')
                ->all();
            if (!empty($validatedPaymentIds)) {
                \Illuminate\Support\Facades\Log::warning('[FEC Immutability] ClientPayment(s) #' . implode(', #', $validatedPaymentIds) . ' deleted while validated accounting entries exist; validated ledger entries left untouched (OD extourne required).');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC Immutability] Delete check failed on ClientPayment: ' . $e->getMessage());
        }

        DB::transaction(function () use ($foundIds) {
            $this->withoutObserverBroadcast(['ClientPayment'], function () use ($foundIds) {
                ClientPayment::whereIn('id', $foundIds)->delete();
            });
        });

        app(InvoiceSettlementService::class)->resolveSettledNotifications();

        foreach ($payments as $p) {
            $deletePayload = $this->attachSettlementData([
                'id' => (int) $p->id,
                'date' => $p->date ? $p->date->format('Y-m-d') : null,
                'client_id' => $p->client_id ? (int) $p->client_id : null,
                'client_invoice_id' => $p->client_invoice_id ? (int) $p->client_invoice_id : null,
            ], array_filter([$p->client_invoice_id]), array_filter([(int) $p->client_id]), $p->client_invoice_id);
            $this->broadcastChange('ClientPayment', 'deleted', (int) $p->id, $deletePayload, $p->toArray());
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
            'client_invoice_id' => [
                'nullable',
                'integer',
                Rule::exists('client_invoices', 'id')->whereNull('deleted_at'),
            ],
            'client_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id')->whereNull('deleted_at'),
            ],
            'payment_type' => 'required|in:cash,check,bank_transfer,bill_of_exchange,offset',
            'amount' => 'required|numeric|min:0.01',
            'reference' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'due_date' => 'nullable|date',
            'notes' => 'nullable|string|max:2000',
        ]);

        if (!empty($data['client_invoice_id'])) {
            $invoice = ClientInvoice::find($data['client_invoice_id']);
            if ($invoice && $invoice->client_id && (int) $invoice->client_id !== (int) $data['client_id']) {
                throw ValidationException::withMessages([
                    'client_invoice_id' => ['The selected invoice does not belong to the selected client.'],
                ]);
            }
        }

        return $data;
    }

    private function attachSettlementData(array $payload, array $invoiceIds, array $clientIds = [], ?int $primaryInvoiceId = null): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        $invoices = collect();

        if (!empty($invoiceIds)) {
            $invoices = ClientInvoice::whereIn('id', $invoiceIds)->get();
        } elseif (!empty($clientIds)) {
            $invoices = ClientInvoice::whereIn('client_id', $clientIds)->get();
        }

        if ($invoices->isEmpty()) {
            return $payload;
        }

        app(InvoiceSettlementService::class)->enrichClientInvoices($invoices);

        $settlements = [];
        foreach ($invoices as $inv) {
            $entry = [
                'id' => (int) $inv->id,
                'paid_amount' => (float) $inv->paid_amount,
                'remaining_amount' => (float) $inv->remaining_amount,
                'settlement_status' => $inv->settlement_status,
                'days_overdue' => (int) $inv->days_overdue,
                'days_until_due' => $inv->days_until_due,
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
     * Monthly client balance for a year.
     */
    public function clientBalance(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        // Get carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $ranService = app(RapportANouveauService::class);
        $resolvedRan = $ranService->getResolvedEntriesMap(RapportANouveau::PARTNER_CLIENT, $year);
        $carryForwardLines = [];
        foreach ($resolvedRan as $cidKey => $meta) {
            $eff = (float) ($meta['effective_amount'] ?? 0);
            if ($eff != 0.0 || !empty($meta['is_configured'])) {
                $carryForwardLines[(int) $cidKey] = round($eff, 2);
            }
        }

        // Get all client invoices for the year
        $yearInvoices = DB::table('client_invoices')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->get(['client_id', 'date', 'total_price', 'total_ttc']);

        // Build monthly invoices per client [client_id][month] => total
        $invoiceMap = [];
        foreach ($yearInvoices as $inv) {
            if (!$inv->date || !$inv->client_id) {
                continue;
            }
            $month = (int) date('m', strtotime((string) $inv->date));
            $clientId = (int) $inv->client_id;
            if ($month < 1 || $month > 12 || $clientId <= 0) {
                continue;
            }
            $invoiceMap[$clientId][$month] = ($invoiceMap[$clientId][$month] ?? 0.0)
                + RapportANouveauService::resolveEffectiveInvoiceAmount($inv);
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $monthExpr = $isSqlite ? "CAST(strftime('%m', date) AS INTEGER)" : "MONTH(date)";

        // Monthly payments per client
        $payments = DB::table('client_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->select('client_id', DB::raw("{$monthExpr} as month"), DB::raw('SUM(amount) as total'))
            ->groupBy('client_id', DB::raw($monthExpr))
            ->get();

        $paymentMap = [];
        foreach ($payments as $p) {
            $cid = (int) $p->client_id;
            $month = (int) $p->month;
            if ($cid > 0 && $month >= 1 && $month <= 12) {
                $paymentMap[$cid][$month] = (float) $p->total;
            }
        }

        // Build balance matrix
        $clientIds = collect(array_keys($invoiceMap))
            ->merge(array_keys($paymentMap))
            ->merge(array_keys($carryForwardLines))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $balance = [];
        foreach ($clientIds as $cid) {
            $ranMeta = $resolvedRan[$cid] ?? null;
            $cf = round((float) ($carryForwardLines[$cid] ?? 0), 2);
            $row = [
                'client_id' => $cid,
                'carry_forward' => $cf,
                'rapport_mode' => $ranMeta['mode'] ?? RapportANouveau::MODE_AUTOMATIC,
                'rapport_label' => $ranMeta['label'] ?? RapportANouveau::AUTOMATIC_LABEL,
                'rapport_color' => $ranMeta['color'] ?? RapportANouveau::AUTOMATIC_COLOR,
                'rapport_configured' => (bool) ($ranMeta['is_configured'] ?? false),
                'months' => [],
            ];
            $running = $cf;
            for ($m = 1; $m <= 12; $m++) {
                $invTotal = (float) ($invoiceMap[$cid][$m] ?? 0);
                $payTotal = (float) ($paymentMap[$cid][$m] ?? 0);
                $running += $invTotal - $payTotal;
                $row['months'][$m] = [
                    'invoices' => round($invTotal, 2),
                    'payments' => round($payTotal, 2),
                    'balance' => round($running, 2),
                ];
            }
            $balance[] = $row;
        }

        // Get client names
        $clients = DB::table('clients')->whereIn('id', $clientIds)->pluck('name', 'id');

        return response()->json([
            'balance' => $balance,
            'clients' => $clients,
            'carry_forward_total' => round(array_sum($carryForwardLines), 2),
        ]);
    }

    /**
     * Year summary aggregates per client.
     */
    public function yearSummary(Request $request)
    {
        $year = $this->resolveValidatedYear($request);

        // Get invoices per client (preferring total_ttc when > 0)
        $yearInvoices = DB::table('client_invoices')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->get(['client_id', 'total_price', 'total_ttc']);

        $invoiceTotals = [];
        foreach ($yearInvoices as $inv) {
            $cid = (int) $inv->client_id;
            if ($cid <= 0) {
                continue;
            }
            if (!isset($invoiceTotals[$cid])) {
                $invoiceTotals[$cid] = (object) ['total_invoices' => 0.0, 'invoice_count' => 0];
            }
            $invoiceTotals[$cid]->total_invoices += RapportANouveauService::resolveEffectiveInvoiceAmount($inv);
            $invoiceTotals[$cid]->invoice_count++;
        }

        $payments = DB::table('client_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->select('client_id', DB::raw('SUM(amount) as total_payments'), DB::raw('COUNT(*) as payment_count'))
            ->groupBy('client_id')
            ->get()
            ->keyBy('client_id');

        // Carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $ranService = app(RapportANouveauService::class);
        $resolvedRan = $ranService->getResolvedEntriesMap(RapportANouveau::PARTNER_CLIENT, $year);
        $carryForward = [];
        foreach ($resolvedRan as $cidKey => $meta) {
            $eff = (float) ($meta['effective_amount'] ?? 0);
            if ($eff != 0.0 || !empty($meta['is_configured'])) {
                $carryForward[(int) $cidKey] = round($eff, 2);
            }
        }

        $clientIds = collect(array_keys($invoiceTotals))
            ->merge($payments->keys())
            ->merge(array_keys($carryForward))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        $clientsData = DB::table('clients')->whereIn('id', $clientIds)
            ->select('id', 'name', 'enable_plafond', 'plafond_amount', 'block_on_plafond', 'plafond_mode')
            ->get()
            ->keyBy('id');

        $summary = [];
        foreach ($clientIds as $cid) {
            $invData = $invoiceTotals[$cid] ?? null;
            $payData = $payments[$cid] ?? null;
            $invTotal = $invData ? (float) $invData->total_invoices : 0.0;
            $invCount = $invData ? (int) $invData->invoice_count : 0;
            $payTotal = $payData ? (float) $payData->total_payments : 0.0;
            $payCount = $payData ? (int) $payData->payment_count : 0;
            $cf = (float) ($carryForward[$cid] ?? 0);
            $cData = $clientsData[$cid] ?? null;
            $ranMeta = $resolvedRan[$cid] ?? null;
            $summary[] = [
                'client_id' => $cid,
                'client_name' => $cData->name ?? '—',
                'enable_plafond' => (bool) ($cData->enable_plafond ?? false),
                'plafond_amount' => $cData && $cData->plafond_amount !== null ? (float) $cData->plafond_amount : null,
                'block_on_plafond' => (bool) ($cData->block_on_plafond ?? false),
                'plafond_mode' => $cData->plafond_mode ?? 'monthly',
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
        $closing = ClientFiscalYearClosing::where('year', $year)->first();

        return response()->json([
            'summary' => $summary,
            'closing' => $closing,
        ]);
    }
}
