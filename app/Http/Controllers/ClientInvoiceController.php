<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Client;
use App\Models\Notification;
use App\Models\Shipping;
use App\Models\Production;
use App\Models\SparePart;
use App\Models\SparePartInvoiceItem;
use App\Models\SparePartMovement;
use App\Models\ClientInvoice;
use App\Models\ClientFiscalYearClosing;
use App\Services\InvoiceSettlementService;
use App\Services\MoroccanTaxService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ClientInvoiceController extends Controller
{
    use BroadcastsModelChanges;

    private const INVOICE_RELATIONS = [
        'client',
        'shippings.client',
        'shippings.trucks',
        'shippings.shippingCategory',
        'shippings.detailShippings.stockable',
        'productions.client',
        'productions.productionCategory',
        'productions.detailProductions.stockable',
        'sparePartItems.sparePart',
        'sparePartMovements.sparePart',
    ];

    public function index(Request $request)
    {
        $date_start = $request->query('date_start');
        $date_end = $request->query('date_end');

        $query = ClientInvoice::with(self::INVOICE_RELATIONS)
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
            'spare_part_movement_ids' => 'nullable|array',
            'spare_part_movement_ids.*' => 'exists:spare_part_movements,id',
            'spare_part_items' => 'nullable|array',
            'spare_part_items.*.spare_part_id' => 'nullable|exists:spare_parts,id',
            'spare_part_items.*.spare_part_movement_id' => 'nullable|exists:spare_part_movements,id',
            'spare_part_items.*.quantity' => 'nullable|numeric|min:0.01',
            'spare_part_items.*.unit_price' => 'nullable|numeric|min:0',
            'spare_part_items.*.date' => 'nullable|date',
            'spare_part_items.*.reference' => 'nullable|string|max:80',
            'spare_part_items.*.part_reference' => 'nullable|string|max:80',
            'spare_part_items.*.designation' => 'nullable|string|max:255',
            'spare_part_items.*.unit' => 'nullable|string|max:24',
            'spare_part_items.*.notes' => 'nullable|string|max:2000',
            'record_stock_movement' => 'nullable|boolean',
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
        $movementIdsFromList = array_values(array_unique(array_map('intval', $data['spare_part_movement_ids'] ?? [])));
        $rawSpareItems = $data['spare_part_items'] ?? [];
        $recordStockMovement = (bool) ($data['record_stock_movement'] ?? false);

        // Check fiscal year is not closed
        $invoiceYear = date('Y', strtotime($data['date']));
        $closing = ClientFiscalYearClosing::where('year', $invoiceYear)->where('is_closed', true)->first();
        if ($closing) {
            return response()->json(['message' => "Fiscal year {$invoiceYear} is closed. Cannot create invoices."], 403);
        }

        $movementOverrides = [];
        $catalogOrCustomItems = [];
        $itemMovementIds = [];

        foreach ($rawSpareItems as $index => $item) {
            if (!empty($item['spare_part_movement_id'])) {
                $movId = (int) $item['spare_part_movement_id'];
                $movementOverrides[$movId] = $item;
                $itemMovementIds[] = $movId;
                continue;
            }

            if (empty($item['spare_part_id']) && trim((string) ($item['designation'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "spare_part_items.{$index}" => ['Each spare part item must reference a spare part, a movement, or a designation.'],
                ]);
            }

            $catalogOrCustomItems[] = $item;
        }

        $allMovementIds = array_values(array_unique(array_merge($movementIdsFromList, $itemMovementIds)));

        $txResult = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use (
            $data,
            $shipping_ids,
            $production_ids,
            $allMovementIds,
            $movementOverrides,
            $catalogOrCustomItems,
            $recordStockMovement
        ) {
            return DB::transaction(function () use (
                $data,
                $shipping_ids,
                $production_ids,
                $allMovementIds,
                $movementOverrides,
                $catalogOrCustomItems,
                $recordStockMovement
            ) {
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

                $lockedMovements = collect();
                if (!empty($allMovementIds)) {
                    $lockedMovements = SparePartMovement::with('sparePart')
                        ->whereIn('id', $allMovementIds)
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    if ($lockedMovements->count() !== count($allMovementIds)) {
                        throw ValidationException::withMessages([
                            'spare_part_movement_ids' => ['One or more selected spare part movements could not be found.'],
                        ]);
                    }

                    $alreadyInvoiced = $lockedMovements->filter(fn ($m) => $m->client_invoice_id !== null);
                    if ($alreadyInvoiced->isNotEmpty()) {
                        $refs = $alreadyInvoiced->pluck('reference')->implode(', ');
                        throw ValidationException::withMessages([
                            'spare_part_movement_ids' => ["One or more spare part movements are already linked to a client invoice ({$refs})."],
                        ]);
                    }
                }

                $catalogPartIds = collect($catalogOrCustomItems)
                    ->pluck('spare_part_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                $lockedParts = !empty($catalogPartIds)
                    ? SparePart::whereIn('id', $catalogPartIds)->lockForUpdate()->get()->keyBy('id')
                    : collect();

                if ($lockedParts->count() !== count($catalogPartIds)) {
                    throw ValidationException::withMessages([
                        'spare_part_items' => ['One or more selected spare parts could not be found.'],
                    ]);
                }

                $spareTotalPrice = 0.0;
                $spareTotalWeight = 0.0;
                $preparedMovementItems = [];
                $preparedCatalogItems = [];

                foreach ($allMovementIds as $movId) {
                    /** @var SparePartMovement $movement */
                    $movement = $lockedMovements->get($movId);
                    $part = $movement->sparePart;
                    $override = $movementOverrides[$movId] ?? [];

                    $qty = array_key_exists('quantity', $override) && $override['quantity'] !== null
                        ? round((float) $override['quantity'], 2)
                        : round((float) $movement->quantity, 2);

                    $defaultUnitPrice = ((float) $movement->unit_cost > 0)
                        ? (float) $movement->unit_cost
                        : (float) ($part?->unit_price ?? 0);

                    $unitPrice = array_key_exists('unit_price', $override) && $override['unit_price'] !== null
                        ? round((float) $override['unit_price'], 2)
                        : round($defaultUnitPrice, 2);

                    $lineTotal = round($qty * $unitPrice, 2);
                    $unit = !empty($override['unit']) ? trim((string) $override['unit']) : ($part?->unit ?: 'pcs');
                    $designation = !empty($override['designation'])
                        ? trim((string) $override['designation'])
                        : ($part?->name ?: ($movement->reference ?? 'Spare part'));
                    $itemDate = !empty($override['date'])
                        ? Carbon::parse($override['date'])->toDateString()
                        : ($movement->date instanceof Carbon ? $movement->date->toDateString() : (string) $movement->date);
                    $reference = !empty($override['reference']) ? trim((string) $override['reference']) : $movement->reference;
                    $partReference = !empty($override['part_reference']) ? trim((string) $override['part_reference']) : $part?->reference;
                    $notes = array_key_exists('notes', $override) ? $override['notes'] : $movement->notes;

                    $spareTotalPrice = round($spareTotalPrice + $lineTotal, 2);
                    if (strtolower($unit) === 'kg') {
                        $spareTotalWeight = round($spareTotalWeight + $qty, 2);
                    }

                    $preparedMovementItems[] = [
                        'spare_part_id' => $movement->spare_part_id,
                        'spare_part_movement_id' => $movement->id,
                        'date' => $itemDate,
                        'reference' => $reference,
                        'part_reference' => $partReference,
                        'designation' => $designation,
                        'unit' => $unit,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'total_price' => $lineTotal,
                        'notes' => $notes,
                    ];
                }

                // Pre-check cumulative stock availability per part when stock-out movement is requested
                $requestedQtyByPart = [];
                foreach ($catalogOrCustomItems as $item) {
                    $partId = !empty($item['spare_part_id']) ? (int) $item['spare_part_id'] : null;
                    $part = $partId ? $lockedParts->get($partId) : null;

                    $qty = array_key_exists('quantity', $item) && $item['quantity'] !== null
                        ? round((float) $item['quantity'], 2)
                        : 1.0;

                    if ($part && $recordStockMovement) {
                        $requestedQtyByPart[$part->id] = round(($requestedQtyByPart[$part->id] ?? 0.0) + $qty, 2);
                        $available = round((float) $part->current_stock, 2);
                        if ($available < $requestedQtyByPart[$part->id]) {
                            throw ValidationException::withMessages([
                                'spare_part_items' => [
                                    "Insufficient stock for {$part->reference} ({$part->name}): available {$available} {$part->unit}, requested {$requestedQtyByPart[$part->id]} {$part->unit}.",
                                ],
                            ]);
                        }
                    }

                    $unitPrice = array_key_exists('unit_price', $item) && $item['unit_price'] !== null
                        ? round((float) $item['unit_price'], 2)
                        : round((float) ($part?->unit_price ?? 0), 2);

                    $lineTotal = round($qty * $unitPrice, 2);
                    $unit = !empty($item['unit']) ? trim((string) $item['unit']) : ($part?->unit ?: 'pcs');
                    $designation = !empty($item['designation'])
                        ? trim((string) $item['designation'])
                        : ($part?->name ?: 'Spare part');
                    $itemDate = !empty($item['date'])
                        ? Carbon::parse($item['date'])->toDateString()
                        : Carbon::parse($data['date'])->toDateString();
                    $reference = !empty($item['reference']) ? trim((string) $item['reference']) : null;
                    $partReference = !empty($item['part_reference']) ? trim((string) $item['part_reference']) : $part?->reference;
                    $notes = $item['notes'] ?? null;

                    $spareTotalPrice = round($spareTotalPrice + $lineTotal, 2);
                    if (strtolower($unit) === 'kg') {
                        $spareTotalWeight = round($spareTotalWeight + $qty, 2);
                    }

                    $preparedCatalogItems[] = [
                        'spare_part_id' => $partId,
                        'date' => $itemDate,
                        'reference' => $reference,
                        'part_reference' => $partReference,
                        'designation' => $designation,
                        'unit' => $unit,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'total_price' => $lineTotal,
                        'notes' => $notes,
                    ];
                }

                $total_price = round((float) ($shipTotals->total_price ?? 0) + (float) ($prodTotals->total_price ?? 0) + $spareTotalPrice, 2);
                $total_weight = round((float) ($shipTotals->total_weight ?? 0) + (float) ($prodTotals->total_weight ?? 0) + $spareTotalWeight, 2);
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

                // Persist export-specific fields only when those optional columns exist in the table schema
                if ($typeInvoice === 'export') {
                    $optionalExportFields = [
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
                        'export_details' => $data['export_details'] ?? null,
                    ];
                    foreach ($optionalExportFields as $col => $val) {
                        if (Schema::hasColumn('client_invoices', $col)) {
                            $invoiceData[$col] = $val;
                        }
                    }
                    $invoiceData['tax_percentage'] = $tax['tva_rate'];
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

                // Link existing spare part movements & create invoice item snapshots
                if (!empty($allMovementIds)) {
                    SparePartMovement::whereIn('id', $allMovementIds)
                        ->whereNull('client_invoice_id')
                        ->update(['client_invoice_id' => $client_invoice->id]);

                    foreach ($preparedMovementItems as $itemData) {
                        SparePartInvoiceItem::create(array_merge($itemData, [
                            'client_invoice_id' => $client_invoice->id,
                        ]));
                    }
                }

                // Create invoice items (and optional atomic stock-out movements) for catalog/manual items
                $createdMovements = [];
                $touchedParts = [];
                $oldPartDataById = [];

                foreach ($preparedCatalogItems as $itemData) {
                    $createdMovementId = null;

                    if (!empty($itemData['spare_part_id']) && $recordStockMovement) {
                        /** @var SparePart $part */
                        $part = $lockedParts->get($itemData['spare_part_id']);
                        $oldPartDataById[$part->id] ??= $part->toArray();

                        $stockBefore = round((float) $part->current_stock, 2);
                        $qty = $itemData['quantity'];
                        if ($stockBefore < $qty) {
                            throw ValidationException::withMessages([
                                'spare_part_items' => [
                                    "Insufficient stock for {$part->reference} ({$part->name}): available {$stockBefore} {$part->unit}, requested {$qty} {$part->unit}.",
                                ],
                            ]);
                        }
                        $stockAfter = round($stockBefore - $qty, 2);

                        $part->current_stock = $stockAfter;
                        $part->save();

                        $movement = SparePartMovement::create([
                            'spare_part_id' => $part->id,
                            'type' => 'stock_out',
                            'quantity' => $qty,
                            'quantity_delta' => -$qty,
                            'stock_before' => $stockBefore,
                            'stock_after' => $stockAfter,
                            'unit_cost' => $itemData['unit_price'],
                            'total_cost' => $itemData['total_price'],
                            'date' => $itemData['date'],
                            'client_invoice_id' => $client_invoice->id,
                            'recipient_name' => $client?->name,
                            'notes' => $itemData['notes'],
                            'created_by' => Auth::id(),
                        ]);

                        $createdMovementId = $movement->id;
                        $createdMovements[] = $movement;
                        $touchedParts[$part->id] = $part;

                        if (empty($itemData['reference'])) {
                            $itemData['reference'] = $movement->reference;
                        }
                    }

                    SparePartInvoiceItem::create(array_merge($itemData, [
                        'client_invoice_id' => $client_invoice->id,
                        'spare_part_movement_id' => $createdMovementId,
                    ]));
                }

                return [
                    'invoice' => $client_invoice,
                    'created_movements' => $createdMovements,
                    'touched_parts' => $touchedParts,
                    'old_part_data' => $oldPartDataById,
                ];
            });
        });

        /** @var ClientInvoice $client_invoice */
        $client_invoice = $txResult['invoice'];

        // Stage 8B FEC: Non-fatal automatic draft entry generation (VT journal) when FY mappings are confirmed
        try {
            $freshInvoice = $client_invoice->fresh();
            if ($freshInvoice) {
                $postResult = app(\App\Services\Accounting\AccountingAutoPostingService::class)
                    ->postClientInvoice($freshInvoice, $request->user());
                if (($postResult['status'] ?? null) === 'created' && !empty($postResult['entry'])) {
                    $entry = $postResult['entry'];
                    $entryNumber = (int) ($entry['entry_number'] ?? 0);
                    $actorName = $request->user()?->name ?? 'System';
                    $actorId = $request->user()?->id;
                    $entryData = [
                        'fiscal_year' => (int) ($entry['fiscal_year'] ?? date('Y')),
                        'entry_number' => $entryNumber,
                        'journal_code' => $entry['journal_code'] ?? 'VT',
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
            \Illuminate\Support\Facades\Log::warning('[FEC AutoPost] ClientInvoice #' . $client_invoice->id . ' skipped/failed: ' . $e->getMessage());
        }

        foreach ($txResult['created_movements'] as $movement) {
            $movement->load([
                'sparePart:id,reference,name,unit,bin_location,spare_part_category_id',
                'sparePart.category:id,name,name_fr,name_en,name_es,color,icon',
                'clientInvoice:id,date,tracking_numbers,total_price,total_ttc',
                'creator:id,name',
            ]);
            $this->broadcastChange('SparePartMovement', 'created', $movement->id, $movement->toArray());
        }

        foreach ($txResult['touched_parts'] as $partId => $part) {
            $part->load(['category', 'supplier:id,name', 'warehouse:id,name', 'creator:id,name']);
            $this->broadcastChange('SparePart', 'updated', $part->id, $part->toArray(), $txResult['old_part_data'][$partId] ?? []);
        }

        $client_invoice->load(self::INVOICE_RELATIONS);
        app(InvoiceSettlementService::class)->enrichClientInvoice($client_invoice);

        $linkedSparePartMovementIds = $client_invoice->sparePartMovements->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $client_invoice->setAttribute('spare_part_movement_ids', $linkedSparePartMovementIds);

        $broadcastData = $client_invoice->toArray();
        $broadcastData['shipping_ids'] = $client_invoice->shippings->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $broadcastData['production_ids'] = $client_invoice->productions->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $broadcastData['spare_part_movement_ids'] = $linkedSparePartMovementIds;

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
            $sparePartMovementIds = SparePartMovement::where('client_invoice_id', $invoice->id)->pluck('id')->map(fn ($id) => (int) $id)->values()->all();

            // Unlink shippings
            Shipping::where('invoice_id', $invoice->id)->update(['invoice_id' => null]);
            // Unlink productions
            Production::where('client_invoice_id', $invoice->id)->update(['client_invoice_id' => null]);
            // Unlink spare part movements & delete invoice item snapshots
            SparePartMovement::where('client_invoice_id', $invoice->id)->update(['client_invoice_id' => null]);
            SparePartInvoiceItem::where('client_invoice_id', $invoice->id)->delete();

            $deleted_tracking_numbers = array_merge($deleted_tracking_numbers, $invoice->tracking_numbers ?? []);
            $invoiceId = $invoice->id;
            $deletedIds[] = $invoiceId;

            // Stage 8B FEC Safeguard #5: Validated accounting entries remain 100% immutable (require OD extourne)
            try {
                $hasValidatedEntry = \App\Models\AccountingEntry::query()
                    ->where('source_type', \App\Models\AccountingEntry::SOURCE_CLIENT_INVOICE)
                    ->where('source_id', $invoiceId)
                    ->where('status', \App\Models\AccountingEntry::STATUS_VALIDATED)
                    ->exists();
                if ($hasValidatedEntry) {
                    \Illuminate\Support\Facades\Log::warning("[FEC Immutability] ClientInvoice #{$invoiceId} deleted while a validated accounting entry exists; validated ledger entry left untouched (OD extourne required).");
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[FEC Immutability] Check failed on ClientInvoice #' . $invoiceId . ': ' . $e->getMessage());
            }

            $invoice->delete();
            $this->broadcastChange('ClientInvoice', 'deleted', $invoiceId, [
                'shipping_ids' => $shippingIds,
                'production_ids' => $productionIds,
                'spare_part_movement_ids' => $sparePartMovementIds,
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
            ->with(self::INVOICE_RELATIONS)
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
