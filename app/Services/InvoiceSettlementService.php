<?php

namespace App\Services;

use App\Events\ModelChanged;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\Notification;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentOrderInvoice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class InvoiceSettlementService
{
    /**
     * Batch-enrich a collection of SupplierInvoice models with settlement & due-date fields.
     */
    public function enrichSupplierInvoices(Collection $invoices): Collection
    {
        return $this->enrichInvoicesBatch($invoices, 'supplier');
    }

    /**
     * Enrich a single SupplierInvoice model with settlement & due-date fields.
     */
    public function enrichSupplierInvoice(SupplierInvoice $invoice): SupplierInvoice
    {
        $this->enrichInvoicesBatch(collect([$invoice]), 'supplier');
        return $invoice;
    }

    /**
     * Batch-enrich a collection of ClientInvoice models with settlement & due-date fields.
     */
    public function enrichClientInvoices(Collection $invoices): Collection
    {
        return $this->enrichInvoicesBatch($invoices, 'client');
    }

    /**
     * Enrich a single ClientInvoice model with settlement & due-date fields.
     */
    public function enrichClientInvoice(ClientInvoice $invoice): ClientInvoice
    {
        $this->enrichInvoicesBatch(collect([$invoice]), 'client');
        return $invoice;
    }

    /**
     * Shared zero-N+1 batch enrichment implementation for SupplierInvoice & ClientInvoice.
     */
    private function enrichInvoicesBatch(Collection $invoices, string $kind): Collection
    {
        if ($invoices->isEmpty()) {
            return $invoices;
        }

        $isSupplier = ($kind === 'supplier');
        $partnerFk = $isSupplier ? 'supplier_id' : 'client_id';
        $partnerRel = $isSupplier ? 'supplier' : 'client';
        $partnerClass = $isSupplier ? Supplier::class : Client::class;
        $invoiceClass = $isSupplier ? SupplierInvoice::class : ClientInvoice::class;
        $paymentClass = $isSupplier ? SupplierPayment::class : ClientPayment::class;
        $paymentFk = $isSupplier ? 'supplier_invoice_id' : 'client_invoice_id';

        $invoiceIds = $invoices->pluck('id')->filter()->unique()->values()->all();
        $partnerIds = $invoices->pluck($partnerFk)->filter()->unique()->values()->all();

        // Batch-load missing partner relations to avoid lazy loading
        $missingPartnerIds = $invoices
            ->filter(fn ($inv) => !empty($inv->{$partnerFk}) && !$inv->relationLoaded($partnerRel))
            ->pluck($partnerFk)
            ->unique()
            ->values()
            ->all();

        if (!empty($missingPartnerIds)) {
            $partnersMap = $partnerClass::withTrashed()
                ->whereIn('id', $missingPartnerIds)
                ->get()
                ->keyBy('id');

            foreach ($invoices as $inv) {
                $pid = $inv->{$partnerFk};
                if ($pid && !$inv->relationLoaded($partnerRel) && isset($partnersMap[$pid])) {
                    $inv->setRelation($partnerRel, $partnersMap[$pid]);
                }
            }
        }

        // Batch query 1: direct payments linked to these invoice IDs
        $directPaidMap = [];
        if (!empty($invoiceIds)) {
            $directPaidMap = $paymentClass::query()
                ->whereIn($paymentFk, $invoiceIds)
                ->selectRaw("{$paymentFk} as inv_id, COALESCE(SUM(amount), 0) as paid_sum")
                ->groupBy($paymentFk)
                ->pluck('paid_sum', 'inv_id')
                ->toArray();
        }

        // Batch query 2 & 3: partner net lifetime balance (all invoices - all payments)
        $partnerNetBalance = [];
        if (!empty($partnerIds)) {
            $lifetimeInvoiced = $invoiceClass::query()
                ->whereIn($partnerFk, $partnerIds)
                ->selectRaw("{$partnerFk} as partner_id, COALESCE(SUM(CASE WHEN total_ttc IS NOT NULL AND total_ttc > 0 THEN total_ttc ELSE total_price END), 0) as total_inv")
                ->groupBy($partnerFk)
                ->pluck('total_inv', 'partner_id')
                ->toArray();

            $lifetimePaid = $paymentClass::query()
                ->whereIn($partnerFk, $partnerIds)
                ->selectRaw("{$partnerFk} as partner_id, COALESCE(SUM(amount), 0) as total_pay")
                ->groupBy($partnerFk)
                ->pluck('total_pay', 'partner_id')
                ->toArray();

            foreach ($partnerIds as $pid) {
                $invSum = (float) ($lifetimeInvoiced[$pid] ?? 0);
                $paySum = (float) ($lifetimePaid[$pid] ?? 0);
                $partnerNetBalance[$pid] = round($invSum - $paySum, 2);
            }
        }

        // Batch query 4: payment orders count (supplier invoices only)
        $paymentOrdersCountMap = [];
        if (
            $isSupplier
            && !empty($invoiceIds)
            && Schema::hasTable('supplier_payment_order_invoices')
            && Schema::hasTable('supplier_payment_orders')
        ) {
            $paymentOrdersCountMap = SupplierPaymentOrderInvoice::query()
                ->join('supplier_payment_orders as spo', 'spo.id', '=', 'supplier_payment_order_invoices.supplier_payment_order_id')
                ->whereIn('supplier_payment_order_invoices.supplier_invoice_id', $invoiceIds)
                ->whereNull('spo.deleted_at')
                ->where('spo.status', '!=', 'cancelled')
                ->selectRaw('supplier_payment_order_invoices.supplier_invoice_id as inv_id, COUNT(DISTINCT spo.id) as cnt')
                ->groupBy('supplier_payment_order_invoices.supplier_invoice_id')
                ->pluck('cnt', 'inv_id')
                ->toArray();
        }

        $today = Carbon::today()->startOfDay();

        foreach ($invoices as $inv) {
            $partner = $inv->relationLoaded($partnerRel) ? $inv->getRelation($partnerRel) : null;
            $partnerId = $inv->{$partnerFk};

            $effectiveDelay = $inv->payment_delay_days !== null
                ? (int) $inv->payment_delay_days
                : ($partner && $partner->payment_delay_days !== null ? (int) $partner->payment_delay_days : null);

            $effectiveDueCarbon = null;
            if ($inv->due_date) {
                $effectiveDueCarbon = Carbon::parse($inv->due_date)->startOfDay();
            } elseif ($inv->date && $effectiveDelay !== null) {
                $effectiveDueCarbon = Carbon::parse($inv->date)->startOfDay()->addDays($effectiveDelay);
            }
            $effectiveDueDate = $effectiveDueCarbon ? $effectiveDueCarbon->toDateString() : null;

            $totalTtc = $inv->total_ttc !== null ? (float) $inv->total_ttc : 0.0;
            $totalPrice = $inv->total_price !== null ? (float) $inv->total_price : 0.0;
            $effectiveTotal = round($totalTtc > 0 ? $totalTtc : $totalPrice, 2);

            $directPaid = round((float) ($directPaidMap[$inv->id] ?? 0), 2);
            $partnerSettled = $partnerId && array_key_exists($partnerId, $partnerNetBalance) && $partnerNetBalance[$partnerId] <= 0.005;

            if ($effectiveTotal <= 0.005) {
                $paidAmount = $directPaid;
                $remainingAmount = 0.0;
            } elseif ($partnerSettled) {
                $paidAmount = max($directPaid, $effectiveTotal);
                $remainingAmount = 0.0;
            } else {
                $paidAmount = $directPaid;
                $remainingAmount = max(0.0, round($effectiveTotal - $paidAmount, 2));
            }

            if ($remainingAmount <= 0.005) {
                $status = 'settled';
                $daysOverdue = 0;
                $daysUntilDue = null;
            } elseif ($effectiveDueCarbon !== null) {
                $diffDays = (int) round($today->diffInDays($effectiveDueCarbon, false));
                if ($diffDays < 0) {
                    $status = 'overdue';
                    $daysOverdue = abs($diffDays);
                    $daysUntilDue = 0;
                } elseif ($diffDays === 0) {
                    $status = 'due_today';
                    $daysOverdue = 0;
                    $daysUntilDue = 0;
                } else {
                    $status = $paidAmount > 0.005 ? 'partial' : 'upcoming';
                    $daysOverdue = 0;
                    $daysUntilDue = $diffDays;
                }
            } else {
                $status = $paidAmount > 0.005 ? 'partial' : 'no_delay';
                $daysOverdue = 0;
                $daysUntilDue = null;
            }

            $inv->setAttribute('effective_payment_delay_days', $effectiveDelay);
            $inv->setAttribute('effective_due_date', $effectiveDueDate);
            $inv->setAttribute('effective_total_amount', $effectiveTotal);
            $inv->setAttribute('paid_amount', round($paidAmount, 2));
            $inv->setAttribute('remaining_amount', round($remainingAmount, 2));
            $inv->setAttribute('settlement_status', $status);
            $inv->setAttribute('days_overdue', $daysOverdue);
            $inv->setAttribute('days_until_due', $daysUntilDue);
            $inv->setAttribute('payment_orders_count', $isSupplier ? (int) ($paymentOrdersCountMap[$inv->id] ?? 0) : 0);
        }

        return $invoices;
    }

    /**
     * Recalculate payment_delay_days & due_date on unsettled invoices of a partner when delay changes.
     */
    public function syncDueDatesForPartner(string $type, Model $partner): int
    {
        $normalizedType = strtolower(trim($type));
        $isSupplier = $normalizedType === 'supplier';
        $invoiceClass = $isSupplier ? SupplierInvoice::class : ClientInvoice::class;
        $partnerFk = $isSupplier ? 'supplier_id' : 'client_id';
        $partnerRel = $isSupplier ? 'supplier' : 'client';

        $invoices = $invoiceClass::where($partnerFk, $partner->id)->get();
        if ($invoices->isEmpty()) {
            return 0;
        }

        foreach ($invoices as $inv) {
            $inv->setRelation($partnerRel, $partner);
        }

        $this->enrichInvoicesBatch($invoices, $isSupplier ? 'supplier' : 'client');

        $delay = $partner->payment_delay_days !== null ? (int) $partner->payment_delay_days : null;
        $updated = 0;

        foreach ($invoices as $inv) {
            if ($inv->settlement_status === 'settled') {
                continue;
            }

            $newDueDate = ($delay !== null && $inv->date)
                ? Carbon::parse($inv->date)->startOfDay()->addDays($delay)->toDateString()
                : null;

            $currentDueDate = $inv->due_date ? Carbon::parse($inv->due_date)->toDateString() : null;
            $currentDelay = $inv->payment_delay_days !== null ? (int) $inv->payment_delay_days : null;

            if ($currentDelay !== $delay || $currentDueDate !== $newDueDate) {
                $invoiceClass::where('id', $inv->id)->update([
                    'payment_delay_days' => $delay,
                    'due_date' => $newDueDate,
                ]);
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * Return overdue & due-today invoices summary scoped by user role permissions.
     */
    public function getDueAlertsSummary(?User $user = null): array
    {
        $canViewSupplier = !$user
            || $user->isSuperAdmin()
            || $user->hasPermission('supplier_invoices.view')
            || $user->hasPermission('supplier_invoices.settlement');

        $canViewClient = !$user
            || $user->isSuperAdmin()
            || $user->hasPermission('client_invoices.view')
            || $user->hasPermission('client_invoices.settlement');

        $supplierAlerts = [];
        $supplierOverdueCount = 0;
        $supplierDueTodayCount = 0;
        $supplierTotalRemaining = 0.0;

        if ($canViewSupplier) {
            $supplierInvoices = SupplierInvoice::with('supplier')
                ->get([
                    'id', 'date', 'due_date', 'payment_delay_days', 'tracking_numbers',
                    'type_invoice', 'total_price', 'total_ttc', 'supplier_id',
                ]);

            $this->enrichSupplierInvoices($supplierInvoices);

            foreach ($supplierInvoices as $inv) {
                if (!in_array($inv->settlement_status, ['overdue', 'due_today'], true)) {
                    continue;
                }
                if ($inv->settlement_status === 'overdue') {
                    $supplierOverdueCount++;
                } else {
                    $supplierDueTodayCount++;
                }
                $supplierTotalRemaining += (float) $inv->remaining_amount;
                $supplierAlerts[] = $this->formatAlertItem($inv, 'supplier');
            }

            usort($supplierAlerts, [$this, 'compareAlertPriority']);
        }

        $clientAlerts = [];
        $clientOverdueCount = 0;
        $clientDueTodayCount = 0;
        $clientTotalRemaining = 0.0;

        if ($canViewClient) {
            $clientInvoices = ClientInvoice::with('client')
                ->get([
                    'id', 'date', 'due_date', 'payment_delay_days', 'tracking_numbers',
                    'type_invoice', 'total_price', 'total_ttc', 'client_id',
                ]);

            $this->enrichClientInvoices($clientInvoices);

            foreach ($clientInvoices as $inv) {
                if (!in_array($inv->settlement_status, ['overdue', 'due_today'], true)) {
                    continue;
                }
                if ($inv->settlement_status === 'overdue') {
                    $clientOverdueCount++;
                } else {
                    $clientDueTodayCount++;
                }
                $clientTotalRemaining += (float) $inv->remaining_amount;
                $clientAlerts[] = $this->formatAlertItem($inv, 'client');
            }

            usort($clientAlerts, [$this, 'compareAlertPriority']);
        }

        $supplierCount = count($supplierAlerts);
        $clientCount = count($clientAlerts);

        return [
            'summary' => [
                'total_count' => $supplierCount + $clientCount,
                'supplier_count' => $supplierCount,
                'client_count' => $clientCount,
                'supplier_overdue_count' => $supplierOverdueCount,
                'supplier_due_today_count' => $supplierDueTodayCount,
                'client_overdue_count' => $clientOverdueCount,
                'client_due_today_count' => $clientDueTodayCount,
                'supplier_total_remaining' => round($supplierTotalRemaining, 2),
                'client_total_remaining' => round($clientTotalRemaining, 2),
            ],
            'supplier_invoices' => $supplierAlerts,
            'client_invoices' => $clientAlerts,
        ];
    }

    /**
     * Mark unread due notifications as read when their corresponding invoice is settled or deleted.
     */
    public function resolveSettledNotifications(?array $activeSupplierIds = null, ?array $activeClientIds = null): int
    {
        if ($activeSupplierIds === null || $activeClientIds === null) {
            $summary = $this->getDueAlertsSummary(null);
            $activeSupplierIds = array_column($summary['supplier_invoices'], 'id');
            $activeClientIds = array_column($summary['client_invoices'], 'id');
        }

        $now = now();
        $resolved = 0;

        $resolved += Notification::where('type', 'SupplierInvoiceDue')
            ->whereNull('read_at')
            ->when(!empty($activeSupplierIds), fn ($q) => $q->whereNotIn('record_id', $activeSupplierIds))
            ->update(['read_at' => $now]);

        $resolved += Notification::where('type', 'ClientInvoiceDue')
            ->whereNull('read_at')
            ->when(!empty($activeClientIds), fn ($q) => $q->whereNotIn('record_id', $activeClientIds))
            ->update(['read_at' => $now]);

        return $resolved;
    }

    /**
     * Create deduplicated Notification rows for due/overdue invoices, broadcast ModelChanged + WebPush,
     * and resolve notifications for invoices that have become settled.
     */
    public function syncDueNotifications(bool $broadcast = true): array
    {
        $summary = $this->getDueAlertsSummary(null);
        $activeSupplierIds = array_column($summary['supplier_invoices'], 'id');
        $activeClientIds = array_column($summary['client_invoices'], 'id');

        $resolvedCount = $this->resolveSettledNotifications($activeSupplierIds, $activeClientIds);

        $activeUsers = User::where('is_active', true)->with('role')->get();
        $supplierUsers = $activeUsers->filter(fn (User $u) =>
            $u->isSuperAdmin()
            || $u->hasPermission('supplier_invoices.view')
            || $u->hasPermission('supplier_invoices.settlement')
        )->values();

        $clientUsers = $activeUsers->filter(fn (User $u) =>
            $u->isSuperAdmin()
            || $u->hasPermission('client_invoices.view')
            || $u->hasPermission('client_invoices.settlement')
        )->values();

        $today = Carbon::today()->toDateString();
        $existingMap = [];
        $existingUnreadToday = Notification::whereIn('type', ['SupplierInvoiceDue', 'ClientInvoiceDue'])
            ->whereNull('read_at')
            ->whereDate('created_at', $today)
            ->get(['user_id', 'type', 'record_id']);

        foreach ($existingUnreadToday as $row) {
            $existingMap["{$row->user_id}|{$row->type}|{$row->record_id}"] = true;
        }

        $now = now();
        $toInsert = [];
        $dispatchQueue = [];

        $groups = [
            [
                'type' => 'SupplierInvoiceDue',
                'permission_key' => 'supplier_invoices.view',
                'items' => $summary['supplier_invoices'],
                'users' => $supplierUsers,
            ],
            [
                'type' => 'ClientInvoiceDue',
                'permission_key' => 'client_invoices.view',
                'items' => $summary['client_invoices'],
                'users' => $clientUsers,
            ],
        ];

        foreach ($groups as $group) {
            $notifType = $group['type'];
            $permKey = $group['permission_key'];
            $eligibleUsers = $group['users'];

            if ($eligibleUsers->isEmpty() || empty($group['items'])) {
                continue;
            }

            foreach ($group['items'] as $item) {
                $recordId = (int) $item['id'];
                $snapshot = [
                    'invoice_id' => $recordId,
                    'tracking' => $item['invoice_number'],
                    'invoice_number' => $item['invoice_number'],
                    'date' => $item['date'],
                    'due_date' => $item['effective_due_date'],
                    'effective_due_date' => $item['effective_due_date'],
                    'settlement_status' => $item['settlement_status'],
                    'days_overdue' => $item['days_overdue'],
                    'price' => $item['remaining_amount'],
                    'total_price' => $item['effective_total_amount'],
                    'effective_total_amount' => $item['effective_total_amount'],
                    'paid_amount' => $item['paid_amount'],
                    'remaining_amount' => $item['remaining_amount'],
                    'partner_id' => $item['partner_id'],
                    'partner_name' => $item['partner_name'],
                    'partner_rib' => $item['partner_rib'],
                    'currency' => 'MAD',
                ];
                if ($item['type'] === 'supplier') {
                    $snapshot['supplier'] = $item['partner_name'];
                    $snapshot['supplier_name'] = $item['partner_name'];
                } else {
                    $snapshot['client'] = $item['partner_name'];
                    $snapshot['client_name'] = $item['partner_name'];
                }

                $newUserIds = [];
                foreach ($eligibleUsers as $user) {
                    $dedupKey = "{$user->id}|{$notifType}|{$recordId}";
                    if (isset($existingMap[$dedupKey])) {
                        continue;
                    }
                    $existingMap[$dedupKey] = true;
                    $newUserIds[] = $user->id;

                    $toInsert[] = [
                        'user_id' => $user->id,
                        'type' => $notifType,
                        'action' => 'created',
                        'record_id' => $recordId,
                        'data' => json_encode($snapshot),
                        'actor_name' => 'System',
                        'actor_id' => null,
                        'permission_key' => $permKey,
                        'read_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if (!empty($newUserIds)) {
                    $dispatchQueue[] = [
                        'model' => $notifType,
                        'record_id' => $recordId,
                        'snapshot' => $snapshot,
                        'permission_key' => $permKey,
                        'user_ids' => $newUserIds,
                    ];
                }
            }
        }

        foreach (array_chunk($toInsert, 500) as $chunk) {
            Notification::insert($chunk);
        }

        if ($broadcast && !empty($dispatchQueue)) {
            $webPush = app(WebPushService::class);
            foreach ($dispatchQueue as $dispatch) {
                try {
                    broadcast(new ModelChanged(
                        $dispatch['model'],
                        'created',
                        $dispatch['record_id'],
                        'System',
                        $dispatch['snapshot'],
                        null,
                        $dispatch['permission_key']
                    ));
                } catch (\Throwable $e) {
                    Log::warning('[InvoiceSettlementService] ModelChanged broadcast failed: ' . $e->getMessage());
                }

                try {
                    $payload = $webPush->buildModelPayload(
                        $dispatch['model'],
                        'created',
                        $dispatch['record_id'],
                        'System',
                        $dispatch['snapshot']
                    );
                    $webPush->sendToUsers($dispatch['user_ids'], $payload);
                    $webPush->recordDomainPushDispatch($dispatch['user_ids'], "{$dispatch['model']}:created:{$dispatch['record_id']}");
                } catch (\Throwable $e) {
                    Log::warning('[InvoiceSettlementService] WebPush send failed: ' . $e->getMessage());
                }
            }
        }

        return [
            'created_count' => count($toInsert),
            'resolved_count' => $resolvedCount,
            'notified_invoices_count' => count($dispatchQueue),
            'summary' => $summary['summary'],
        ];
    }

    /**
     * Format a due/overdue invoice into a clean payload for alerts & snackbar dialogs.
     * Avoids calling ClientInvoice::toArray() to prevent triggering $appends lazy loading.
     */
    private function formatAlertItem(Model $inv, string $type): array
    {
        $isSupplier = $type === 'supplier';
        $partner = $isSupplier
            ? ($inv->relationLoaded('supplier') ? $inv->getRelation('supplier') : null)
            : ($inv->relationLoaded('client') ? $inv->getRelation('client') : null);

        $trackingNumbers = is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [];
        $invoiceNumber = !empty($trackingNumbers) ? implode(', ', $trackingNumbers) : ('#' . $inv->id);

        $partnerSlim = $partner ? [
            'id' => $partner->id,
            'name' => $partner->name,
            'ice' => $partner->ice,
            'address' => $partner->address,
            'city' => $partner->city,
            'bank_name' => $partner->bank_name,
            'bank_agency' => $partner->bank_agency,
            'bank_account_holder' => $partner->bank_account_holder,
            'rib' => $partner->rib,
            'iban' => $partner->iban,
            'swift_code' => $partner->swift_code,
            'payment_delay_days' => $partner->payment_delay_days !== null ? (int) $partner->payment_delay_days : null,
        ] : null;

        $row = [
            'id' => (int) $inv->id,
            'type' => $type,
            'date' => $inv->date ? Carbon::parse($inv->date)->toDateString() : null,
            'tracking_numbers' => $trackingNumbers,
            'invoice_number' => $invoiceNumber,
            'type_invoice' => $inv->type_invoice ?: 'local',
            'partner_id' => $partner?->id ?? ($isSupplier ? $inv->supplier_id : $inv->client_id),
            'partner_name' => $partner?->name ?? '—',
            'partner_rib' => $partner?->rib,
            'partner_bank_name' => $partner?->bank_name,
            'partner_bank_agency' => $partner?->bank_agency,
            'partner_bank_account_holder' => $partner?->bank_account_holder,
            'partner_iban' => $partner?->iban,
            'partner_swift_code' => $partner?->swift_code,
            'partner_payment_delay_days' => $partner?->payment_delay_days !== null ? (int) $partner->payment_delay_days : null,
            'due_date' => $inv->due_date ? Carbon::parse($inv->due_date)->toDateString() : null,
            'payment_delay_days' => $inv->payment_delay_days !== null ? (int) $inv->payment_delay_days : null,
            'effective_due_date' => $inv->effective_due_date,
            'effective_payment_delay_days' => $inv->effective_payment_delay_days,
            'effective_total_amount' => (float) $inv->effective_total_amount,
            'total_price' => (float) ($inv->total_price ?? 0),
            'total_ttc' => $inv->total_ttc !== null ? (float) $inv->total_ttc : null,
            'paid_amount' => (float) $inv->paid_amount,
            'remaining_amount' => (float) $inv->remaining_amount,
            'settlement_status' => $inv->settlement_status,
            'days_overdue' => (int) $inv->days_overdue,
            'days_until_due' => $inv->days_until_due !== null ? (int) $inv->days_until_due : null,
            'payment_orders_count' => (int) ($inv->payment_orders_count ?? 0),
        ];

        if ($isSupplier) {
            $row['supplier_id'] = $inv->supplier_id ? (int) $inv->supplier_id : null;
            $row['supplier'] = $partnerSlim;
        } else {
            $row['client_id'] = $inv->client_id ? (int) $inv->client_id : null;
            $row['client'] = $partnerSlim;
        }

        return $row;
    }

    private function compareAlertPriority(array $a, array $b): int
    {
        $cmpOverdue = ($b['days_overdue'] ?? 0) <=> ($a['days_overdue'] ?? 0);
        if ($cmpOverdue !== 0) {
            return $cmpOverdue;
        }
        $cmpDue = strcmp((string) ($a['effective_due_date'] ?? ''), (string) ($b['effective_due_date'] ?? ''));
        if ($cmpDue !== 0) {
            return $cmpDue;
        }
        return ($b['id'] ?? 0) <=> ($a['id'] ?? 0);
    }
}
