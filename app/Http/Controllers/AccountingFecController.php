<?php

namespace App\Http\Controllers;

use App\Events\ModelChanged;
use App\Exceptions\AccountingValidationException;
use App\Models\AccountingAccount;
use App\Models\AccountingJournal;
use App\Models\CompanySetting;
use App\Models\User;
use App\Services\Accounting\AccountingAutoPostingService;
use App\Services\Accounting\AccountingEntryService;
use App\Services\Accounting\AccountingFecPermissionGuard;
use App\Services\Accounting\AccountingReferenceDataService;
use App\Services\Accounting\FecExportService;
use App\Services\Kpi\KpiCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Stage 8B — Accounting Ledger & FEC Export HTTP Controller.
 *
 * Security invariants (Safeguards #5, #7, #9, #10):
 * - Every action calls AccountingFecPermissionGuard::assertPermission() fresh against DB.
 *   ZERO Admin / Super Admin or wildcard `<module>.manage` bypass.
 * - Validated or numbered accounting entries are strictly immutable (PUT/PATCH/DELETE rejected with HTTP 422).
 * - WebSocket broadcasts on private channel `accounting-fec` contain minimal metadata only
 *   (no sensitive line amounts or account balances).
 */
class AccountingFecController extends Controller
{
    public function __construct(
        private readonly AccountingFecPermissionGuard $guard,
        private readonly AccountingReferenceDataService $referenceData,
        private readonly AccountingEntryService $entryService,
        private readonly AccountingAutoPostingService $autoPosting,
        private readonly FecExportService $exportService,
    ) {
    }

    /**
     * GET /api/accounting/fec/overview?year=YYYY
     */
    public function overview(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VIEW);
        $fiscalYear = $this->resolveFiscalYear($request->query('year'));

        $this->referenceData->ensureSeeded($fiscalYear);
        $this->referenceData->ensureFiscalYearMappings($fiscalYear);

        $rawPreview = $this->exportService->preview($fiscalYear);
        $mappingsData = $this->referenceData->getMappingsForYear($fiscalYear);
        $rawSummary = $rawPreview['summary'];

        // Collect detailed diagnostic arrays from blockers for structured overview summary
        $missingNumbers = [];
        $duplicateNumbers = [];
        $unconfirmedKeys = [];
        $sourceAnomalies = [];

        foreach ($rawPreview['blockers'] as $blocker) {
            $code = (string) ($blocker['code'] ?? '');
            $details = $blocker['details'] ?? [];

            if (($code === 'sequence_gap' || $code === 'sequence_gap_draft_in_range') && is_array($details)) {
                foreach ($details as $num) {
                    if (is_numeric($num)) {
                        $missingNumbers[] = (int) $num;
                    }
                }
            } elseif ($code === 'sequence_duplicate' && is_array($details)) {
                foreach ($details as $item) {
                    if (is_array($item) && isset($item['entry_number'])) {
                        $duplicateNumbers[] = (int) $item['entry_number'];
                    } elseif (is_numeric($item)) {
                        $duplicateNumbers[] = (int) $item;
                    }
                }
            } elseif ($code === 'unconfirmed_mappings' && is_array($details)) {
                foreach ($details as $item) {
                    if (is_array($item) && !empty($item['mapping_key'])) {
                        $unconfirmedKeys[] = (string) $item['mapping_key'];
                    }
                }
            } elseif ($code === 'source_anomalies' && is_array($details)) {
                $sourceAnomalies = $details;
            }
        }

        // If preview truncated source_anomalies at 25, fetch full list for the anomalies table
        $sourceAnomalyCount = (int) ($rawSummary['source_anomaly_count'] ?? 0);
        if ($sourceAnomalyCount > count($sourceAnomalies)) {
            $inspection = $this->autoPosting->inspectFiscalYearSources($fiscalYear);
            $sourceAnomalies = $inspection['anomalies'];
        }

        $missingNumbers = array_values(array_unique($missingNumbers));
        sort($missingNumbers);
        $duplicateNumbers = array_values(array_unique($duplicateNumbers));
        sort($duplicateNumbers);
        $unconfirmedKeys = array_values(array_unique($unconfirmedKeys));

        // Compute required mapping progress (core + any conditional keys flagged in preview)
        $requiredKeysSet = [];
        foreach ($mappingsData['mappings'] as $m) {
            if (!empty($m['required_core'])) {
                $requiredKeysSet[(string) $m['mapping_key']] = true;
            }
        }
        foreach ($unconfirmedKeys as $uk) {
            $requiredKeysSet[$uk] = true;
        }

        $unmappedKeys = [];
        $confirmedRequiredCount = 0;
        foreach ($mappingsData['mappings'] as $m) {
            $k = (string) $m['mapping_key'];
            $hasCode = trim((string) ($m['account_code'] ?? '')) !== '';
            if (!$hasCode && isset($requiredKeysSet[$k])) {
                $unmappedKeys[] = $k;
            }
            if (isset($requiredKeysSet[$k]) && !empty($m['is_confirmed']) && !empty($m['account_is_active']) && $hasCode) {
                $confirmedRequiredCount++;
            }
        }

        $requiredMappingsCount = count($requiredKeysSet);
        $mappingsConfirmed = (bool) ($mappingsData['summary']['all_core_confirmed'] ?? false) && empty($unconfirmedKeys);

        $debitCents = AccountingEntryService::toCents($rawSummary['total_debit'] ?? 0);
        $creditCents = AccountingEntryService::toCents($rawSummary['total_credit'] ?? 0);
        $balanceDelta = AccountingEntryService::fromCents(abs($debitCents - $creditCents));

        $formattedBlockers = array_map(
            fn (array $blocker): array => $this->formatBlockerForUi($blocker),
            $rawPreview['blockers']
        );

        $permMap = $this->guard->permissionsMapForUser($actor);

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'company' => [
                'name' => CompanySetting::getValue('company_name')
                    ?: CompanySetting::getValue('name')
                    ?: config('app.name', 'Jupiter'),
                'ice' => CompanySetting::getValue('ice'),
                'tva_number' => CompanySetting::getValue('tva_number') ?: CompanySetting::getValue('tva'),
                'city' => CompanySetting::getValue('company_city') ?: CompanySetting::getValue('company_origin'),
            ],
            'fiscal_year_status' => $rawPreview['is_closed'],
            'preview' => [
                'can_export_complete' => (bool) $rawPreview['ready_for_complete_export'],
                'can_export_partial' => (bool) $rawPreview['ready_for_partial_export'],
                'allow_partial_export' => (bool) ($rawPreview['settings']['allow_partial_export'] ?? false),
                'summary' => [
                    'validated_entries_count' => (int) ($rawSummary['validated_entry_count'] ?? 0),
                    'validated_lines_count' => (int) ($rawSummary['validated_line_count'] ?? 0),
                    'draft_entries_count' => (int) ($rawSummary['draft_entry_count'] ?? 0),
                    'total_debit' => (string) ($rawSummary['total_debit'] ?? '0.00'),
                    'total_credit' => (string) ($rawSummary['total_credit'] ?? '0.00'),
                    'balance_delta' => $balanceDelta,
                    'is_balanced' => (bool) ($rawSummary['is_balanced'] ?? true),
                    'sequence_ok' => (bool) ($rawSummary['sequence_ok'] ?? true),
                    'missing_numbers' => $missingNumbers,
                    'duplicate_numbers' => $duplicateNumbers,
                    'missing_document_count' => (int) ($rawSummary['missing_document_count'] ?? 0),
                    'unmapped_keys' => array_values(array_unique($unmappedKeys)),
                    'unconfirmed_keys' => $unconfirmedKeys,
                    'source_anomalies_count' => $sourceAnomalyCount,
                    'unposted_sources_count' => (int) ($rawSummary['unposted_source_count'] ?? 0),
                ],
                'blockers' => $formattedBlockers,
                'source_anomalies' => array_values($sourceAnomalies),
                'mappings_confirmed' => $mappingsConfirmed,
                'mappings_count' => $requiredMappingsCount,
                'confirmed_mappings_count' => $confirmedRequiredCount,
                'fec_headers' => $rawPreview['fec_headers'],
                'legal_notice_fr' => $rawPreview['legal_notice_fr'],
            ],
            'settings' => $rawPreview['settings'],
            'recent_exports' => $rawPreview['recent_exports'],
            'permissions' => [
                'view' => (bool) ($permMap[AccountingFecPermissionGuard::PERM_VIEW] ?? false),
                'validate' => (bool) ($permMap[AccountingFecPermissionGuard::PERM_VALIDATE] ?? false),
                'backfill' => (bool) ($permMap[AccountingFecPermissionGuard::PERM_BACKFILL] ?? false),
                'manage_mappings' => (bool) ($permMap[AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS] ?? false),
                'export' => (bool) ($permMap[AccountingFecPermissionGuard::PERM_EXPORT] ?? false),
            ],
        ]);
    }

    /**
     * GET /api/accounting/fec/entries?year=YYYY&journal=&status=&search=&per_page=25&page=1
     */
    public function entries(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VIEW);
        $fiscalYear = $this->resolveFiscalYear($request->query('year'));
        $this->referenceData->ensureSeeded($fiscalYear);

        $validated = $request->validate([
            'journal' => ['nullable', 'string', 'max:16'],
            'journal_code' => ['nullable', 'string', 'max:16'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'validated'])],
            'search' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
        ]);

        $filters = [
            'journal_code' => $validated['journal'] ?? ($validated['journal_code'] ?? null),
            'status' => $validated['status'] ?? null,
            'search' => $validated['search'] ?? null,
            'date_from' => $validated['date_from'] ?? null,
            'date_to' => $validated['date_to'] ?? null,
            'per_page' => $validated['per_page'] ?? 25,
            'page' => $validated['page'] ?? 1,
            'sort_dir' => $validated['sort_dir'] ?? 'desc',
        ];

        $result = $this->entryService->listEntries($fiscalYear, $filters);
        $entriesData = array_map(
            fn (array $entry): array => $this->attachLineDocumentMetadata($entry),
            $result['data']
        );

        $journals = AccountingJournal::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'code', 'label', 'is_active']);

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'entries' => [
                'data' => $entriesData,
                'current_page' => (int) ($result['meta']['page'] ?? 1),
                'last_page' => (int) ($result['meta']['last_page'] ?? 1),
                'per_page' => (int) ($result['meta']['per_page'] ?? 25),
                'total' => (int) ($result['meta']['total_entries'] ?? 0),
                'meta' => $result['meta'],
            ],
            'journals' => $journals,
        ]);
    }

    /**
     * POST /api/accounting/fec/entries/{fiscalYear}/{entryNumber}/validate
     */
    public function validateEntry(Request $request, int $fiscalYear, int $entryNumber): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VALIDATE);

        $entry = $this->entryService->validateEntry($fiscalYear, $entryNumber, $actor);

        $this->broadcastFecEvent(
            'AccountingEntry',
            'validated',
            $entryNumber,
            $actor,
            [
                'fiscal_year' => $fiscalYear,
                'entry_number' => $entryNumber,
                'journal_code' => $entry['journal_code'] ?? null,
                'status' => $entry['status'] ?? 'validated',
            ]
        );

        return response()->json([
            'ok' => true,
            'message' => "Écriture #{$entryNumber} ({$fiscalYear}) validée définitivement.",
            'entry' => $this->attachLineDocumentMetadata($entry),
            'snackbar' => [
                'title' => "Écriture #{$entryNumber} validée",
                'type' => 'success',
                'fiscal_year' => $fiscalYear,
                'entry_number' => $entryNumber,
            ],
        ]);
    }

    /**
     * POST /api/accounting/fec/entries/{fiscalYear}/{entryNumber}/reverse
     */
    public function reverseEntry(Request $request, int $fiscalYear, int $entryNumber): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VALIDATE);

        $validated = $request->validate([
            'justification' => ['required', 'string', 'min:5', 'max:2000'],
            'entry_date' => ['nullable', 'date'],
        ]);

        $reversal = $this->entryService->reverseEntry(
            $fiscalYear,
            $entryNumber,
            $validated['justification'],
            $actor,
            $validated['entry_date'] ?? null
        );

        $revNumber = (int) ($reversal['entry_number'] ?? 0);
        $revYear = (int) ($reversal['fiscal_year'] ?? $fiscalYear);

        $this->broadcastFecEvent(
            'AccountingEntry',
            'reversed',
            $revNumber,
            $actor,
            [
                'fiscal_year' => $revYear,
                'entry_number' => $revNumber,
                'journal_code' => $reversal['journal_code'] ?? AccountingJournal::CODE_OD,
                'reversed_fiscal_year' => $fiscalYear,
                'reversed_entry_number' => $entryNumber,
                'status' => $reversal['status'] ?? 'draft',
            ]
        );

        return response()->json([
            'ok' => true,
            'message' => "Écriture d'extourne OD #{$revNumber} créée en contrepassation de #{$entryNumber}.",
            'reversal_entry' => $this->attachLineDocumentMetadata($reversal),
            'snackbar' => [
                'title' => "Extourne OD #{$revNumber} créée",
                'type' => 'success',
                'fiscal_year' => $revYear,
                'entry_number' => $revNumber,
            ],
        ], 201);
    }

    /**
     * POST /api/accounting/fec/entries/manual-od
     */
    public function createManualOd(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VALIDATE);

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'entry_date' => ['required', 'date'],
            'label' => ['required', 'string', 'min:2', 'max:255'],
            'justification' => ['required', 'string', 'min:5', 'max:2000'],
            'document_ref' => ['nullable', 'string', 'max:255'],
            'document_date' => ['nullable', 'date'],
            'lines' => ['required', 'array', 'min:2'],
            'lines.*.general_account_code' => ['required', 'string', 'max:32'],
            'lines.*.auxiliary_account_code' => ['nullable', 'string', 'max:32'],
            'lines.*.auxiliary_account_label' => ['nullable', 'string', 'max:255'],
            'lines.*.label' => ['nullable', 'string', 'max:255'],
            'lines.*.debit' => ['nullable', 'numeric', 'min:0'],
            'lines.*.credit' => ['nullable', 'numeric', 'min:0'],
        ]);

        $this->referenceData->ensureSeeded((int) $validated['fiscal_year']);
        $entry = $this->entryService->createManualOd($validated, $actor);

        $entryNumber = (int) ($entry['entry_number'] ?? 0);
        $entryYear = (int) ($entry['fiscal_year'] ?? (int) $validated['fiscal_year']);

        $this->broadcastFecEvent(
            'AccountingEntry',
            'created',
            $entryNumber,
            $actor,
            [
                'fiscal_year' => $entryYear,
                'entry_number' => $entryNumber,
                'journal_code' => AccountingJournal::CODE_OD,
                'status' => $entry['status'] ?? 'draft',
            ]
        );

        return response()->json([
            'ok' => true,
            'message' => "Écriture OD manuelle #{$entryNumber} enregistrée (brouillon).",
            'entry' => $this->attachLineDocumentMetadata($entry),
            'snackbar' => [
                'title' => "Écriture OD #{$entryNumber} créée",
                'type' => 'success',
                'fiscal_year' => $entryYear,
                'entry_number' => $entryNumber,
            ],
        ], 201);
    }

    /**
     * PUT|PATCH|DELETE /api/accounting/fec/entries/{fiscalYear}/{entryNumber}
     * Always rejected with HTTP 422 to enforce legal immutability (Safeguard #5).
     */
    public function rejectEntryMutation(Request $request, int $fiscalYear, int $entryNumber): JsonResponse
    {
        $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VALIDATE);

        return response()->json([
            'ok' => false,
            'error' => 'accounting_entry_immutable',
            'message' => "Les écritures comptables validées ou numérotées sont immuables et ne peuvent être ni modifiées ni supprimées. Utilisez une écriture d'extourne (OD).",
        ], 422);
    }

    /**
     * GET /api/accounting/fec/accounts
     */
    public function accounts(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VIEW);
        $this->referenceData->ensureSeeded();

        $accounts = AccountingAccount::query()
            ->orderBy('code')
            ->get();

        $journals = AccountingJournal::query()
            ->orderBy('id')
            ->get(['id', 'code', 'label', 'is_active']);

        return response()->json([
            'ok' => true,
            'accounts' => $accounts,
            'journals' => $journals,
        ]);
    }

    /**
     * POST /api/accounting/fec/accounts
     */
    public function storeAccount(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS);
        $this->referenceData->ensureSeeded();

        $validated = $request->validate([
            'code' => ['required', 'string', 'min:4', 'max:32'],
            'label' => ['required', 'string', 'min:2', 'max:255'],
            'class' => ['required', 'integer', 'min:1', 'max:7'],
            'is_auxiliary' => ['nullable', 'boolean'],
            'parent_code' => ['nullable', 'string', 'max:32'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $account = $this->referenceData->createAccount($validated, $actor);

        $this->broadcastFecEvent(
            'AccountingAccount',
            'created',
            (int) $account->id,
            $actor,
            [
                'id' => (int) $account->id,
                'code' => $account->code,
                'class' => (int) $account->class,
                'is_active' => (bool) $account->is_active,
            ]
        );

        return response()->json([
            'ok' => true,
            'account' => $account,
            'snackbar' => [
                'title' => "Compte CGNC {$account->code} créé",
                'type' => 'success',
                'code' => $account->code,
            ],
        ], 201);
    }

    /**
     * PUT /api/accounting/fec/accounts/{account}
     */
    public function updateAccount(Request $request, AccountingAccount $account): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS);

        $validated = $request->validate([
            'label' => ['sometimes', 'required', 'string', 'min:2', 'max:255'],
            'class' => ['sometimes', 'required', 'integer', 'min:1', 'max:7'],
            'is_active' => ['sometimes', 'boolean'],
            'parent_code' => ['nullable', 'string', 'max:32'],
        ]);

        $updated = $this->referenceData->updateAccount($account, $validated, $actor);

        $this->broadcastFecEvent(
            'AccountingAccount',
            'updated',
            (int) $updated->id,
            $actor,
            [
                'id' => (int) $updated->id,
                'code' => $updated->code,
                'class' => (int) $updated->class,
                'is_active' => (bool) $updated->is_active,
            ]
        );

        return response()->json([
            'ok' => true,
            'account' => $updated,
            'snackbar' => [
                'title' => "Compte CGNC {$updated->code} mis à jour",
                'type' => 'success',
                'code' => $updated->code,
            ],
        ]);
    }

    /**
     * GET /api/accounting/fec/mappings?year=YYYY
     */
    public function mappings(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VIEW);
        $fiscalYear = $this->resolveFiscalYear($request->query('year'));
        $this->referenceData->ensureSeeded($fiscalYear);

        $data = $this->referenceData->getMappingsForYear($fiscalYear);

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'mappings' => $this->formatMappingsPayload($data['mappings']),
            'all_required_confirmed' => (bool) ($data['summary']['all_core_confirmed'] ?? false),
        ]);
    }

    /**
     * PUT /api/accounting/fec/mappings
     */
    public function updateMappings(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS);

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'mappings' => ['required', 'array', 'min:1'],
            'mappings.*.mapping_key' => ['required', 'string', 'max:64'],
            'mappings.*.account_code' => ['nullable', 'string', 'max:32'],
            'mappings.*.notes' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        $fiscalYear = (int) $validated['fiscal_year'];
        $confirm = (bool) ($validated['confirm'] ?? false);
        $this->referenceData->ensureSeeded($fiscalYear);

        $definitions = $this->referenceData->getMappingDefinitions();
        $updatedCount = 0;

        foreach ($validated['mappings'] as $item) {
            $key = (string) $item['mapping_key'];
            $accountCode = array_key_exists('account_code', $item) ? $item['account_code'] : null;
            $cleanCode = $accountCode !== null ? trim((string) $accountCode) : '';
            $isRequiredCore = (bool) ($definitions[$key]['required_core'] ?? false);

            // Optional unmapped keys (e.g. payment_offset) remain unconfirmed when account_code is empty;
            // empty required core keys still fail strictly inside updateMapping() when confirm=true.
            $confirmRow = $confirm && ($cleanCode !== '' || $isRequiredCore);

            $this->referenceData->updateMapping(
                $fiscalYear,
                $key,
                $cleanCode !== '' ? $cleanCode : null,
                $confirmRow,
                array_key_exists('notes', $item) ? ($item['notes'] !== null ? (string) $item['notes'] : null) : null,
                $actor
            );
            $updatedCount++;
        }

        $reloaded = $this->referenceData->getMappingsForYear($fiscalYear);

        $this->broadcastFecEvent(
            'AccountingAccountMapping',
            'updated',
            $fiscalYear,
            $actor,
            [
                'fiscal_year' => $fiscalYear,
                'updated_count' => $updatedCount,
                'all_required_confirmed' => (bool) ($reloaded['summary']['all_core_confirmed'] ?? false),
            ]
        );

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'mappings' => $this->formatMappingsPayload($reloaded['mappings']),
            'all_required_confirmed' => (bool) ($reloaded['summary']['all_core_confirmed'] ?? false),
            'snackbar' => [
                'title' => "Mappings CGNC ({$fiscalYear}) enregistrés",
                'type' => 'success',
                'fiscal_year' => $fiscalYear,
                'updated_count' => $updatedCount,
            ],
        ]);
    }

    /**
     * POST /api/accounting/fec/mappings/confirm
     */
    public function confirmMappings(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS);

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'mapping_keys' => ['nullable', 'array'],
            'mapping_keys.*' => ['string', 'max:64'],
            'confirm_all' => ['nullable', 'boolean'],
        ]);

        $fiscalYear = (int) $validated['fiscal_year'];
        $this->referenceData->ensureSeeded($fiscalYear);

        $confirmAll = (bool) ($validated['confirm_all'] ?? false);
        $keys = (!$confirmAll && !empty($validated['mapping_keys']))
            ? array_values(array_unique($validated['mapping_keys']))
            : null;

        $confirmResult = $this->referenceData->confirmFiscalYearMappings($fiscalYear, $actor, $keys);
        $reloaded = $this->referenceData->getMappingsForYear($fiscalYear);

        $this->broadcastFecEvent(
            'AccountingAccountMapping',
            'confirmed',
            $fiscalYear,
            $actor,
            [
                'fiscal_year' => $fiscalYear,
                'updated_count' => (int) ($confirmResult['confirmed_count'] ?? 0),
                'all_required_confirmed' => (bool) ($reloaded['summary']['all_core_confirmed'] ?? false),
            ]
        );

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'confirmed_count' => (int) ($confirmResult['confirmed_count'] ?? 0),
            'skipped_unmapped' => $confirmResult['skipped_unmapped'] ?? [],
            'mappings' => $this->formatMappingsPayload($reloaded['mappings']),
            'all_required_confirmed' => (bool) ($reloaded['summary']['all_core_confirmed'] ?? false),
            'snackbar' => [
                'title' => "Mappings CGNC ({$fiscalYear}) confirmés par le comptable",
                'type' => 'success',
                'fiscal_year' => $fiscalYear,
                'confirmed_count' => (int) ($confirmResult['confirmed_count'] ?? 0),
            ],
        ]);
    }

    /**
     * GET /api/accounting/fec/settings
     */
    public function settings(Request $request): JsonResponse
    {
        $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_VIEW);
        $this->referenceData->ensureSeeded();

        $settings = $this->referenceData->getOrCreateSettings();

        return response()->json([
            'ok' => true,
            'settings' => $this->formatSettingsPayload($settings),
        ]);
    }

    /**
     * PUT /api/accounting/fec/settings
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS);
        $this->referenceData->ensureSeeded();

        // Preserve TAB separator before Laravel's TrimStrings / ConvertEmptyStringsToNull middleware strips "\t" to null
        $rawContent = $request->getContent();
        if (is_string($rawContent) && $rawContent !== '') {
            $decodedRaw = json_decode($rawContent, true);
            if (is_array($decodedRaw) && array_key_exists('separator', $decodedRaw) && is_string($decodedRaw['separator'])) {
                if (
                    $decodedRaw['separator'] === "\t"
                    || $decodedRaw['separator'] === '\t'
                    || strtolower(trim($decodedRaw['separator'])) === 'tab'
                ) {
                    $request->merge(['separator' => 'tab']);
                }
            }
        }

        $inputSeparator = $request->input('separator');
        if (
            is_string($inputSeparator)
            && ($inputSeparator === "\t" || $inputSeparator === '\t' || strtolower(trim($inputSeparator)) === 'tab')
        ) {
            $request->merge(['separator' => 'tab']);
        }

        $validated = $request->validate([
            'separator' => ['sometimes', 'string', 'max:8'],
            'encoding' => ['sometimes', 'string', 'max:32'],
            'decimal_separator' => ['sometimes', 'string', 'max:4'],
            'date_format' => ['sometimes', 'string', 'max:32'],
            'filename_pattern' => ['sometimes', 'string', 'min:3', 'max:160'],
            'allow_partial_export' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->referenceData->updateSettings($validated, $actor);
        $payload = $this->formatSettingsPayload($updated);

        $this->broadcastFecEvent(
            'AccountingFecSetting',
            'updated',
            (int) $updated->id,
            $actor,
            $payload
        );

        return response()->json([
            'ok' => true,
            'settings' => $payload,
            'snackbar' => [
                'title' => 'Paramètres de format FEC enregistrés',
                'type' => 'success',
            ],
        ]);
    }

    /**
     * POST /api/accounting/fec/backfill
     */
    public function backfill(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_BACKFILL);

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'include_opening_balances' => ['nullable', 'boolean'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $fiscalYear = (int) $validated['fiscal_year'];
        $includeOpening = array_key_exists('include_opening_balances', $validated)
            ? (bool) $validated['include_opening_balances']
            : true;
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $report = $this->autoPosting->backfillFiscalYear($fiscalYear, $actor, [
            'include_opening_balances' => $includeOpening,
            'dry_run' => $dryRun,
        ]);

        if (!$dryRun && ((int) ($report['created_entries'] ?? 0)) > 0) {
            $this->broadcastFecEvent(
                'AccountingEntry',
                'backfilled',
                $fiscalYear,
                $actor,
                [
                    'fiscal_year' => $fiscalYear,
                    'created_entries' => (int) ($report['created_entries'] ?? 0),
                    'opening_entries_created' => (int) ($report['opening_entries_created'] ?? 0),
                ]
            );
        }

        return response()->json([
            'ok' => true,
            'dry_run' => $dryRun,
            'fiscal_year' => $fiscalYear,
            'report' => $report,
            'snackbar' => [
                'title' => $dryRun
                    ? "Simulation de reprise ({$fiscalYear}) terminée"
                    : "Reprise comptable ({$fiscalYear}) exécutée",
                'type' => ((int) ($report['blocked_anomalies'] ?? 0)) > 0 ? 'warning' : 'success',
                'fiscal_year' => $fiscalYear,
                'created_entries' => (int) ($report['created_entries'] ?? 0),
                'skipped_existing' => (int) ($report['skipped_existing'] ?? 0),
                'blocked_anomalies' => (int) ($report['blocked_anomalies'] ?? 0),
            ],
        ]);
    }

    /**
     * POST /api/accounting/fec/opening-balances
     */
    public function openingBalances(Request $request): JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_BACKFILL);

        $validated = $request->validate([
            'fiscal_year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $fiscalYear = (int) $validated['fiscal_year'];
        $dryRun = (bool) ($validated['dry_run'] ?? false);

        $report = $this->autoPosting->generateOpeningBalances($fiscalYear, $actor, $dryRun);
        $report['opening_entries_created'] = (int) ($report['created_entries'] ?? 0);

        if (!$dryRun && ((int) ($report['created_entries'] ?? 0)) > 0) {
            $this->broadcastFecEvent(
                'AccountingEntry',
                'opening_generated',
                $fiscalYear,
                $actor,
                [
                    'fiscal_year' => $fiscalYear,
                    'created_entries' => (int) ($report['created_entries'] ?? 0),
                    'journal_code' => AccountingJournal::CODE_AN,
                ]
            );
        }

        return response()->json([
            'ok' => true,
            'fiscal_year' => $fiscalYear,
            'dry_run' => $dryRun,
            'report' => $report,
            'snackbar' => [
                'title' => "À-Nouveaux ({$fiscalYear}) générés",
                'type' => ((int) ($report['blocked_anomalies'] ?? 0)) > 0 ? 'warning' : 'success',
                'fiscal_year' => $fiscalYear,
                'created_entries' => (int) ($report['created_entries'] ?? 0),
            ],
        ]);
    }

    /**
     * GET /api/accounting/fec/export?year=YYYY&mode=complete|partial
     */
    public function export(Request $request): Response|JsonResponse
    {
        $actor = $this->guard->assertPermission($request->user(), AccountingFecPermissionGuard::PERM_EXPORT);
        $fiscalYear = $this->resolveFiscalYear($request->query('year'));

        $validated = $request->validate([
            'mode' => ['nullable', 'string', Rule::in(['complete', 'partial'])],
        ]);

        $mode = (string) ($validated['mode'] ?? 'complete');

        try {
            $result = $this->exportService->generateExport($fiscalYear, $actor, $mode);
        } catch (AccountingValidationException $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
                'blockers' => array_map(
                    fn (array $blocker): array => $this->formatBlockerForUi($blocker),
                    $e->blockers()
                ),
            ], 422);
        }

        $exportRecord = $result['export_record'];

        // Safeguard #10: Broadcast only non-sensitive export metadata (no amounts / account details)
        $this->broadcastFecEvent(
            'AccountingFecExport',
            'exported',
            (int) $exportRecord->id,
            $actor,
            [
                'id' => (int) $exportRecord->id,
                'fiscal_year' => $fiscalYear,
                'export_mode' => $result['export_mode'],
                'filename' => $result['filename'],
                'entry_count' => (int) $result['entry_count'],
                'line_count' => (int) $result['line_count'],
                'file_sha256' => $result['sha256'],
            ]
        );

        $safeQuotedName = str_replace(['"', "\r", "\n"], '', $result['filename']);

        return response($result['content'], 200, [
            'Content-Type' => $result['content_type'],
            'Content-Disposition' => "attachment; filename=\"{$safeQuotedName}\"; filename*=UTF-8''" . rawurlencode($result['filename']),
            'X-FEC-Export-Mode' => $result['export_mode'],
            'X-FEC-File-Sha256' => $result['sha256'],
            'X-FEC-Entry-Count' => (string) $result['entry_count'],
            'X-FEC-Line-Count' => (string) $result['line_count'],
            'Access-Control-Expose-Headers' => 'Content-Disposition, X-FEC-Export-Mode, X-FEC-File-Sha256, X-FEC-Entry-Count, X-FEC-Line-Count',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function resolveFiscalYear(mixed $rawYear): int
    {
        if ($rawYear === null || $rawYear === '') {
            return (int) date('Y');
        }

        $year = (int) $rawYear;
        if ($year < 2000 || $year > 2100) {
            throw new AccountingValidationException(
                'Exercice fiscal invalide (doit être compris entre 2000 et 2100).',
                [['code' => 'invalid_fiscal_year', 'message_fr' => 'Exercice fiscal invalide (2000-2100).']]
            );
        }

        return $year;
    }

    /**
     * Ensure every mapping row exposes both `required` (contract #75) and `required_core`.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function formatMappingsPayload(array $rows): array
    {
        return array_map(static function (array $row): array {
            $row['required'] = (bool) ($row['required_core'] ?? false);
            return $row;
        }, $rows);
    }

    /**
     * @param \App\Models\AccountingFecSetting $settings
     * @return array<string, mixed>
     */
    private function formatSettingsPayload(\App\Models\AccountingFecSetting $settings): array
    {
        $year = (int) date('Y');
        return [
            'id' => (int) $settings->id,
            'separator' => $settings->separator,
            'encoding' => $settings->encoding,
            'decimal_separator' => $settings->decimal_separator,
            'date_format' => $settings->date_format,
            'filename_pattern' => $settings->filename_pattern,
            'allow_partial_export' => (bool) $settings->allow_partial_export,
            'resolved_filename_complete' => $this->exportService->resolveFilename($year, $settings, 'complete'),
            'resolved_filename_partial' => $this->exportService->resolveFilename($year, $settings, 'partial'),
            'updated_by' => $settings->updated_by !== null ? (int) $settings->updated_by : null,
            'updated_at' => $settings->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Attach entry-level document_ref & document_date onto each line so frontend tables
     * matching contract #75 can render line-level piece references seamlessly.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function attachLineDocumentMetadata(array $entry): array
    {
        $docRef = $entry['document_ref'] ?? null;
        $docDate = $entry['document_date'] ?? null;
        if (!empty($entry['lines']) && is_array($entry['lines'])) {
            $entry['lines'] = array_map(static function (array $line) use ($docRef, $docDate): array {
                $line['document_ref'] = $line['document_ref'] ?? $docRef;
                $line['document_date'] = $line['document_date'] ?? $docDate;
                return $line;
            }, $entry['lines']);
        }

        return $entry;
    }

    /**
     * Normalize blocker `details` into clean display-safe strings when structured sub-arrays are returned,
     * avoiding `[object Object]` rendering while keeping structured diagnostics intact on `source_anomalies`.
     *
     * @param array<string, mixed> $blocker
     * @return array<string, mixed>
     */
    private function formatBlockerForUi(array $blocker): array
    {
        $details = $blocker['details'] ?? null;
        if (!is_array($details) || empty($details)) {
            return $blocker;
        }

        $formatted = [];
        foreach (array_slice($details, 0, 12) as $item) {
            if (!is_array($item)) {
                $formatted[] = is_numeric($item) ? ('#' . (int) $item) : (string) $item;
                continue;
            }

            if (isset($item['mapping_key'])) {
                $formatted[] = (string) $item['mapping_key'];
            } elseif (isset($item['source_type'], $item['source_id'])) {
                $codeSuffix = !empty($item['code']) ? " ({$item['code']})" : '';
                $formatted[] = "{$item['source_type']} #{$item['source_id']}{$codeSuffix}";
            } elseif (isset($item['entry_number'])) {
                $formatted[] = '#' . (int) $item['entry_number'];
            } elseif (isset($item['total_debit'], $item['total_credit'])) {
                $formatted[] = "Débit {$item['total_debit']} ≠ Crédit {$item['total_credit']}";
            } elseif (isset($item['message_fr'])) {
                $formatted[] = (string) $item['message_fr'];
            }
        }

        $blocker['details'] = $formatted;

        return $blocker;
    }

    /**
     * Broadcast a real-time sync event on the private `accounting-fec` channel.
     * Strictly non-fatal when WebSocket/Reverb is unavailable.
     *
     * @param array<string, mixed> $recordData
     */
    private function broadcastFecEvent(
        string $model,
        string $action,
        int $recordId,
        User $actor,
        array $recordData = []
    ): void {
        KpiCacheService::bumpIfRelevant($model);

        try {
            broadcast(new ModelChanged(
                $model,
                $action,
                $recordId,
                $actor->name ?? 'System',
                $recordData,
                (int) $actor->id,
                AccountingFecPermissionGuard::PERM_VIEW
            ))->toOthers();
        } catch (\Throwable $e) {
            Log::warning("[AccountingFecController] Broadcast {$model}:{$action} failed: " . $e->getMessage());
        }
    }
}
