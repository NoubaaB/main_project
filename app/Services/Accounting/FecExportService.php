<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingValidationException;
use App\Models\AccountingEntry;
use App\Models\AccountingFecExport;
use App\Models\AccountingFecSetting;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * 18-Field FEC (Fichier des Écritures Comptables) Preview, Completeness Gate & Export Engine.
 *
 * Follows the 18-field annex structure of CNC Opinion No. 24 (14 June 2023) with
 * fully configurable presentation defaults (separator, encoding, decimal separator,
 * date format, filename pattern) — honestly labeled as defaults pending DGI Circular No. 737
 * and accountant confirmation.
 */
class FecExportService
{
    /**
     * Exact 18 standard FEC column headers per CNC Opinion No. 24 (14 June 2023) annex.
     *
     * @var array<int, string>
     */
    public const FEC_HEADERS = [
        'JournalCode',
        'JournalLib',
        'EcritureNum',
        'EcritureDate',
        'CompteNum',
        'CompteLib',
        'CompAuxNum',
        'CompAuxLib',
        'PieceRef',
        'PieceDate',
        'EcritureLib',
        'Debit',
        'Credit',
        'EcritureLet',
        'DateLet',
        'ValidDate',
        'Montantdevise',
        'Idevise',
    ];

    public const LEGAL_DISCLAIMER_FR = "Format configurable par défaut structuré sur les 18 champs de l'annexe de l'Avis CNC n° 24 (14 juin 2023). Les paramètres techniques (séparateur, encodage, format de date, nom de fichier) sont des valeurs par défaut à confirmer avec votre expert-comptable et selon la note circulaire DGI n° 737 — cet export ne constitue pas une attestation de conformité réglementaire.";

    /**
     * Blocker codes that ALWAYS block even a PARTIAL export (integrity/balance/structure).
     *
     * @var array<int, string>
     */
    private const HARD_BLOCKER_CODES = [
        'unconfirmed_mappings',
        'no_validated_entries',
        'sequence_duplicate',
        'sequence_gap',
        'unbalanced_entry',
        'annual_imbalance',
        'missing_document',
        'missing_required_fields',
    ];

    public function __construct(
        private readonly AccountingReferenceDataService $referenceData,
        private readonly AccountingAutoPostingService $autoPosting,
    ) {
    }

    /**
     * Build full FEC preview with KPIs, completeness gate blockers, settings, and export history.
     *
     * @return array<string, mixed>
     */
    public function preview(int $fiscalYear): array
    {
        $this->referenceData->ensureSeeded($fiscalYear);
        $settings = $this->referenceData->getOrCreateSettings();
        $closedInfo = $this->autoPosting->isFiscalYearClosed($fiscalYear);
        $sourceInspection = $this->autoPosting->inspectFiscalYearSources($fiscalYear);

        /** @var Collection<int, AccountingEntry> $allLines */
        $allLines = AccountingEntry::query()
            ->with('journal:id,code,label')
            ->where('fiscal_year', $fiscalYear)
            ->orderBy('entry_number', 'asc')
            ->orderBy('line_number', 'asc')
            ->get();

        $hardBlockers = [];
        $completenessBlockers = [];

        // 1. Check required CGNC mappings (core + any conditional mapping required by source docs)
        $mappingKeysToCheck = array_values(array_unique(array_merge(
            $this->referenceData->coreMappingKeys(),
            $sourceInspection['required_conditional_mappings']
        )));

        $unconfirmedMappings = [];
        foreach ($mappingKeysToCheck as $mKey) {
            $res = $this->referenceData->resolveConfirmedAccount($fiscalYear, $mKey);
            if (!$res['ok']) {
                $unconfirmedMappings[] = [
                    'mapping_key' => $mKey,
                    'code' => $res['blocker_code'],
                    'message_fr' => $res['message_fr'],
                ];
            }
        }
        if (!empty($unconfirmedMappings)) {
            $hardBlockers[] = [
                'code' => 'unconfirmed_mappings',
                'severity' => 'hard',
                'count' => count($unconfirmedMappings),
                'message_fr' => count($unconfirmedMappings) . " mapping(s) CGNC obligatoire(s) manquant(s) ou non confirmé(s) par un comptable pour l'exercice {$fiscalYear}.",
                'details' => $unconfirmedMappings,
            ];
        }

        // Partition entries by entry_number
        $groupedAll = $allLines->groupBy('entry_number');
        $validatedEntryNumbers = [];
        $draftEntryNumbers = [];
        $allEntryNumbers = [];

        $validatedLineCount = 0;
        $validatedDebitCents = 0;
        $validatedCreditCents = 0;

        $duplicateDetails = [];
        $unbalancedDetails = [];
        $missingDocDetails = [];
        $missingFieldDetails = [];

        foreach ($groupedAll as $entryNum => $entryLines) {
            $num = (int) $entryNum;
            $allEntryNumbers[] = $num;

            $statuses = $entryLines->pluck('status')->unique()->values()->all();
            $journalIds = $entryLines->pluck('journal_id')->unique()->values()->all();
            $entryDates = $entryLines->map(fn (AccountingEntry $l) => $l->entry_date instanceof Carbon ? $l->entry_date->toDateString() : (string) $l->entry_date)->unique()->values()->all();
            $lineNumbers = $entryLines->pluck('line_number')->map(fn ($v) => (int) $v)->all();

            if (
                count($statuses) > 1
                || count($journalIds) > 1
                || count($entryDates) > 1
                || count($lineNumbers) !== count(array_unique($lineNumbers))
            ) {
                $duplicateDetails[] = [
                    'entry_number' => $num,
                    'reason' => 'inconsistent_or_duplicate_entry_lines',
                ];
            }

            $isValidated = count($statuses) === 1 && $statuses[0] === AccountingEntry::STATUS_VALIDATED;
            if ($isValidated) {
                $validatedEntryNumbers[] = $num;
            } else {
                $draftEntryNumbers[] = $num;
            }

            $entryDebitCents = 0;
            $entryCreditCents = 0;

            foreach ($entryLines as $line) {
                $d = AccountingEntryService::toCents($line->debit);
                $c = AccountingEntryService::toCents($line->credit);
                $entryDebitCents += $d;
                $entryCreditCents += $c;

                if ($isValidated) {
                    $validatedLineCount++;
                    $validatedDebitCents += $d;
                    $validatedCreditCents += $c;
                }

                // Supporting document / justification check
                $isOdSpecial = in_array(
                    $line->source_type,
                    [AccountingEntry::SOURCE_MANUAL_OD, AccountingEntry::SOURCE_REVERSAL],
                    true
                );
                $hasDocRef = trim((string) ($line->document_ref ?? '')) !== '';
                $hasDocDate = $line->document_date !== null;
                $hasSource = !empty($line->source_type) && !empty($line->source_id);
                $hasJustif = mb_strlen(trim((string) ($line->justification ?? ''))) >= 5;

                if (!$hasDocRef || !$hasDocDate || ($isOdSpecial && !$hasJustif) || (!$isOdSpecial && !$hasSource)) {
                    $missingDocDetails[$num] = [
                        'entry_number' => $num,
                        'status' => $line->status,
                        'missing_doc_ref' => !$hasDocRef,
                        'missing_doc_date' => !$hasDocDate,
                        'missing_source_or_justification' => $isOdSpecial ? !$hasJustif : !$hasSource,
                    ];
                }

                // Required FEC annex fields check (on validated lines)
                if ($isValidated) {
                    $missing = [];
                    if (empty($line->journal?->code)) $missing[] = 'JournalCode';
                    if (empty($line->journal?->label)) $missing[] = 'JournalLib';
                    if ($line->entry_date === null) $missing[] = 'EcritureDate';
                    if (trim((string) $line->general_account_code) === '') $missing[] = 'CompteNum';
                    if (trim((string) $line->general_account_label) === '') $missing[] = 'CompteLib';
                    if (trim((string) $line->label) === '') $missing[] = 'EcritureLib';
                    if ($line->validated_at === null) $missing[] = 'ValidDate';

                    if (!empty($missing)) {
                        $missingFieldDetails[$num] = [
                            'entry_number' => $num,
                            'line_number' => (int) $line->line_number,
                            'missing_fields' => $missing,
                        ];
                    }
                }
            }

            if ($entryDebitCents <= 0 || $entryDebitCents !== $entryCreditCents) {
                $unbalancedDetails[] = [
                    'entry_number' => $num,
                    'status' => $statuses[0] ?? 'unknown',
                    'total_debit' => AccountingEntryService::fromCents($entryDebitCents),
                    'total_credit' => AccountingEntryService::fromCents($entryCreditCents),
                ];
            }
        }

        // 2. No validated entries
        if (empty($validatedEntryNumbers)) {
            $hardBlockers[] = [
                'code' => 'no_validated_entries',
                'severity' => 'hard',
                'count' => 0,
                'message_fr' => "Aucune écriture validée n'est disponible pour l'exercice {$fiscalYear}. Validez les écritures avant d'exporter le FEC.",
                'details' => [],
            ];
        }

        // 3. Sequence duplicates / structural corruption
        if (!empty($duplicateDetails)) {
            $hardBlockers[] = [
                'code' => 'sequence_duplicate',
                'severity' => 'hard',
                'count' => count($duplicateDetails),
                'message_fr' => count($duplicateDetails) . " anomalie(s) de doublon ou d'incohérence de numéro d'écriture détectée(s).",
                'details' => array_slice($duplicateDetails, 0, 25),
            ];
        }

        // 4. Sequence gaps check across ALL entries (true numbering gap in fiscal year)
        sort($allEntryNumbers);
        $missingAllNumbers = $this->findSequenceGaps($allEntryNumbers);
        if (!empty($missingAllNumbers)) {
            $hardBlockers[] = [
                'code' => 'sequence_gap',
                'severity' => 'hard',
                'count' => count($missingAllNumbers),
                'message_fr' => "Rupture de numérotation détectée sur l'exercice {$fiscalYear} (" . count($missingAllNumbers) . ' numéro(s) manquant(s) : #' . implode(', #', array_slice($missingAllNumbers, 0, 10)) . ').',
                'details' => array_slice($missingAllNumbers, 0, 50),
            ];
        }

        // Also detect gaps within validated entries caused by intervening draft entries
        sort($validatedEntryNumbers);
        $missingValidatedNumbers = !empty($validatedEntryNumbers) ? $this->findSequenceGaps($validatedEntryNumbers) : [];
        $draftInducedGaps = array_values(array_diff($missingValidatedNumbers, $missingAllNumbers));
        if (!empty($draftInducedGaps)) {
            $completenessBlockers[] = [
                'code' => 'sequence_gap_draft_in_range',
                'severity' => 'completeness',
                'count' => count($draftInducedGaps),
                'message_fr' => count($draftInducedGaps) . " écriture(s) brouillon(s) créent une rupture dans la séquence des écritures validées (#" . implode(', #', array_slice($draftInducedGaps, 0, 10)) . ').',
                'details' => array_slice($draftInducedGaps, 0, 50),
            ];
        }

        // 5. Unbalanced entries (both validated and draft!)
        if (!empty($unbalancedDetails)) {
            $hardBlockers[] = [
                'code' => 'unbalanced_entry',
                'severity' => 'hard',
                'count' => count($unbalancedDetails),
                'message_fr' => count($unbalancedDetails) . " écriture(s) déséquilibrée(s) détectée(s) (total débit ≠ total crédit).",
                'details' => array_slice($unbalancedDetails, 0, 25),
            ];
        }

        // 6. Annual balance check across validated lines
        $isAnnualBalanced = $validatedDebitCents === $validatedCreditCents;
        if (!$isAnnualBalanced) {
            $hardBlockers[] = [
                'code' => 'annual_imbalance',
                'severity' => 'hard',
                'count' => 1,
                'message_fr' => "Déséquilibre annuel des écritures validées : total débit (" . AccountingEntryService::fromCents($validatedDebitCents) . ') ≠ total crédit (' . AccountingEntryService::fromCents($validatedCreditCents) . ').',
                'details' => [[
                    'total_debit' => AccountingEntryService::fromCents($validatedDebitCents),
                    'total_credit' => AccountingEntryService::fromCents($validatedCreditCents),
                ]],
            ];
        }

        // 7. Missing supporting document / justification
        if (!empty($missingDocDetails)) {
            $hardBlockers[] = [
                'code' => 'missing_document',
                'severity' => 'hard',
                'count' => count($missingDocDetails),
                'message_fr' => count($missingDocDetails) . " écriture(s) sans pièce justificative complète ou sans justification OD.",
                'details' => array_slice(array_values($missingDocDetails), 0, 25),
            ];
        }

        // 8. Missing required FEC annex fields
        if (!empty($missingFieldDetails)) {
            $hardBlockers[] = [
                'code' => 'missing_required_fields',
                'severity' => 'hard',
                'count' => count($missingFieldDetails),
                'message_fr' => count($missingFieldDetails) . " écriture(s) validée(s) comportent des champs obligatoires manquants pour l'annexe CNC n° 24.",
                'details' => array_slice(array_values($missingFieldDetails), 0, 25),
            ];
        }

        // 9. Unvalidated draft entries in fiscal year
        if (!empty($draftEntryNumbers)) {
            sort($draftEntryNumbers);
            $completenessBlockers[] = [
                'code' => 'unvalidated_drafts',
                'severity' => 'completeness',
                'count' => count($draftEntryNumbers),
                'message_fr' => count($draftEntryNumbers) . " écriture(s) au statut brouillon restent non validées sur l'exercice {$fiscalYear}.",
                'details' => array_slice($draftEntryNumbers, 0, 25),
            ];
        }

        // 10. Unposted source documents in fiscal year
        if ($sourceInspection['unposted_count'] > 0) {
            $completenessBlockers[] = [
                'code' => 'unposted_sources',
                'severity' => 'completeness',
                'count' => $sourceInspection['unposted_count'],
                'message_fr' => $sourceInspection['unposted_count'] . " pièce(s) source(s) (factures/règlements) de l'exercice {$fiscalYear} ne sont pas encore comptabilisées. Lancez la reprise (backfill).",
                'details' => $sourceInspection['unposted_samples'],
            ];
        }

        // 11. Anomalous / blocked source documents in fiscal year
        if (!empty($sourceInspection['anomalies'])) {
            $completenessBlockers[] = [
                'code' => 'source_anomalies',
                'severity' => 'completeness',
                'count' => count($sourceInspection['anomalies']),
                'message_fr' => count($sourceInspection['anomalies']) . " pièce(s) source(s) de l'exercice {$fiscalYear} présentent une anomalie bloquante (tiers manquant, montant nul/négatif, écart HT+TVA≠TTC, ou mode non mappé).",
                'details' => array_slice($sourceInspection['anomalies'], 0, 25),
            ];
        }

        $allBlockers = array_merge($hardBlockers, $completenessBlockers);
        $sequenceOk = empty($duplicateDetails) && empty($missingAllNumbers) && empty($draftInducedGaps);

        $recentExports = AccountingFecExport::query()
            ->with('exportedBy:id,name')
            ->where('fiscal_year', $fiscalYear)
            ->orderByDesc('exported_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (AccountingFecExport $exp) => [
                'id' => (int) $exp->id,
                'fiscal_year' => (int) $exp->fiscal_year,
                'export_mode' => $exp->export_mode,
                'filename' => $exp->filename,
                'separator' => $exp->separator,
                'encoding' => $exp->encoding,
                'entry_count' => (int) $exp->entry_count,
                'line_count' => (int) $exp->line_count,
                'file_sha256' => $exp->file_sha256,
                'exported_by' => $exp->exported_by !== null ? (int) $exp->exported_by : null,
                'exported_by_name' => $exp->exportedBy?->name,
                'exported_at' => $exp->exported_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'fiscal_year' => $fiscalYear,
            'is_closed' => $closedInfo,
            'ready_for_complete_export' => empty($allBlockers),
            'ready_for_partial_export' => (bool) $settings->allow_partial_export && empty($hardBlockers),
            'summary' => [
                'validated_entry_count' => count($validatedEntryNumbers),
                'validated_line_count' => $validatedLineCount,
                'draft_entry_count' => count($draftEntryNumbers),
                'total_entry_count' => count($allEntryNumbers),
                'total_debit' => AccountingEntryService::fromCents($validatedDebitCents),
                'total_credit' => AccountingEntryService::fromCents($validatedCreditCents),
                'is_balanced' => $isAnnualBalanced && empty($unbalancedDetails),
                'sequence_ok' => $sequenceOk,
                'missing_document_count' => count($missingDocDetails),
                'unposted_source_count' => (int) $sourceInspection['unposted_count'],
                'source_anomaly_count' => count($sourceInspection['anomalies']),
                'unconfirmed_mapping_count' => count($unconfirmedMappings),
            ],
            'blockers' => $allBlockers,
            'hard_blockers' => $hardBlockers,
            'completeness_blockers' => $completenessBlockers,
            'settings' => [
                'separator' => $settings->separator,
                'encoding' => $settings->encoding,
                'decimal_separator' => $settings->decimal_separator,
                'date_format' => $settings->date_format,
                'filename_pattern' => $settings->filename_pattern,
                'allow_partial_export' => (bool) $settings->allow_partial_export,
                'resolved_filename_complete' => $this->resolveFilename($fiscalYear, $settings, AccountingFecExport::MODE_COMPLETE),
                'resolved_filename_partial' => $this->resolveFilename($fiscalYear, $settings, AccountingFecExport::MODE_PARTIAL),
            ],
            'recent_exports' => $recentExports,
            'fec_headers' => self::FEC_HEADERS,
            'legal_notice_fr' => self::LEGAL_DISCLAIMER_FR,
        ];
    }

    /**
     * Validate completeness gate, serialize 18-field FEC file, hash it, log it in
     * `accounting_fec_exports` & `AuditLog`, and return bytes + metadata.
     *
     * @return array{content: string, filename: string, content_type: string, sha256: string, entry_count: int, line_count: int, export_mode: string, export_record: AccountingFecExport}
     */
    public function generateExport(int $fiscalYear, User $actor, string $mode = AccountingFecExport::MODE_COMPLETE): array
    {
        $cleanMode = strtolower(trim($mode)) === AccountingFecExport::MODE_PARTIAL
            ? AccountingFecExport::MODE_PARTIAL
            : AccountingFecExport::MODE_COMPLETE;

        $preview = $this->preview($fiscalYear);
        $settings = $this->referenceData->getOrCreateSettings();

        if ($cleanMode === AccountingFecExport::MODE_PARTIAL) {
            if (!$settings->allow_partial_export) {
                throw new AccountingValidationException(
                    "L'export FEC partiel est désactivé dans les paramètres.",
                    [[
                        'code' => 'partial_export_disabled',
                        'message_fr' => "Activez explicitement l'export partiel dans les paramètres FEC pour autoriser un export PARTIAL non complet.",
                    ]]
                );
            }

            if (!empty($preview['hard_blockers'])) {
                throw new AccountingValidationException(
                    "Export FEC partiel bloqué : des anomalies d'intégrité comptable subsistent.",
                    $preview['hard_blockers']
                );
            }
        } else {
            if (!empty($preview['blockers'])) {
                throw new AccountingValidationException(
                    "Export FEC complet bloqué : " . count($preview['blockers']) . " problème(s) détecté(s) sur l'exercice {$fiscalYear}.",
                    $preview['blockers']
                );
            }
        }

        /** @var Collection<int, AccountingEntry> $validatedLines */
        $validatedLines = AccountingEntry::query()
            ->with('journal:id,code,label')
            ->where('fiscal_year', $fiscalYear)
            ->where('status', AccountingEntry::STATUS_VALIDATED)
            ->orderBy('entry_number', 'asc')
            ->orderBy('line_number', 'asc')
            ->get();

        $sep = $settings->resolvedSeparator();
        $decSep = (string) ($settings->decimal_separator ?: ',');
        $dateFmt = $settings->resolvedPhpDateFormat();

        $rows = [];
        $rows[] = $this->encodeCsvLine(self::FEC_HEADERS, $sep);

        $entryNumbers = [];
        foreach ($validatedLines as $line) {
            $entryNumbers[(int) $line->entry_number] = true;

            $fields = [
                (string) ($line->journal?->code ?? ''),
                (string) ($line->journal?->label ?? ''),
                (string) $line->entry_number,
                $this->formatDateField($line->entry_date, $dateFmt),
                (string) $line->general_account_code,
                (string) $line->general_account_label,
                (string) ($line->auxiliary_account_code ?? ''),
                (string) ($line->auxiliary_account_label ?? ''),
                (string) ($line->document_ref ?? ''),
                $this->formatDateField($line->document_date, $dateFmt),
                (string) $line->label,
                $this->formatAmountField($line->debit, $decSep),
                $this->formatAmountField($line->credit, $decSep),
                (string) ($line->lettrage_code ?? ''),
                $this->formatDateField($line->lettrage_date, $dateFmt),
                $line->validated_at !== null ? $line->validated_at->format($dateFmt) : '',
                $line->currency_amount !== null ? $this->formatAmountField($line->currency_amount, $decSep) : '',
                (string) ($line->currency_code ?? ''),
            ];

            $rows[] = $this->encodeCsvLine($fields, $sep);
        }

        $utf8Content = implode("\r\n", $rows) . "\r\n";
        $encoding = (string) ($settings->encoding ?: 'UTF-8');

        if ($encoding === 'UTF-8-BOM') {
            $finalContent = "\xEF\xBB\xBF" . $utf8Content;
            $contentType = 'text/csv; charset=UTF-8';
        } elseif ($encoding === 'ISO-8859-1') {
            $finalContent = function_exists('mb_convert_encoding')
                ? mb_convert_encoding($utf8Content, 'ISO-8859-1', 'UTF-8')
                : $utf8Content;
            $contentType = 'text/csv; charset=ISO-8859-1';
        } else {
            $finalContent = $utf8Content;
            $contentType = 'text/csv; charset=UTF-8';
        }

        $filename = $this->resolveFilename($fiscalYear, $settings, $cleanMode);
        $sha256 = hash('sha256', $finalContent);
        $entryCount = count($entryNumbers);
        $lineCount = $validatedLines->count();
        $now = now();

        $exportRecord = AccountingFecExport::create([
            'fiscal_year' => $fiscalYear,
            'export_mode' => $cleanMode,
            'filename' => $filename,
            'separator' => $settings->separator,
            'encoding' => $encoding,
            'entry_count' => $entryCount,
            'line_count' => $lineCount,
            'file_sha256' => $sha256,
            'exported_by' => $actor->id,
            'exported_at' => $now,
            'created_at' => $now,
        ]);

        // Safeguard #10: AuditLog records actor, time, fiscal year, counts, mode, and SHA-256 hash — NO amounts/account details
        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name ?? 'System',
            'auditable_type' => 'FecExport',
            'auditable_id' => $exportRecord->id,
            'action' => 'exported',
            'old_values' => null,
            'new_values' => [
                'fiscal_year' => $fiscalYear,
                'export_mode' => $cleanMode,
                'filename' => $filename,
                'separator' => $settings->separator,
                'encoding' => $encoding,
                'entry_count' => $entryCount,
                'line_count' => $lineCount,
                'file_sha256' => $sha256,
                'exported_at' => $now->toIso8601String(),
            ],
            'created_at' => $now,
        ]);

        return [
            'content' => $finalContent,
            'filename' => $filename,
            'content_type' => $contentType,
            'sha256' => $sha256,
            'entry_count' => $entryCount,
            'line_count' => $lineCount,
            'export_mode' => $cleanMode,
            'export_record' => $exportRecord,
        ];
    }

    /**
     * Deterministically parse a generated FEC CSV back into headers & associative row maps
     * (enables exact round-trip verification).
     *
     * @return array{headers: array<int, string>, rows: array<int, array<string, string>>}
     */
    public function parseExportCsv(string $content, AccountingFecSetting $settings): array
    {
        $text = $content;
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        } elseif ($settings->encoding === 'ISO-8859-1' && function_exists('mb_convert_encoding')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
        }

        $sep = $settings->resolvedSeparator();
        $rawLines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $nonEmpty = array_values(array_filter($rawLines, fn (string $line) => $line !== ''));

        if (empty($nonEmpty)) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = array_map('strval', str_getcsv($nonEmpty[0], $sep, '"', ''));
        $rows = [];

        for ($i = 1, $n = count($nonEmpty); $i < $n; $i++) {
            $cols = array_map('strval', str_getcsv($nonEmpty[$i], $sep, '"', ''));
            $assoc = [];
            foreach ($headers as $idx => $header) {
                $assoc[$header] = $cols[$idx] ?? '';
            }
            $rows[] = $assoc;
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
        ];
    }

    public function resolveFilename(int $fiscalYear, AccountingFecSetting $settings, string $mode = AccountingFecExport::MODE_COMPLETE): string
    {
        $ice = trim((string) (CompanySetting::getValue('ice') ?? ''));
        $companyName = trim((string) (CompanySetting::getValue('company_name') ?: CompanySetting::getValue('name') ?: 'COMPANY'));

        $rawIdentifier = $ice !== '' ? $ice : $companyName;
        $safeIdentifier = preg_replace('/[^A-Za-z0-9_-]+/', '_', $rawIdentifier) ?: 'COMPANY';
        $safeIdentifier = trim($safeIdentifier, '_');
        if ($safeIdentifier === '') {
            $safeIdentifier = 'COMPANY';
        }

        $pattern = trim((string) ($settings->filename_pattern ?: 'FEC-{ice}-{year}.csv'));
        $filename = str_replace(
            ['{ice}', '{company}', '{year}', '{exercice}'],
            [$safeIdentifier, $safeIdentifier, (string) $fiscalYear, (string) $fiscalYear],
            $pattern
        );

        $filename = preg_replace('/[\/\\\\:*?"<>|]/', '_', $filename) ?: "FEC-{$safeIdentifier}-{$fiscalYear}.csv";

        if ($mode === AccountingFecExport::MODE_PARTIAL && !str_starts_with(strtoupper($filename), 'PARTIAL-')) {
            $filename = 'PARTIAL-' . $filename;
        }

        return $filename;
    }

    /**
     * Find missing integers strictly inside 1..max($sortedNumbers).
     *
     * @param array<int, int> $sortedNumbers
     * @return array<int, int>
     */
    private function findSequenceGaps(array $sortedNumbers): array
    {
        if (empty($sortedNumbers)) {
            return [];
        }

        $present = array_flip($sortedNumbers);
        $max = (int) max($sortedNumbers);
        $missing = [];

        for ($expected = 1; $expected <= $max; $expected++) {
            if (!isset($present[$expected])) {
                $missing[] = $expected;
            }
        }

        return $missing;
    }

    private function formatDateField(mixed $date, string $phpFormat): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        if ($date instanceof Carbon) {
            return $date->format($phpFormat);
        }

        return Carbon::parse((string) $date)->format($phpFormat);
    }

    private function formatAmountField(mixed $amount, string $decimalSeparator): string
    {
        $cents = AccountingEntryService::toCents($amount);
        $str = AccountingEntryService::fromCents($cents);

        return $decimalSeparator === ',' ? str_replace('.', ',', $str) : $str;
    }

    /**
     * @param array<int, string> $fields
     */
    private function encodeCsvLine(array $fields, string $separator): string
    {
        $encoded = [];
        foreach ($fields as $value) {
            $clean = preg_replace('/[\r\n]+/', ' ', $value) ?? $value;
            if (str_contains($clean, $separator) || str_contains($clean, '"')) {
                $encoded[] = '"' . str_replace('"', '""', $clean) . '"';
            } else {
                $encoded[] = $clean;
            }
        }

        return implode($separator, $encoded);
    }
}
