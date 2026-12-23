<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingValidationException;
use App\Models\AccountingEntry;
use App\Models\AccountingJournal;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\FiscalYearClosing;
use App\Models\RapportANouveau;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic source-based auto-posting, idempotent backfill, opening balance generation,
 * and source completeness inspection for Stage 8B FEC.
 *
 * Non-negotiable rules:
 * - NEVER posts from `Charge` or `SupplierPaymentOrder` (avoids double-counting).
 * - NEVER invents accounts, amounts, tax, or balancing plugs.
 * - Blocks & reports missing/unconfirmed mappings, missing partners, zero/negative amounts,
 *   missing HT/TVA/TTC breakdown, HT + TVA != TTC discrepancies, or unsupported payment types.
 * - Blocks backfill on closed fiscal years (Safeguard #15).
 */
class AccountingAutoPostingService
{
    public function __construct(
        private readonly AccountingReferenceDataService $referenceData,
        private readonly AccountingEntryService $entryService,
    ) {
    }

    /**
     * Check whether a fiscal year is closed for suppliers and/or clients.
     *
     * @return array{is_closed: bool, supplier_closed: bool, client_closed: bool}
     */
    public function isFiscalYearClosed(int $year): array
    {
        $supplierClosed = FiscalYearClosing::query()
            ->where('year', $year)
            ->where('is_closed', true)
            ->exists();

        $clientClosed = ClientFiscalYearClosing::query()
            ->where('year', $year)
            ->where('is_closed', true)
            ->exists();

        return [
            'is_closed' => $supplierClosed || $clientClosed,
            'supplier_closed' => $supplierClosed,
            'client_closed' => $clientClosed,
        ];
    }

    /**
     * Deterministically post a ClientInvoice into the VT journal (idempotent).
     *
     * @return array<string, mixed>
     */
    public function postClientInvoice(ClientInvoice $invoice, ?User $actor = null, bool $dryRun = false): array
    {
        if ($this->entryExistsForSource(AccountingEntry::SOURCE_CLIENT_INVOICE, (int) $invoice->id)) {
            return [
                'status' => 'skipped',
                'reason' => 'already_posted',
                'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                'source_id' => (int) $invoice->id,
            ];
        }

        $validation = $this->validateClientInvoiceSource($invoice);
        if (!$validation['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_INVOICE,
                (int) $invoice->id,
                $validation['code'],
                $validation['message_fr']
            );
        }

        $fiscalYear = $validation['fiscal_year'];
        $entryDate = $validation['entry_date'];
        $htCents = $validation['ht_cents'];
        $tvaCents = $validation['tva_cents'];
        $ttcCents = $validation['ttc_cents'];
        /** @var Client $client */
        $client = $validation['client'];
        $salesMappingKey = $validation['sales_mapping_key'];

        $clientReceivable = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'client_receivable');
        if (!$clientReceivable['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_INVOICE,
                (int) $invoice->id,
                $clientReceivable['blocker_code'],
                $clientReceivable['message_fr']
            );
        }

        $salesAccountRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, $salesMappingKey);
        if (!$salesAccountRes['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_INVOICE,
                (int) $invoice->id,
                $salesAccountRes['blocker_code'],
                $salesAccountRes['message_fr']
            );
        }

        $vatAccount = null;
        if ($tvaCents > 0) {
            $vatRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'vat_collected');
            if (!$vatRes['ok']) {
                return $this->blockedResult(
                    AccountingEntry::SOURCE_CLIENT_INVOICE,
                    (int) $invoice->id,
                    $vatRes['blocker_code'],
                    $vatRes['message_fr']
                );
            }
            $vatAccount = $vatRes['account'];
        }

        if ($dryRun) {
            return [
                'status' => 'created',
                'dry_run' => true,
                'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                'source_id' => (int) $invoice->id,
            ];
        }

        $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
            'client',
            (int) $client->id,
            (string) $client->name,
            $clientReceivable['account']->code
        );

        $docRef = $this->formatDocumentRef($invoice->tracking_numbers, 'FC', (int) $invoice->id);
        $entryLabel = mb_substr("Facture client {$docRef} — {$client->name}", 0, 255);

        $lines = [
            [
                'general_account_code' => $clientReceivable['account']->code,
                'general_account_label' => $clientReceivable['account']->label,
                'auxiliary_account_code' => $auxAccount->code,
                'auxiliary_account_label' => $auxAccount->label,
                'label' => $entryLabel,
                'debit' => AccountingEntryService::fromCents($ttcCents),
                'credit' => '0.00',
            ],
        ];

        if ($htCents > 0) {
            $lines[] = [
                'general_account_code' => $salesAccountRes['account']->code,
                'general_account_label' => $salesAccountRes['account']->label,
                'label' => $entryLabel,
                'debit' => '0.00',
                'credit' => AccountingEntryService::fromCents($htCents),
            ];
        }

        if ($tvaCents > 0 && $vatAccount !== null) {
            $lines[] = [
                'general_account_code' => $vatAccount->code,
                'general_account_label' => $vatAccount->label,
                'label' => mb_substr("TVA facturée {$docRef} — {$client->name}", 0, 255),
                'debit' => '0.00',
                'credit' => AccountingEntryService::fromCents($tvaCents),
            ];
        }

        return DB::transaction(function () use ($invoice, $fiscalYear, $entryDate, $docRef, $entryLabel, $lines, $actor): array {
            if ($this->entryExistsForSource(AccountingEntry::SOURCE_CLIENT_INVOICE, (int) $invoice->id)) {
                return [
                    'status' => 'skipped',
                    'reason' => 'already_posted',
                    'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                    'source_id' => (int) $invoice->id,
                ];
            }

            $entry = $this->entryService->createEntry([
                'journal_code' => AccountingJournal::CODE_VT,
                'fiscal_year' => $fiscalYear,
                'entry_date' => $entryDate,
                'document_ref' => $docRef,
                'document_date' => $entryDate,
                'label' => $entryLabel,
                'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                'source_id' => (int) $invoice->id,
            ], $lines, $actor);

            return [
                'status' => 'created',
                'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                'source_id' => (int) $invoice->id,
                'entry' => $entry,
            ];
        });
    }

    /**
     * Deterministically post a SupplierInvoice into the AC journal (idempotent).
     *
     * @return array<string, mixed>
     */
    public function postSupplierInvoice(SupplierInvoice $invoice, ?User $actor = null, bool $dryRun = false): array
    {
        if ($this->entryExistsForSource(AccountingEntry::SOURCE_SUPPLIER_INVOICE, (int) $invoice->id)) {
            return [
                'status' => 'skipped',
                'reason' => 'already_posted',
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                'source_id' => (int) $invoice->id,
            ];
        }

        $validation = $this->validateSupplierInvoiceSource($invoice);
        if (!$validation['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                (int) $invoice->id,
                $validation['code'],
                $validation['message_fr']
            );
        }

        $fiscalYear = $validation['fiscal_year'];
        $entryDate = $validation['entry_date'];
        $htCents = $validation['ht_cents'];
        $tvaCents = $validation['tva_cents'];
        $ttcCents = $validation['ttc_cents'];
        /** @var Supplier $supplier */
        $supplier = $validation['supplier'];

        $supplierPayable = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'supplier_payable');
        if (!$supplierPayable['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                (int) $invoice->id,
                $supplierPayable['blocker_code'],
                $supplierPayable['message_fr']
            );
        }

        $purchasesRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'purchases_local');
        if (!$purchasesRes['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                (int) $invoice->id,
                $purchasesRes['blocker_code'],
                $purchasesRes['message_fr']
            );
        }

        $vatAccount = null;
        if ($tvaCents > 0) {
            $vatRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'vat_recoverable');
            if (!$vatRes['ok']) {
                return $this->blockedResult(
                    AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                    (int) $invoice->id,
                    $vatRes['blocker_code'],
                    $vatRes['message_fr']
                );
            }
            $vatAccount = $vatRes['account'];
        }

        if ($dryRun) {
            return [
                'status' => 'created',
                'dry_run' => true,
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                'source_id' => (int) $invoice->id,
            ];
        }

        $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
            'supplier',
            (int) $supplier->id,
            (string) $supplier->name,
            $supplierPayable['account']->code
        );

        $docRef = $this->formatDocumentRef($invoice->tracking_numbers, 'FF', (int) $invoice->id);
        $entryLabel = mb_substr("Facture fournisseur {$docRef} — {$supplier->name}", 0, 255);

        $lines = [];
        if ($htCents > 0) {
            $lines[] = [
                'general_account_code' => $purchasesRes['account']->code,
                'general_account_label' => $purchasesRes['account']->label,
                'label' => $entryLabel,
                'debit' => AccountingEntryService::fromCents($htCents),
                'credit' => '0.00',
            ];
        }

        if ($tvaCents > 0 && $vatAccount !== null) {
            $lines[] = [
                'general_account_code' => $vatAccount->code,
                'general_account_label' => $vatAccount->label,
                'label' => mb_substr("TVA récupérable {$docRef} — {$supplier->name}", 0, 255),
                'debit' => AccountingEntryService::fromCents($tvaCents),
                'credit' => '0.00',
            ];
        }

        $lines[] = [
            'general_account_code' => $supplierPayable['account']->code,
            'general_account_label' => $supplierPayable['account']->label,
            'auxiliary_account_code' => $auxAccount->code,
            'auxiliary_account_label' => $auxAccount->label,
            'label' => $entryLabel,
            'debit' => '0.00',
            'credit' => AccountingEntryService::fromCents($ttcCents),
        ];

        return DB::transaction(function () use ($invoice, $fiscalYear, $entryDate, $docRef, $entryLabel, $lines, $actor): array {
            if ($this->entryExistsForSource(AccountingEntry::SOURCE_SUPPLIER_INVOICE, (int) $invoice->id)) {
                return [
                    'status' => 'skipped',
                    'reason' => 'already_posted',
                    'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                    'source_id' => (int) $invoice->id,
                ];
            }

            $entry = $this->entryService->createEntry([
                'journal_code' => AccountingJournal::CODE_AC,
                'fiscal_year' => $fiscalYear,
                'entry_date' => $entryDate,
                'document_ref' => $docRef,
                'document_date' => $entryDate,
                'label' => $entryLabel,
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                'source_id' => (int) $invoice->id,
            ], $lines, $actor);

            return [
                'status' => 'created',
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                'source_id' => (int) $invoice->id,
                'entry' => $entry,
            ];
        });
    }

    /**
     * Deterministically post a ClientPayment into BQ / CA / OD journal (idempotent).
     *
     * @return array<string, mixed>
     */
    public function postClientPayment(ClientPayment $payment, ?User $actor = null, bool $dryRun = false): array
    {
        if ($this->entryExistsForSource(AccountingEntry::SOURCE_CLIENT_PAYMENT, (int) $payment->id)) {
            return [
                'status' => 'skipped',
                'reason' => 'already_posted',
                'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                'source_id' => (int) $payment->id,
            ];
        }

        $validation = $this->validateClientPaymentSource($payment);
        if (!$validation['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_PAYMENT,
                (int) $payment->id,
                $validation['code'],
                $validation['message_fr']
            );
        }

        $fiscalYear = $validation['fiscal_year'];
        $entryDate = $validation['entry_date'];
        $amountCents = $validation['amount_cents'];
        $journalCode = $validation['journal_code'];
        $treasuryMappingKey = $validation['treasury_mapping_key'];
        /** @var Client $client */
        $client = $validation['client'];

        $treasuryRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, $treasuryMappingKey);
        if (!$treasuryRes['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_PAYMENT,
                (int) $payment->id,
                $treasuryRes['blocker_code'],
                $treasuryRes['message_fr']
            );
        }

        $clientReceivable = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'client_receivable');
        if (!$clientReceivable['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_CLIENT_PAYMENT,
                (int) $payment->id,
                $clientReceivable['blocker_code'],
                $clientReceivable['message_fr']
            );
        }

        if ($dryRun) {
            return [
                'status' => 'created',
                'dry_run' => true,
                'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                'source_id' => (int) $payment->id,
            ];
        }

        $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
            'client',
            (int) $client->id,
            (string) $client->name,
            $clientReceivable['account']->code
        );

        $rawRef = trim((string) ($payment->reference ?? ''));
        $docRef = $rawRef !== '' ? mb_substr($rawRef, 0, 255) : "RC-{$payment->id}";
        $entryLabel = mb_substr("Règlement client ({$payment->payment_type}) {$docRef} — {$client->name}", 0, 255);
        $amountStr = AccountingEntryService::fromCents($amountCents);

        $lines = [
            [
                'general_account_code' => $treasuryRes['account']->code,
                'general_account_label' => $treasuryRes['account']->label,
                'label' => $entryLabel,
                'debit' => $amountStr,
                'credit' => '0.00',
            ],
            [
                'general_account_code' => $clientReceivable['account']->code,
                'general_account_label' => $clientReceivable['account']->label,
                'auxiliary_account_code' => $auxAccount->code,
                'auxiliary_account_label' => $auxAccount->label,
                'label' => $entryLabel,
                'debit' => '0.00',
                'credit' => $amountStr,
            ],
        ];

        return DB::transaction(function () use ($payment, $journalCode, $fiscalYear, $entryDate, $docRef, $entryLabel, $lines, $actor): array {
            if ($this->entryExistsForSource(AccountingEntry::SOURCE_CLIENT_PAYMENT, (int) $payment->id)) {
                return [
                    'status' => 'skipped',
                    'reason' => 'already_posted',
                    'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                    'source_id' => (int) $payment->id,
                ];
            }

            $entry = $this->entryService->createEntry([
                'journal_code' => $journalCode,
                'fiscal_year' => $fiscalYear,
                'entry_date' => $entryDate,
                'document_ref' => $docRef,
                'document_date' => $entryDate,
                'label' => $entryLabel,
                'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                'source_id' => (int) $payment->id,
            ], $lines, $actor);

            return [
                'status' => 'created',
                'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                'source_id' => (int) $payment->id,
                'entry' => $entry,
            ];
        });
    }

    /**
     * Deterministically post a SupplierPayment into BQ / CA / OD journal (idempotent).
     *
     * @return array<string, mixed>
     */
    public function postSupplierPayment(SupplierPayment $payment, ?User $actor = null, bool $dryRun = false): array
    {
        if ($this->entryExistsForSource(AccountingEntry::SOURCE_SUPPLIER_PAYMENT, (int) $payment->id)) {
            return [
                'status' => 'skipped',
                'reason' => 'already_posted',
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                'source_id' => (int) $payment->id,
            ];
        }

        $validation = $this->validateSupplierPaymentSource($payment);
        if (!$validation['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                (int) $payment->id,
                $validation['code'],
                $validation['message_fr']
            );
        }

        $fiscalYear = $validation['fiscal_year'];
        $entryDate = $validation['entry_date'];
        $amountCents = $validation['amount_cents'];
        $journalCode = $validation['journal_code'];
        $treasuryMappingKey = $validation['treasury_mapping_key'];
        /** @var Supplier $supplier */
        $supplier = $validation['supplier'];

        $treasuryRes = $this->referenceData->resolveConfirmedAccount($fiscalYear, $treasuryMappingKey);
        if (!$treasuryRes['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                (int) $payment->id,
                $treasuryRes['blocker_code'],
                $treasuryRes['message_fr']
            );
        }

        $supplierPayable = $this->referenceData->resolveConfirmedAccount($fiscalYear, 'supplier_payable');
        if (!$supplierPayable['ok']) {
            return $this->blockedResult(
                AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                (int) $payment->id,
                $supplierPayable['blocker_code'],
                $supplierPayable['message_fr']
            );
        }

        if ($dryRun) {
            return [
                'status' => 'created',
                'dry_run' => true,
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                'source_id' => (int) $payment->id,
            ];
        }

        $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
            'supplier',
            (int) $supplier->id,
            (string) $supplier->name,
            $supplierPayable['account']->code
        );

        $rawRef = trim((string) ($payment->reference ?? ''));
        $docRef = $rawRef !== '' ? mb_substr($rawRef, 0, 255) : "RF-{$payment->id}";
        $entryLabel = mb_substr("Règlement fournisseur ({$payment->payment_type}) {$docRef} — {$supplier->name}", 0, 255);
        $amountStr = AccountingEntryService::fromCents($amountCents);

        $lines = [
            [
                'general_account_code' => $supplierPayable['account']->code,
                'general_account_label' => $supplierPayable['account']->label,
                'auxiliary_account_code' => $auxAccount->code,
                'auxiliary_account_label' => $auxAccount->label,
                'label' => $entryLabel,
                'debit' => $amountStr,
                'credit' => '0.00',
            ],
            [
                'general_account_code' => $treasuryRes['account']->code,
                'general_account_label' => $treasuryRes['account']->label,
                'label' => $entryLabel,
                'debit' => '0.00',
                'credit' => $amountStr,
            ],
        ];

        return DB::transaction(function () use ($payment, $journalCode, $fiscalYear, $entryDate, $docRef, $entryLabel, $lines, $actor): array {
            if ($this->entryExistsForSource(AccountingEntry::SOURCE_SUPPLIER_PAYMENT, (int) $payment->id)) {
                return [
                    'status' => 'skipped',
                    'reason' => 'already_posted',
                    'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                    'source_id' => (int) $payment->id,
                ];
            }

            $entry = $this->entryService->createEntry([
                'journal_code' => $journalCode,
                'fiscal_year' => $fiscalYear,
                'entry_date' => $entryDate,
                'document_ref' => $docRef,
                'document_date' => $entryDate,
                'label' => $entryLabel,
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                'source_id' => (int) $payment->id,
            ], $lines, $actor);

            return [
                'status' => 'created',
                'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                'source_id' => (int) $payment->id,
                'entry' => $entry,
            ];
        });
    }

    /**
     * Generate balanced opening entries (AN journal on YYYY-01-01) from prior closed fiscal year lines
     * (reading per-partner `lines.balance`, NEVER the legacy client closing header `carried_forward`)
     * and configured Rapport à Nouveau entries. Fully idempotent per partner and year.
     *
     * @return array{fiscal_year: int, created_entries: int, skipped_existing: int, blocked_anomalies: int, anomalies: array<int, array<string, mixed>>}
     */
    public function generateOpeningBalances(int $year, ?User $actor = null, bool $dryRun = false): array
    {
        $closed = $this->isFiscalYearClosed($year);
        if ($closed['is_closed']) {
            throw new AccountingValidationException(
                "L'exercice {$year} est clôturé. La génération d'à-nouveaux sur un exercice clôturé est bloquée.",
                [['code' => 'fiscal_year_closed', 'message_fr' => "L'exercice {$year} est clôturé."]]
            );
        }

        $this->referenceData->ensureSeeded($year);

        $prevYear = $year - 1;
        $openingDate = sprintf('%04d-01-01', $year);

        // Gather authoritative supplier balances from closed Y-1 lines + explicit Y RapportANouveau overrides
        $supplierBalances = $this->collectOpeningPartnerBalances('supplier', $year, $prevYear);
        $clientBalances = $this->collectOpeningPartnerBalances('client', $year, $prevYear);

        $created = 0;
        $skipped = 0;
        $anomalies = [];

        if (empty($supplierBalances) && empty($clientBalances)) {
            return [
                'fiscal_year' => $year,
                'created_entries' => 0,
                'skipped_existing' => 0,
                'blocked_anomalies' => 0,
                'anomalies' => [],
            ];
        }

        $openCreditRes = $this->referenceData->resolveConfirmedAccount($year, 'opening_balance_credit');
        $openDebitRes = $this->referenceData->resolveConfirmedAccount($year, 'opening_balance_debit');

        // Process supplier opening balances
        if (!empty($supplierBalances)) {
            $supplierPayableRes = $this->referenceData->resolveConfirmedAccount($year, 'supplier_payable');
            $suppliersById = Supplier::withTrashed()
                ->whereIn('id', array_keys($supplierBalances))
                ->get()
                ->keyBy('id');

            foreach ($supplierBalances as $supplierId => $balanceCents) {
                if ($balanceCents === 0) {
                    continue;
                }

                if ($this->entryExistsForSourceInYear(AccountingEntry::SOURCE_OPENING_SUPPLIER, (int) $supplierId, $year)) {
                    $skipped++;
                    continue;
                }

                if (!$supplierPayableRes['ok']) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_SUPPLIER,
                        'source_id' => (int) $supplierId,
                        'code' => $supplierPayableRes['blocker_code'],
                        'message_fr' => $supplierPayableRes['message_fr'],
                    ];
                    continue;
                }

                $counterpartRes = $balanceCents > 0 ? $openDebitRes : $openCreditRes;
                if (!$counterpartRes['ok']) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_SUPPLIER,
                        'source_id' => (int) $supplierId,
                        'code' => $counterpartRes['blocker_code'],
                        'message_fr' => $counterpartRes['message_fr'],
                    ];
                    continue;
                }

                /** @var Supplier|null $supplier */
                $supplier = $suppliersById->get($supplierId);
                if ($supplier === null) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_SUPPLIER,
                        'source_id' => (int) $supplierId,
                        'code' => 'missing_supplier',
                        'message_fr' => "À-Nouveau fournisseur #{$supplierId} : fournisseur introuvable.",
                    ];
                    continue;
                }

                if ($dryRun) {
                    $created++;
                    continue;
                }

                $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
                    'supplier',
                    (int) $supplier->id,
                    (string) $supplier->name,
                    $supplierPayableRes['account']->code
                );

                $absStr = AccountingEntryService::fromCents(abs($balanceCents));
                $docRef = "AN-{$year}-F{$supplier->id}";
                $label = mb_substr("À-Nouveau {$year} fournisseur — {$supplier->name}", 0, 255);

                if ($balanceCents > 0) {
                    // Positive balance = company owes supplier (Credit 4411, Debit opening counterpart)
                    $lines = [
                        [
                            'general_account_code' => $counterpartRes['account']->code,
                            'general_account_label' => $counterpartRes['account']->label,
                            'label' => $label,
                            'debit' => $absStr,
                            'credit' => '0.00',
                        ],
                        [
                            'general_account_code' => $supplierPayableRes['account']->code,
                            'general_account_label' => $supplierPayableRes['account']->label,
                            'auxiliary_account_code' => $auxAccount->code,
                            'auxiliary_account_label' => $auxAccount->label,
                            'label' => $label,
                            'debit' => '0.00',
                            'credit' => $absStr,
                        ],
                    ];
                } else {
                    // Negative balance = advance/credit owed by supplier (Debit 4411, Credit opening counterpart)
                    $lines = [
                        [
                            'general_account_code' => $supplierPayableRes['account']->code,
                            'general_account_label' => $supplierPayableRes['account']->label,
                            'auxiliary_account_code' => $auxAccount->code,
                            'auxiliary_account_label' => $auxAccount->label,
                            'label' => $label,
                            'debit' => $absStr,
                            'credit' => '0.00',
                        ],
                        [
                            'general_account_code' => $counterpartRes['account']->code,
                            'general_account_label' => $counterpartRes['account']->label,
                            'label' => $label,
                            'debit' => '0.00',
                            'credit' => $absStr,
                        ],
                    ];
                }

                $this->entryService->createEntry([
                    'journal_code' => AccountingJournal::CODE_AN,
                    'fiscal_year' => $year,
                    'entry_date' => $openingDate,
                    'document_ref' => $docRef,
                    'document_date' => $openingDate,
                    'label' => $label,
                    'source_type' => AccountingEntry::SOURCE_OPENING_SUPPLIER,
                    'source_id' => (int) $supplier->id,
                ], $lines, $actor);

                $created++;
            }
        }

        // Process client opening balances
        if (!empty($clientBalances)) {
            $clientReceivableRes = $this->referenceData->resolveConfirmedAccount($year, 'client_receivable');
            $clientsById = Client::withTrashed()
                ->whereIn('id', array_keys($clientBalances))
                ->get()
                ->keyBy('id');

            foreach ($clientBalances as $clientId => $balanceCents) {
                if ($balanceCents === 0) {
                    continue;
                }

                if ($this->entryExistsForSourceInYear(AccountingEntry::SOURCE_OPENING_CLIENT, (int) $clientId, $year)) {
                    $skipped++;
                    continue;
                }

                if (!$clientReceivableRes['ok']) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_CLIENT,
                        'source_id' => (int) $clientId,
                        'code' => $clientReceivableRes['blocker_code'],
                        'message_fr' => $clientReceivableRes['message_fr'],
                    ];
                    continue;
                }

                $counterpartRes = $balanceCents > 0 ? $openCreditRes : $openDebitRes;
                if (!$counterpartRes['ok']) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_CLIENT,
                        'source_id' => (int) $clientId,
                        'code' => $counterpartRes['blocker_code'],
                        'message_fr' => $counterpartRes['message_fr'],
                    ];
                    continue;
                }

                /** @var Client|null $client */
                $client = $clientsById->get($clientId);
                if ($client === null) {
                    $anomalies[] = [
                        'source_type' => AccountingEntry::SOURCE_OPENING_CLIENT,
                        'source_id' => (int) $clientId,
                        'code' => 'missing_client',
                        'message_fr' => "À-Nouveau client #{$clientId} : client introuvable.",
                    ];
                    continue;
                }

                if ($dryRun) {
                    $created++;
                    continue;
                }

                $auxAccount = $this->referenceData->ensureAuxiliaryAccount(
                    'client',
                    (int) $client->id,
                    (string) $client->name,
                    $clientReceivableRes['account']->code
                );

                $absStr = AccountingEntryService::fromCents(abs($balanceCents));
                $docRef = "AN-{$year}-C{$client->id}";
                $label = mb_substr("À-Nouveau {$year} client — {$client->name}", 0, 255);

                if ($balanceCents > 0) {
                    // Positive balance = client owes company (Debit 3421, Credit opening counterpart)
                    $lines = [
                        [
                            'general_account_code' => $clientReceivableRes['account']->code,
                            'general_account_label' => $clientReceivableRes['account']->label,
                            'auxiliary_account_code' => $auxAccount->code,
                            'auxiliary_account_label' => $auxAccount->label,
                            'label' => $label,
                            'debit' => $absStr,
                            'credit' => '0.00',
                        ],
                        [
                            'general_account_code' => $counterpartRes['account']->code,
                            'general_account_label' => $counterpartRes['account']->label,
                            'label' => $label,
                            'debit' => '0.00',
                            'credit' => $absStr,
                        ],
                    ];
                } else {
                    // Negative balance = client advance/overpayment (Credit 3421, Debit opening counterpart)
                    $lines = [
                        [
                            'general_account_code' => $counterpartRes['account']->code,
                            'general_account_label' => $counterpartRes['account']->label,
                            'label' => $label,
                            'debit' => $absStr,
                            'credit' => '0.00',
                        ],
                        [
                            'general_account_code' => $clientReceivableRes['account']->code,
                            'general_account_label' => $clientReceivableRes['account']->label,
                            'auxiliary_account_code' => $auxAccount->code,
                            'auxiliary_account_label' => $auxAccount->label,
                            'label' => $label,
                            'debit' => '0.00',
                            'credit' => $absStr,
                        ],
                    ];
                }

                $this->entryService->createEntry([
                    'journal_code' => AccountingJournal::CODE_AN,
                    'fiscal_year' => $year,
                    'entry_date' => $openingDate,
                    'document_ref' => $docRef,
                    'document_date' => $openingDate,
                    'label' => $label,
                    'source_type' => AccountingEntry::SOURCE_OPENING_CLIENT,
                    'source_id' => (int) $client->id,
                ], $lines, $actor);

                $created++;
            }
        }

        if (!$dryRun && ($actor !== null || $created > 0)) {
            AuditLog::create([
                'user_id' => $actor?->id,
                'user_name' => $actor?->name ?? 'System',
                'auditable_type' => 'AccountingOpeningBalances',
                'auditable_id' => $year,
                'action' => 'generated',
                'old_values' => null,
                'new_values' => [
                    'fiscal_year' => $year,
                    'created_entries' => $created,
                    'skipped_existing' => $skipped,
                    'blocked_anomalies' => count($anomalies),
                ],
                'created_at' => now(),
            ]);
        }

        return [
            'fiscal_year' => $year,
            'dry_run' => $dryRun,
            'created_entries' => $created,
            'skipped_existing' => $skipped,
            'blocked_anomalies' => count($anomalies),
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Idempotently backfill all open-year invoices and payments (and optionally opening balances).
     * Strictly blocks closed fiscal years (Safeguard #15).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function backfillFiscalYear(int $year, ?User $actor = null, array $options = []): array
    {
        $closed = $this->isFiscalYearClosed($year);
        if ($closed['is_closed']) {
            throw new AccountingValidationException(
                "L'exercice {$year} est clôturé. La reprise comptable rétroactive d'un exercice clôturé est bloquée sans procédure dédiée validée par l'expert-comptable.",
                [[
                    'code' => 'fiscal_year_closed',
                    'message_fr' => "L'exercice {$year} est clôturé (fournisseurs : " . ($closed['supplier_closed'] ? 'clôturé' : 'ouvert') . ", clients : " . ($closed['client_closed'] ? 'clôturé' : 'ouvert') . ').',
                ]]
            );
        }

        $this->referenceData->ensureSeeded($year);

        $includeOpening = array_key_exists('include_opening_balances', $options)
            ? (bool) $options['include_opening_balances']
            : true;
        $dryRun = (bool) ($options['dry_run'] ?? false);

        $createdEntries = 0;
        $skippedExisting = 0;
        $openingCreated = 0;
        $anomalies = [];
        $bySource = [
            'client_invoices' => ['created' => 0, 'skipped' => 0, 'blocked' => 0],
            'supplier_invoices' => ['created' => 0, 'skipped' => 0, 'blocked' => 0],
            'client_payments' => ['created' => 0, 'skipped' => 0, 'blocked' => 0],
            'supplier_payments' => ['created' => 0, 'skipped' => 0, 'blocked' => 0],
            'opening_balances' => ['created' => 0, 'skipped' => 0, 'blocked' => 0],
        ];

        if ($includeOpening) {
            $openRes = $this->generateOpeningBalances($year, $actor, $dryRun);
            $openingCreated = (int) $openRes['created_entries'];
            $createdEntries += $openingCreated;
            $skippedExisting += (int) $openRes['skipped_existing'];
            $bySource['opening_balances'] = [
                'created' => $openingCreated,
                'skipped' => (int) $openRes['skipped_existing'],
                'blocked' => (int) $openRes['blocked_anomalies'],
            ];
            foreach ($openRes['anomalies'] as $anom) {
                $anomalies[] = $anom;
            }
        }

        // 1. Client Invoices
        ClientInvoice::query()
            ->whereYear('date', $year)
            ->orderBy('date')
            ->orderBy('id')
            ->chunk(200, function ($invoices) use ($actor, $dryRun, &$createdEntries, &$skippedExisting, &$anomalies, &$bySource): void {
                foreach ($invoices as $invoice) {
                    $res = $this->postClientInvoice($invoice, $actor, $dryRun);
                    if ($res['status'] === 'created') {
                        $createdEntries++;
                        $bySource['client_invoices']['created']++;
                    } elseif ($res['status'] === 'skipped') {
                        $skippedExisting++;
                        $bySource['client_invoices']['skipped']++;
                    } else {
                        $bySource['client_invoices']['blocked']++;
                        $anomalies[] = $this->extractAnomaly($res);
                    }
                }
            });

        // 2. Supplier Invoices
        SupplierInvoice::query()
            ->whereYear('date', $year)
            ->orderBy('date')
            ->orderBy('id')
            ->chunk(200, function ($invoices) use ($actor, $dryRun, &$createdEntries, &$skippedExisting, &$anomalies, &$bySource): void {
                foreach ($invoices as $invoice) {
                    $res = $this->postSupplierInvoice($invoice, $actor, $dryRun);
                    if ($res['status'] === 'created') {
                        $createdEntries++;
                        $bySource['supplier_invoices']['created']++;
                    } elseif ($res['status'] === 'skipped') {
                        $skippedExisting++;
                        $bySource['supplier_invoices']['skipped']++;
                    } else {
                        $bySource['supplier_invoices']['blocked']++;
                        $anomalies[] = $this->extractAnomaly($res);
                    }
                }
            });

        // 3. Client Payments
        ClientPayment::query()
            ->whereYear('date', $year)
            ->orderBy('date')
            ->orderBy('id')
            ->chunk(200, function ($payments) use ($actor, $dryRun, &$createdEntries, &$skippedExisting, &$anomalies, &$bySource): void {
                foreach ($payments as $payment) {
                    $res = $this->postClientPayment($payment, $actor, $dryRun);
                    if ($res['status'] === 'created') {
                        $createdEntries++;
                        $bySource['client_payments']['created']++;
                    } elseif ($res['status'] === 'skipped') {
                        $skippedExisting++;
                        $bySource['client_payments']['skipped']++;
                    } else {
                        $bySource['client_payments']['blocked']++;
                        $anomalies[] = $this->extractAnomaly($res);
                    }
                }
            });

        // 4. Supplier Payments
        SupplierPayment::query()
            ->whereYear('date', $year)
            ->orderBy('date')
            ->orderBy('id')
            ->chunk(200, function ($payments) use ($actor, $dryRun, &$createdEntries, &$skippedExisting, &$anomalies, &$bySource): void {
                foreach ($payments as $payment) {
                    $res = $this->postSupplierPayment($payment, $actor, $dryRun);
                    if ($res['status'] === 'created') {
                        $createdEntries++;
                        $bySource['supplier_payments']['created']++;
                    } elseif ($res['status'] === 'skipped') {
                        $skippedExisting++;
                        $bySource['supplier_payments']['skipped']++;
                    } else {
                        $bySource['supplier_payments']['blocked']++;
                        $anomalies[] = $this->extractAnomaly($res);
                    }
                }
            });

        if (!$dryRun) {
            AuditLog::create([
                'user_id' => $actor?->id,
                'user_name' => $actor?->name ?? 'System',
                'auditable_type' => 'AccountingBackfill',
                'auditable_id' => $year,
                'action' => 'backfill',
                'old_values' => null,
                'new_values' => [
                    'fiscal_year' => $year,
                    'created_entries' => $createdEntries,
                    'skipped_existing' => $skippedExisting,
                    'blocked_anomalies' => count($anomalies),
                    'opening_entries_created' => $openingCreated,
                ],
                'created_at' => now(),
            ]);
        }

        return [
            'fiscal_year' => $year,
            'dry_run' => $dryRun,
            'created_entries' => $createdEntries,
            'skipped_existing' => $skippedExisting,
            'blocked_anomalies' => count($anomalies),
            'opening_entries_created' => $openingCreated,
            'by_source' => $bySource,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Read-only inspection of all source documents in a fiscal year for the FEC completeness gate.
     *
     * @return array{unposted_count: int, unposted_samples: array<int, array<string, mixed>>, anomalies: array<int, array<string, mixed>>, required_conditional_mappings: array<int, string>}
     */
    public function inspectFiscalYearSources(int $year): array
    {
        $postedMap = [];
        $postedRows = DB::table('accounting_entries')
            ->where('fiscal_year', $year)
            ->whereNotNull('source_type')
            ->whereNotNull('source_id')
            ->select('source_type', 'source_id')
            ->distinct()
            ->get();

        foreach ($postedRows as $r) {
            $postedMap[$r->source_type . ':' . (int) $r->source_id] = true;
        }

        $unpostedCount = 0;
        $unpostedSamples = [];
        $anomalies = [];
        $requiredConditionalMappings = [];

        // Client invoices
        ClientInvoice::query()
            ->whereYear('date', $year)
            ->orderBy('id')
            ->chunk(300, function ($rows) use (&$postedMap, &$unpostedCount, &$unpostedSamples, &$anomalies, &$requiredConditionalMappings): void {
                foreach ($rows as $inv) {
                    if ($inv->type_invoice === 'export') {
                        $requiredConditionalMappings['sales_export'] = true;
                    }
                    $key = AccountingEntry::SOURCE_CLIENT_INVOICE . ':' . (int) $inv->id;
                    if (isset($postedMap[$key])) {
                        continue;
                    }
                    $val = $this->validateClientInvoiceSource($inv);
                    if (!$val['ok']) {
                        $anomalies[] = [
                            'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                            'source_id' => (int) $inv->id,
                            'code' => $val['code'],
                            'message_fr' => $val['message_fr'],
                        ];
                    } else {
                        $unpostedCount++;
                        if (count($unpostedSamples) < 25) {
                            $unpostedSamples[] = [
                                'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
                                'source_id' => (int) $inv->id,
                                'date' => $val['entry_date'],
                            ];
                        }
                    }
                }
            });

        // Supplier invoices
        SupplierInvoice::query()
            ->whereYear('date', $year)
            ->orderBy('id')
            ->chunk(300, function ($rows) use (&$postedMap, &$unpostedCount, &$unpostedSamples, &$anomalies): void {
                foreach ($rows as $inv) {
                    $key = AccountingEntry::SOURCE_SUPPLIER_INVOICE . ':' . (int) $inv->id;
                    if (isset($postedMap[$key])) {
                        continue;
                    }
                    $val = $this->validateSupplierInvoiceSource($inv);
                    if (!$val['ok']) {
                        $anomalies[] = [
                            'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                            'source_id' => (int) $inv->id,
                            'code' => $val['code'],
                            'message_fr' => $val['message_fr'],
                        ];
                    } else {
                        $unpostedCount++;
                        if (count($unpostedSamples) < 25) {
                            $unpostedSamples[] = [
                                'source_type' => AccountingEntry::SOURCE_SUPPLIER_INVOICE,
                                'source_id' => (int) $inv->id,
                                'date' => $val['entry_date'],
                            ];
                        }
                    }
                }
            });

        // Client payments
        ClientPayment::query()
            ->whereYear('date', $year)
            ->orderBy('id')
            ->chunk(300, function ($rows) use (&$postedMap, &$unpostedCount, &$unpostedSamples, &$anomalies, &$requiredConditionalMappings): void {
                foreach ($rows as $pay) {
                    if ($pay->payment_type === 'bill_of_exchange') {
                        $requiredConditionalMappings['client_bill_of_exchange'] = true;
                    } elseif ($pay->payment_type === 'offset') {
                        $requiredConditionalMappings['payment_offset'] = true;
                    }
                    $key = AccountingEntry::SOURCE_CLIENT_PAYMENT . ':' . (int) $pay->id;
                    if (isset($postedMap[$key])) {
                        continue;
                    }
                    $val = $this->validateClientPaymentSource($pay);
                    if (!$val['ok']) {
                        $anomalies[] = [
                            'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                            'source_id' => (int) $pay->id,
                            'code' => $val['code'],
                            'message_fr' => $val['message_fr'],
                        ];
                    } else {
                        $unpostedCount++;
                        if (count($unpostedSamples) < 25) {
                            $unpostedSamples[] = [
                                'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
                                'source_id' => (int) $pay->id,
                                'date' => $val['entry_date'],
                            ];
                        }
                    }
                }
            });

        // Supplier payments
        SupplierPayment::query()
            ->whereYear('date', $year)
            ->orderBy('id')
            ->chunk(300, function ($rows) use (&$postedMap, &$unpostedCount, &$unpostedSamples, &$anomalies, &$requiredConditionalMappings): void {
                foreach ($rows as $pay) {
                    if ($pay->payment_type === 'bill_of_exchange') {
                        $requiredConditionalMappings['supplier_bill_of_exchange'] = true;
                    } elseif ($pay->payment_type === 'offset') {
                        $requiredConditionalMappings['payment_offset'] = true;
                    }
                    $key = AccountingEntry::SOURCE_SUPPLIER_PAYMENT . ':' . (int) $pay->id;
                    if (isset($postedMap[$key])) {
                        continue;
                    }
                    $val = $this->validateSupplierPaymentSource($pay);
                    if (!$val['ok']) {
                        $anomalies[] = [
                            'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                            'source_id' => (int) $pay->id,
                            'code' => $val['code'],
                            'message_fr' => $val['message_fr'],
                        ];
                    } else {
                        $unpostedCount++;
                        if (count($unpostedSamples) < 25) {
                            $unpostedSamples[] = [
                                'source_type' => AccountingEntry::SOURCE_SUPPLIER_PAYMENT,
                                'source_id' => (int) $pay->id,
                                'date' => $val['entry_date'],
                            ];
                        }
                    }
                }
            });

        return [
            'unposted_count' => $unpostedCount,
            'unposted_samples' => $unpostedSamples,
            'anomalies' => $anomalies,
            'required_conditional_mappings' => array_keys($requiredConditionalMappings),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateClientInvoiceSource(ClientInvoice $invoice): array
    {
        if ($invoice->date === null) {
            return [
                'ok' => false,
                'code' => 'missing_date',
                'message_fr' => "Facture client #{$invoice->id} : date manquante.",
            ];
        }

        if (empty($invoice->client_id)) {
            return [
                'ok' => false,
                'code' => 'missing_client',
                'message_fr' => "Facture client #{$invoice->id} : aucun client associé (client_id manquant) — impossible de déterminer le compte auxiliaire.",
            ];
        }

        $client = Client::withTrashed()->find((int) $invoice->client_id);
        if ($client === null) {
            return [
                'ok' => false,
                'code' => 'missing_client',
                'message_fr' => "Facture client #{$invoice->id} : client #{$invoice->client_id} introuvable.",
            ];
        }

        // Guard against unsupported non-MAD currencies if column exists in attributes
        $attrs = $invoice->getAttributes();
        if (array_key_exists('currency', $attrs) && !empty($attrs['currency']) && strtoupper(trim((string) $attrs['currency'])) !== 'MAD') {
            return [
                'ok' => false,
                'code' => 'unsupported_currency',
                'message_fr' => "Facture client #{$invoice->id} : devise étrangère ({$attrs['currency']}) sans taux de change — écriture automatique bloquée.",
            ];
        }

        if ($invoice->subtotal_ht === null || $invoice->total_ttc === null || $invoice->tva_amount === null) {
            return [
                'ok' => false,
                'code' => 'missing_tax_breakdown',
                'message_fr' => "Facture client #{$invoice->id} : ventilation HT/TVA/TTC incomplète (subtotal_ht, tva_amount ou total_ttc manquant).",
            ];
        }

        $htCents = AccountingEntryService::toCents($invoice->subtotal_ht);
        $tvaCents = AccountingEntryService::toCents($invoice->tva_amount);
        $ttcCents = AccountingEntryService::toCents($invoice->total_ttc);

        if ($htCents < 0 || $tvaCents < 0 || $ttcCents < 0) {
            return [
                'ok' => false,
                'code' => 'negative_or_credit_note',
                'message_fr' => "Facture client #{$invoice->id} : montant négatif ou avoir détecté — saisie comptable manuelle requise.",
            ];
        }

        if ($ttcCents === 0) {
            return [
                'ok' => false,
                'code' => 'zero_amount',
                'message_fr' => "Facture client #{$invoice->id} : montant TTC nul (0,00 MAD).",
            ];
        }

        if (($htCents + $tvaCents) !== $ttcCents) {
            return [
                'ok' => false,
                'code' => 'source_discrepancy',
                'message_fr' => "Facture client #{$invoice->id} : incohérence source (HT " . AccountingEntryService::fromCents($htCents) . ' + TVA ' . AccountingEntryService::fromCents($tvaCents) . ' ≠ TTC ' . AccountingEntryService::fromCents($ttcCents) . ').',
            ];
        }

        $entryDate = $invoice->date instanceof Carbon
            ? $invoice->date->toDateString()
            : Carbon::parse((string) $invoice->date)->toDateString();

        return [
            'ok' => true,
            'fiscal_year' => (int) substr($entryDate, 0, 4),
            'entry_date' => $entryDate,
            'ht_cents' => $htCents,
            'tva_cents' => $tvaCents,
            'ttc_cents' => $ttcCents,
            'client' => $client,
            'sales_mapping_key' => $invoice->type_invoice === 'export' ? 'sales_export' : 'sales_local',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSupplierInvoiceSource(SupplierInvoice $invoice): array
    {
        if ($invoice->date === null) {
            return [
                'ok' => false,
                'code' => 'missing_date',
                'message_fr' => "Facture fournisseur #{$invoice->id} : date manquante.",
            ];
        }

        if (empty($invoice->supplier_id)) {
            return [
                'ok' => false,
                'code' => 'missing_supplier',
                'message_fr' => "Facture fournisseur #{$invoice->id} : aucun fournisseur associé (supplier_id manquant) — impossible de déterminer le compte auxiliaire.",
            ];
        }

        $supplier = Supplier::withTrashed()->find((int) $invoice->supplier_id);
        if ($supplier === null) {
            return [
                'ok' => false,
                'code' => 'missing_supplier',
                'message_fr' => "Facture fournisseur #{$invoice->id} : fournisseur #{$invoice->supplier_id} introuvable.",
            ];
        }

        if ($invoice->subtotal_ht === null || $invoice->total_ttc === null || $invoice->tva_amount === null) {
            return [
                'ok' => false,
                'code' => 'missing_tax_breakdown',
                'message_fr' => "Facture fournisseur #{$invoice->id} : ventilation HT/TVA/TTC incomplète (subtotal_ht, tva_amount ou total_ttc manquant).",
            ];
        }

        $htCents = AccountingEntryService::toCents($invoice->subtotal_ht);
        $tvaCents = AccountingEntryService::toCents($invoice->tva_amount);
        $ttcCents = AccountingEntryService::toCents($invoice->total_ttc);

        if ($htCents < 0 || $tvaCents < 0 || $ttcCents < 0) {
            return [
                'ok' => false,
                'code' => 'negative_or_credit_note',
                'message_fr' => "Facture fournisseur #{$invoice->id} : montant négatif ou avoir détecté — saisie comptable manuelle requise.",
            ];
        }

        if ($ttcCents === 0) {
            return [
                'ok' => false,
                'code' => 'zero_amount',
                'message_fr' => "Facture fournisseur #{$invoice->id} : montant TTC nul (0,00 MAD).",
            ];
        }

        if (($htCents + $tvaCents) !== $ttcCents) {
            return [
                'ok' => false,
                'code' => 'source_discrepancy',
                'message_fr' => "Facture fournisseur #{$invoice->id} : incohérence source (HT " . AccountingEntryService::fromCents($htCents) . ' + TVA ' . AccountingEntryService::fromCents($tvaCents) . ' ≠ TTC ' . AccountingEntryService::fromCents($ttcCents) . ').',
            ];
        }

        $entryDate = $invoice->date instanceof Carbon
            ? $invoice->date->toDateString()
            : Carbon::parse((string) $invoice->date)->toDateString();

        return [
            'ok' => true,
            'fiscal_year' => (int) substr($entryDate, 0, 4),
            'entry_date' => $entryDate,
            'ht_cents' => $htCents,
            'tva_cents' => $tvaCents,
            'ttc_cents' => $ttcCents,
            'supplier' => $supplier,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateClientPaymentSource(ClientPayment $payment): array
    {
        if ($payment->date === null) {
            return [
                'ok' => false,
                'code' => 'missing_date',
                'message_fr' => "Règlement client #{$payment->id} : date manquante.",
            ];
        }

        if (empty($payment->client_id)) {
            return [
                'ok' => false,
                'code' => 'missing_client',
                'message_fr' => "Règlement client #{$payment->id} : aucun client associé.",
            ];
        }

        $client = Client::withTrashed()->find((int) $payment->client_id);
        if ($client === null) {
            return [
                'ok' => false,
                'code' => 'missing_client',
                'message_fr' => "Règlement client #{$payment->id} : client #{$payment->client_id} introuvable.",
            ];
        }

        $amountCents = AccountingEntryService::toCents($payment->amount);
        if ($amountCents <= 0) {
            return [
                'ok' => false,
                'code' => 'invalid_payment_amount',
                'message_fr' => "Règlement client #{$payment->id} : le montant doit être strictement positif.",
            ];
        }

        $route = $this->resolvePaymentRouting((string) $payment->payment_type, 'client');
        if ($route === null) {
            return [
                'ok' => false,
                'code' => 'unsupported_payment_type',
                'message_fr' => "Règlement client #{$payment->id} : mode de règlement non pris en charge (« {$payment->payment_type} »).",
            ];
        }

        $entryDate = $payment->date instanceof Carbon
            ? $payment->date->toDateString()
            : Carbon::parse((string) $payment->date)->toDateString();

        return [
            'ok' => true,
            'fiscal_year' => (int) substr($entryDate, 0, 4),
            'entry_date' => $entryDate,
            'amount_cents' => $amountCents,
            'journal_code' => $route['journal_code'],
            'treasury_mapping_key' => $route['mapping_key'],
            'client' => $client,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSupplierPaymentSource(SupplierPayment $payment): array
    {
        if ($payment->date === null) {
            return [
                'ok' => false,
                'code' => 'missing_date',
                'message_fr' => "Règlement fournisseur #{$payment->id} : date manquante.",
            ];
        }

        if (empty($payment->supplier_id)) {
            return [
                'ok' => false,
                'code' => 'missing_supplier',
                'message_fr' => "Règlement fournisseur #{$payment->id} : aucun fournisseur associé.",
            ];
        }

        $supplier = Supplier::withTrashed()->find((int) $payment->supplier_id);
        if ($supplier === null) {
            return [
                'ok' => false,
                'code' => 'missing_supplier',
                'message_fr' => "Règlement fournisseur #{$payment->id} : fournisseur #{$payment->supplier_id} introuvable.",
            ];
        }

        $amountCents = AccountingEntryService::toCents($payment->amount);
        if ($amountCents <= 0) {
            return [
                'ok' => false,
                'code' => 'invalid_payment_amount',
                'message_fr' => "Règlement fournisseur #{$payment->id} : le montant doit être strictement positif.",
            ];
        }

        $route = $this->resolvePaymentRouting((string) $payment->payment_type, 'supplier');
        if ($route === null) {
            return [
                'ok' => false,
                'code' => 'unsupported_payment_type',
                'message_fr' => "Règlement fournisseur #{$payment->id} : mode de règlement non pris en charge (« {$payment->payment_type} »).",
            ];
        }

        $entryDate = $payment->date instanceof Carbon
            ? $payment->date->toDateString()
            : Carbon::parse((string) $payment->date)->toDateString();

        return [
            'ok' => true,
            'fiscal_year' => (int) substr($entryDate, 0, 4),
            'entry_date' => $entryDate,
            'amount_cents' => $amountCents,
            'journal_code' => $route['journal_code'],
            'treasury_mapping_key' => $route['mapping_key'],
            'supplier' => $supplier,
        ];
    }

    /**
     * @return array{journal_code: string, mapping_key: string}|null
     */
    private function resolvePaymentRouting(string $paymentType, string $party): ?array
    {
        return match (strtolower(trim($paymentType))) {
            'cash' => ['journal_code' => AccountingJournal::CODE_CA, 'mapping_key' => 'cash'],
            'bank_transfer', 'check' => ['journal_code' => AccountingJournal::CODE_BQ, 'mapping_key' => 'bank'],
            'bill_of_exchange' => [
                'journal_code' => AccountingJournal::CODE_OD,
                'mapping_key' => $party === 'client' ? 'client_bill_of_exchange' : 'supplier_bill_of_exchange',
            ],
            'offset' => ['journal_code' => AccountingJournal::CODE_OD, 'mapping_key' => 'payment_offset'],
            default => null,
        };
    }

    /**
     * Collect deterministic per-partner opening balances (in integer cents) for $year
     * from closed Y-1 closing lines (`lines.balance`, NEVER header `carried_forward`)
     * plus explicit RapportANouveau configurations for $year.
     *
     * @return array<int, int> [partner_id => cents]
     */
    private function collectOpeningPartnerBalances(string $partnerType, int $year, int $prevYear): array
    {
        $balances = [];

        if ($partnerType === 'supplier') {
            $prevClosing = FiscalYearClosing::query()
                ->where('year', $prevYear)
                ->where('is_closed', true)
                ->with('lines')
                ->first();

            if ($prevClosing !== null) {
                foreach ($prevClosing->lines as $line) {
                    $pid = (int) $line->supplier_id;
                    if ($pid > 0) {
                        $balances[$pid] = AccountingEntryService::toCents($line->balance);
                    }
                }
            }
        } else {
            $prevClosing = ClientFiscalYearClosing::query()
                ->where('year', $prevYear)
                ->where('is_closed', true)
                ->with('lines')
                ->first();

            if ($prevClosing !== null) {
                foreach ($prevClosing->lines as $line) {
                    $pid = (int) $line->client_id;
                    if ($pid > 0) {
                        $balances[$pid] = AccountingEntryService::toCents($line->balance);
                    }
                }
            }
        }

        // Honor explicit accountant-configured Rapport à Nouveau rows for $year
        $rans = RapportANouveau::query()
            ->where('partner_type', $partnerType)
            ->where('year', $year)
            ->get();

        foreach ($rans as $ran) {
            $pid = (int) $ran->partner_id;
            if ($pid <= 0) {
                continue;
            }
            if ($ran->mode === RapportANouveau::MODE_MANUAL && $ran->manual_amount !== null) {
                $balances[$pid] = AccountingEntryService::toCents($ran->manual_amount);
            } elseif (!array_key_exists($pid, $balances)) {
                $balances[$pid] = AccountingEntryService::toCents($ran->effective_amount);
            }
        }

        // Drop zero balances
        return array_filter($balances, fn (int $cents) => $cents !== 0);
    }

    private function entryExistsForSource(string $sourceType, int $sourceId): bool
    {
        return AccountingEntry::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->exists();
    }

    private function entryExistsForSourceInYear(string $sourceType, int $sourceId, int $fiscalYear): bool
    {
        return AccountingEntry::query()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->where('fiscal_year', $fiscalYear)
            ->exists();
    }

    private function formatDocumentRef(mixed $trackingNumbers, string $fallbackPrefix, int $id): string
    {
        $refs = [];
        if (is_array($trackingNumbers)) {
            foreach ($trackingNumbers as $item) {
                $s = trim((string) $item);
                if ($s !== '') {
                    $refs[] = $s;
                }
            }
        } elseif (is_string($trackingNumbers) && trim($trackingNumbers) !== '') {
            $decoded = json_decode($trackingNumbers, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    $s = trim((string) $item);
                    if ($s !== '') {
                        $refs[] = $s;
                    }
                }
            } else {
                $refs[] = trim($trackingNumbers);
            }
        }

        if (empty($refs)) {
            return "{$fallbackPrefix}-{$id}";
        }

        $joined = implode(', ', $refs);
        if (mb_strlen($joined) <= 255) {
            return $joined;
        }

        $kept = [];
        $len = 0;
        $total = count($refs);
        foreach ($refs as $idx => $ref) {
            $addition = ($idx === 0 ? '' : ', ') . $ref;
            if ($len + mb_strlen($addition) > 235) {
                break;
            }
            $kept[] = $ref;
            $len += mb_strlen($addition);
        }

        $remaining = $total - count($kept);
        if (empty($kept)) {
            return mb_substr($refs[0], 0, 240) . ($total > 1 ? ' (+' . ($total - 1) . ')' : '');
        }

        return implode(', ', $kept) . " (+{$remaining})";
    }

    /**
     * @return array<string, mixed>
     */
    private function blockedResult(string $sourceType, int $sourceId, string $code, string $messageFr): array
    {
        return [
            'status' => 'blocked',
            'code' => $code,
            'message_fr' => $messageFr,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
        ];
    }

    /**
     * @param array<string, mixed> $res
     * @return array<string, mixed>
     */
    private function extractAnomaly(array $res): array
    {
        return [
            'source_type' => $res['source_type'] ?? '',
            'source_id' => $res['source_id'] ?? 0,
            'code' => $res['code'] ?? 'unknown',
            'message_fr' => $res['message_fr'] ?? 'Anomalie comptable détectée.',
        ];
    }
}
