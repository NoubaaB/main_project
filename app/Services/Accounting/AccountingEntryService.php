<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingValidationException;
use App\Models\AccountingAccount;
use App\Models\AccountingEntry;
use App\Models\AccountingEntrySequence;
use App\Models\AccountingJournal;
use App\Models\AuditLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Core transactional accounting ledger service.
 *
 * Enforces:
 * - Exact debit == credit balance in integer cents (zero fabricated plug lines).
 * - Concurrency-safe continuous sequential entry_number per fiscal year (no gaps/duplicates).
 * - Mandatory supporting document link (source_type/source_id/document_ref/document_date)
 *   or mandatory free-text justification on Manual OD / Reversal (extourne) entries.
 * - Validated immutability and reversal (extourne) workflow with AuditLog tracking.
 */
class AccountingEntryService
{
    /**
     * Exact decimal-to-integer-cents converter (avoids IEEE-754 float rounding drift).
     */
    public static function toCents(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        if (is_int($amount)) {
            return $amount * 100;
        }

        $str = trim((string) $amount);
        if ($str === '') {
            return 0;
        }

        $str = str_replace([' ', ','], ['', '.'], $str);
        if (!is_numeric($str)) {
            return 0;
        }

        $negative = str_starts_with($str, '-');
        $unsigned = ltrim($str, '+-');

        // Format safely to 2 decimal places using bcmath when available or exact rounding
        if (function_exists('bcmul')) {
            $scaled = bcmul($unsigned, '100', 4);
            $parts = explode('.', $scaled, 2);
            $whole = (int) $parts[0];
            $frac = isset($parts[1]) ? (float) ('0.' . $parts[1]) : 0.0;
            $cents = $frac >= 0.5 ? $whole + 1 : $whole;
        } else {
            $cents = (int) round(((float) $unsigned) * 100);
        }

        return $negative ? -$cents : $cents;
    }

    /**
     * Exact integer-cents-to-decimal string formatter ('1234.56').
     */
    public static function fromCents(int $cents): string
    {
        $negative = $cents < 0;
        $abs = abs($cents);
        $whole = intdiv($abs, 100);
        $rem = $abs % 100;

        return ($negative ? '-' : '') . $whole . '.' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Create a complete, balanced, transaction-locked accounting entry (N lines sharing 1 entry_number).
     *
     * @param array<string, mixed> $header
     * @param array<int, array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    public function createEntry(array $header, array $lines, ?User $actor = null): array
    {
        $blockers = [];

        if (count($lines) < 2) {
            throw new AccountingValidationException(
                'Une écriture comptable doit comporter au moins 2 lignes équilibrées.',
                [['code' => 'insufficient_lines', 'message_fr' => 'Au moins 2 lignes comptables sont obligatoires.']]
            );
        }

        // Resolve journal
        $journal = null;
        if (!empty($header['journal_id'])) {
            $journal = AccountingJournal::query()->where('id', (int) $header['journal_id'])->where('is_active', true)->first();
        } elseif (!empty($header['journal_code'])) {
            $journal = AccountingJournal::query()
                ->where('code', strtoupper(trim((string) $header['journal_code'])))
                ->where('is_active', true)
                ->first();
        }
        if ($journal === null) {
            $blockers[] = [
                'code' => 'invalid_journal',
                'message_fr' => 'Journal comptable introuvable ou inactif.',
            ];
        }

        // Parse & validate entry_date + fiscal_year
        $entryDate = null;
        try {
            if (empty($header['entry_date'])) {
                throw new \InvalidArgumentException('empty');
            }
            $entryDate = Carbon::parse((string) $header['entry_date'])->toDateString();
        } catch (\Throwable) {
            $blockers[] = [
                'code' => 'invalid_entry_date',
                'message_fr' => "Date d'écriture invalide ou manquante.",
            ];
        }

        $derivedYear = $entryDate !== null ? (int) substr($entryDate, 0, 4) : null;
        $fiscalYear = isset($header['fiscal_year']) && $header['fiscal_year'] !== ''
            ? (int) $header['fiscal_year']
            : $derivedYear;

        if ($fiscalYear === null || $fiscalYear < 2000 || $fiscalYear > 2100) {
            $blockers[] = [
                'code' => 'invalid_fiscal_year',
                'message_fr' => 'Exercice comptable invalide.',
            ];
        } elseif ($derivedYear !== null && $fiscalYear !== $derivedYear) {
            $blockers[] = [
                'code' => 'fiscal_year_date_mismatch',
                'message_fr' => "La date d'écriture ({$entryDate}) ne correspond pas à l'exercice {$fiscalYear}.",
            ];
        }

        $sourceType = isset($header['source_type']) && trim((string) $header['source_type']) !== ''
            ? trim((string) $header['source_type'])
            : null;
        $sourceId = isset($header['source_id']) && $header['source_id'] !== '' && $header['source_id'] !== null
            ? (int) $header['source_id']
            : null;
        $documentRef = isset($header['document_ref']) ? trim((string) $header['document_ref']) : '';
        $documentDate = null;
        if (!empty($header['document_date'])) {
            try {
                $documentDate = Carbon::parse((string) $header['document_date'])->toDateString();
            } catch (\Throwable) {
                $blockers[] = [
                    'code' => 'invalid_document_date',
                    'message_fr' => 'Date de pièce justificative invalide.',
                ];
            }
        }
        $justification = isset($header['justification']) ? trim((string) $header['justification']) : '';
        $isManualOdOrReversal = in_array($sourceType, [AccountingEntry::SOURCE_MANUAL_OD, AccountingEntry::SOURCE_REVERSAL], true);

        if ($isManualOdOrReversal) {
            if ($journal !== null && $journal->code !== AccountingJournal::CODE_OD) {
                $blockers[] = [
                    'code' => 'od_journal_required',
                    'message_fr' => "Les écritures manuelles et d'extourne doivent être enregistrées dans le journal OD.",
                ];
            }
            if (mb_strlen($justification) < 5) {
                $blockers[] = [
                    'code' => 'missing_justification',
                    'message_fr' => "Une justification écrite (au moins 5 caractères) est obligatoire pour toute écriture OD manuelle ou d'extourne.",
                ];
            }
            if ($documentDate === null && $entryDate !== null) {
                $documentDate = $entryDate;
            }
        } else {
            if ($sourceType === null || $sourceId === null || $sourceId <= 0) {
                $blockers[] = [
                    'code' => 'missing_source_link',
                    'message_fr' => 'Toute écriture non-OD doit être liée à sa pièce source (source_type et source_id).',
                ];
            }
            if ($documentRef === '') {
                $blockers[] = [
                    'code' => 'missing_document_ref',
                    'message_fr' => 'Référence de pièce justificative (PieceRef) obligatoire.',
                ];
            }
            if ($documentDate === null) {
                $blockers[] = [
                    'code' => 'missing_document_date',
                    'message_fr' => 'Date de pièce justificative (PieceDate) obligatoire.',
                ];
            }
        }

        // Pre-validate every line & resolve active general accounts
        $accountCodes = [];
        foreach ($lines as $line) {
            $code = trim((string) ($line['general_account_code'] ?? ''));
            if ($code !== '') {
                $accountCodes[] = $code;
            }
        }
        $accountsByCode = AccountingAccount::query()
            ->whereIn('code', array_values(array_unique($accountCodes)))
            ->where('is_active', true)
            ->get()
            ->keyBy('code');

        $preparedLines = [];
        $totalDebitCents = 0;
        $totalCreditCents = 0;
        $defaultLabel = isset($header['label']) ? trim((string) $header['label']) : '';

        foreach (array_values($lines) as $idx => $line) {
            $lineNo = $idx + 1;
            $code = trim((string) ($line['general_account_code'] ?? ''));
            /** @var AccountingAccount|null $account */
            $account = $code !== '' ? $accountsByCode->get($code) : null;

            if ($account === null || $account->is_auxiliary) {
                $blockers[] = [
                    'code' => 'invalid_general_account',
                    'message_fr' => "Ligne {$lineNo} : le compte général CGNC « {$code} » est introuvable ou inactif.",
                ];
            }

            $debitCents = self::toCents($line['debit'] ?? 0);
            $creditCents = self::toCents($line['credit'] ?? 0);

            if ($debitCents < 0 || $creditCents < 0) {
                $blockers[] = [
                    'code' => 'negative_line_amount',
                    'message_fr' => "Ligne {$lineNo} : les montants débit et crédit ne peuvent pas être négatifs.",
                ];
            } elseif ($debitCents > 0 && $creditCents > 0) {
                $blockers[] = [
                    'code' => 'both_debit_and_credit',
                    'message_fr' => "Ligne {$lineNo} : une ligne ne peut pas comporter simultanément un débit et un crédit.",
                ];
            } elseif ($debitCents === 0 && $creditCents === 0) {
                $blockers[] = [
                    'code' => 'zero_line_amount',
                    'message_fr' => "Ligne {$lineNo} : une ligne à 0,00 débit et 0,00 crédit est interdite.",
                ];
            }

            $lineLabel = isset($line['label']) && trim((string) $line['label']) !== ''
                ? trim((string) $line['label'])
                : $defaultLabel;

            if ($lineLabel === '') {
                $blockers[] = [
                    'code' => 'missing_line_label',
                    'message_fr' => "Ligne {$lineNo} : libellé d'écriture obligatoire.",
                ];
            }

            $auxCode = isset($line['auxiliary_account_code']) && trim((string) $line['auxiliary_account_code']) !== ''
                ? trim((string) $line['auxiliary_account_code'])
                : null;
            $auxLabel = isset($line['auxiliary_account_label']) && trim((string) $line['auxiliary_account_label']) !== ''
                ? trim((string) $line['auxiliary_account_label'])
                : null;

            $totalDebitCents += $debitCents;
            $totalCreditCents += $creditCents;

            $preparedLines[] = [
                'line_number' => $lineNo,
                'general_account_code' => $code,
                'general_account_label' => isset($line['general_account_label']) && trim((string) $line['general_account_label']) !== ''
                    ? mb_substr(trim((string) $line['general_account_label']), 0, 255)
                    : mb_substr((string) ($account?->label ?? ''), 0, 255),
                'auxiliary_account_code' => $auxCode !== null ? mb_substr($auxCode, 0, 32) : null,
                'auxiliary_account_label' => $auxLabel !== null ? mb_substr($auxLabel, 0, 255) : null,
                'label' => mb_substr($lineLabel, 0, 255),
                'debit' => self::fromCents($debitCents),
                'credit' => self::fromCents($creditCents),
                'lettrage_code' => isset($line['lettrage_code']) && trim((string) $line['lettrage_code']) !== ''
                    ? mb_substr(trim((string) $line['lettrage_code']), 0, 32)
                    : null,
                'lettrage_date' => !empty($line['lettrage_date'])
                    ? Carbon::parse((string) $line['lettrage_date'])->toDateString()
                    : null,
                'currency_amount' => isset($line['currency_amount']) && $line['currency_amount'] !== null && $line['currency_amount'] !== ''
                    ? self::fromCents(self::toCents($line['currency_amount']))
                    : (isset($header['currency_amount']) && $header['currency_amount'] !== null && $header['currency_amount'] !== ''
                        ? self::fromCents(self::toCents($header['currency_amount']))
                        : null),
                'currency_code' => isset($line['currency_code']) && trim((string) $line['currency_code']) !== ''
                    ? strtoupper(mb_substr(trim((string) $line['currency_code']), 0, 8))
                    : (isset($header['currency_code']) && trim((string) $header['currency_code']) !== ''
                        ? strtoupper(mb_substr(trim((string) $header['currency_code']), 0, 8))
                        : null),
            ];
        }

        if ($totalDebitCents <= 0 || $totalDebitCents !== $totalCreditCents) {
            $debitStr = self::fromCents($totalDebitCents);
            $creditStr = self::fromCents($totalCreditCents);
            $blockers[] = [
                'code' => 'entry_unbalanced',
                'message_fr' => "Écriture déséquilibrée : total débit ({$debitStr}) ≠ total crédit ({$creditStr}). Aucune ligne d'ajustement artificielle n'est autorisée.",
            ];
        }

        if (!empty($blockers)) {
            throw new AccountingValidationException(
                $blockers[0]['message_fr'],
                $blockers
            );
        }

        $reversedEntryNumber = isset($header['reversed_entry_number']) && $header['reversed_entry_number'] !== null
            ? (int) $header['reversed_entry_number']
            : null;
        $reversedFiscalYear = isset($header['reversed_fiscal_year']) && $header['reversed_fiscal_year'] !== null
            ? (int) $header['reversed_fiscal_year']
            : null;

        /** @var int $entryNumber */
        $entryNumber = DB::transaction(function () use (
            $journal,
            $fiscalYear,
            $entryDate,
            $documentRef,
            $documentDate,
            $sourceType,
            $sourceId,
            $reversedEntryNumber,
            $reversedFiscalYear,
            $justification,
            $isManualOdOrReversal,
            $preparedLines,
            $actor
        ): int {
            $allocatedNumber = $this->allocateNextEntryNumber((int) $fiscalYear);
            $finalDocRef = $documentRef !== ''
                ? mb_substr($documentRef, 0, 255)
                : ($isManualOdOrReversal ? "OD-{$fiscalYear}-{$allocatedNumber}" : null);

            foreach ($preparedLines as $line) {
                AccountingEntry::create([
                    'journal_id' => $journal->id,
                    'fiscal_year' => (int) $fiscalYear,
                    'entry_number' => $allocatedNumber,
                    'line_number' => $line['line_number'],
                    'entry_date' => $entryDate,
                    'general_account_code' => $line['general_account_code'],
                    'general_account_label' => $line['general_account_label'],
                    'auxiliary_account_code' => $line['auxiliary_account_code'],
                    'auxiliary_account_label' => $line['auxiliary_account_label'],
                    'document_ref' => $finalDocRef,
                    'document_date' => $documentDate,
                    'label' => $line['label'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'lettrage_code' => $line['lettrage_code'],
                    'lettrage_date' => $line['lettrage_date'],
                    'currency_amount' => $line['currency_amount'],
                    'currency_code' => $line['currency_code'],
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'reversed_entry_number' => $reversedEntryNumber,
                    'reversed_fiscal_year' => $reversedFiscalYear,
                    'justification' => $justification !== '' ? $justification : null,
                    'status' => AccountingEntry::STATUS_DRAFT,
                    'validated_at' => null,
                    'validated_by' => null,
                    'created_by' => $actor?->id,
                ]);
            }

            return $allocatedNumber;
        });

        return $this->getFormattedEntry((int) $fiscalYear, $entryNumber);
    }

    /**
     * Validate a draft accounting entry definitively (immutability boundary).
     *
     * @return array<string, mixed>
     */
    public function validateEntry(int $fiscalYear, int $entryNumber, User $actor): array
    {
        DB::transaction(function () use ($fiscalYear, $entryNumber, $actor): void {
            /** @var Collection<int, AccountingEntry> $lines */
            $lines = AccountingEntry::query()
                ->with('journal')
                ->where('fiscal_year', $fiscalYear)
                ->where('entry_number', $entryNumber)
                ->orderBy('line_number')
                ->lockForUpdate()
                ->get();

            if ($lines->isEmpty()) {
                throw (new ModelNotFoundException())->setModel(AccountingEntry::class, [$fiscalYear, $entryNumber]);
            }

            if ($lines->contains(fn (AccountingEntry $l) => $l->status === AccountingEntry::STATUS_VALIDATED)) {
                throw new AccountingValidationException(
                    "L'écriture #{$entryNumber} de l'exercice {$fiscalYear} est déjà validée.",
                    [['code' => 'already_validated', 'message_fr' => "L'écriture #{$entryNumber} ({$fiscalYear}) est déjà validée."]]
                );
            }

            $blockers = [];
            $debitCents = 0;
            $creditCents = 0;

            foreach ($lines as $line) {
                $debitCents += self::toCents($line->debit);
                $creditCents += self::toCents($line->credit);

                $isOdSpecial = in_array(
                    $line->source_type,
                    [AccountingEntry::SOURCE_MANUAL_OD, AccountingEntry::SOURCE_REVERSAL],
                    true
                );

                if (trim((string) ($line->document_ref ?? '')) === '' || $line->document_date === null) {
                    $blockers[] = [
                        'code' => 'missing_document',
                        'message_fr' => "L'écriture #{$entryNumber} (ligne {$line->line_number}) ne comporte pas de référence ou date de pièce justificative.",
                    ];
                }

                if ($isOdSpecial) {
                    if (mb_strlen(trim((string) ($line->justification ?? ''))) < 5) {
                        $blockers[] = [
                            'code' => 'missing_justification',
                            'message_fr' => "L'écriture OD #{$entryNumber} requiert une justification explicite.",
                        ];
                    }
                } elseif (empty($line->source_type) || empty($line->source_id)) {
                    $blockers[] = [
                        'code' => 'missing_source_link',
                        'message_fr' => "L'écriture #{$entryNumber} n'est liée à aucune pièce source.",
                    ];
                }
            }

            if ($debitCents <= 0 || $debitCents !== $creditCents) {
                $blockers[] = [
                    'code' => 'entry_unbalanced',
                    'message_fr' => "Impossible de valider l'écriture #{$entryNumber} : débit (" . self::fromCents($debitCents) . ") ≠ crédit (" . self::fromCents($creditCents) . ").",
                ];
            }

            if (!empty($blockers)) {
                throw new AccountingValidationException($blockers[0]['message_fr'], $blockers);
            }

            $now = now();
            foreach ($lines as $line) {
                $line->status = AccountingEntry::STATUS_VALIDATED;
                $line->validated_at = $now;
                $line->validated_by = $actor->id;
                $line->save();
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name ?? 'System',
                'auditable_type' => 'AccountingEntry',
                'auditable_id' => $entryNumber,
                'action' => 'validated',
                'old_values' => [
                    'fiscal_year' => $fiscalYear,
                    'entry_number' => $entryNumber,
                    'status' => AccountingEntry::STATUS_DRAFT,
                ],
                'new_values' => [
                    'fiscal_year' => $fiscalYear,
                    'entry_number' => $entryNumber,
                    'status' => AccountingEntry::STATUS_VALIDATED,
                    'line_count' => $lines->count(),
                    'validated_at' => $now->toIso8601String(),
                ],
                'created_at' => $now,
            ]);
        });

        return $this->getFormattedEntry($fiscalYear, $entryNumber);
    }

    /**
     * Validate multiple draft entries for a fiscal year inside a single transaction.
     *
     * @param array<int, int> $entryNumbers
     * @return array{fiscal_year: int, validated_count: int, entry_numbers: array<int, int>}
     */
    public function validateBatch(int $fiscalYear, array $entryNumbers, User $actor): array
    {
        $numbers = array_values(array_unique(array_filter(array_map('intval', $entryNumbers), fn (int $n) => $n > 0)));
        sort($numbers);

        if (empty($numbers)) {
            throw new AccountingValidationException(
                'Aucune écriture sélectionnée pour la validation.',
                [['code' => 'empty_selection', 'message_fr' => 'Sélectionnez au moins une écriture brouillon à valider.']]
            );
        }

        DB::transaction(function () use ($fiscalYear, $numbers, $actor): void {
            foreach ($numbers as $num) {
                $this->validateEntry($fiscalYear, $num, $actor);
            }
        });

        return [
            'fiscal_year' => $fiscalYear,
            'validated_count' => count($numbers),
            'entry_numbers' => $numbers,
        ];
    }

    /**
     * Create a balanced OD reversal (extourne) referencing an already-validated entry.
     *
     * @return array<string, mixed>
     */
    public function reverseEntry(
        int $fiscalYear,
        int $entryNumber,
        string $justification,
        User $actor,
        ?string $entryDate = null
    ): array {
        $cleanJustification = trim($justification);
        if (mb_strlen($cleanJustification) < 5) {
            throw new AccountingValidationException(
                "Une justification écrite (au moins 5 caractères) est obligatoire pour l'extourne.",
                [['code' => 'missing_justification', 'message_fr' => "Indiquez un motif d'extourne d'au moins 5 caractères."]]
            );
        }

        return DB::transaction(function () use ($fiscalYear, $entryNumber, $cleanJustification, $actor, $entryDate): array {
            /** @var Collection<int, AccountingEntry> $originalLines */
            $originalLines = AccountingEntry::query()
                ->with('journal')
                ->where('fiscal_year', $fiscalYear)
                ->where('entry_number', $entryNumber)
                ->orderBy('line_number')
                ->lockForUpdate()
                ->get();

            if ($originalLines->isEmpty()) {
                throw (new ModelNotFoundException())->setModel(AccountingEntry::class, [$fiscalYear, $entryNumber]);
            }

            if ($originalLines->contains(fn (AccountingEntry $l) => $l->status !== AccountingEntry::STATUS_VALIDATED)) {
                throw new AccountingValidationException(
                    "Seule une écriture déjà validée peut faire l'objet d'une extourne.",
                    [['code' => 'cannot_reverse_draft', 'message_fr' => "L'écriture #{$entryNumber} ({$fiscalYear}) est encore au statut brouillon."]]
                );
            }

            $alreadyReversed = AccountingEntry::query()
                ->where('reversed_fiscal_year', $fiscalYear)
                ->where('reversed_entry_number', $entryNumber)
                ->exists();

            if ($alreadyReversed) {
                throw new AccountingValidationException(
                    "L'écriture #{$entryNumber} (exercice {$fiscalYear}) a déjà été extournée.",
                    [['code' => 'already_reversed', 'message_fr' => "Une extourne existe déjà pour l'écriture #{$entryNumber} ({$fiscalYear})."]]
                );
            }

            $firstOriginal = $originalLines->first();
            $originalDate = $firstOriginal->entry_date instanceof Carbon
                ? $firstOriginal->entry_date->toDateString()
                : (string) $firstOriginal->entry_date;

            if ($entryDate !== null && trim($entryDate) !== '') {
                $revDate = Carbon::parse($entryDate)->toDateString();
                $revFiscalYear = (int) substr($revDate, 0, 4);
            } else {
                // Default into the same fiscal year so reversing preserves annual balance
                $today = Carbon::today();
                if ($today->year === $fiscalYear) {
                    $revDate = $today->toDateString();
                } else {
                    $revDate = $originalDate;
                }
                $revFiscalYear = $fiscalYear;
            }

            $reversedLines = [];
            foreach ($originalLines as $orig) {
                $reversedLines[] = [
                    'general_account_code' => $orig->general_account_code,
                    'general_account_label' => $orig->general_account_label,
                    'auxiliary_account_code' => $orig->auxiliary_account_code,
                    'auxiliary_account_label' => $orig->auxiliary_account_label,
                    'label' => mb_substr("Extourne #{$entryNumber} — {$orig->label}", 0, 255),
                    'debit' => (string) $orig->credit,
                    'credit' => (string) $orig->debit,
                    'currency_amount' => $orig->currency_amount !== null ? (string) $orig->currency_amount : null,
                    'currency_code' => $orig->currency_code,
                ];
            }

            $created = $this->createEntry([
                'journal_code' => AccountingJournal::CODE_OD,
                'fiscal_year' => $revFiscalYear,
                'entry_date' => $revDate,
                'document_ref' => "EXT-{$fiscalYear}-{$entryNumber}",
                'document_date' => $revDate,
                'source_type' => AccountingEntry::SOURCE_REVERSAL,
                'source_id' => $entryNumber,
                'reversed_fiscal_year' => $fiscalYear,
                'reversed_entry_number' => $entryNumber,
                'justification' => $cleanJustification,
            ], $reversedLines, $actor);

            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name ?? 'System',
                'auditable_type' => 'AccountingEntry',
                'auditable_id' => (int) $created['entry_number'],
                'action' => 'reversed',
                'old_values' => [
                    'reversed_fiscal_year' => $fiscalYear,
                    'reversed_entry_number' => $entryNumber,
                ],
                'new_values' => [
                    'fiscal_year' => $revFiscalYear,
                    'entry_number' => (int) $created['entry_number'],
                    'reversed_fiscal_year' => $fiscalYear,
                    'reversed_entry_number' => $entryNumber,
                    'line_count' => count($reversedLines),
                ],
                'created_at' => now(),
            ]);

            return $created;
        });
    }

    /**
     * Create a manual OD (Opérations Diverses) entry with mandatory free-text justification.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createManualOd(array $payload, User $actor): array
    {
        $justification = trim((string) ($payload['justification'] ?? ''));
        if (mb_strlen($justification) < 5) {
            throw new AccountingValidationException(
                'Une justification écrite (au moins 5 caractères) est obligatoire pour toute écriture OD manuelle.',
                [['code' => 'missing_justification', 'message_fr' => 'Saisissez une justification (minimum 5 caractères) pour cette écriture OD.']]
            );
        }

        $entryDate = (string) ($payload['entry_date'] ?? '');
        $documentDate = !empty($payload['document_date']) ? (string) $payload['document_date'] : $entryDate;
        $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];

        $created = $this->createEntry([
            'journal_code' => AccountingJournal::CODE_OD,
            'fiscal_year' => $payload['fiscal_year'] ?? null,
            'entry_date' => $entryDate,
            'document_ref' => trim((string) ($payload['document_ref'] ?? '')),
            'document_date' => $documentDate,
            'label' => trim((string) ($payload['label'] ?? '')),
            'source_type' => AccountingEntry::SOURCE_MANUAL_OD,
            'source_id' => null,
            'justification' => $justification,
        ], $lines, $actor);

        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name ?? 'System',
            'auditable_type' => 'AccountingEntry',
            'auditable_id' => (int) $created['entry_number'],
            'action' => 'created_manual_od',
            'old_values' => null,
            'new_values' => [
                'fiscal_year' => (int) $created['fiscal_year'],
                'entry_number' => (int) $created['entry_number'],
                'line_count' => count($created['lines']),
            ],
            'created_at' => now(),
        ]);

        return $created;
    }

    /**
     * Paginated list of grouped accounting entries for a fiscal year.
     *
     * @param array<string, mixed> $filters
     * @return array{data: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listEntries(int $fiscalYear, array $filters = []): array
    {
        $baseQuery = AccountingEntry::query()->where('fiscal_year', $fiscalYear);

        if (!empty($filters['journal_code'])) {
            $jCode = strtoupper(trim((string) $filters['journal_code']));
            $baseQuery->whereHas('journal', fn ($q) => $q->where('code', $jCode));
        }

        if (!empty($filters['status']) && in_array($filters['status'], [AccountingEntry::STATUS_DRAFT, AccountingEntry::STATUS_VALIDATED], true)) {
            $baseQuery->where('status', $filters['status']);
        }

        if (!empty($filters['date_from'])) {
            $baseQuery->whereDate('entry_date', '>=', (string) $filters['date_from']);
        }

        if (!empty($filters['date_to'])) {
            $baseQuery->whereDate('entry_date', '<=', (string) $filters['date_to']);
        }

        if (!empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $like = '%' . $term . '%';
            $baseQuery->where(function ($q) use ($like, $term) {
                $q->where('document_ref', 'like', $like)
                    ->orWhere('label', 'like', $like)
                    ->orWhere('general_account_code', 'like', $like)
                    ->orWhere('general_account_label', 'like', $like)
                    ->orWhere('auxiliary_account_code', 'like', $like)
                    ->orWhere('auxiliary_account_label', 'like', $like)
                    ->orWhere('justification', 'like', $like);
                if (ctype_digit($term)) {
                    $q->orWhere('entry_number', (int) $term);
                }
            });
        }

        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(200, (int) ($filters['per_page'] ?? 25)));
        $page = max(1, (int) ($filters['page'] ?? 1));

        $matchingNumbers = (clone $baseQuery)
            ->select('entry_number')
            ->distinct()
            ->orderBy('entry_number', $sortDir)
            ->pluck('entry_number')
            ->map(fn ($n) => (int) $n)
            ->values();

        $totalEntries = $matchingNumbers->count();
        $lastPage = max(1, (int) ceil($totalEntries / $perPage));
        $page = min($page, $lastPage);
        $pageNumbers = $matchingNumbers->slice(($page - 1) * $perPage, $perPage)->values()->all();

        // Totals across the filtered entry numbers
        $totalsRow = !empty($matchingNumbers->all())
            ? DB::table('accounting_entries')
                ->where('fiscal_year', $fiscalYear)
                ->whereIn('entry_number', $matchingNumbers->all())
                ->selectRaw('COALESCE(SUM(debit), 0) as sum_debit, COALESCE(SUM(credit), 0) as sum_credit')
                ->first()
            : null;

        $draftCount = (int) DB::table('accounting_entries')
            ->where('fiscal_year', $fiscalYear)
            ->where('status', AccountingEntry::STATUS_DRAFT)
            ->distinct()
            ->count('entry_number');

        $validatedCount = (int) DB::table('accounting_entries')
            ->where('fiscal_year', $fiscalYear)
            ->where('status', AccountingEntry::STATUS_VALIDATED)
            ->distinct()
            ->count('entry_number');

        if (empty($pageNumbers)) {
            return [
                'data' => [],
                'meta' => [
                    'fiscal_year' => $fiscalYear,
                    'total_entries' => $totalEntries,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'total_debit' => self::fromCents(self::toCents($totalsRow->sum_debit ?? 0)),
                    'total_credit' => self::fromCents(self::toCents($totalsRow->sum_credit ?? 0)),
                    'draft_count' => $draftCount,
                    'validated_count' => $validatedCount,
                ],
            ];
        }

        $lines = AccountingEntry::query()
            ->with(['journal:id,code,label', 'validatedBy:id,name', 'createdBy:id,name'])
            ->where('fiscal_year', $fiscalYear)
            ->whereIn('entry_number', $pageNumbers)
            ->orderBy('entry_number', $sortDir)
            ->orderBy('line_number', 'asc')
            ->get()
            ->groupBy('entry_number');

        // Identify which of these entries already have an extourne (reversal)
        $reversedMap = AccountingEntry::query()
            ->where('reversed_fiscal_year', $fiscalYear)
            ->whereIn('reversed_entry_number', $pageNumbers)
            ->select('reversed_entry_number', 'fiscal_year', 'entry_number')
            ->distinct()
            ->get()
            ->keyBy('reversed_entry_number');

        $entries = [];
        foreach ($pageNumbers as $num) {
            /** @var Collection<int, AccountingEntry>|null $group */
            $group = $lines->get($num);
            if ($group === null || $group->isEmpty()) {
                continue;
            }
            $rev = $reversedMap->get($num);
            $entries[] = $this->formatGroupedEntry($group, $rev ? [
                'fiscal_year' => (int) $rev->fiscal_year,
                'entry_number' => (int) $rev->entry_number,
            ] : null);
        }

        return [
            'data' => $entries,
            'meta' => [
                'fiscal_year' => $fiscalYear,
                'total_entries' => $totalEntries,
                'page' => $page,
                'per_page' => $perPage,
                'last_page' => $lastPage,
                'total_debit' => self::fromCents(self::toCents($totalsRow->sum_debit ?? 0)),
                'total_credit' => self::fromCents(self::toCents($totalsRow->sum_credit ?? 0)),
                'draft_count' => $draftCount,
                'validated_count' => $validatedCount,
            ],
        ];
    }

    /**
     * Fetch and format a single accounting entry by (fiscal_year, entry_number).
     *
     * @return array<string, mixed>
     */
    public function getFormattedEntry(int $fiscalYear, int $entryNumber): array
    {
        $lines = AccountingEntry::query()
            ->with(['journal:id,code,label', 'validatedBy:id,name', 'createdBy:id,name'])
            ->where('fiscal_year', $fiscalYear)
            ->where('entry_number', $entryNumber)
            ->orderBy('line_number', 'asc')
            ->get();

        if ($lines->isEmpty()) {
            throw (new ModelNotFoundException())->setModel(AccountingEntry::class, [$fiscalYear, $entryNumber]);
        }

        $rev = AccountingEntry::query()
            ->where('reversed_fiscal_year', $fiscalYear)
            ->where('reversed_entry_number', $entryNumber)
            ->select('fiscal_year', 'entry_number')
            ->first();

        return $this->formatGroupedEntry($lines, $rev ? [
            'fiscal_year' => (int) $rev->fiscal_year,
            'entry_number' => (int) $rev->entry_number,
        ] : null);
    }

    /**
     * Concurrency-safe sequential entry_number allocation per fiscal year inside active DB transaction.
     */
    private function allocateNextEntryNumber(int $fiscalYear): int
    {
        $now = now();
        DB::table('accounting_entry_sequences')->insertOrIgnore([
            'fiscal_year' => $fiscalYear,
            'last_entry_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        /** @var AccountingEntrySequence $seq */
        $seq = AccountingEntrySequence::query()
            ->where('fiscal_year', $fiscalYear)
            ->lockForUpdate()
            ->firstOrFail();

        $maxExisting = (int) (DB::table('accounting_entries')
            ->where('fiscal_year', $fiscalYear)
            ->max('entry_number') ?? 0);

        $next = max((int) $seq->last_entry_number, $maxExisting) + 1;
        $seq->last_entry_number = $next;
        $seq->save();

        return $next;
    }

    /**
     * @param Collection<int, AccountingEntry> $lines
     * @param array{fiscal_year: int, entry_number: int}|null $reversedBy
     * @return array<string, mixed>
     */
    private function formatGroupedEntry(Collection $lines, ?array $reversedBy = null): array
    {
        /** @var AccountingEntry $first */
        $first = $lines->first();

        $debitCents = 0;
        $creditCents = 0;
        $formattedLines = [];

        foreach ($lines as $line) {
            $d = self::toCents($line->debit);
            $c = self::toCents($line->credit);
            $debitCents += $d;
            $creditCents += $c;

            $formattedLines[] = [
                'id' => (int) $line->id,
                'line_number' => (int) $line->line_number,
                'general_account_code' => $line->general_account_code,
                'general_account_label' => $line->general_account_label,
                'auxiliary_account_code' => $line->auxiliary_account_code,
                'auxiliary_account_label' => $line->auxiliary_account_label,
                'label' => $line->label,
                'debit' => self::fromCents($d),
                'credit' => self::fromCents($c),
                'lettrage_code' => $line->lettrage_code,
                'lettrage_date' => $line->lettrage_date instanceof Carbon ? $line->lettrage_date->toDateString() : $line->lettrage_date,
                'currency_amount' => $line->currency_amount !== null ? (string) $line->currency_amount : null,
                'currency_code' => $line->currency_code,
            ];
        }

        return [
            'fiscal_year' => (int) $first->fiscal_year,
            'entry_number' => (int) $first->entry_number,
            'journal_id' => (int) $first->journal_id,
            'journal_code' => $first->journal?->code,
            'journal_label' => $first->journal?->label,
            'entry_date' => $first->entry_date instanceof Carbon ? $first->entry_date->toDateString() : (string) $first->entry_date,
            'document_ref' => $first->document_ref,
            'document_date' => $first->document_date instanceof Carbon ? $first->document_date->toDateString() : $first->document_date,
            'label' => $first->label,
            'source_type' => $first->source_type,
            'source_id' => $first->source_id !== null ? (int) $first->source_id : null,
            'reversed_fiscal_year' => $first->reversed_fiscal_year !== null ? (int) $first->reversed_fiscal_year : null,
            'reversed_entry_number' => $first->reversed_entry_number !== null ? (int) $first->reversed_entry_number : null,
            'is_reversed' => $reversedBy !== null,
            'reversed_by' => $reversedBy,
            'justification' => $first->justification,
            'status' => $first->status,
            'is_immutable' => $first->status === AccountingEntry::STATUS_VALIDATED,
            'validated_at' => $first->validated_at?->toIso8601String(),
            'validated_by' => $first->validated_by !== null ? (int) $first->validated_by : null,
            'validated_by_name' => $first->validatedBy?->name,
            'created_by' => $first->created_by !== null ? (int) $first->created_by : null,
            'created_by_name' => $first->createdBy?->name,
            'total_debit' => self::fromCents($debitCents),
            'total_credit' => self::fromCents($creditCents),
            'is_balanced' => $debitCents > 0 && $debitCents === $creditCents,
            'line_count' => count($formattedLines),
            'lines' => $formattedLines,
        ];
    }
}
