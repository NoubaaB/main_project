<?php

namespace App\Services\Ai\Tools;

use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\RapportANouveau;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Services\Ai\Agent\AiToolInterface;
use App\Services\InvoiceSettlementService;
use App\Services\PlafondService;
use App\Services\RapportANouveauService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

class InvoiceSettlementSummaryTool implements AiToolInterface
{
    private const VALID_SIDES = ['supplier', 'client', 'both', 'due_alerts'];

    private const VALID_STATUSES = ['all', 'overdue', 'due_today', 'upcoming', 'partial', 'settled', 'no_delay'];

    public function __construct(
        private InvoiceSettlementService $settlementService,
        private RapportANouveauService $rapportService,
        private PlafondService $plafondService
    ) {}

    public function name(): string
    {
        return 'invoice_settlement_summary';
    }

    public function description(): string
    {
        return 'Retrieve supplier and/or client invoice settlement summaries, due/overdue alerts, carry-forward balances (Rapport à Nouveau), and partner credit plafond checks using InvoiceSettlementService, RapportANouveauService, and PlafondService. Strictly enforces supplier vs. client sub-module permission isolation.';
    }

    public function parametersSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'side' => [
                    'type' => 'string',
                    'enum' => self::VALID_SIDES,
                    'description' => 'Scope: "supplier", "client", "both", or "due_alerts" (default).',
                ],
                'partner_id' => [
                    'type' => 'integer',
                    'description' => 'Optional supplier_id or client_id to inspect a specific partner (enables Plafond check).',
                ],
                'partner_name' => [
                    'type' => 'string',
                    'description' => 'Optional partner name search (used when partner_id is unknown).',
                ],
                'year' => [
                    'type' => 'integer',
                    'minimum' => 2000,
                    'maximum' => 2100,
                    'description' => 'Optional fiscal year filter (also used for Rapport à Nouveau carry-forward).',
                ],
                'date_start' => [
                    'type' => 'string',
                    'description' => 'Optional invoice start date (YYYY-MM-DD).',
                ],
                'date_end' => [
                    'type' => 'string',
                    'description' => 'Optional invoice end date (YYYY-MM-DD).',
                ],
                'settlement_status' => [
                    'type' => 'string',
                    'enum' => self::VALID_STATUSES,
                    'description' => 'Optional settlement status filter: all (default), overdue, due_today, upcoming, partial, settled, no_delay.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => 50,
                    'description' => 'Maximum invoice rows per side (1..50, default 25).',
                ],
            ],
            'required' => [],
        ];
    }

    public function requiredPermissions(): array
    {
        return [
            'supplier_invoices.view',
            'supplier_invoices.settlement',
            'client_invoices.view',
            'client_invoices.settlement',
            'accounting.chef',
        ];
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function timeoutSeconds(): int
    {
        return 20;
    }

    public function validateArguments(array $arguments): array
    {
        $errors = [];

        $side = strtolower(trim((string) ($arguments['side'] ?? 'due_alerts')));
        if (!in_array($side, self::VALID_SIDES, true)) {
            $errors[] = 'Invalid side. Allowed: supplier, client, both, due_alerts.';
        }

        $partnerId = null;
        if (isset($arguments['partner_id']) && $arguments['partner_id'] !== null && $arguments['partner_id'] !== '') {
            $partnerId = (int) $arguments['partner_id'];
            if ($partnerId <= 0) {
                $errors[] = 'partner_id must be a positive integer.';
            }
        }

        $partnerName = isset($arguments['partner_name']) ? trim((string) $arguments['partner_name']) : '';

        $year = null;
        if (isset($arguments['year']) && $arguments['year'] !== null && $arguments['year'] !== '') {
            $year = (int) $arguments['year'];
            if ($year < 2000 || $year > 2100) {
                $errors[] = 'year must be between 2000 and 2100.';
            }
        }

        $dateStart = $this->parseDate($arguments['date_start'] ?? null, 'date_start', $errors);
        $dateEnd = $this->parseDate($arguments['date_end'] ?? null, 'date_end', $errors);

        $status = strtolower(trim((string) ($arguments['settlement_status'] ?? 'all')));
        if (!in_array($status, self::VALID_STATUSES, true)) {
            $errors[] = 'Invalid settlement_status.';
        }

        $limit = max(1, min(50, (int) ($arguments['limit'] ?? 25)));

        return [
            'valid' => empty($errors),
            'arguments' => [
                'side' => $side,
                'partner_id' => $partnerId,
                'partner_name' => $partnerName,
                'year' => $year,
                'date_start' => $dateStart,
                'date_end' => $dateEnd,
                'settlement_status' => $status,
                'limit' => $limit,
            ],
            'errors' => $errors,
        ];
    }

    public function execute(User $user, array $validatedArguments, array $context = []): array
    {
        $side = $validatedArguments['side'] ?? 'due_alerts';
        $limit = (int) ($validatedArguments['limit'] ?? 25);

        $canSupplier = $this->canAccessSupplier($user);
        $canClient = $this->canAccessClient($user);

        if ($side === 'supplier' && !$canSupplier) {
            return [
                'ok' => false,
                'tool_kind' => 'invoice_settlement_summary',
                'permission_denied' => true,
                'denied_sides' => ['supplier'],
                'error' => 'Permission denied: user lacks supplier invoice or chef accounting permissions.',
            ];
        }

        if ($side === 'client' && !$canClient) {
            return [
                'ok' => false,
                'tool_kind' => 'invoice_settlement_summary',
                'permission_denied' => true,
                'denied_sides' => ['client'],
                'error' => 'Permission denied: user lacks client invoice or chef accounting permissions.',
            ];
        }

        if (!$canSupplier && !$canClient) {
            return [
                'ok' => false,
                'tool_kind' => 'invoice_settlement_summary',
                'permission_denied' => true,
                'denied_sides' => ['supplier', 'client'],
                'error' => 'Permission denied for invoice settlement summaries.',
            ];
        }

        $isChef = $this->rapportService->isChefAccountingUser($user);
        $targetYear = $validatedArguments['year'] ?? (int) date('Y');

        if ($side === 'due_alerts') {
            return $this->executeDueAlerts(
                $canSupplier,
                $canClient,
                $isChef,
                $targetYear,
                $validatedArguments,
                $limit
            );
        }

        $includeSupplier = ($side === 'supplier' || $side === 'both') && $canSupplier;
        $includeClient = ($side === 'client' || $side === 'both') && $canClient;

        $omittedSides = [];
        if ($side === 'both' && !$canSupplier) {
            $omittedSides[] = 'supplier';
        }
        if ($side === 'both' && !$canClient) {
            $omittedSides[] = 'client';
        }

        $tablesReferenced = [];
        $payload = [
            'ok' => true,
            'tool_kind' => 'invoice_settlement_summary',
            'side' => $side,
            'year' => $targetYear,
            'is_chef_accounting' => $isChef,
            'omitted_sides' => $omittedSides,
        ];

        $totalRowCount = 0;
        $anyTruncated = false;

        if ($includeSupplier) {
            $supplierData = $this->buildSideSummary('supplier', $targetYear, $validatedArguments, $limit);
            $payload['supplier'] = $supplierData;
            $totalRowCount += count($supplierData['invoices']);
            $anyTruncated = $anyTruncated || $supplierData['truncated'];
            array_push($tablesReferenced, 'suppliers', 'supplier_invoices', 'supplier_payments', 'supplier_payment_orders', 'rapport_a_nouveaus');
        }

        if ($includeClient) {
            $clientData = $this->buildSideSummary('client', $targetYear, $validatedArguments, $limit);
            $payload['client'] = $clientData;
            $totalRowCount += count($clientData['invoices']);
            $anyTruncated = $anyTruncated || $clientData['truncated'];
            array_push($tablesReferenced, 'clients', 'client_invoices', 'client_payments', 'rapport_a_nouveaus');
        }

        $payload['row_count'] = $totalRowCount;
        $payload['truncated'] = $anyTruncated;
        $payload['tables_referenced'] = array_values(array_unique($tablesReferenced));

        return $payload;
    }

    private function canAccessSupplier(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('supplier_invoices.view')
            || $user->hasPermission('supplier_invoices.settlement')
            || $user->hasPermission('accounting.chef');
    }

    private function canAccessClient(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasPermission('client_invoices.view')
            || $user->hasPermission('client_invoices.settlement')
            || $user->hasPermission('accounting.chef');
    }

    private function executeDueAlerts(
        bool $canSupplier,
        bool $canClient,
        bool $isChef,
        int $targetYear,
        array $args,
        int $limit
    ): array {
        // Compute via InvoiceSettlementService then strictly isolate unauthorized sides
        $alerts = $this->settlementService->getDueAlertsSummary(null);

        $partnerId = $args['partner_id'] ?? null;
        $partnerName = mb_strtolower((string) ($args['partner_name'] ?? ''), 'UTF-8');

        $filterList = static function (array $items) use ($partnerId, $partnerName, $args): array {
            return array_values(array_filter($items, static function (array $item) use ($partnerId, $partnerName, $args): bool {
                if ($partnerId !== null && (int) ($item['partner_id'] ?? 0) !== $partnerId) {
                    return false;
                }
                if ($partnerName !== '' && !str_contains(mb_strtolower((string) ($item['partner_name'] ?? ''), 'UTF-8'), $partnerName)) {
                    return false;
                }
                $d = (string) ($item['date'] ?? '');
                if (!empty($args['year']) && $d !== '' && (int) substr($d, 0, 4) !== (int) $args['year']) {
                    return false;
                }
                if (!empty($args['date_start']) && $d !== '' && $d < $args['date_start']) {
                    return false;
                }
                if (!empty($args['date_end']) && $d !== '' && $d > $args['date_end']) {
                    return false;
                }
                return true;
            }));
        };

        $supplierAlerts = $canSupplier ? $filterList($alerts['supplier_invoices'] ?? []) : [];
        $clientAlerts = $canClient ? $filterList($alerts['client_invoices'] ?? []) : [];

        $supplierOverdue = count(array_filter($supplierAlerts, fn ($i) => ($i['settlement_status'] ?? '') === 'overdue'));
        $supplierDueToday = count(array_filter($supplierAlerts, fn ($i) => ($i['settlement_status'] ?? '') === 'due_today'));
        $supplierRemaining = round(array_sum(array_map(fn ($i) => (float) ($i['remaining_amount'] ?? 0), $supplierAlerts)), 2);

        $clientOverdue = count(array_filter($clientAlerts, fn ($i) => ($i['settlement_status'] ?? '') === 'overdue'));
        $clientDueToday = count(array_filter($clientAlerts, fn ($i) => ($i['settlement_status'] ?? '') === 'due_today'));
        $clientRemaining = round(array_sum(array_map(fn ($i) => (float) ($i['remaining_amount'] ?? 0), $clientAlerts)), 2);

        $compactItem = static fn (array $item): array => [
            'id' => $item['id'],
            'type' => $item['type'],
            'invoice_number' => $item['invoice_number'],
            'date' => $item['date'],
            'effective_due_date' => $item['effective_due_date'],
            'partner_id' => $item['partner_id'],
            'partner_name' => $item['partner_name'],
            'effective_total_amount' => $item['effective_total_amount'],
            'paid_amount' => $item['paid_amount'],
            'remaining_amount' => $item['remaining_amount'],
            'settlement_status' => $item['settlement_status'],
            'days_overdue' => $item['days_overdue'],
            'days_until_due' => $item['days_until_due'],
            'payment_orders_count' => $item['payment_orders_count'] ?? 0,
        ];

        $boundedSupplier = array_map($compactItem, array_slice($supplierAlerts, 0, $limit));
        $boundedClient = array_map($compactItem, array_slice($clientAlerts, 0, $limit));

        $tables = [];
        if ($canSupplier) {
            array_push($tables, 'suppliers', 'supplier_invoices', 'supplier_payments');
        }
        if ($canClient) {
            array_push($tables, 'clients', 'client_invoices', 'client_payments');
        }

        $omitted = [];
        if (!$canSupplier) {
            $omitted[] = 'supplier';
        }
        if (!$canClient) {
            $omitted[] = 'client';
        }

        return [
            'ok' => true,
            'tool_kind' => 'invoice_settlement_summary',
            'side' => 'due_alerts',
            'year' => $targetYear,
            'is_chef_accounting' => $isChef,
            'omitted_sides' => $omitted,
            'summary' => [
                'total_count' => count($supplierAlerts) + count($clientAlerts),
                'supplier_count' => count($supplierAlerts),
                'client_count' => count($clientAlerts),
                'supplier_overdue_count' => $supplierOverdue,
                'supplier_due_today_count' => $supplierDueToday,
                'client_overdue_count' => $clientOverdue,
                'client_due_today_count' => $clientDueToday,
                'supplier_total_remaining' => $supplierRemaining,
                'client_total_remaining' => $clientRemaining,
            ],
            'supplier_invoices' => $boundedSupplier,
            'client_invoices' => $boundedClient,
            'row_count' => count($boundedSupplier) + count($boundedClient),
            'truncated' => count($supplierAlerts) > $limit || count($clientAlerts) > $limit,
            'tables_referenced' => $tables,
        ];
    }

    private function buildSideSummary(string $side, int $targetYear, array $args, int $limit): array
    {
        $isSupplier = $side === 'supplier';
        $partnerModelClass = $isSupplier ? Supplier::class : Client::class;
        $invoiceModelClass = $isSupplier ? SupplierInvoice::class : ClientInvoice::class;
        $partnerFk = $isSupplier ? 'supplier_id' : 'client_id';
        $partnerRel = $isSupplier ? 'supplier' : 'client';
        $rapportType = $isSupplier ? RapportANouveau::PARTNER_SUPPLIER : RapportANouveau::PARTNER_CLIENT;

        $matchedPartners = collect();
        $partnerId = $args['partner_id'] ?? null;
        $partnerName = trim((string) ($args['partner_name'] ?? ''));

        if ($partnerId !== null) {
            $matchedPartners = $partnerModelClass::where('id', $partnerId)->get();
        } elseif ($partnerName !== '') {
            $matchedPartners = $partnerModelClass::where('name', 'like', '%' . $partnerName . '%')->get();
        }

        $partnerFilterIds = null;
        if ($partnerId !== null) {
            $partnerFilterIds = [$partnerId];
        } elseif ($partnerName !== '') {
            $partnerFilterIds = $matchedPartners->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        $query = $invoiceModelClass::with($partnerRel)
            ->select([
                'id',
                'date',
                'due_date',
                'payment_delay_days',
                'tracking_numbers',
                'type_invoice',
                'total_price',
                'subtotal_ht',
                'tax_percentage',
                'tva_amount',
                'total_ttc',
                $partnerFk,
            ]);

        if ($partnerFilterIds !== null) {
            if (empty($partnerFilterIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn($partnerFk, $partnerFilterIds);
            }
        }

        if (!empty($args['year'])) {
            $query->whereYear('date', (int) $args['year']);
        }
        if (!empty($args['date_start'])) {
            $query->whereDate('date', '>=', $args['date_start']);
        }
        if (!empty($args['date_end'])) {
            $query->whereDate('date', '<=', $args['date_end']);
        }

        $invoices = $query->orderByDesc('date')->orderByDesc('id')->get();

        if ($isSupplier) {
            $this->settlementService->enrichSupplierInvoices($invoices);
        } else {
            $this->settlementService->enrichClientInvoices($invoices);
        }

        $statusFilter = $args['settlement_status'] ?? 'all';
        if ($statusFilter !== 'all') {
            $invoices = $invoices->filter(fn ($inv) => $inv->settlement_status === $statusFilter)->values();
        }

        $totalInvoiced = 0.0;
        $totalPaid = 0.0;
        $totalRemaining = 0.0;
        $statusCounts = [
            'overdue' => 0,
            'due_today' => 0,
            'upcoming' => 0,
            'partial' => 0,
            'settled' => 0,
            'no_delay' => 0,
        ];

        foreach ($invoices as $inv) {
            $totalInvoiced += (float) ($inv->effective_total_amount ?? 0);
            $totalPaid += (float) ($inv->paid_amount ?? 0);
            $totalRemaining += (float) ($inv->remaining_amount ?? 0);
            $st = (string) ($inv->settlement_status ?? 'no_delay');
            if (isset($statusCounts[$st])) {
                $statusCounts[$st]++;
            }
        }

        $carryForwardMap = $this->rapportService->getEffectiveCarryForwardMap($rapportType, $targetYear);
        $carryForwardTotal = 0.0;
        if ($partnerFilterIds !== null) {
            foreach ($partnerFilterIds as $pid) {
                $carryForwardTotal += (float) ($carryForwardMap[$pid] ?? 0.0);
            }
        } else {
            $carryForwardTotal = array_sum($carryForwardMap);
        }

        $plafond = null;
        if ($matchedPartners->count() === 1) {
            $partner = $matchedPartners->first();
            $plafond = $isSupplier
                ? $this->plafondService->checkSupplierPlafond($partner)
                : $this->plafondService->checkClientPlafond($partner);
        }

        $sorted = $invoices->sort(function ($a, $b) {
            $prio = static function (string $status): int {
                return match ($status) {
                    'overdue' => 0,
                    'due_today' => 1,
                    'partial' => 2,
                    'upcoming' => 3,
                    'no_delay' => 4,
                    default => 5,
                };
            };
            $cmp = $prio((string) $a->settlement_status) <=> $prio((string) $b->settlement_status);
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($b->days_overdue ?? 0) <=> ($a->days_overdue ?? 0)
                ?: strcmp((string) ($b->date?->toDateString() ?? ''), (string) ($a->date?->toDateString() ?? ''));
        })->values();

        $totalMatches = $sorted->count();
        $bounded = $sorted->take($limit)->map(function ($inv) use ($isSupplier, $partnerFk, $partnerRel): array {
            $partner = $inv->relationLoaded($partnerRel) ? $inv->getRelation($partnerRel) : null;
            $tracking = is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [];
            return [
                'id' => (int) $inv->id,
                'side' => $isSupplier ? 'supplier' : 'client',
                'invoice_number' => !empty($tracking) ? implode(', ', $tracking) : ('#' . $inv->id),
                'date' => $inv->date ? $inv->date->toDateString() : null,
                'effective_due_date' => $inv->effective_due_date,
                'partner_id' => $inv->{$partnerFk} ? (int) $inv->{$partnerFk} : null,
                'partner_name' => $partner?->name ?? '—',
                'type_invoice' => $inv->type_invoice ?: 'local',
                'effective_total_amount' => round((float) $inv->effective_total_amount, 2),
                'paid_amount' => round((float) $inv->paid_amount, 2),
                'remaining_amount' => round((float) $inv->remaining_amount, 2),
                'settlement_status' => $inv->settlement_status,
                'days_overdue' => (int) ($inv->days_overdue ?? 0),
                'days_until_due' => $inv->days_until_due !== null ? (int) $inv->days_until_due : null,
                'payment_orders_count' => (int) ($inv->payment_orders_count ?? 0),
            ];
        })->all();

        $result = [
            'kpis' => [
                'invoices_count' => $totalMatches,
                'total_invoiced' => round($totalInvoiced, 2),
                'total_paid' => round($totalPaid, 2),
                'total_remaining' => round($totalRemaining, 2),
                'carry_forward_year' => $targetYear,
                'carry_forward_total' => round($carryForwardTotal, 2),
                'status_counts' => $statusCounts,
            ],
            'invoices' => $bounded,
            'truncated' => $totalMatches > $limit,
        ];

        if ($plafond !== null) {
            $result['partner_plafond'] = $plafond;
        }

        return $result;
    }

    private function parseDate(mixed $raw, string $field, array &$errors): ?string
    {
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }
        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (Throwable) {
            $errors[] = "{$field} must be a valid date (YYYY-MM-DD).";
            return null;
        }
    }
}
