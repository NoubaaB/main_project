<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingValidationException;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingFecSetting;
use App\Models\AccountingJournal;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Manages CGNC chart of accounts, journals, versioned per-fiscal-year account mappings
 * (always starting UNCONFIRMED until an accountant explicitly confirms them),
 * auxiliary partner accounts, and configurable FEC format settings.
 */
class AccountingReferenceDataService
{
    /**
     * Standard accounting journals (CNC Opinion No. 24).
     *
     * @var array<int, array{code: string, label: string}>
     */
    public const DEFAULT_JOURNALS = [
        ['code' => AccountingJournal::CODE_VT, 'label' => 'Journal des ventes'],
        ['code' => AccountingJournal::CODE_AC, 'label' => 'Journal des achats'],
        ['code' => AccountingJournal::CODE_BQ, 'label' => 'Journal de banque'],
        ['code' => AccountingJournal::CODE_CA, 'label' => 'Journal de caisse'],
        ['code' => AccountingJournal::CODE_OD, 'label' => 'Opérations diverses'],
        ['code' => AccountingJournal::CODE_AN, 'label' => 'À-Nouveaux (Reprise des soldes)'],
    ];

    /**
     * Verified Moroccan CGNC (Plan Comptable Général Marocain) starting subset
     * tailored to a fish-processing / cold-storage enterprise.
     * Editable by the accountant in settings.
     *
     * @var array<int, array{code: string, label: string, class: int}>
     */
    public const DEFAULT_CGNC_ACCOUNTS = [
        ['code' => '1161', 'label' => 'Report à nouveau (solde créditeur)', 'class' => 1],
        ['code' => '1169', 'label' => 'Report à nouveau (solde débiteur)', 'class' => 1],
        ['code' => '3421', 'label' => 'Clients', 'class' => 3],
        ['code' => '3425', 'label' => 'Clients - effets à recevoir', 'class' => 3],
        ['code' => '34551', 'label' => 'État - TVA récupérable sur immobilisations', 'class' => 3],
        ['code' => '34552', 'label' => 'État - TVA récupérable sur charges', 'class' => 3],
        ['code' => '4411', 'label' => 'Fournisseurs', 'class' => 4],
        ['code' => '4415', 'label' => 'Fournisseurs - effets à payer', 'class' => 4],
        ['code' => '4455', 'label' => 'État - TVA facturée', 'class' => 4],
        ['code' => '44551', 'label' => 'État - TVA facturée (taux normal 20%)', 'class' => 4],
        ['code' => '5141', 'label' => 'Banques (soldes débiteurs)', 'class' => 5],
        ['code' => '5161', 'label' => 'Caisses', 'class' => 5],
        ['code' => '6111', 'label' => 'Achats de marchandises', 'class' => 6],
        ['code' => '6121', 'label' => 'Achats de matières premières', 'class' => 6],
        ['code' => '6122', 'label' => 'Achats de matières et fournitures consommables', 'class' => 6],
        ['code' => '7111', 'label' => 'Ventes de marchandises au Maroc', 'class' => 7],
        ['code' => '7113', 'label' => "Ventes de marchandises à l'étranger", 'class' => 7],
        ['code' => '7121', 'label' => 'Ventes de biens produits au Maroc', 'class' => 7],
    ];

    /**
     * Authoritative per-fiscal-year CGNC mapping keys.
     * Core keys MUST be confirmed by the accountant before posting/exporting.
     * Optional/conditional keys are required whenever matching source documents exist.
     *
     * @var array<string, array{key: string, label_fr: string, default_account_code: ?string, required_core: bool, group: string, description_fr: string}>
     */
    public const MAPPING_DEFINITIONS = [
        'client_receivable' => [
            'key' => 'client_receivable',
            'label_fr' => 'Compte général Clients',
            'default_account_code' => '3421',
            'required_core' => true,
            'group' => 'sales',
            'description_fr' => 'Compte collectif clients (auxiliaires générés par client : 3421xxxx).',
        ],
        'sales_local' => [
            'key' => 'sales_local',
            'label_fr' => 'Ventes locales (HT)',
            'default_account_code' => '7111',
            'required_core' => true,
            'group' => 'sales',
            'description_fr' => 'Compte de produits crédité du montant HT pour les factures clients locales.',
        ],
        'vat_collected' => [
            'key' => 'vat_collected',
            'label_fr' => 'TVA facturée (ventes)',
            'default_account_code' => '4455',
            'required_core' => true,
            'group' => 'sales',
            'description_fr' => 'Compte de TVA collectée crédité lorsque tva_amount > 0 sur les factures clients.',
        ],
        'supplier_payable' => [
            'key' => 'supplier_payable',
            'label_fr' => 'Compte général Fournisseurs',
            'default_account_code' => '4411',
            'required_core' => true,
            'group' => 'purchases',
            'description_fr' => 'Compte collectif fournisseurs (auxiliaires générés par fournisseur : 4411xxxx).',
        ],
        'purchases_local' => [
            'key' => 'purchases_local',
            'label_fr' => 'Achats locaux (HT)',
            'default_account_code' => '6111',
            'required_core' => true,
            'group' => 'purchases',
            'description_fr' => 'Compte de charges débité du montant HT pour les factures fournisseurs.',
        ],
        'vat_recoverable' => [
            'key' => 'vat_recoverable',
            'label_fr' => 'TVA récupérable sur charges (achats)',
            'default_account_code' => '34552',
            'required_core' => true,
            'group' => 'purchases',
            'description_fr' => 'Compte CGNC 34552 débité lorsque tva_amount > 0 sur les factures fournisseurs.',
        ],
        'bank' => [
            'key' => 'bank',
            'label_fr' => 'Banque (virements & chèques)',
            'default_account_code' => '5141',
            'required_core' => true,
            'group' => 'treasury',
            'description_fr' => 'Compte de trésorerie utilisé pour les règlements par virement bancaire et chèque.',
        ],
        'cash' => [
            'key' => 'cash',
            'label_fr' => 'Caisse (espèces)',
            'default_account_code' => '5161',
            'required_core' => true,
            'group' => 'treasury',
            'description_fr' => 'Compte de trésorerie utilisé pour les règlements en espèces.',
        ],
        'sales_export' => [
            'key' => 'sales_export',
            'label_fr' => "Ventes à l'export (HT)",
            'default_account_code' => '7113',
            'required_core' => false,
            'group' => 'sales',
            'description_fr' => 'Compte de produits crédité pour les factures clients de type export.',
        ],
        'client_bill_of_exchange' => [
            'key' => 'client_bill_of_exchange',
            'label_fr' => 'Effets à recevoir (clients)',
            'default_account_code' => '3425',
            'required_core' => false,
            'group' => 'treasury',
            'description_fr' => 'Compte utilisé pour les règlements clients par effet de commerce (traite / LC).',
        ],
        'supplier_bill_of_exchange' => [
            'key' => 'supplier_bill_of_exchange',
            'label_fr' => 'Effets à payer (fournisseurs)',
            'default_account_code' => '4415',
            'required_core' => false,
            'group' => 'treasury',
            'description_fr' => 'Compte utilisé pour les règlements fournisseurs par effet de commerce.',
        ],
        'payment_offset' => [
            'key' => 'payment_offset',
            'label_fr' => 'Compensation (offset) — non mappé par défaut',
            'default_account_code' => null,
            'required_core' => false,
            'group' => 'treasury',
            'description_fr' => 'Laissé vide par défaut : tout règlement par compensation reste bloqué tant que le comptable ne définit et ne confirme pas un compte explicite.',
        ],
        'opening_balance_credit' => [
            'key' => 'opening_balance_credit',
            'label_fr' => "Contrepartie À-Nouveaux (solde créditeur)",
            'default_account_code' => '1161',
            'required_core' => false,
            'group' => 'opening',
            'description_fr' => "Compte CGNC utilisé en contrepartie créditrice lors de la reprise des soldes d'ouverture (AN).",
        ],
        'opening_balance_debit' => [
            'key' => 'opening_balance_debit',
            'label_fr' => "Contrepartie À-Nouveaux (solde débiteur)",
            'default_account_code' => '1169',
            'required_core' => false,
            'group' => 'opening',
            'description_fr' => "Compte CGNC utilisé en contrepartie débitrice lors de la reprise des soldes d'ouverture (AN).",
        ],
    ];

    /**
     * Idempotently seed journals, default CGNC accounts, default FEC settings,
     * and unconfirmed default mappings for the given fiscal year.
     */
    public function ensureSeeded(?int $fiscalYear = null): void
    {
        foreach (self::DEFAULT_JOURNALS as $j) {
            AccountingJournal::query()->firstOrCreate(
                ['code' => $j['code']],
                ['label' => $j['label'], 'is_active' => true]
            );
        }

        foreach (self::DEFAULT_CGNC_ACCOUNTS as $acc) {
            AccountingAccount::query()->firstOrCreate(
                ['code' => $acc['code']],
                [
                    'label' => $acc['label'],
                    'class' => $acc['class'],
                    'is_auxiliary' => false,
                    'parent_code' => null,
                    'auxiliary_entity_type' => null,
                    'auxiliary_entity_id' => null,
                    'is_active' => true,
                ]
            );
        }

        $this->getOrCreateSettings();

        $this->ensureFiscalYearMappings($fiscalYear ?? (int) date('Y'));
    }

    /**
     * Ensure all default mapping keys exist for a fiscal year (always created UNCONFIRMED).
     *
     * @return Collection<int, AccountingAccountMapping>
     */
    public function ensureFiscalYearMappings(int $fiscalYear): Collection
    {
        foreach (self::MAPPING_DEFINITIONS as $key => $def) {
            AccountingAccountMapping::query()->firstOrCreate(
                [
                    'fiscal_year' => $fiscalYear,
                    'mapping_key' => $key,
                ],
                [
                    'account_code' => $def['default_account_code'],
                    'version' => 1,
                    'is_confirmed' => false,
                    'confirmed_by' => null,
                    'confirmed_at' => null,
                    'updated_by' => null,
                    'notes' => null,
                ]
            );
        }

        return AccountingAccountMapping::query()
            ->where('fiscal_year', $fiscalYear)
            ->with(['account', 'confirmedBy:id,name', 'updatedBy:id,name'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getMappingDefinitions(): array
    {
        return self::MAPPING_DEFINITIONS;
    }

    /**
     * @return array<int, string>
     */
    public function coreMappingKeys(): array
    {
        $keys = [];
        foreach (self::MAPPING_DEFINITIONS as $key => $def) {
            if ($def['required_core']) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Return enriched mapping rows and confirmation summary for a fiscal year.
     *
     * @return array{fiscal_year: int, mappings: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function getMappingsForYear(int $fiscalYear): array
    {
        $rows = $this->ensureFiscalYearMappings($fiscalYear);
        $byKey = $rows->keyBy('mapping_key');

        $formatted = [];
        $confirmedCount = 0;
        $unconfirmedCoreCount = 0;

        foreach (self::MAPPING_DEFINITIONS as $key => $def) {
            /** @var AccountingAccountMapping|null $row */
            $row = $byKey->get($key);
            $account = $row?->account;
            $isConfirmed = (bool) ($row?->is_confirmed ?? false);
            $isAccountActive = $account !== null && (bool) $account->is_active;

            if ($isConfirmed && $isAccountActive) {
                $confirmedCount++;
            }
            if ($def['required_core'] && (!$isConfirmed || !$isAccountActive || empty($row?->account_code))) {
                $unconfirmedCoreCount++;
            }

            $formatted[] = [
                'id' => $row?->id,
                'fiscal_year' => $fiscalYear,
                'mapping_key' => $key,
                'label_fr' => $def['label_fr'],
                'description_fr' => $def['description_fr'],
                'group' => $def['group'],
                'required_core' => $def['required_core'],
                'default_account_code' => $def['default_account_code'],
                'account_code' => $row?->account_code,
                'account_label' => $account?->label,
                'account_is_active' => $isAccountActive,
                'version' => (int) ($row?->version ?? 1),
                'is_confirmed' => $isConfirmed,
                'confirmed_by' => $row?->confirmed_by,
                'confirmed_by_name' => $row?->confirmedBy?->name,
                'confirmed_at' => $row?->confirmed_at?->toIso8601String(),
                'updated_by' => $row?->updated_by,
                'updated_by_name' => $row?->updatedBy?->name,
                'notes' => $row?->notes,
                'updated_at' => $row?->updated_at?->toIso8601String(),
            ];
        }

        return [
            'fiscal_year' => $fiscalYear,
            'mappings' => $formatted,
            'summary' => [
                'total' => count($formatted),
                'confirmed_count' => $confirmedCount,
                'unconfirmed_core_count' => $unconfirmedCoreCount,
                'all_core_confirmed' => $unconfirmedCoreCount === 0,
            ],
        ];
    }

    public function getMapping(int $fiscalYear, string $mappingKey): ?AccountingAccountMapping
    {
        return AccountingAccountMapping::query()
            ->with('account')
            ->where('fiscal_year', $fiscalYear)
            ->where('mapping_key', $mappingKey)
            ->first();
    }

    /**
     * Strictly resolve an accountant-confirmed, active CGNC general account for (fiscal_year, mapping_key).
     * Never guesses or falls back when missing, unmapped, unconfirmed, or inactive.
     *
     * @return array{ok: bool, mapping?: AccountingAccountMapping, account?: AccountingAccount, blocker_code?: string, message_fr?: string}
     */
    public function resolveConfirmedAccount(int $fiscalYear, string $mappingKey): array
    {
        $def = self::MAPPING_DEFINITIONS[$mappingKey] ?? null;
        $label = $def['label_fr'] ?? $mappingKey;

        $mapping = $this->getMapping($fiscalYear, $mappingKey);
        if ($mapping === null) {
            return [
                'ok' => false,
                'blocker_code' => 'missing_mapping',
                'message_fr' => "Mapping CGNC manquant pour « {$label} » ({$mappingKey}) sur l'exercice {$fiscalYear}.",
            ];
        }

        $code = trim((string) ($mapping->account_code ?? ''));
        if ($code === '') {
            return [
                'ok' => false,
                'blocker_code' => 'unmapped_account',
                'message_fr' => "Aucun compte CGNC n'est configuré pour « {$label} » ({$mappingKey}) sur l'exercice {$fiscalYear}.",
            ];
        }

        if (!$mapping->is_confirmed) {
            return [
                'ok' => false,
                'blocker_code' => 'unconfirmed_mapping',
                'message_fr' => "Le mapping CGNC « {$label} » ({$mappingKey} → {$code}) pour l'exercice {$fiscalYear} n'est pas encore confirmé par un comptable.",
            ];
        }

        $account = $mapping->account;
        if ($account === null || !$account->is_active || $account->is_auxiliary) {
            return [
                'ok' => false,
                'blocker_code' => 'inactive_or_missing_account',
                'message_fr' => "Le compte général CGNC « {$code} » associé au mapping « {$label} » ({$fiscalYear}) est introuvable ou inactif.",
            ];
        }

        return [
            'ok' => true,
            'mapping' => $mapping,
            'account' => $account,
        ];
    }

    /**
     * Update a versioned CGNC mapping for a fiscal year and optionally confirm it.
     */
    public function updateMapping(
        int $fiscalYear,
        string $mappingKey,
        ?string $accountCode,
        bool $confirm,
        ?string $notes,
        User $actor
    ): AccountingAccountMapping {
        if (!array_key_exists($mappingKey, self::MAPPING_DEFINITIONS)) {
            throw new AccountingValidationException(
                "Clé de mapping comptable inconnue : {$mappingKey}.",
                [['code' => 'invalid_mapping_key', 'message_fr' => "Clé de mapping inconnue : {$mappingKey}."]]
            );
        }

        $cleanCode = $accountCode !== null ? trim($accountCode) : '';
        $cleanCode = $cleanCode === '' ? null : $cleanCode;

        if ($cleanCode !== null) {
            $account = AccountingAccount::query()
                ->where('code', $cleanCode)
                ->where('is_auxiliary', false)
                ->where('is_active', true)
                ->first();

            if ($account === null) {
                throw new AccountingValidationException(
                    "Le compte général CGNC « {$cleanCode} » est introuvable ou inactif.",
                    [['code' => 'invalid_account_code', 'message_fr' => "Le compte général CGNC « {$cleanCode} » n'existe pas ou est inactif."]]
                );
            }
        } elseif ($confirm) {
            throw new AccountingValidationException(
                "Impossible de confirmer le mapping « {$mappingKey} » sans compte CGNC associé.",
                [['code' => 'cannot_confirm_empty_mapping', 'message_fr' => "Un compte CGNC actif est requis pour confirmer le mapping « {$mappingKey} »."]]
            );
        }

        return DB::transaction(function () use ($fiscalYear, $mappingKey, $cleanCode, $confirm, $notes, $actor): AccountingAccountMapping {
            $this->ensureFiscalYearMappings($fiscalYear);

            /** @var AccountingAccountMapping $mapping */
            $mapping = AccountingAccountMapping::query()
                ->where('fiscal_year', $fiscalYear)
                ->where('mapping_key', $mappingKey)
                ->lockForUpdate()
                ->firstOrFail();

            $previousCode = $mapping->account_code;
            $previousConfirmed = (bool) $mapping->is_confirmed;
            $codeChanged = $previousCode !== $cleanCode;

            $mapping->account_code = $cleanCode;
            if ($codeChanged) {
                $mapping->version = (int) $mapping->version + 1;
            }

            if ($confirm && $cleanCode !== null) {
                $mapping->is_confirmed = true;
                $mapping->confirmed_by = $actor->id;
                $mapping->confirmed_at = now();
            } else {
                $mapping->is_confirmed = false;
                $mapping->confirmed_by = null;
                $mapping->confirmed_at = null;
            }

            $mapping->updated_by = $actor->id;
            $mapping->notes = $notes !== null ? trim($notes) : $mapping->notes;
            $mapping->save();

            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name ?? 'System',
                'auditable_type' => 'AccountingAccountMapping',
                'auditable_id' => $mapping->id,
                'action' => 'updated',
                'old_values' => [
                    'fiscal_year' => $fiscalYear,
                    'mapping_key' => $mappingKey,
                    'is_confirmed' => $previousConfirmed,
                ],
                'new_values' => [
                    'fiscal_year' => $fiscalYear,
                    'mapping_key' => $mappingKey,
                    'version' => (int) $mapping->version,
                    'is_confirmed' => (bool) $mapping->is_confirmed,
                ],
                'created_at' => now(),
            ]);

            return $mapping->fresh(['account', 'confirmedBy:id,name', 'updatedBy:id,name']);
        });
    }

    /**
     * Batch-confirm all mapped & active CGNC mappings for a fiscal year.
     *
     * @param array<int, string>|null $mappingKeys
     * @return array{fiscal_year: int, confirmed_count: int, skipped_unmapped: array<int, string>, summary: array<string, mixed>}
     */
    public function confirmFiscalYearMappings(int $fiscalYear, User $actor, ?array $mappingKeys = null): array
    {
        $confirmedCount = 0;
        $skippedUnmapped = [];

        DB::transaction(function () use ($fiscalYear, $actor, $mappingKeys, &$confirmedCount, &$skippedUnmapped): void {
            $this->ensureFiscalYearMappings($fiscalYear);

            $query = AccountingAccountMapping::query()
                ->where('fiscal_year', $fiscalYear)
                ->with('account')
                ->lockForUpdate();

            if ($mappingKeys !== null && !empty($mappingKeys)) {
                $query->whereIn('mapping_key', $mappingKeys);
            }

            $rows = $query->get();
            $now = now();

            foreach ($rows as $row) {
                $code = trim((string) ($row->account_code ?? ''));
                if ($code === '') {
                    $skippedUnmapped[] = $row->mapping_key;
                    continue;
                }

                $account = $row->account;
                if ($account === null || !$account->is_active || $account->is_auxiliary) {
                    throw new AccountingValidationException(
                        "Le compte général CGNC « {$code} » du mapping « {$row->mapping_key} » est introuvable ou inactif.",
                        [['code' => 'inactive_or_missing_account', 'message_fr' => "Le compte « {$code} » ({$row->mapping_key}) est introuvable ou inactif."]]
                    );
                }

                $row->is_confirmed = true;
                $row->confirmed_by = $actor->id;
                $row->confirmed_at = $now;
                $row->updated_by = $actor->id;
                $row->save();
                $confirmedCount++;
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'user_name' => $actor->name ?? 'System',
                'auditable_type' => 'AccountingAccountMapping',
                'auditable_id' => $fiscalYear,
                'action' => 'confirmed_fiscal_year',
                'old_values' => null,
                'new_values' => [
                    'fiscal_year' => $fiscalYear,
                    'confirmed_count' => $confirmedCount,
                    'skipped_unmapped' => $skippedUnmapped,
                ],
                'created_at' => $now,
            ]);
        });

        $reloaded = $this->getMappingsForYear($fiscalYear);

        return [
            'fiscal_year' => $fiscalYear,
            'confirmed_count' => $confirmedCount,
            'skipped_unmapped' => $skippedUnmapped,
            'summary' => $reloaded['summary'],
        ];
    }

    /**
     * Create a new CGNC account in the chart of accounts.
     */
    public function createAccount(array $data, User $actor): AccountingAccount
    {
        $code = trim((string) ($data['code'] ?? ''));
        $label = trim((string) ($data['label'] ?? ''));
        $class = (int) ($data['class'] ?? 0);
        $isAuxiliary = (bool) ($data['is_auxiliary'] ?? false);
        $parentCode = isset($data['parent_code']) && trim((string) $data['parent_code']) !== ''
            ? trim((string) $data['parent_code'])
            : null;
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;

        if (!preg_match('/^[0-9A-Za-z]{4,32}$/', $code)) {
            throw new AccountingValidationException(
                "Code de compte CGNC invalide : « {$code} » (4 à 32 caractères alphanumériques requis).",
                [['code' => 'invalid_account_code', 'message_fr' => "Le code de compte CGNC doit contenir entre 4 et 32 caractères alphanumériques."]]
            );
        }

        if ($label === '' || $class < 1 || $class > 7) {
            throw new AccountingValidationException(
                'Libellé et classe CGNC (1 à 7) obligatoires.',
                [['code' => 'invalid_account_fields', 'message_fr' => 'Le libellé du compte et une classe CGNC comprise entre 1 et 7 sont obligatoires.']]
            );
        }

        if (AccountingAccount::query()->where('code', $code)->exists()) {
            throw new AccountingValidationException(
                "Le compte CGNC « {$code} » existe déjà.",
                [['code' => 'duplicate_account_code', 'message_fr' => "Le code de compte CGNC « {$code} » existe déjà."]]
            );
        }

        if ($parentCode !== null) {
            if ($parentCode === $code) {
                throw new AccountingValidationException(
                    "Un compte CGNC ne peut pas être son propre compte parent (« {$parentCode} »).",
                    [['code' => 'self_parent_account', 'message_fr' => "Le compte parent ne peut pas être identique au compte « {$code} »."]]
                );
            }

            if (!AccountingAccount::query()->where('code', $parentCode)->exists()) {
                throw new AccountingValidationException(
                    "Le compte parent « {$parentCode} » n'existe pas.",
                    [['code' => 'missing_parent_account', 'message_fr' => "Le compte parent « {$parentCode} » est introuvable."]]
                );
            }
        }

        $account = AccountingAccount::create([
            'code' => $code,
            'label' => $label,
            'class' => $class,
            'is_auxiliary' => $isAuxiliary,
            'parent_code' => $parentCode,
            'is_active' => $isActive,
        ]);

        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name ?? 'System',
            'auditable_type' => 'AccountingAccount',
            'auditable_id' => $account->id,
            'action' => 'created',
            'old_values' => null,
            'new_values' => [
                'account_id' => $account->id,
                'class' => $account->class,
                'is_auxiliary' => $account->is_auxiliary,
                'is_active' => $account->is_active,
            ],
            'created_at' => now(),
        ]);

        return $account;
    }

    /**
     * Update an existing CGNC account's label, class, or active status.
     */
    public function updateAccount(AccountingAccount $account, array $data, User $actor): AccountingAccount
    {
        $oldActive = (bool) $account->is_active;

        if (array_key_exists('label', $data)) {
            $label = trim((string) $data['label']);
            if ($label === '') {
                throw new AccountingValidationException(
                    'Le libellé du compte CGNC ne peut pas être vide.',
                    [['code' => 'invalid_account_label', 'message_fr' => 'Le libellé du compte CGNC est obligatoire.']]
                );
            }
            $account->label = $label;
        }

        if (array_key_exists('class', $data)) {
            $class = (int) $data['class'];
            if ($class < 1 || $class > 7) {
                throw new AccountingValidationException(
                    'La classe CGNC doit être comprise entre 1 et 7.',
                    [['code' => 'invalid_account_class', 'message_fr' => 'La classe CGNC doit être comprise entre 1 et 7.']]
                );
            }
            $account->class = $class;
        }

        if (array_key_exists('parent_code', $data)) {
            $parentCode = $data['parent_code'] !== null && trim((string) $data['parent_code']) !== ''
                ? trim((string) $data['parent_code'])
                : null;

            if ($parentCode !== null) {
                if ($parentCode === $account->code) {
                    throw new AccountingValidationException(
                        "Un compte CGNC ne peut pas être son propre compte parent (« {$parentCode} »).",
                        [['code' => 'self_parent_account', 'message_fr' => "Le compte parent ne peut pas être identique au compte « {$account->code} »."]]
                    );
                }

                if (!AccountingAccount::query()->where('code', $parentCode)->exists()) {
                    throw new AccountingValidationException(
                        "Le compte parent « {$parentCode} » n'existe pas.",
                        [['code' => 'missing_parent_account', 'message_fr' => "Le compte parent « {$parentCode} » est introuvable."]]
                    );
                }
            }

            $account->parent_code = $parentCode;
        }

        if (array_key_exists('is_active', $data)) {
            $account->is_active = (bool) $data['is_active'];
        }

        $account->save();

        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name ?? 'System',
            'auditable_type' => 'AccountingAccount',
            'auditable_id' => $account->id,
            'action' => 'updated',
            'old_values' => ['is_active' => $oldActive],
            'new_values' => ['is_active' => (bool) $account->is_active],
            'created_at' => now(),
        ]);

        return $account->fresh();
    }

    /**
     * Deterministically create or fetch a partner auxiliary account (e.g. 34210001 or 44110001).
     */
    public function ensureAuxiliaryAccount(
        string $entityType,
        int $entityId,
        string $entityName,
        string $parentCode
    ): AccountingAccount {
        $cleanType = strtolower(trim($entityType));
        $cleanParent = trim($parentCode);
        $cleanName = trim($entityName) !== '' ? trim($entityName) : ucfirst($cleanType) . " #{$entityId}";
        $paddedId = str_pad((string) $entityId, 4, '0', STR_PAD_LEFT);
        $auxCode = $cleanParent . $paddedId;
        $class = (int) substr($cleanParent, 0, 1);
        if ($class < 1 || $class > 7) {
            $class = 3;
        }

        $existing = AccountingAccount::query()
            ->where('auxiliary_entity_type', $cleanType)
            ->where('auxiliary_entity_id', $entityId)
            ->where('parent_code', $cleanParent)
            ->first();

        if ($existing !== null) {
            if ($existing->label !== $cleanName) {
                $existing->label = mb_substr($cleanName, 0, 255);
                $existing->save();
            }
            return $existing;
        }

        // Also check by code in case an account with the exact code already exists
        $byCode = AccountingAccount::query()->where('code', $auxCode)->first();
        if ($byCode !== null) {
            return $byCode;
        }

        try {
            return AccountingAccount::create([
                'code' => $auxCode,
                'label' => mb_substr($cleanName, 0, 255),
                'class' => $class,
                'is_auxiliary' => true,
                'parent_code' => $cleanParent,
                'auxiliary_entity_type' => $cleanType,
                'auxiliary_entity_id' => $entityId,
                'is_active' => true,
            ]);
        } catch (QueryException) {
            // Concurrent creation race: re-fetch the winning row
            return AccountingAccount::query()
                ->where('code', $auxCode)
                ->firstOrFail();
        }
    }

    public function getOrCreateSettings(): AccountingFecSetting
    {
        $existing = AccountingFecSetting::query()->orderBy('id')->first();
        if ($existing !== null) {
            return $existing;
        }

        return AccountingFecSetting::create([
            'separator' => ';',
            'encoding' => 'UTF-8',
            'decimal_separator' => ',',
            'date_format' => 'YYYYMMDD',
            'filename_pattern' => 'FEC-{ice}-{year}.csv',
            'allow_partial_export' => false,
            'updated_by' => null,
        ]);
    }

    /**
     * Update configurable FEC format settings (never hard-coded; labeled as defaults).
     */
    public function updateSettings(array $data, User $actor): AccountingFecSetting
    {
        $settings = $this->getOrCreateSettings();
        $oldValues = [
            'separator' => $settings->separator,
            'encoding' => $settings->encoding,
            'decimal_separator' => $settings->decimal_separator,
            'date_format' => $settings->date_format,
            'filename_pattern' => $settings->filename_pattern,
            'allow_partial_export' => (bool) $settings->allow_partial_export,
        ];

        $separator = array_key_exists('separator', $data) ? (string) $data['separator'] : (string) $settings->separator;
        if ($separator === "\t" || $separator === '\t' || strtolower(trim($separator)) === 'tab') {
            $separator = 'tab';
        }
        if (!in_array($separator, AccountingFecSetting::ALLOWED_SEPARATORS, true)) {
            throw new AccountingValidationException(
                'Séparateur FEC non pris en charge.',
                [['code' => 'invalid_separator', 'message_fr' => 'Séparateurs autorisés : ; | , ou tabulation.']]
            );
        }

        $encoding = array_key_exists('encoding', $data) ? (string) $data['encoding'] : $settings->encoding;
        if (!in_array($encoding, AccountingFecSetting::ALLOWED_ENCODINGS, true)) {
            throw new AccountingValidationException(
                'Encodage FEC non pris en charge.',
                [['code' => 'invalid_encoding', 'message_fr' => 'Encodages autorisés : UTF-8, UTF-8-BOM ou ISO-8859-1.']]
            );
        }

        $decimalSeparator = array_key_exists('decimal_separator', $data)
            ? (string) $data['decimal_separator']
            : $settings->decimal_separator;
        if (!in_array($decimalSeparator, AccountingFecSetting::ALLOWED_DECIMAL_SEPARATORS, true)) {
            throw new AccountingValidationException(
                'Séparateur décimal FEC non pris en charge.',
                [['code' => 'invalid_decimal_separator', 'message_fr' => 'Séparateurs décimaux autorisés : , ou .']]
            );
        }

        if ($separator === $decimalSeparator) {
            throw new AccountingValidationException(
                'Le séparateur de colonnes ne peut pas être identique au séparateur décimal.',
                [['code' => 'separator_collision', 'message_fr' => 'Choisissez un séparateur de colonnes différent du séparateur décimal.']]
            );
        }

        $dateFormat = array_key_exists('date_format', $data) ? (string) $data['date_format'] : $settings->date_format;
        if (!in_array($dateFormat, AccountingFecSetting::ALLOWED_DATE_FORMATS, true)) {
            throw new AccountingValidationException(
                'Format de date FEC non pris en charge.',
                [['code' => 'invalid_date_format', 'message_fr' => 'Formats de date autorisés : YYYYMMDD ou YYYY-MM-DD.']]
            );
        }

        $filenamePattern = array_key_exists('filename_pattern', $data)
            ? trim((string) $data['filename_pattern'])
            : $settings->filename_pattern;
        if ($filenamePattern === '' || strlen($filenamePattern) > 160 || preg_match('/[\/\\\\:*?"<>|]/', $filenamePattern)) {
            throw new AccountingValidationException(
                'Modèle de nom de fichier FEC invalide.',
                [['code' => 'invalid_filename_pattern', 'message_fr' => 'Le modèle de nom de fichier ne doit pas contenir de caractères interdits (/ \\ : * ? " < > |).']]
            );
        }

        $allowPartial = array_key_exists('allow_partial_export', $data)
            ? (bool) $data['allow_partial_export']
            : (bool) $settings->allow_partial_export;

        $settings->fill([
            'separator' => $separator,
            'encoding' => $encoding,
            'decimal_separator' => $decimalSeparator,
            'date_format' => $dateFormat,
            'filename_pattern' => $filenamePattern,
            'allow_partial_export' => $allowPartial,
            'updated_by' => $actor->id,
        ])->save();

        AuditLog::create([
            'user_id' => $actor->id,
            'user_name' => $actor->name ?? 'System',
            'auditable_type' => 'AccountingFecSetting',
            'auditable_id' => $settings->id,
            'action' => 'updated',
            'old_values' => $oldValues,
            'new_values' => [
                'separator' => $settings->separator,
                'encoding' => $settings->encoding,
                'decimal_separator' => $settings->decimal_separator,
                'date_format' => $settings->date_format,
                'filename_pattern' => $settings->filename_pattern,
                'allow_partial_export' => (bool) $settings->allow_partial_export,
            ],
            'created_at' => now(),
        ]);

        return $settings->fresh(['updatedBy:id,name']);
    }
}
