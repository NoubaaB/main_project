<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Client;
use App\Models\Notification;
use App\Models\Shipping;
use App\Models\Production;
use App\Models\ClientInvoice;
use App\Models\ClientFiscalYearClosing;
use App\Services\InvoiceSettlementService;
use App\Services\MoroccanTaxService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Support\Facades\DB;

class ClientInvoiceController extends Controller
{
    use BroadcastsModelChanges;

    public function index(Request $request)
    {
        $date_start = $request->query('date_start');
        $date_end = $request->query('date_end');

        $query = ClientInvoice::with([
                'client',
                'shippings.client',
                'shippings.trucks',
                'shippings.shippingCategory',
                'shippings.detailShippings.stockable',
                'productions.client',
                'productions.productionCategory',
                'productions.detailProductions.stockable',
            ])
            ->orderBy('date', 'desc');

        if ($date_start && $date_end) {
            $query->whereBetween('date', [$date_start, $date_end]);
        }

        $client_invoices = $query->get();
        app(InvoiceSettlementService::class)->enrichClientInvoices($client_invoices);

        return response()->json(['client_invoices' => $client_invoices], 200);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date',
            'type_invoice' => 'nullable|string|in:local,export',
            'tracking_numbers' => 'required|array',
            'client_id' => 'required|exists:clients,id',
            'shipping_ids' => 'nullable|array',
            'shipping_ids.*' => 'exists:shippings,id',
            'production_ids' => 'nullable|array',
            'production_ids.*' => 'exists:productions,id',
            // Export-specific fields
            'incoterm' => 'nullable|string|max:10',
            'currency' => 'nullable|string|max:10',
            'total_gross_weight' => 'nullable|numeric|min:0',
            'intermediary_company' => 'nullable|string|max:255',
            'intermediary_address' => 'nullable|string|max:500',
            'intermediary_country' => 'nullable|string|max:255',
            'destination_company' => 'nullable|string|max:255',
            'destination_address' => 'nullable|string|max:500',
            'destination_country' => 'nullable|string|max:255',
            'shipment_country' => 'nullable|string|max:255',
            'tax_percentage' => 'nullable|numeric|min:0|max:100',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'due_date' => 'nullable|date',
            'payment_delay_days' => 'nullable|integer|min:0|max:3650',
            'export_details' => 'nullable|array',
            'export_details.*.description' => 'nullable|string',
            'export_details.*.container_or_truck_id' => 'nullable|string',
            'export_details.*.weight_mt' => 'nullable|numeric|min:0',
            'export_details.*.unit_price_per_ton' => 'nullable|numeric|min:0',
            'export_details.*.total_price' => 'nullable|numeric|min:0',
        ]);

        $shipping_ids = $data['shipping_ids'] ?? [];
        $production_ids = $data['production_ids'] ?? [];

        // Check fiscal year is not closed
        $invoiceYear = date('Y', strtotime($data['date']));
        $closing = ClientFiscalYearClosing::where('year', $invoiceYear)->where('is_closed', true)->first();
        if ($closing) {
            return response()->json(['message' => "Fiscal year {$invoiceYear} is closed. Cannot create invoices."], 403);
        }

        // Compute totals from shippings
        $shipTotals = DB::table('shippings')
            ->whereIn('id', $shipping_ids)
            ->where('allow_invoice', true)
            ->whereNull('invoice_id')
            ->selectRaw('COALESCE(SUM(total_price),0) as total_price, COALESCE(SUM(total_weight),0) as total_weight')
            ->first();

        // Compute totals from productions
        $prodTotals = DB::table('productions')
            ->whereIn('id', $production_ids)
            ->where('allow_invoice', true)
            ->whereNull('client_invoice_id')
            ->selectRaw('COALESCE(SUM(total_price),0) as total_price, COALESCE(SUM(total_weight),0) as total_weight')
            ->first();

        $total_price = ($shipTotals->total_price ?? 0) + ($prodTotals->total_price ?? 0);
        $total_weight = ($shipTotals->total_weight ?? 0) + ($prodTotals->total_weight ?? 0);
        $typeInvoice = $data['type_invoice'] ?? 'local';
        $explicitRate = $data['tax_percentage'] ?? ($data['tva_rate'] ?? null);

        $tax = app(MoroccanTaxService::class)->calculateTaxForAmount(
            (float) $total_price,
            'client_invoice',
            $typeInvoice,
            $explicitRate !== null ? (float) $explicitRate : null
        );

        $client = Client::find($data['client_id']);
        $delayDays = array_key_exists('payment_delay_days', $data) && $data['payment_delay_days'] !== null
            ? (int) $data['payment_delay_days']
            : ($client && $client->payment_delay_days !== null ? (int) $client->payment_delay_days : null);
        $dueDate = !empty($data['due_date'])
            ? Carbon::parse($data['due_date'])->toDateString()
            : ($delayDays !== null ? Carbon::parse($data['date'])->addDays($delayDays)->toDateString() : null);

        $invoiceData = [
            'date' => $data['date'],
            'due_date' => $dueDate,
            'payment_delay_days' => $delayDays,
            'type_invoice' => $typeInvoice,
            'total_price' => $total_price,
            'total_weight' => $total_weight,
            'tracking_numbers' => $data['tracking_numbers'],
            'client_id' => $data['client_id'],
            'print_counter' => 0,
            'tax_percentage' => $tax['tva_rate'],
            'tva_amount' => $tax['tva_amount'],
            'subtotal_ht' => $tax['subtotal_ht'],
            'total_ttc' => $tax['total_ttc'],
        ];

        // Persist export-specific fields
        if ($typeInvoice === 'export') {
            $invoiceData = array_merge($invoiceData, [
                'incoterm' => $data['incoterm'] ?? null,
                'currency' => $data['currency'] ?? null,
                'total_gross_weight' => $data['total_gross_weight'] ?? null,
                'intermediary_company' => $data['intermediary_company'] ?? null,
                'intermediary_address' => $data['intermediary_address'] ?? null,
                'intermediary_country' => $data['intermediary_country'] ?? null,
                'destination_company' => $data['destination_company'] ?? null,
                'destination_address' => $data['destination_address'] ?? null,
                'destination_country' => $data['destination_country'] ?? null,
                'shipment_country' => $data['shipment_country'] ?? null,
                'tax_percentage' => $tax['tva_rate'],
                'export_details' => $data['export_details'] ?? null,
            ]);
        }

        $client_invoice = ClientInvoice::create($invoiceData);

        // Link shippings
        if (count($shipping_ids)) {
            Shipping::whereIn('id', $shipping_ids)
                ->where('allow_invoice', true)
                ->whereNull('invoice_id')
                ->update(['invoice_id' => $client_invoice->id]);
        }

        // Link productions
        if (count($production_ids)) {
            Production::whereIn('id', $production_ids)
                ->where('allow_invoice', true)
                ->whereNull('client_invoice_id')
                ->update(['client_invoice_id' => $client_invoice->id]);
        }

        $client_invoice->load([
            'client',
            'shippings.client',
            'shippings.trucks',
            'shippings.shippingCategory',
            'shippings.detailShippings.stockable',
            'productions.client',
            'productions.productionCategory',
            'productions.detailProductions.stockable',
        ]);
        app(InvoiceSettlementService::class)->enrichClientInvoice($client_invoice);

        $broadcastData = $client_invoice->toArray();
        $broadcastData['shipping_ids'] = $client_invoice->shippings->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $broadcastData['production_ids'] = $client_invoice->productions->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

        $this->broadcastChange('ClientInvoice', 'created', $client_invoice->id, $broadcastData);

        return response()->json(['client_invoice' => $client_invoice], 200);
    }

    public function destroy(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array']);
        $invoices = ClientInvoice::whereIn('id', $data['ids'])->get();
        $deleted_tracking_numbers = [];

        $deletedIds = [];
        foreach ($invoices as $invoice) {
            // Capture linked IDs BEFORE unlinking so clients can clear invoice refs surgically
            $shippingIds = Shipping::where('invoice_id', $invoice->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $productionIds = Production::where('client_invoice_id', $invoice->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            // Unlink shippings
            Shipping::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
            // Unlink productions
            Production::where('client_invoice_id', $invoice->id)->update(['client_invoice_id' => null]);

            $deleted_tracking_numbers = array_merge($deleted_tracking_numbers, $invoice->tracking_numbers ?? []);
            $invoiceId = $invoice->id;
            $deletedIds[] = $invoiceId;
            $invoice->delete();
            $this->broadcastChange('ClientInvoice', 'deleted', $invoiceId, [
                'shipping_ids' => $shippingIds,
                'production_ids' => $productionIds,
            ]);
        }

        if (!empty($deletedIds)) {
            Notification::where('type', 'ClientInvoiceDue')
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
     * Check if a tracking number already exists in any client invoice,
     * scoped by shipping_category_id or production_category_id and type_invoice.
     */
    public function checkTrackingNumber(Request $request)
    {
        $tracking = $request->query('tracking_number');
        $typeInvoice = $request->query('type_invoice');
        $shippingCategoryId = $request->query('shipping_category_id');
        $productionCategoryId = $request->query('production_category_id');

        $query = ClientInvoice::whereJsonContains('tracking_numbers', $tracking);

        // Scope by type_invoice if provided
        if ($typeInvoice) {
            $query->where('type_invoice', $typeInvoice);
        }

        // Scope by shipping_category_id: invoice must have at least one shipping in that category
        if ($shippingCategoryId) {
            $query->whereHas('shippings', function ($q) use ($shippingCategoryId) {
                $q->where('shipping_category_id', $shippingCategoryId);
            });
        }

        // Scope by production_category_id: invoice must have at least one production in that category
        if ($productionCategoryId) {
            $query->whereHas('productions', function ($q) use ($productionCategoryId) {
                $q->where('production_category_id', $productionCategoryId);
            });
        }

        $exists = $query->exists();
        return response()->json(['exists' => $exists]);
    }

    /**
     * Get next available tracking number for a given invoice type,
     * scoped by shipping_category_id or production_category_id.
     * Local:  YY-0001, YY-0002 ...
     * Export: YY-E001, YY-E002 ...
     */
    public function nextTrackingNumber(Request $request)
    {
        $type = $request->query('type', 'local');
        $shippingCategoryId = $request->query('shipping_category_id');
        $productionCategoryId = $request->query('production_category_id');
        $invoiceDate = $request->query('date'); // YYYY-MM-DD format

        // Determine year from invoice date or current
        if ($invoiceDate) {
            $year = substr($invoiceDate, 2, 2);
        } else {
            $year = date('y'); // 2-digit year
        }

        if ($type === 'export') {
            $prefix = $year . '-E';
        } else {
            $prefix = $year . '-';
        }

        // Build scoped query
        $query = ClientInvoice::where('type_invoice', $type);

        if ($shippingCategoryId) {
            $query->whereHas('shippings', function ($q) use ($shippingCategoryId) {
                $q->where('shipping_category_id', $shippingCategoryId);
            });
        }

        if ($productionCategoryId) {
            $query->whereHas('productions', function ($q) use ($productionCategoryId) {
                $q->where('production_category_id', $productionCategoryId);
            });
        }

        // Find all tracking numbers from invoices of this type in the scoped query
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

    /**
     * Fetch specific client invoices by their IDs (for view/print page).
     */
    public function clientInvoicesByIds(Request $request)
    {
        $ids = $request->query('ids', []);
        if (is_string($ids)) {
            $ids = trim($ids, '[] ');
            $ids = explode(',', $ids);
        }
        $ids = array_filter(array_map('intval', (array) $ids));
        if (empty($ids)) {
            return response()->json(['client_invoices' => []], 200);
        }

        $client_invoices = ClientInvoice::whereIn('id', $ids)
            ->with([
                'client',
                'shippings.client',
                'shippings.trucks',
                'shippings.shippingCategory',
                'shippings.detailShippings.stockable',
                'productions.client',
                'productions.productionCategory',
                'productions.detailProductions.stockable',
            ])
            ->get();

        app(InvoiceSettlementService::class)->enrichClientInvoices($client_invoices);

        return response()->json(['client_invoices' => $client_invoices], 200);
    }

    /**
     * Increment print counter for a client invoice.
     */
    public function incrementPrintCounter(Request $request)
    {
        $data = $request->validate(['id' => 'required|exists:client_invoices,id']);
        $invoice = ClientInvoice::findOrFail($data['id']);
        $invoice->increment('print_counter');

        return response()->json(['print_counter' => $invoice->print_counter], 200);
    }
}
