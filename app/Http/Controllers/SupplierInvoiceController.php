<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use App\Models\Charge;
use App\Models\Notification;
use App\Models\Production;
use App\Models\Supplier;
use Illuminate\Http\Request;
use App\Models\SupplierInvoice;
use App\Services\InvoiceSettlementService;
use App\Services\MoroccanTaxService;
use Illuminate\Support\Facades\DB;
use App\Traits\BroadcastsModelChanges;

class SupplierInvoiceController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * List supplier invoices within a date range.
     * Eagerly loads charges (with suppliers, trucks, chargeCategory, fishery, ship, origin, detailCharges)
     * and productions (with productionCategory, suppliers).
     */
    public function index()
    {
        $date_start = request()->query('date_start');
        $date_end = request()->query('date_end');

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
                'supplier',
            ])
            ->orderBy('date', 'desc');

        if ($date_start && $date_end) {
            $query->whereBetween('date', [$date_start, $date_end]);
        }

        $supplier_invoices = $query->get();
        app(InvoiceSettlementService::class)->enrichSupplierInvoices($supplier_invoices);

        return response()->json(['supplier_invoices' => $supplier_invoices], 200);
    }

    /**
     * Create a new supplier invoice from selected charges and/or productions.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date',
            'tracking_numbers' => 'required|array',
            'type_invoice' => 'nullable|string|in:local,export',
            'supplier_id' => 'required|exists:suppliers,id',
            'charge_ids' => 'nullable|array',
            'charge_ids.*' => 'exists:charges,id',
            'production_ids' => 'nullable|array',
            'production_ids.*' => 'exists:productions,id',
            'tax_percentage' => 'nullable|numeric|min:0|max:100',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'due_date' => 'nullable|date',
            'payment_delay_days' => 'nullable|integer|min:0|max:3650',
        ]);

        $charge_ids = $data['charge_ids'] ?? [];
        $production_ids = $data['production_ids'] ?? [];

        // Check fiscal year is not closed
        $invoiceYear = date('Y', strtotime($data['date']));
        $closing = \App\Models\FiscalYearClosing::where('year', $invoiceYear)->where('is_closed', true)->first();
        if ($closing) {
            return response()->json(['message' => "Fiscal year {$invoiceYear} is closed. Cannot create invoices."], 403);
        }

        // Compute totals from charges
        $chargeTotals = DB::table('charges')
            ->whereIn('id', $charge_ids)
            ->where('allow_invoice', true)
            ->whereNull('invoice_id')
            ->selectRaw('COALESCE(SUM(total_price),0) as total_price, COALESCE(SUM(total_weight),0) as total_weight')
            ->first();

        // Compute totals from productions
        $prodTotals = DB::table('productions')
            ->whereIn('id', $production_ids)
            ->where('allow_invoice', true)
            ->whereNull('supplier_invoice_id')
            ->selectRaw('COALESCE(SUM(total_price),0) as total_price, COALESCE(SUM(total_weight),0) as total_weight')
            ->first();

        $total_price = ($chargeTotals->total_price ?? 0) + ($prodTotals->total_price ?? 0);
        $total_weight = ($chargeTotals->total_weight ?? 0) + ($prodTotals->total_weight ?? 0);
        $typeInvoice = $data['type_invoice'] ?? 'local';
        $explicitRate = $data['tax_percentage'] ?? ($data['tva_rate'] ?? null);

        $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
            (float) $total_price,
            'supplier_invoice',
            $typeInvoice,
            $explicitRate !== null ? (float) $explicitRate : null
        );

        $supplier = Supplier::find($data['supplier_id']);
        $delayDays = array_key_exists('payment_delay_days', $data) && $data['payment_delay_days'] !== null
            ? (int) $data['payment_delay_days']
            : ($supplier && $supplier->payment_delay_days !== null ? (int) $supplier->payment_delay_days : null);
        $dueDate = !empty($data['due_date'])
            ? Carbon::parse($data['due_date'])->toDateString()
            : ($delayDays !== null ? Carbon::parse($data['date'])->addDays($delayDays)->toDateString() : null);

        $supplier_invoice = SupplierInvoice::create([
            'date' => $data['date'],
            'due_date' => $dueDate,
            'payment_delay_days' => $delayDays,
            'tracking_numbers' => $data['tracking_numbers'],
            'type_invoice' => $typeInvoice,
            'total_price' => $total_price,
            'total_weight' => $total_weight,
            'print_counter' => 0,
            'supplier_id' => $data['supplier_id'],
        ]);

        $supplier_invoice->forceFill([
            'tax_percentage' => $tax['tva_rate'],
            'tva_amount' => $tax['tva_amount'],
            'subtotal_ht' => $tax['subtotal_ht'],
            'total_ttc' => $tax['total_ttc'],
            'due_date' => $dueDate,
            'payment_delay_days' => $delayDays,
        ])->save();

        // Link charges to this invoice
        if (count($charge_ids)) {
            Charge::whereIn('id', $charge_ids)
                ->where('allow_invoice', true)
                ->whereNull('invoice_id')
                ->update(['invoice_id' => $supplier_invoice->id]);
        }

        // Link productions to this invoice
        if (count($production_ids)) {
            Production::whereIn('id', $production_ids)
                ->where('allow_invoice', true)
                ->whereNull('supplier_invoice_id')
                ->update(['supplier_invoice_id' => $supplier_invoice->id]);
        }

        // Reload with relations
        $supplier_invoice->load([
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
            'supplier',
        ]);

        app(InvoiceSettlementService::class)->enrichSupplierInvoice($supplier_invoice);

        $linkedChargeIds = $supplier_invoice->charges->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $linkedProductionIds = $supplier_invoice->productions->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $supplier_invoice->setAttribute('charge_ids', $linkedChargeIds);
        $supplier_invoice->setAttribute('production_ids', $linkedProductionIds);

        $this->broadcastChange('SupplierInvoice', 'created', $supplier_invoice->id, $supplier_invoice->toArray());

        return response()->json(['supplier_invoice' => $supplier_invoice], 200);
    }

    /**
     * Delete supplier invoices by IDs and unlink their charges/productions.
     */
    public function destroy()
    {
        $ids = request()->query('ids', []);
        if (empty($ids)) {
            return response()->json(['message' => 'No IDs provided'], 400);
        }

        $invoices = SupplierInvoice::whereIn('id', $ids)->get();
        $deleted_tracking_numbers = [];

        $deletedIds = [];
        foreach ($invoices as $invoice) {
            // Capture linked IDs BEFORE unlinking so clients can clear invoice refs surgically
            $chargeIds = Charge::where('invoice_id', $invoice->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $productionIds = Production::where('supplier_invoice_id', $invoice->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            // Unlink charges
            Charge::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
            // Unlink productions
            Production::where('supplier_invoice_id', $invoice->id)->update(['supplier_invoice_id' => null]);

            $deleted_tracking_numbers = array_merge($deleted_tracking_numbers, $invoice->tracking_numbers ?? []);
            $invoiceId = $invoice->id;
            $deletedIds[] = $invoiceId;
            $invoice->delete();
            $this->broadcastChange('SupplierInvoice', 'deleted', $invoiceId, [
                'charge_ids' => $chargeIds,
                'production_ids' => $productionIds,
            ]);
        }

        if (!empty($deletedIds)) {
            Notification::where('type', 'SupplierInvoiceDue')
                ->whereIn('record_id', $deletedIds)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        return response()->json([
            'message' => 'Invoices deleted',
            'deleted_tracking_numbers' => $deleted_tracking_numbers,
        ], 200);
    }

    /**
     * Fetch specific supplier invoices by their IDs (for view/print page).
     */
    public function supplierInvoicesByIds(Request $request = null)
    {
        $ids = $request ? $request->query('ids', []) : request()->query('ids', []);
        if (is_string($ids)) {
            $ids = trim($ids, '[] ');
            $ids = explode(',', $ids);
        }
        $ids = array_filter(array_map('intval', (array) $ids));
        if (empty($ids)) {
            return response()->json(['supplier_invoices' => []], 200);
        }

        $supplier_invoices = SupplierInvoice::whereIn('id', $ids)
            ->with([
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
                'supplier',
            ])
            ->get();

        app(InvoiceSettlementService::class)->enrichSupplierInvoices($supplier_invoices);

        return response()->json(['supplier_invoices' => $supplier_invoices], 200);
    }

    /**
     * Increment print counter for a supplier invoice.
     */
    public function incrementPrintCounter(Request $request)
    {
        $data = $request->validate(['id' => 'required|exists:supplier_invoices,id']);
        $invoice = SupplierInvoice::findOrFail($data['id']);
        $invoice->increment('print_counter');

        return response()->json(['print_counter' => $invoice->print_counter], 200);
    }

    /**
     * Check if a tracking number already exists in any supplier invoice,
     * scoped by charge_category_id or production_category_id and type_invoice.
     */
    public function checkTrackingNumber()
    {
        $trackingNumber = request()->query('tracking_number');
        $typeInvoice = request()->query('type_invoice');
        $chargeCategoryId = request()->query('charge_category_id');
        $productionCategoryId = request()->query('production_category_id');

        $query = SupplierInvoice::whereJsonContains('tracking_numbers', $trackingNumber);

        // Scope by type_invoice if provided
        if ($typeInvoice) {
            $query->where('type_invoice', $typeInvoice);
        }

        // Scope by charge_category_id: invoice must have at least one charge in that category
        if ($chargeCategoryId) {
            $query->whereHas('charges', function ($q) use ($chargeCategoryId) {
                $q->where('charge_category_id', $chargeCategoryId);
            });
        }

        // Scope by production_category_id: invoice must have at least one production in that category
        if ($productionCategoryId) {
            $query->whereHas('productions', function ($q) use ($productionCategoryId) {
                $q->where('production_category_id', $productionCategoryId);
            });
        }

        $exists = $query->exists();

        return response()->json(['exists' => $exists], 200);
    }

    /**
     * Get next available tracking number for supplier invoices.
     * Scoped by charge_category_id or production_category_id and type.
     * Local:  YY-0001, YY-0002 ...
     * Export: YY-E001, YY-E002 ...
     */
    public function nextTrackingNumber(Request $request)
    {
        $type = $request->query('type', 'local');
        $chargeCategoryId = $request->query('charge_category_id');
        $productionCategoryId = $request->query('production_category_id');
        $invoiceDate = $request->query('date'); // YYYY-MM-DD format

        // Determine year from invoice date or current
        if ($invoiceDate) {
            $year = substr($invoiceDate, 2, 2); // e.g. "2026-05-14" -> "26"
        } else {
            $year = date('y'); // 2-digit year
        }

        if ($type === 'export') {
            $prefix = $year . '-E';
        } else {
            $prefix = $year . '-';
        }

        // Build scoped query
        $query = SupplierInvoice::where('type_invoice', $type);

        if ($chargeCategoryId) {
            $query->whereHas('charges', function ($q) use ($chargeCategoryId) {
                $q->where('charge_category_id', $chargeCategoryId);
            });
        }

        if ($productionCategoryId) {
            $query->whereHas('productions', function ($q) use ($productionCategoryId) {
                $q->where('production_category_id', $productionCategoryId);
            });
        }

        $invoices = $query->get();
        $maxNum = 0;

        foreach ($invoices as $inv) {
            $trackingNumbers = $inv->tracking_numbers ?? [];
            foreach ($trackingNumbers as $tn) {
                if (str_starts_with($tn, $prefix)) {
                    $numPart = substr($tn, strlen($prefix));
                    $num = intval($numPart);
                    if ($num > $maxNum) $maxNum = $num;
                }
            }
        }

        $nextNum = $maxNum + 1;
        $next = $prefix . str_pad($nextNum, 4, '0', STR_PAD_LEFT);

        return response()->json(['next_tracking_number' => $next]);
    }
}
