<?php

namespace App\Http\Controllers;

use App\Models\ClientFiscalYearClosing;
use App\Models\ClientFiscalYearClosingLine;
use App\Models\RapportANouveau;
use App\Services\RapportANouveauService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClientFiscalYearClosingController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List all client fiscal year closings.
     */
    public function index()
    {
        $closings = ClientFiscalYearClosing::orderBy('year', 'desc')->get();
        return response()->json(['closings' => $closings]);
    }

    /**
     * Close a fiscal year for clients.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $year = (int) $data['year'];

        // Check not already closed (include soft-deleted rows because year has a unique constraint)
        $existing = ClientFiscalYearClosing::withTrashed()->where('year', $year)->first();
        if ($existing && !$existing->trashed() && $existing->is_closed) {
            return response()->json(['message' => "Year {$year} is already closed."], 422);
        }

        $ranService = app(RapportANouveauService::class);

        // Compute effective invoice totals per client (preferring total_ttc when > 0)
        $invoiceTotals = DB::table('client_invoices')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->select(
                'client_id',
                DB::raw('SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE COALESCE(total_price, 0) END) as total')
            )
            ->groupBy('client_id')
            ->pluck('total', 'client_id')
            ->map(fn ($v) => (float) $v)
            ->toArray();

        $paymentTotals = DB::table('client_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('client_id')
            ->select('client_id', DB::raw('SUM(amount) as total'))
            ->groupBy('client_id')
            ->pluck('total', 'client_id')
            ->toArray();

        // Carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $prevCarry = $ranService->getEffectiveCarryForwardMap(RapportANouveau::PARTNER_CLIENT, $year);

        $clientIds = collect(array_keys($invoiceTotals))
            ->merge(array_keys($paymentTotals))
            ->merge(array_keys($prevCarry))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $grandInvoices = 0.0;
        $grandPayments = 0.0;
        $grandCarry = 0.0;

        $wasTrashed = $existing && $existing->trashed();
        $oldData = ($existing && !$wasTrashed) ? $existing->toArray() : [];
        $action = ($existing && !$wasTrashed) ? 'updated' : 'created';

        $closing = DB::transaction(function () use (
            $year, $existing, $wasTrashed, $clientIds, $invoiceTotals, $paymentTotals, $prevCarry,
            &$grandInvoices, &$grandPayments, &$grandCarry
        ) {
            if ($wasTrashed) {
                $existing->restore();
            }

            $closing = $existing ?? ClientFiscalYearClosing::create([
                'year' => $year,
                'is_closed' => true,
                'closing_date' => now()->toDateString(),
            ]);

            if ($existing) {
                $closing->update(['is_closed' => true, 'closing_date' => now()->toDateString()]);
                $closing->lines()->forceDelete();
            }

            foreach ($clientIds as $cid) {
                $inv = (float) ($invoiceTotals[$cid] ?? 0);
                $pay = (float) ($paymentTotals[$cid] ?? 0);
                $cf = (float) ($prevCarry[$cid] ?? 0);
                $balance = $cf + $inv - $pay;

                ClientFiscalYearClosingLine::create([
                    'client_fiscal_year_closing_id' => $closing->id,
                    'client_id' => $cid,
                    'total_invoices' => round($inv, 2),
                    'total_payments' => round($pay, 2),
                    'carry_forward' => round($cf, 2),
                    'balance' => round($balance, 2),
                ]);

                $grandInvoices += $inv;
                $grandPayments += $pay;
                $grandCarry += $cf;
            }

            $closing->update([
                'total_invoices' => round($grandInvoices, 2),
                'total_payments' => round($grandPayments, 2),
                'carried_forward' => round($grandCarry, 2),
            ]);

            $closing->load(['lines.client' => fn ($q) => $q->withTrashed()]);

            return $closing;
        });

        $this->broadcastChange('ClientFiscalYearClosing', $action, $closing->id, $closing->toArray(), $oldData);

        // Stage 8B FEC: Non-fatally generate opening balances (AN) for year + 1 when mappings are confirmed
        try {
            $nextYear = $year + 1;
            $openReport = app(\App\Services\Accounting\AccountingAutoPostingService::class)
                ->generateOpeningBalances($nextYear, $request->user());
            if (((int) ($openReport['created_entries'] ?? 0)) > 0) {
                broadcast(new \App\Events\ModelChanged(
                    'AccountingEntry',
                    'opening_generated',
                    $nextYear,
                    $request->user()?->name ?? 'System',
                    [
                        'fiscal_year' => $nextYear,
                        'created_entries' => (int) $openReport['created_entries'],
                        'journal_code' => 'AN',
                    ],
                    $request->user()?->id,
                    \App\Services\Accounting\AccountingFecPermissionGuard::PERM_VIEW
                ))->toOthers();
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FEC OpeningBalances] ClientFiscalYearClosing ' . $year . ' -> ' . ($year + 1) . ' skipped/failed: ' . $e->getMessage());
        }

        return response()->json(['closing' => $closing], 201);
    }

    /**
     * Reopen a closed fiscal year.
     */
    public function reopen(ClientFiscalYearClosing $clientFiscalYearClosing)
    {
        if (!$clientFiscalYearClosing->is_closed) {
            return response()->json(['message' => 'Year is not closed.'], 422);
        }

        $oldData = $clientFiscalYearClosing->toArray();
        $clientFiscalYearClosing->update(['is_closed' => false, 'closing_date' => null]);

        $this->broadcastChange('ClientFiscalYearClosing', 'updated', $clientFiscalYearClosing->id, $clientFiscalYearClosing->toArray(), $oldData);

        return response()->json(['closing' => $clientFiscalYearClosing]);
    }
}
