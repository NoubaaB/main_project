<?php

namespace App\Models;

use App\Exceptions\AccountingImmutabilityException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable ledger line belonging to an accounting entry (grouped by fiscal_year + entry_number).
 *
 * Hard legal safeguards (CNC Opinion No. 24 / CGI Art. 145-I):
 * - Validated entries can NEVER be updated or deleted.
 * - Draft entries can ONLY transition status draft -> validated (with validated_at/validated_by);
 *   all direct mutations to amounts, accounts, dates, numbers, or links are rejected.
 * - Deletion is ALWAYS forbidden so sequential entry numbering per fiscal year can never develop gaps.
 */
class AccountingEntry extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_VALIDATED = 'validated';

    public const SOURCE_CLIENT_INVOICE = 'ClientInvoice';
    public const SOURCE_SUPPLIER_INVOICE = 'SupplierInvoice';
    public const SOURCE_CLIENT_PAYMENT = 'ClientPayment';
    public const SOURCE_SUPPLIER_PAYMENT = 'SupplierPayment';
    public const SOURCE_OPENING_CLIENT = 'OpeningBalanceClient';
    public const SOURCE_OPENING_SUPPLIER = 'OpeningBalanceSupplier';
    public const SOURCE_MANUAL_OD = 'ManualOd';
    public const SOURCE_REVERSAL = 'Reversal';

    protected $table = 'accounting_entries';

    protected $fillable = [
        'journal_id',
        'fiscal_year',
        'entry_number',
        'line_number',
        'entry_date',
        'general_account_code',
        'general_account_label',
        'auxiliary_account_code',
        'auxiliary_account_label',
        'document_ref',
        'document_date',
        'label',
        'debit',
        'credit',
        'lettrage_code',
        'lettrage_date',
        'currency_amount',
        'currency_code',
        'source_type',
        'source_id',
        'reversed_entry_number',
        'reversed_fiscal_year',
        'justification',
        'status',
        'validated_at',
        'validated_by',
        'created_by',
    ];

    protected $casts = [
        'journal_id' => 'integer',
        'fiscal_year' => 'integer',
        'entry_number' => 'integer',
        'line_number' => 'integer',
        'entry_date' => 'date:Y-m-d',
        'document_date' => 'date:Y-m-d',
        'lettrage_date' => 'date:Y-m-d',
        'debit' => 'decimal:2',
        'credit' => 'decimal:2',
        'currency_amount' => 'decimal:2',
        'source_id' => 'integer',
        'reversed_entry_number' => 'integer',
        'reversed_fiscal_year' => 'integer',
        'validated_at' => 'datetime',
        'validated_by' => 'integer',
        'created_by' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            $originalStatus = (string) $entry->getOriginal('status');
            if ($originalStatus === self::STATUS_VALIDATED) {
                throw new AccountingImmutabilityException(
                    "L'écriture comptable validée #{$entry->entry_number} (exercice {$entry->fiscal_year}) est immuable et ne peut être modifiée. Utilisez une écriture d'extourne (OD)."
                );
            }

            $dirtyKeys = array_keys($entry->getDirty());
            $allowedValidationKeys = ['status', 'validated_at', 'validated_by', 'updated_at'];
            $forbiddenKeys = array_values(array_diff($dirtyKeys, $allowedValidationKeys));

            if (!empty($forbiddenKeys) || $entry->status !== self::STATUS_VALIDATED) {
                $fieldsList = !empty($forbiddenKeys) ? implode(', ', $forbiddenKeys) : 'status';
                throw new AccountingImmutabilityException(
                    "La modification directe d'une écriture comptable (#{$entry->entry_number}, exercice {$entry->fiscal_year}) est interdite (champs : {$fieldsList}). Seule la validation définitive d'un brouillon est autorisée."
                );
            }
        });

        static::deleting(function (self $entry): void {
            throw new AccountingImmutabilityException(
                "La suppression d'une écriture comptable (#{$entry->entry_number}, exercice {$entry->fiscal_year}) est interdite afin de préserver la séquence continue sans rupture. Utilisez une écriture d'extourne (OD)."
            );
        });
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(AccountingJournal::class, 'journal_id');
    }

    public function validatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
