<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Models\FiscalYearClosing;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentOrder;
use App\Models\SupplierPaymentOrderInvoice;
use App\Services\InvoiceSettlementService;
use App\Traits\BroadcastsModelChanges;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierPaymentOrderController extends Controller
{
    use BroadcastsModelChanges;

    private const ORDER_RELATIONS = [
        'supplier',
        'creator:id,name,email',
        'invoiceItems.supplierInvoice',
        'invoices',
    ];

    /**
     * List supplier payment orders with optional date range, status, supplier, and search filters.
     */
    public function index(Request $request)
    {
        $query = SupplierPaymentOrder::with(self::ORDER_RELATIONS);

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [$request->query('date_start'), $request->query('date_end')]);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->query('supplier_id'));
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->query('search')) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('order_number', 'like', $term)
                    ->orWhere('beneficiary_name', 'like', $term)
                    ->orWhere('beneficiary_rib', 'like', $term)
                    ->orWhere('motif', 'like', $term);
            });
        }

        $orders = $query->orderBy('date', 'desc')->orderBy('id', 'desc')->get();

        return response()->json([
            'payment_orders' => $orders,
        ], 200);
    }

    /**
     * Generate the next sequential order number (OP-YYYY-XXXX).
     */
    public function nextOrderNumber(Request $request)
    {
        $date = $request->query('date');
        return response()->json([
            'next_order_number' => $this->generateNextOrderNumber($date),
        ], 200);
    }

    /**
     * Fetch multiple payment orders by IDs (for batch printing).
     */
    public function byIds(Request $request)
    {
        $ids = $request->query('ids', []);
        if (is_string($ids)) {
            $ids = explode(',', trim($ids, '[] '));
        }
        $ids = array_values(array_filter(array_map('intval', (array) $ids)));

        if (empty($ids)) {
            return response()->json(['payment_orders' => []], 200);
        }

        $orders = SupplierPaymentOrder::with(self::ORDER_RELATIONS)
            ->whereIn('id', $ids)
            ->orderBy('id', 'asc')
            ->get();

        return response()->json(['payment_orders' => $orders], 200);
    }

    /**
     * Show a single payment order.
     */
    public function show(SupplierPaymentOrder $supplierPaymentOrder)
    {
        $supplierPaymentOrder->load(self::ORDER_RELATIONS);
        return response()->json(['payment_order' => $supplierPaymentOrder], 200);
    }

    /**
     * Create a new supplier payment order linked to one or more supplier invoices.
     */
    public function store(Request $request)
    {
        $data = $this->validateOrderPayload($request);
        $invoiceLines = $this->normalizeInvoiceLines($request);

        if (empty($invoiceLines)) {
            throw ValidationException::withMessages([
                'invoices' => ['At least one supplier invoice is required.'],
            ]);
        }

        $invoiceIds = array_column($invoiceLines, 'supplier_invoice_id');
        $invoicesMap = $this->loadEnrichedInvoicesMap($invoiceIds);

        $firstInvoice = $invoicesMap->get($invoiceIds[0]);
        $supplierId = !empty($data['supplier_id'])
            ? (int) $data['supplier_id']
            : ($firstInvoice?->supplier_id ? (int) $firstInvoice->supplier_id : null);

        $supplier = $supplierId ? Supplier::find($supplierId) : null;

        $order = $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($data, $invoiceLines, $invoicesMap, $supplier) {
            return DB::transaction(function () use ($data, $invoiceLines, $invoicesMap, $supplier) {
                return $this->persistSingleOrder($data, $invoiceLines, $invoicesMap, $supplier);
            });
        });

        $order->load(self::ORDER_RELATIONS);
        $this->broadcastOrderChange('created', $order);

        return response()->json(['payment_order' => $order], 201);
    }

    /**
     * Batch-create one payment order per supplier for invoices spanning multiple suppliers.
     */
    public function batchStore(Request $request)
    {
        $data = $request->validate([
            'date' => 'nullable|date',
            'execution_date' => 'nullable|date',
            'payment_method' => 'nullable|string|in:virement_bancaire,virement_instantane,cheque,effet_commerce,mis_a_disposition',
            'currency' => 'nullable|string|max:10',
            'charge_bearer' => 'nullable|string|in:SHA,OUR,BEN',
            'city' => 'nullable|string|max:120',
            'payer_company_name' => 'nullable|string|max:150',
            'payer_bank_name' => 'nullable|string|max:120',
            'payer_bank_agency' => 'nullable|string|max:120',
            'payer_rib' => 'nullable|string|max:60',
            'payer_iban' => 'nullable|string|max:60',
            'payer_swift' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:2000',
            'status' => 'nullable|string|in:draft,issued,sent_to_bank,executed,cancelled',
            'approved_by' => 'nullable|string|max:150',
            'invoice_ids' => 'nullable|array',
            'invoice_ids.*' => 'integer|exists:supplier_invoices,id',
            'invoices' => 'nullable|array',
            'invoices.*.supplier_invoice_id' => 'required_with:invoices|integer|exists:supplier_invoices,id',
            'invoices.*.allocated_amount' => 'nullable|numeric|min:0',
            'per_supplier' => 'nullable|array',
        ]);

        $invoiceLines = $this->normalizeInvoiceLines($request);
        if (empty($invoiceLines)) {
            throw ValidationException::withMessages([
                'invoice_ids' => ['At least one supplier invoice is required for batch creation.'],
            ]);
        }

        $invoiceIds = array_column($invoiceLines, 'supplier_invoice_id');
        $invoicesMap = $this->loadEnrichedInvoicesMap($invoiceIds);

        // Group lines by supplier_id
        $grouped = [];
        foreach ($invoiceLines as $line) {
            $inv = $invoicesMap->get($line['supplier_invoice_id']);
            $sid = (int) ($inv?->supplier_id ?? 0);
            if ($sid <= 0) {
                throw ValidationException::withMessages([
                    'invoices' => ["Invoice #{$line['supplier_invoice_id']} has no linked supplier."],
                ]);
            }
            $grouped[$sid][] = $line;
        }

        $suppliersMap = Supplier::whereIn('id', array_keys($grouped))->get()->keyBy('id');
        $perSupplierOverrides = is_array($data['per_supplier'] ?? null) ? $data['per_supplier'] : [];

        $createdOrders = $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($grouped, $suppliersMap, $perSupplierOverrides, $data, $invoicesMap) {
            return DB::transaction(function () use ($grouped, $suppliersMap, $perSupplierOverrides, $data, $invoicesMap) {
                $orders = [];
                foreach ($grouped as $sid => $lines) {
                    $supplier = $suppliersMap->get($sid);
                    $override = is_array($perSupplierOverrides[$sid] ?? null)
                        ? $perSupplierOverrides[$sid]
                        : (is_array($perSupplierOverrides[(string) $sid] ?? null) ? $perSupplierOverrides[(string) $sid] : []);

                    $orderData = array_merge($data, $override);
                    unset($orderData['order_number'], $orderData['invoice_ids'], $orderData['invoices'], $orderData['per_supplier']);
                    $orderData['date'] = $orderData['date'] ?? Carbon::today()->toDateString();

                    $orders[] = $this->persistSingleOrder($orderData, $lines, $invoicesMap, $supplier);
                }
                return $orders;
            });
        });

        foreach ($createdOrders as $order) {
            $order->load(self::ORDER_RELATIONS);
            $this->broadcastOrderChange('created', $order);
        }

        return response()->json([
            'payment_orders' => $createdOrders,
            'count' => count($createdOrders),
        ], 201);
    }

    /**
     * Update an existing supplier payment order and optionally re-sync its invoice allocations.
     */
    public function update(Request $request, SupplierPaymentOrder $supplierPaymentOrder)
    {
        $data = $this->validateOrderPayload($request, $supplierPaymentOrder->id);
        $oldData = $supplierPaymentOrder->toArray();

        $hasInvoicesPayload = $request->has('invoices') || $request->has('invoice_ids');
        $invoiceLines = $hasInvoicesPayload ? $this->normalizeInvoiceLines($request) : [];

        if ($hasInvoicesPayload && empty($invoiceLines)) {
            throw ValidationException::withMessages([
                'invoices' => ['At least one supplier invoice is required.'],
            ]);
        }

        $invoicesMap = !empty($invoiceLines)
            ? $this->loadEnrichedInvoicesMap(array_column($invoiceLines, 'supplier_invoice_id'))
            : collect();

        $oldInvoiceIds = $hasInvoicesPayload
            ? $supplierPaymentOrder->invoiceItems()->pluck('supplier_invoice_id')->map(fn ($id) => (int) $id)->all()
            : [];

        $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($supplierPaymentOrder, $data, $hasInvoicesPayload, $invoiceLines, $invoicesMap) {
            DB::transaction(function () use ($supplierPaymentOrder, $data, $hasInvoicesPayload, $invoiceLines, $invoicesMap) {
                $updateFields = collect($data)->except(['invoices', 'invoice_ids'])->toArray();

                if ($hasInvoicesPayload) {
                    $computedTotal = 0.0;
                    $pivotRows = [];
                    $now = now();

                    foreach ($invoiceLines as $line) {
                        $inv = $invoicesMap->get($line['supplier_invoice_id']);
                        if (!$inv) {
                            continue;
                        }
                        $allocated = $line['allocated_amount'] !== null
                            ? round((float) $line['allocated_amount'], 2)
                            : ($inv->remaining_amount > 0 ? (float) $inv->remaining_amount : (float) $inv->effective_total_amount);

                        $computedTotal += $allocated;
                        $refs = is_array($inv->tracking_numbers) ? implode(', ', $inv->tracking_numbers) : '';

                        $pivotRows[] = [
                            'supplier_payment_order_id' => $supplierPaymentOrder->id,
                            'supplier_invoice_id' => $inv->id,
                            'allocated_amount' => $allocated,
                            'invoice_reference' => $refs !== '' ? $refs : ('#' . $inv->id),
                            'invoice_date' => $inv->date ? Carbon::parse($inv->date)->toDateString() : null,
                            'invoice_due_date' => $inv->effective_due_date,
                            'invoice_total_ttc' => (float) $inv->effective_total_amount,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    $supplierPaymentOrder->invoiceItems()->delete();
                    if (!empty($pivotRows)) {
                        SupplierPaymentOrderInvoice::insert($pivotRows);
                    }

                    if (!isset($updateFields['total_amount']) || $computedTotal > 0) {
                        $updateFields['total_amount'] = round($computedTotal, 2);
                    }
                }

                if (array_key_exists('beneficiary_name', $updateFields) && trim((string) $updateFields['beneficiary_name']) === '') {
                    $updateFields['beneficiary_name'] = $supplierPaymentOrder->beneficiary_name ?: 'Fournisseur';
                }

                if (empty($updateFields['amount_in_words']) && isset($updateFields['total_amount'])) {
                    $currency = $updateFields['currency'] ?? $supplierPaymentOrder->currency ?? 'MAD';
                    $updateFields['amount_in_words'] = $this->formatSimpleAmountSummary((float) $updateFields['total_amount'], $currency);
                }

                $supplierPaymentOrder->update($updateFields);
            });
        });

        $supplierPaymentOrder->load(self::ORDER_RELATIONS);
        $this->broadcastOrderChange('updated', $supplierPaymentOrder, $oldData, $oldInvoiceIds);

        return response()->json(['payment_order' => $supplierPaymentOrder], 200);
    }

    /**
     * Update payment order status and optionally create SupplierPayment rows per linked invoice.
     */
    public function updateStatus(Request $request, SupplierPaymentOrder $supplierPaymentOrder)
    {
        $data = $this->validateStatusPayload($request, false);
        $recordPayment = $request->boolean('record_supplier_payment') && $data['status'] === 'executed';
        $paymentDate = $this->resolveOrderPaymentDate($supplierPaymentOrder, $data['execution_date'] ?? null);

        if ($recordPayment) {
            if ($closedResponse = $this->ensureOpenFiscalYearForPaymentDate($paymentDate)) {
                return $closedResponse;
            }
        }

        $oldData = $supplierPaymentOrder->toArray();
        $createdPayments = [];

        $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($supplierPaymentOrder, $data, $recordPayment, $paymentDate, &$createdPayments) {
            DB::transaction(function () use ($supplierPaymentOrder, $data, $recordPayment, $paymentDate, &$createdPayments) {
                $createdPayments = $this->applyStatusUpdate($supplierPaymentOrder, $data, $recordPayment, $paymentDate);
            });
        });

        $this->dispatchStatusSideEffects($createdPayments);

        $supplierPaymentOrder->load(self::ORDER_RELATIONS);
        $this->broadcastOrderChange('updated', $supplierPaymentOrder, $oldData);

        return response()->json([
            'payment_order' => $supplierPaymentOrder,
            'created_payments' => $createdPayments,
        ], 200);
    }

    /**
     * Bulk update status for multiple selected payment orders in one atomic transaction.
     */
    public function bulkUpdateStatus(Request $request)
    {
        $data = $this->validateStatusPayload($request, true);
        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        $recordPayment = $request->boolean('record_supplier_payment') && $data['status'] === 'executed';

        $orders = SupplierPaymentOrder::with('invoiceItems')
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (SupplierPaymentOrder $order) => array_search($order->id, $ids, true))
            ->values();

        if ($orders->isEmpty()) {
            return response()->json(['message' => 'No payment orders found'], 404);
        }

        $paymentDates = [];
        foreach ($orders as $order) {
            $paymentDate = $this->resolveOrderPaymentDate($order, $data['execution_date'] ?? null);
            $paymentDates[$order->id] = $paymentDate;
            if ($recordPayment) {
                if ($closedResponse = $this->ensureOpenFiscalYearForPaymentDate($paymentDate)) {
                    return $closedResponse;
                }
            }
        }

        $oldDataById = [];
        foreach ($orders as $order) {
            $oldDataById[$order->id] = $order->toArray();
        }

        $createdPayments = [];

        $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($orders, $data, $recordPayment, $paymentDates, &$createdPayments) {
            DB::transaction(function () use ($orders, $data, $recordPayment, $paymentDates, &$createdPayments) {
                foreach ($orders as $order) {
                    $payments = $this->applyStatusUpdate(
                        $order,
                        $data,
                        $recordPayment,
                        $paymentDates[$order->id]
                    );
                    if (!empty($payments)) {
                        array_push($createdPayments, ...$payments);
                    }
                }
            });
        });

        $this->dispatchStatusSideEffects($createdPayments);

        $orders->load(self::ORDER_RELATIONS);
        foreach ($orders as $order) {
            $this->broadcastOrderChange('updated', $order, $oldDataById[$order->id] ?? []);
        }

        return response()->json([
            'payment_orders' => $orders,
            'count' => $orders->count(),
            'status' => $data['status'],
            'created_payments' => $createdPayments,
        ], 200);
    }

    /**
     * Validate single or bulk status transition request payload.
     */
    private function validateStatusPayload(Request $request, bool $bulk): array
    {
        $rules = [
            'status' => 'required|string|in:draft,issued,sent_to_bank,executed,cancelled',
            'execution_date' => 'nullable|date',
            'approved_by' => 'nullable|string|max:150',
            'record_supplier_payment' => 'nullable|boolean',
        ];

        if ($bulk) {
            $rules['ids'] = 'required|array|min:1';
            $rules['ids.*'] = 'integer|distinct|exists:supplier_payment_orders,id';
        }

        return $request->validate($rules);
    }

    /**
     * Resolve effective payment date for status updates and optional settlement creation.
     */
    private function resolveOrderPaymentDate(SupplierPaymentOrder $order, ?string $explicitExecutionDate): string
    {
        if (!empty($explicitExecutionDate)) {
            return Carbon::parse($explicitExecutionDate)->toDateString();
        }

        if ($order->execution_date) {
            return Carbon::parse($order->execution_date)->toDateString();
        }

        return $order->date
            ? Carbon::parse($order->date)->toDateString()
            : Carbon::today()->toDateString();
    }

    /**
     * Ensure the fiscal year for the given payment date is not closed.
     */
    private function ensureOpenFiscalYearForPaymentDate(string $paymentDate): ?\Illuminate\Http\JsonResponse
    {
        $year = date('Y', strtotime($paymentDate));
        $closing = FiscalYearClosing::where('year', $year)->where('is_closed', true)->first();
        if ($closing) {
            return response()->json([
                'message' => "Fiscal year {$year} is closed. Cannot record supplier payments.",
            ], 403);
        }

        return null;
    }

    /**
     * Apply a status update to one payment order and optionally create idempotent SupplierPayment rows.
     */
    private function applyStatusUpdate(
        SupplierPaymentOrder $order,
        array $data,
        bool $recordPayment,
        string $paymentDate
    ): array {
        $update = ['status' => $data['status']];
        if (!empty($data['execution_date'])) {
            $update['execution_date'] = $data['execution_date'];
        } elseif ($data['status'] === 'executed' && !$order->execution_date) {
            $update['execution_date'] = $paymentDate;
        }
        if (array_key_exists('approved_by', $data)) {
            $update['approved_by'] = $data['approved_by'];
        }

        $order->update($update);

        if (!$recordPayment) {
            return [];
        }

        $order->loadMissing('invoiceItems');
        $paymentType = match ($order->payment_method) {
            'cheque' => 'check',
            'effet_commerce' => 'bill_of_exchange',
            default => 'bank_transfer',
        };

        $created = [];
        foreach ($order->invoiceItems as $item) {
            $amount = round((float) $item->allocated_amount, 2);
            if ($amount <= 0) {
                continue;
            }

            $alreadyExists = SupplierPayment::where('supplier_invoice_id', $item->supplier_invoice_id)
                ->where('reference', $order->order_number)
                ->exists();

            if ($alreadyExists) {
                continue;
            }

            $inv = SupplierInvoice::find($item->supplier_invoice_id);
            $sid = $order->supplier_id ?: $inv?->supplier_id;
            if (!$sid) {
                continue;
            }

            $created[] = SupplierPayment::create([
                'date' => $paymentDate,
                'supplier_invoice_id' => $item->supplier_invoice_id,
                'supplier_id' => $sid,
                'payment_type' => $paymentType,
                'amount' => $amount,
                'reference' => $order->order_number,
                'bank_name' => $order->payer_bank_name ?: $order->beneficiary_bank_name,
                'due_date' => $item->invoice_due_date ? Carbon::parse($item->invoice_due_date)->toDateString() : null,
                'notes' => "Ordre de paiement {$order->order_number}"
                    . ($item->invoice_reference ? " — Facture {$item->invoice_reference}" : ''),
            ]);
        }

        return $created;
    }

    /**
     * Broadcast newly created supplier payments and resolve settled due-invoice notifications.
     */
    private function dispatchStatusSideEffects(array $createdPayments): void
    {
        if (empty($createdPayments)) {
            return;
        }

        $invoiceIds = [];
        foreach ($createdPayments as $payment) {
            $payment->load('supplierInvoice', 'supplier');
            if ($payment->supplier_invoice_id) {
                $invoiceIds[] = (int) $payment->supplier_invoice_id;
            }
        }

        $settlementsById = $this->buildInvoiceSettlementsMap($invoiceIds);

        foreach ($createdPayments as $payment) {
            // Stage 8B FEC: Non-fatal auto-post from each created SupplierPayment (NEVER from SupplierPaymentOrder directly)
            try {
                $freshPayment = $payment->fresh();
                if ($freshPayment) {
                    $actor = Auth::user();
                    $postResult = app(\App\Services\Accounting\AccountingAutoPostingService::class)
                        ->postSupplierPayment($freshPayment, $actor);
                    if (($postResult['status'] ?? null) === 'created' && !empty($postResult['entry'])) {
                        $entry = $postResult['entry'];
                        broadcast(new \App\Events\ModelChanged(
                            'AccountingEntry',
                            'created',
                            (int) ($entry['entry_number'] ?? 0),
                            $actor?->name ?? 'System',
                            [
                                'fiscal_year' => (int) ($entry['fiscal_year'] ?? date('Y')),
                                'entry_number' => (int) ($entry['entry_number'] ?? 0),
                                'journal_code' => $entry['journal_code'] ?? 'BQ',
                                'status' => $entry['status'] ?? 'draft',
                            ],
                            $actor?->id,
                            \App\Services\Accounting\AccountingFecPermissionGuard::PERM_VIEW
                        ))->toOthers();
                    }
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('[FEC AutoPost] SupplierPayment #' . $payment->id . ' (from order) skipped/failed: ' . $e->getMessage());
            }

            $payload = $payment->toArray();
            $invId = $payment->supplier_invoice_id ? (int) $payment->supplier_invoice_id : null;
            if ($invId && isset($settlementsById[$invId])) {
                $payload['invoice_settlement'] = $settlementsById[$invId];
                $payload['invoice_settlements'] = [$settlementsById[$invId]];
            }
            $this->broadcastChange('SupplierPayment', 'created', $payment->id, $payload);
        }

        app(InvoiceSettlementService::class)->resolveSettledNotifications();
    }

    /**
     * Increment print counter for a payment order.
     */
    public function incrementPrintCounter(SupplierPaymentOrder $supplierPaymentOrder)
    {
        $supplierPaymentOrder->increment('print_counter');

        return response()->json([
            'print_counter' => $supplierPaymentOrder->print_counter,
        ], 200);
    }

    /**
     * Delete a single payment order by route model binding.
     */
    public function destroySingle(SupplierPaymentOrder $supplierPaymentOrder)
    {
        $id = $supplierPaymentOrder->id;
        $affectedInvoiceIds = $supplierPaymentOrder->invoiceItems()->pluck('supplier_invoice_id')->map(fn ($v) => (int) $v)->all();

        $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($supplierPaymentOrder) {
            DB::transaction(function () use ($supplierPaymentOrder) {
                $supplierPaymentOrder->invoiceItems()->delete();
                $supplierPaymentOrder->delete();
            });
        });

        $settlements = array_values($this->buildInvoiceSettlementsMap($affectedInvoiceIds));
        $deletePayload = !empty($settlements) ? ['invoice_settlements' => $settlements] : [];
        $this->broadcastChange('SupplierPaymentOrder', 'deleted', $id, $deletePayload);

        return response()->json(['message' => 'Deleted', 'count' => 1], 200);
    }

    /**
     * Bulk delete payment orders by IDs.
     */
    public function destroy(Request $request)
    {
        $ids = $request->input('ids', $request->query('ids', []));
        if (is_string($ids)) {
            $ids = explode(',', trim($ids, '[] '));
        }
        $ids = array_values(array_filter(array_map('intval', (array) $ids)));

        if (empty($ids)) {
            return response()->json(['message' => 'No IDs provided'], 400);
        }

        $affectedByOrder = [];
        $orders = SupplierPaymentOrder::with('invoiceItems')->whereIn('id', $ids)->get();
        foreach ($orders as $order) {
            $affectedByOrder[$order->id] = $order->invoiceItems->pluck('supplier_invoice_id')->map(fn ($v) => (int) $v)->all();
        }

        $this->withoutObserverBroadcast(['SupplierPaymentOrder', 'SupplierPayment'], function () use ($orders) {
            DB::transaction(function () use ($orders) {
                foreach ($orders as $order) {
                    $order->invoiceItems()->delete();
                    $order->delete();
                }
            });
        });

        $allAffectedIds = [];
        foreach ($affectedByOrder as $invIds) {
            array_push($allAffectedIds, ...$invIds);
        }
        $settlementsById = $this->buildInvoiceSettlementsMap($allAffectedIds);

        foreach ($ids as $id) {
            $orderSettlements = [];
            foreach ($affectedByOrder[$id] ?? [] as $invId) {
                if (isset($settlementsById[$invId])) {
                    $orderSettlements[] = $settlementsById[$invId];
                }
            }
            $deletePayload = !empty($orderSettlements) ? ['invoice_settlements' => $orderSettlements] : [];
            $this->broadcastChange('SupplierPaymentOrder', 'deleted', $id, $deletePayload);
        }

        return response()->json(['message' => 'Deleted', 'count' => count($ids)], 200);
    }

    private function broadcastOrderChange(string $action, SupplierPaymentOrder $order, array $oldData = [], array $extraInvoiceIds = []): void
    {
        $payload = $order->toArray();
        $invIds = array_merge(
            $extraInvoiceIds,
            $order->invoiceItems->pluck('supplier_invoice_id')->map(fn ($v) => (int) $v)->all()
        );
        $settlements = array_values($this->buildInvoiceSettlementsMap($invIds));
        if (!empty($settlements)) {
            $payload['invoice_settlements'] = $settlements;
            if (count($settlements) === 1) {
                $payload['invoice_settlement'] = $settlements[0];
            }
        }

        $this->broadcastChange('SupplierPaymentOrder', $action, $order->id, $payload, $oldData);
    }

    private function buildInvoiceSettlementsMap(array $invoiceIds): array
    {
        $invoiceIds = array_values(array_unique(array_filter(array_map('intval', $invoiceIds))));
        if (empty($invoiceIds)) {
            return [];
        }

        $invoices = SupplierInvoice::whereIn('id', $invoiceIds)->get();
        if ($invoices->isEmpty()) {
            return [];
        }

        app(InvoiceSettlementService::class)->enrichSupplierInvoices($invoices);

        $map = [];
        foreach ($invoices as $inv) {
            $map[(int) $inv->id] = [
                'id' => (int) $inv->id,
                'paid_amount' => (float) $inv->paid_amount,
                'remaining_amount' => (float) $inv->remaining_amount,
                'settlement_status' => $inv->settlement_status,
                'days_overdue' => (int) $inv->days_overdue,
                'days_until_due' => $inv->days_until_due,
                'payment_orders_count' => (int) ($inv->payment_orders_count ?? 0),
            ];
        }

        return $map;
    }

    /**
     * Shared validation rules for store and update.
     */
    private function validateOrderPayload(Request $request, ?int $ignoreId = null): array
    {
        $uniqueRule = 'nullable|string|max:50|unique:supplier_payment_orders,order_number';
        if ($ignoreId !== null) {
            $uniqueRule .= ',' . $ignoreId;
        }

        return $request->validate([
            'order_number' => $uniqueRule,
            'date' => $ignoreId !== null ? 'sometimes|required|date' : 'required|date',
            'execution_date' => 'nullable|date',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'payment_method' => 'nullable|string|in:virement_bancaire,virement_instantane,cheque,effet_commerce,mis_a_disposition',
            'currency' => 'nullable|string|max:10',
            'total_amount' => 'nullable|numeric|min:0',
            'amount_in_words' => 'nullable|string|max:500',
            'charge_bearer' => 'nullable|string|in:SHA,OUR,BEN',
            'city' => 'nullable|string|max:120',
            'payer_company_name' => 'nullable|string|max:150',
            'payer_bank_name' => 'nullable|string|max:120',
            'payer_bank_agency' => 'nullable|string|max:120',
            'payer_rib' => 'nullable|string|max:60',
            'payer_iban' => 'nullable|string|max:60',
            'payer_swift' => 'nullable|string|max:30',
            'beneficiary_name' => 'nullable|string|max:150',
            'beneficiary_ice' => 'nullable|string|max:60',
            'beneficiary_address' => 'nullable|string|max:255',
            'beneficiary_bank_name' => 'nullable|string|max:120',
            'beneficiary_bank_agency' => 'nullable|string|max:120',
            'beneficiary_rib' => 'nullable|string|max:60',
            'beneficiary_iban' => 'nullable|string|max:60',
            'beneficiary_swift' => 'nullable|string|max:30',
            'motif' => 'nullable|string|max:2000',
            'notes' => 'nullable|string|max:2000',
            'status' => 'nullable|string|in:draft,issued,sent_to_bank,executed,cancelled',
            'approved_by' => 'nullable|string|max:150',
            'invoices' => 'nullable|array',
            'invoices.*.supplier_invoice_id' => 'required_with:invoices|integer|exists:supplier_invoices,id',
            'invoices.*.allocated_amount' => 'nullable|numeric|min:0',
            'invoice_ids' => 'nullable|array',
            'invoice_ids.*' => 'integer|exists:supplier_invoices,id',
        ]);
    }

    /**
     * Normalize either `invoices: [{supplier_invoice_id, allocated_amount}]` or `invoice_ids: [1, 2]`.
     *
     * @return array<int, array{supplier_invoice_id: int, allocated_amount: float|null}>
     */
    private function normalizeInvoiceLines(Request $request): array
    {
        $lines = [];
        $seen = [];

        if (is_array($request->input('invoices'))) {
            foreach ($request->input('invoices') as $row) {
                $id = (int) ($row['supplier_invoice_id'] ?? $row['id'] ?? 0);
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $lines[] = [
                    'supplier_invoice_id' => $id,
                    'allocated_amount' => isset($row['allocated_amount']) && $row['allocated_amount'] !== ''
                        ? (float) $row['allocated_amount']
                        : null,
                ];
            }
        } elseif (is_array($request->input('invoice_ids'))) {
            foreach ($request->input('invoice_ids') as $rawId) {
                $id = (int) $rawId;
                if ($id <= 0 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $lines[] = [
                    'supplier_invoice_id' => $id,
                    'allocated_amount' => null,
                ];
            }
        }

        return $lines;
    }

    /**
     * Load & enrich supplier invoices indexed by ID.
     */
    private function loadEnrichedInvoicesMap(array $invoiceIds): Collection
    {
        if (empty($invoiceIds)) {
            return collect();
        }

        $invoices = SupplierInvoice::with('supplier')->whereIn('id', $invoiceIds)->get();
        app(InvoiceSettlementService::class)->enrichSupplierInvoices($invoices);

        return $invoices->keyBy('id');
    }

    /**
     * Persist one SupplierPaymentOrder and its pivot invoice allocations.
     */
    private function persistSingleOrder(
        array $data,
        array $invoiceLines,
        Collection $invoicesMap,
        ?Supplier $supplier
    ): SupplierPaymentOrder {
        $company = CompanySetting::getAllSettings();
        $date = $data['date'] ?? Carbon::today()->toDateString();
        $orderNumber = !empty($data['order_number'])
            ? trim((string) $data['order_number'])
            : $this->generateNextOrderNumber($date);

        $currency = $data['currency'] ?? 'MAD';
        $refs = [];
        $computedTotal = 0.0;
        $preparedItems = [];

        foreach ($invoiceLines as $line) {
            $inv = $invoicesMap->get($line['supplier_invoice_id']);
            if (!$inv) {
                continue;
            }
            $allocated = $line['allocated_amount'] !== null
                ? round((float) $line['allocated_amount'], 2)
                : ($inv->remaining_amount > 0 ? (float) $inv->remaining_amount : (float) $inv->effective_total_amount);

            $computedTotal += $allocated;
            $invRef = is_array($inv->tracking_numbers) && !empty($inv->tracking_numbers)
                ? implode(', ', $inv->tracking_numbers)
                : ('#' . $inv->id);
            $refs[] = $invRef;

            $preparedItems[] = [
                'supplier_invoice_id' => $inv->id,
                'allocated_amount' => $allocated,
                'invoice_reference' => $invRef,
                'invoice_date' => $inv->date ? Carbon::parse($inv->date)->toDateString() : null,
                'invoice_due_date' => $inv->effective_due_date,
                'invoice_total_ttc' => (float) $inv->effective_total_amount,
            ];
        }

        $totalAmount = ($computedTotal > 0)
            ? round($computedTotal, 2)
            : round((float) ($data['total_amount'] ?? 0), 2);

        $beneficiaryName = trim((string) ($data['beneficiary_name'] ?? $supplier?->name ?? ''));
        if ($beneficiaryName === '') {
            $beneficiaryName = 'Fournisseur';
        }

        $motif = trim((string) ($data['motif'] ?? ''));
        if ($motif === '' && !empty($refs)) {
            $motif = 'Règlement Facture(s) Fournisseur N° ' . implode(', ', $refs);
        }

        $amountInWords = trim((string) ($data['amount_in_words'] ?? ''));
        if ($amountInWords === '') {
            $amountInWords = $this->formatSimpleAmountSummary($totalAmount, $currency);
        }

        $payerCompanyName = $data['payer_company_name'] ?? ($company['company_name'] ?? $company['name'] ?? null);
        $payerBankName = $data['payer_bank_name'] ?? ($company['bank_name'] ?? $company['name_bank'] ?? null);
        $payerBankAgency = $data['payer_bank_agency'] ?? ($company['bank_agency'] ?? null);
        $payerRib = $data['payer_rib'] ?? ($company['bank_account_number'] ?? $company['num_compte'] ?? null);
        $payerIban = $data['payer_iban'] ?? ($company['iban'] ?? null);
        $payerSwift = $data['payer_swift'] ?? ($company['swift_code'] ?? null);
        $city = $data['city'] ?? ($company['company_city'] ?? $company['company_origin'] ?? null);

        $order = SupplierPaymentOrder::create([
            'order_number' => $orderNumber,
            'date' => $date,
            'execution_date' => $data['execution_date'] ?? $date,
            'supplier_id' => $supplier?->id,
            'payment_method' => $data['payment_method'] ?? 'virement_bancaire',
            'currency' => $currency,
            'total_amount' => $totalAmount,
            'amount_in_words' => $amountInWords,
            'charge_bearer' => $data['charge_bearer'] ?? 'SHA',
            'city' => $city,
            'payer_company_name' => $payerCompanyName,
            'payer_bank_name' => $payerBankName,
            'payer_bank_agency' => $payerBankAgency,
            'payer_rib' => $payerRib,
            'payer_iban' => $payerIban,
            'payer_swift' => $payerSwift,
            'beneficiary_name' => $beneficiaryName,
            'beneficiary_ice' => $data['beneficiary_ice'] ?? $supplier?->ice,
            'beneficiary_address' => $data['beneficiary_address'] ?? $supplier?->address,
            'beneficiary_bank_name' => $data['beneficiary_bank_name'] ?? $supplier?->bank_name,
            'beneficiary_bank_agency' => $data['beneficiary_bank_agency'] ?? $supplier?->bank_agency,
            'beneficiary_rib' => $data['beneficiary_rib'] ?? $supplier?->rib,
            'beneficiary_iban' => $data['beneficiary_iban'] ?? $supplier?->iban,
            'beneficiary_swift' => $data['beneficiary_swift'] ?? $supplier?->swift_code,
            'motif' => $motif,
            'notes' => $data['notes'] ?? null,
            'status' => $data['status'] ?? 'issued',
            'print_counter' => 0,
            'created_by' => Auth::id(),
            'approved_by' => $data['approved_by'] ?? ($company['director_name'] ?? null),
        ]);

        $now = now();
        $pivotInsert = array_map(fn (array $row) => array_merge($row, [
            'supplier_payment_order_id' => $order->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]), $preparedItems);

        if (!empty($pivotInsert)) {
            SupplierPaymentOrderInvoice::insert($pivotInsert);
        }

        return $order;
    }

    /**
     * SQLite + MySQL safe sequential OP-YYYY-XXXX generator.
     */
    private function generateNextOrderNumber(?string $date = null): string
    {
        $year = $date ? date('Y', strtotime($date)) : date('Y');
        $prefix = "OP-{$year}-";

        $existingNumbers = SupplierPaymentOrder::withTrashed()
            ->where('order_number', 'like', $prefix . '%')
            ->pluck('order_number');

        $maxSeq = 0;
        foreach ($existingNumbers as $num) {
            $suffix = substr((string) $num, strlen($prefix));
            if (is_numeric($suffix)) {
                $maxSeq = max($maxSeq, (int) $suffix);
            }
        }

        return $prefix . str_pad((string) ($maxSeq + 1), 4, '0', STR_PAD_LEFT);
    }

    private function formatSimpleAmountSummary(float $amount, string $currency): string
    {
        return number_format($amount, 2, ',', ' ') . ' ' . strtoupper($currency);
    }
}
