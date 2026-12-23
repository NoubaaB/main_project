<?php

namespace App\Http\Controllers;

use App\Models\FiscalYearClosing;
use App\Models\RapportANouveau;
use App\Models\SupplierInvoice;
use App\Services\RapportANouveauService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FiscalYearClosingController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List all fiscal year closings.
     */
    public function index()
    {
        $closings = FiscalYearClosing::orderBy('year', 'desc')->get();
        return response()->json(['closings' => $closings]);
    }

    /**
     * Show a closing with its per-supplier lines.
     */
    public function show(FiscalYearClosing $fiscalYearClosing)
    {
        $fiscalYearClosing->load(['lines.supplier' => fn ($q) => $q->withTrashed()]);
        return response()->json(['closing' => $fiscalYearClosing]);
    }

    /**
     * Execute fiscal year closing.
     * Computes per-supplier balances and creates closing + lines.
     */
    public function close(Request $request)
    {
        $data = $request->validate([
            'year' => 'required|integer|min:2000|max:2100',
        ]);

        $year = (int) $data['year'];

        // Check if already closed (include soft-deleted rows because year has a unique constraint)
        $existing = FiscalYearClosing::withTrashed()->where('year', $year)->first();
        if ($existing && !$existing->trashed() && $existing->is_closed) {
            return response()->json(['message' => 'Year is already closed.'], 422);
        }

        $ranService = app(RapportANouveauService::class);

        // Carry-forward from Le Rapport à Nouveau (honors Manual overrides & Automatic history)
        $carryForward = $ranService->getEffectiveCarryForwardMap(RapportANouveau::PARTNER_SUPPLIER, $year);

        // Compute per-supplier invoice totals (direct FK + fallback via charges/detailCharges/productions)
        $yearInvoices = SupplierInvoice::whereYear('date', $year)
            ->with(RapportANouveauService::SUPPLIER_INVOICE_PARTNER_RELATIONS)
            ->get();

        $invoices = $ranService->aggregateSupplierInvoices($yearInvoices);

        // Compute per-supplier payment totals for the year
        $payments = DB::table('supplier_payments')
            ->whereYear('date', $year)
            ->whereNull('deleted_at')
            ->whereNotNull('supplier_id')
            ->select('supplier_id', DB::raw('SUM(amount) as total'))
            ->groupBy('supplier_id')
            ->pluck('total', 'supplier_id')
            ->toArray();

        $allSupplierIds = array_values(array_unique(array_filter(array_map('intval', array_merge(
            array_keys($invoices),
            array_keys($payments),
            array_keys($carryForward)
        )), fn ($id) => $id > 0)));

        $totalInvoices = 0.0;
        $totalPayments = 0.0;
        $totalCarryForward = 0.0;

        $lines = [];
        foreach ($allSupplierIds as $sid) {
            $cf = (float) ($carryForward[$sid] ?? 0);
            $inv = (float) ($invoices[$sid] ?? 0);
            $pay = (float) ($payments[$sid] ?? 0);
            $balance = $cf + $inv - $pay;

            $totalInvoices += $inv;
            $totalPayments += $pay;
            $totalCarryForward += $balance;

            $lines[] = [
                'supplier_id' => $sid,
                'invoice_total' => round($inv, 2),
                'payment_total' => round($pay, 2),
                'balance' => round($balance, 2),
            ];
        }

        $wasTrashed = $existing && $existing->trashed();
        $oldData = ($existing && !$wasTrashed) ? $existing->toArray() : [];
        $action = ($existing && !$wasTrashed) ? 'updated' : 'created';

        $closing = DB::transaction(function () use ($year, $totalInvoices, $totalPayments, $totalCarryForward, $lines, $existing, $wasTrashed) {
            if ($wasTrashed) {
                $existing->restore();
            }
            $closing = $existing ?: new FiscalYearClosing();
            $closing->fill([
                'year' => $year,
                'closing_date' => now()->toDateString(),
                'total_invoices' => round($totalInvoices, 2),
                'total_payments' => round($totalPayments, 2),
                'carried_forward' => round($totalCarryForward, 2),
                'is_closed' => true,
            ]);
            $closing->save();

            // Force-delete old lines (not soft-delete) to avoid unique constraint violations
            $closing->lines()->forceDelete();
            foreach ($lines as $line) {
                $closing->lines()->create($line);
            }

            $closing->load(['lines.supplier' => fn ($q) => $q->withTrashed()]);

            return $closing;
        });

        $this->broadcastChange('FiscalYearClosing', $action, $closing->id, $closing->toArray(), $oldData);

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
            \Illuminate\Support\Facades\Log::warning('[FEC OpeningBalances] FiscalYearClosing ' . $year . ' -> ' . ($year + 1) . ' skipped/failed: ' . $e->getMessage());
        }

        return response()->json(['closing' => $closing], 201);
    }

    /**
     * Reopen a closed fiscal year.
     */
    public function reopen(FiscalYearClosing $fiscalYearClosing)
    {
        if (!$fiscalYearClosing->is_closed) {
            return response()->json(['message' => 'Year is not closed.'], 422);
        }

        $oldData = $fiscalYearClosing->toArray();
        $fiscalYearClosing->update(['is_closed' => false]);

        $this->broadcastChange('FiscalYearClosing', 'updated', $fiscalYearClosing->id, $fiscalYearClosing->toArray(), $oldData);

        return response()->json(['closing' => $fiscalYearClosing]);
    }
}
