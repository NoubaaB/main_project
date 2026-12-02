<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Services\MoroccanTaxService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class MigrateVillamarToJupiterCommand extends Command
{
    protected $signature = 'villamar:migrate {--skip-truncate : Do not truncate tables before migrating}';
    protected $description = 'Cleanly migrate Villamar legacy database into Jupiter schema (A1-A4 faithful ETL)';

    public const WH_FRESH = 991;
    public const WH_GUANO = 992;
    public const WH_PACKAGING = 993;

    /** All non-infrastructure Jupiter tables cleared before re-seeding (excludes migrations). */
    public const ALL_TRUNCATE_TABLES = [
        'ai_query_messages',
        'audit_logs',
        'bank_names',
        'cache',
        'cache_locks',
        'charge_categories',
        'charge_truck',
        'charges',
        'chat_conversations',
        'chat_messages',
        'client_fiscal_year_closing_lines',
        'client_fiscal_year_closings',
        'client_invoices',
        'client_payments',
        'clients',
        'company_settings',
        'corporals',
        'cost_configurations',
        'custom_chart_series',
        'custom_charts',
        'detail_charge_categories',
        'detail_charges',
        'detail_inventories',
        'detail_inventory_categories',
        'detail_production_categories',
        'detail_productions',
        'detail_shipping_categories',
        'detail_shippings',
        'detail_warehouse_transfers',
        'failed_jobs',
        'fiscal_year_closing_lines',
        'fiscal_year_closings',
        'fish_families',
        'fish_process_types',
        'fish_type_waps',
        'fish_types',
        'fisheries',
        'formulas',
        'fortnight_activities',
        'fortnight_settings',
        'guano_types',
        'inventories',
        'invoice_layout_settings',
        'job_batches',
        'jobs',
        'notifications',
        'order_transfer_beneficiaries',
        'order_transfers',
        'origins',
        'package_secondary_configs',
        'package_type_components',
        'package_type_stocks',
        'package_types',
        'password_reset_tokens',
        'password_resets',
        'personal_access_tokens',
        'production_categories',
        'productions',
        'profit_and_loss_accounts',
        'push_subscriptions',
        'quality_control_items',
        'quality_controls',
        'record_issues',
        'roles',
        'section_corporals',
        'sections',
        'sejour_rates',
        'sessions',
        'shipping_categories',
        'shipping_truck',
        'shippings',
        'ships',
        'static_charges',
        'storage_invoice_lines',
        'storage_invoices',
        'supplier_invoices',
        'supplier_payment_order_invoices',
        'supplier_payment_orders',
        'supplier_payments',
        'suppliers',
        'team_workforce',
        'teams',
        'trucks',
        'users',
        'warehouse_balance_operations',
        'warehouse_balances',
        'warehouse_categories',
        'warehouse_stock_resets',
        'warehouse_transfer_categories',
        'warehouse_transfer_truck',
        'warehouse_transfers',
        'warehouses',
        'workforce_fortnight_payments',
        'workforce_movements',
        'workforces',
    ];

    /** Legacy fish_types IDs in villamar.types that represent Guano (family_id=7). */
    public const LEGACY_GUANO_FISH_TYPE_MAP = [
        115 => 1, // GUANO ENTIER -> GuanoType #1
        143 => 2, // GUANO HGT    -> GuanoType #2
    ];

    protected array $fishTypesMap = [];
    protected array $packageTypesMap = [];
    protected array $deletedContainerNames = [];
    protected array $guanoTypesMap = [
        1 => ['name_fr' => 'Guano Entier', 'name_in_invoice' => 'Guano Entier', 'process' => 'Entier'],
        2 => ['name_fr' => 'Guano HGT', 'name_in_invoice' => 'Guano HGT', 'process' => 'HGT'],
        3 => ['name_fr' => 'Guano HG', 'name_in_invoice' => 'Guano HG', 'process' => 'HG'],
        4 => ['name_fr' => 'Guano Filet', 'name_in_invoice' => 'Guano Filet', 'process' => 'Filet'],
    ];

    protected array $activeClientIds = [];
    protected array $activeSupplierIds = [];
    protected array $activeWarehouseIds = [];
    protected array $activeClientBillIds = [];
    protected array $activeSupplierBillIds = [];
    protected array $partnerDelayDays = [];
    protected array $shipsMap = [];
    protected array $trucksMap = [];
    protected array $typeOthersMap = [];
    protected array $sectionDailyPrices = [];
    protected array $activeWorkerIds = [];
    protected array $secondaryConfigs = [];
    protected array $packageComponentMap = [];
    protected array $legacyChambreTargets = [];

    protected array $preservedCompanyPaths = [];

    public function handle(): int
    {
        $this->info('Starting Villamar -> Jupiter full clean ETL migration...');
        $startTime = microtime(true);

        if (!$this->villamarDatabaseExists()) {
            $this->error("Database 'villamar' not found on this MySQL server. Import villamar.sql first.");
            return 1;
        }

        $this->setForeignKeys(false);

        try {
            if (!$this->option('skip-truncate')) {
                $this->stepClearJupiterData();
            }

            $this->stepSeedBaseSystem();
            $this->stepMigratePartnersAndMasterData();
            $this->stepMigrateWarehouses();
            $this->stepMigrateWorkforce();

            // Pre-index active invoice IDs before operational links so deleted bills are never linked
            $this->loadActiveLegacyBillIds();

            $this->stepMigrateChargesAndReceptions();
            $this->stepMigrateProductions();
            $this->stepMigrateShippings();
            $this->stepMigrateTransfers();
            $this->stepMigrateInventories();
            $this->stepMigrateInvoicesAndSettlements();
            $this->stepSyncWarehouseBalances();

            $duration = round(microtime(true) - $startTime, 2);
            $this->info("\nMigration completed cleanly in {$duration} seconds.");
            return 0;
        } catch (\Throwable $e) {
            $this->error('Migration failed: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $this->error($e->getTraceAsString());
            return 1;
        } finally {
            $this->setForeignKeys(true);
        }
    }

    protected function villamarDatabaseExists(): bool
    {
        if (DB::getDriverName() !== 'mysql') {
            return false;
        }

        $dbCheck = DB::select("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'villamar'");
        return !empty($dbCheck);
    }

    protected function setForeignKeys(bool $enabled): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            DB::statement('SET FOREIGN_KEY_CHECKS=' . ($enabled ? '1' : '0'));
        } elseif ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = ' . ($enabled ? 'ON' : 'OFF'));
        }
    }

    /* =========================================================================
       PURE HELPER METHODS (Tested directly via SQLite feature/unit tests)
       ========================================================================= */

    /**
     * Legacy Villamar 2021 JSON bug: when num_chambre_id exists and stock_id is absent,
     * legacy stored stock_id inside chambre_id and actual chamber ID inside num_chambre_id.
     */
    public function resolveStockAndChambre(array $item, ?int $defaultChambreId = null): array
    {
        if (array_key_exists('num_chambre_id', $item) && !array_key_exists('stock_id', $item)) {
            $stockId = isset($item['chambre_id']) && $item['chambre_id'] !== '' ? (int) $item['chambre_id'] : null;
            $rawNum = $item['num_chambre_id'] ?? null;
            $chambreId = ($rawNum !== null && $rawNum !== '' && (int) $rawNum > 0) ? (int) $rawNum : null;
            return ['stock_id' => $stockId, 'chambre_id' => $chambreId ?? $defaultChambreId];
        }

        $stockId = isset($item['stock_id']) && $item['stock_id'] !== '' ? (int) $item['stock_id'] : null;
        $rawCh = $item['chambre_id'] ?? null;
        $chambreId = ($rawCh !== null && $rawCh !== '' && (int) $rawCh > 0) ? (int) $rawCh : $defaultChambreId;

        return ['stock_id' => $stockId, 'chambre_id' => $chambreId];
    }

    /**
     * Resolve an active warehouse_id; returns null when chamber was soft-deleted or inactive
     * so soft-deleted chambers are never inserted into Jupiter or assigned phantom stock.
     */
    public function filterActiveWarehouseId(?int $chambreId, array $activeWarehouseIds): ?int
    {
        if ($chambreId === null || $chambreId <= 0) {
            return null;
        }
        return isset($activeWarehouseIds[$chambreId]) ? $chambreId : null;
    }

    /**
     * Resolve invoice-grade designation and short morph stockable pair (A1).
     * Never writes App\Models\... FQCN and never sets stockable_type='FishType' on text items.
     */
    public function resolveArticleDesignationAndStockable(
        mixed $rawType,
        mixed $rawContainer = null,
        bool $isGuanoContext = false,
        ?string $textFallback = null,
        ?array $fishMap = null,
        ?array $guanoMap = null,
        ?array $packageMap = null,
        ?array $deletedContainers = null
    ): array {
        $fishMap = $fishMap ?? $this->fishTypesMap;
        $guanoMap = $guanoMap ?? $this->guanoTypesMap;
        $packageMap = $packageMap ?? $this->packageTypesMap;
        $deletedContainers = $deletedContainers ?? $this->deletedContainerNames;

        $typeStr = is_scalar($rawType) ? trim((string) $rawType) : '';
        $upper = strtoupper($typeStr);

        // 1. Guano context or guano aliases / legacy guano type_ids (115, 143)
        if ($rawType !== null && is_numeric($typeStr) && isset(self::LEGACY_GUANO_FISH_TYPE_MAP[(int) $typeStr])) {
            $gid = self::LEGACY_GUANO_FISH_TYPE_MAP[(int) $typeStr];
            $entry = $guanoMap[$gid] ?? ['name_in_invoice' => 'Guano Entier', 'name_fr' => 'Guano Entier'];
            $desc = trim((string) ($entry['name_in_invoice'] ?: $entry['name_fr']));
            return ['desc' => $desc, 'stockable_type' => 'GuanoType', 'stockable_id' => $gid];
        }

        if ($isGuanoContext || in_array($upper, ['ENTIER', 'HGT', 'HG', 'FILET', 'GUANO ENTIER', 'GUANO HGT', 'GUANO HG', 'GUANO FILET'], true)) {
            $gid = match ($upper) {
                'HGT', 'GUANO HGT', '2' => 2,
                'HG', 'GUANO HG', '3' => 3,
                'FILET', 'GUANO FILET', '4' => 4,
                default => 1,
            };
            $entry = $guanoMap[$gid] ?? ['name_in_invoice' => 'Guano Entier', 'name_fr' => 'Guano Entier'];
            $desc = trim((string) ($entry['name_in_invoice'] ?: $entry['name_fr']));
            return ['desc' => $desc, 'stockable_type' => 'GuanoType', 'stockable_id' => $gid];
        }

        // 2. Numeric article lookup in FishType catalog (prefers name_in_invoice, then name_fr)
        if ($typeStr !== '' && is_numeric($typeStr)) {
            $id = (int) $typeStr;
            if (isset($fishMap[$id])) {
                $entry = $fishMap[$id];
                $desc = is_array($entry)
                    ? trim((string) (($entry['name_in_invoice'] ?? '') ?: ($entry['name_fr'] ?? '')))
                    : trim((string) $entry);
                return ['desc' => $desc ?: ($textFallback ?: "Poisson #$id"), 'stockable_type' => 'FishType', 'stockable_id' => $id];
            }
        }

        // 3. Explicit active PackageType lookup
        if ($rawContainer !== null && $rawContainer !== '' && is_numeric((string) $rawContainer)) {
            $cid = (int) $rawContainer;
            if (isset($packageMap[$cid])) {
                $entry = $packageMap[$cid];
                $desc = is_array($entry)
                    ? trim((string) (($entry['name_in_invoice'] ?? '') ?: ($entry['name_fr'] ?? '')))
                    : trim((string) $entry);
                return ['desc' => $desc ?: ($typeStr ?: "Emballage #$cid"), 'stockable_type' => 'PackageType', 'stockable_id' => $cid];
            }
            if (isset($deletedContainers[$cid])) {
                $label = $typeStr !== '' ? $typeStr : $deletedContainers[$cid];
                return ['desc' => $label, 'stockable_type' => null, 'stockable_id' => null];
            }
        }

        // 4. Text-only / service item -> never force FishType+null!
        $finalDesc = $typeStr !== '' ? $typeStr : ($textFallback !== null && trim($textFallback) !== '' ? trim($textFallback) : 'Service / Divers');
        return ['desc' => $finalDesc, 'stockable_type' => null, 'stockable_id' => null];
    }

    /**
     * Resolve client_id for Sous-Traitance (stock_id = 2) chambers using dominant operational
     * partner history first, then normalized chamber-name matching against active clients.
     */
    public function classifyThirdPartyWarehousePartner(
        int $chambreId,
        string $chamberName,
        array $dominantClientByChambre,
        array $activeClientsById
    ): ?int {
        if (!empty($dominantClientByChambre[$chambreId]) && isset($activeClientsById[(int) $dominantClientByChambre[$chambreId]])) {
            return (int) $dominantClientByChambre[$chambreId];
        }

        $cleanChamber = $this->normalizePartnerMatchString($chamberName);
        if ($cleanChamber === '' || $cleanChamber === 'magasinconsomation' || $cleanChamber === 'diversclt') {
            return null;
        }

        // Exact normalized match first
        foreach ($activeClientsById as $cid => $name) {
            if ($this->normalizePartnerMatchString((string) $name) === $cleanChamber) {
                return (int) $cid;
            }
        }

        // Longest substring match (>= 4 chars)
        $bestId = null;
        $bestScore = 0;
        foreach ($activeClientsById as $cid => $name) {
            $normClient = $this->normalizePartnerMatchString((string) $name);
            if (strlen($normClient) < 4) {
                continue;
            }
            if (str_contains($cleanChamber, $normClient) || str_contains($normClient, $cleanChamber)) {
                $score = min(strlen($cleanChamber), strlen($normClient));
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestId = (int) $cid;
                }
            }
        }

        return $bestId;
    }

    protected function normalizePartnerMatchString(string $value): string
    {
        $stripped = preg_replace('/^(stock|ch\s*\d+|ste|sté|sarl|congelation|frigo)\b/iu', '', $value);
        return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $stripped));
    }

    /**
     * Build Moroccan tax summary & effective due_date (A3).
     * Local / Export in Dakhla (company_origin='Dakhla', company_tva_regime='auto', rate=0) -> 0% TVA.
     */
    public function computeMoroccanInvoiceTaxAndDueDate(
        float $subtotalHt,
        string $date,
        ?int $paymentDelayDays,
        ?string $invoiceType = 'local',
        ?MoroccanTaxService $taxService = null,
        ?array $settingsOverride = null
    ): array {
        $subtotalHt = round($subtotalHt, 2);
        if ($settingsOverride === null && DB::getSchemaBuilder()->hasTable('company_settings')) {
            try {
                $taxSvc = $taxService ?? app(MoroccanTaxService::class);
                $calc = $taxSvc->calculateTaxForAmount($subtotalHt, 'general', $invoiceType ?? 'local');
            } catch (\Throwable) {
                $calc = ['tva_rate' => 0.0, 'tva_amount' => 0.0, 'total_ttc' => $subtotalHt];
            }
        } else {
            $taxSvc = $taxService ?? new MoroccanTaxService();
            $override = $settingsOverride ?? [
                'company_origin' => 'Dakhla',
                'company_tva_regime' => 'auto',
                'company_tva_rate' => 0.0,
            ];
            $calc = $taxSvc->calculateTaxForAmount($subtotalHt, 'general', $invoiceType ?? 'local', null, $override);
        }

        $dueDate = null;
        if ($paymentDelayDays !== null && $paymentDelayDays > 0 && preg_match('/^\d{4}-\d{2}-\d{2}/', $date)) {
            $dueDate = date('Y-m-d', strtotime(substr($date, 0, 10) . " +{$paymentDelayDays} days"));
        }

        return [
            'subtotal_ht' => $subtotalHt,
            'tax_percentage' => round((float) ($calc['tva_rate'] ?? 0.0), 2),
            'tva_amount' => round((float) ($calc['tva_amount'] ?? 0.0), 2),
            'total_ttc' => round((float) ($calc['total_ttc'] ?? $subtotalHt), 2),
            'due_date' => $dueDate,
            'payment_delay_days' => $paymentDelayDays,
        ];
    }

    /**
     * Convert a single legacy pointage record into strict-XOR fortnight_activities rows (A4.4).
     * Never populates both section_id and corporal_id; preserves explicit 0 montant; computes Q1/Q2.
     */
    public function convertPointageToActivities(
        object $pointage,
        array $activeWorkerIds,
        array $sectionDailyPrices
    ): array {
        $wid = (int) ($pointage->ouvrier_id ?? 0);
        if ($wid <= 0 || !isset($activeWorkerIds[$wid])) {
            return [];
        }

        $days = json_decode($pointage->days ?? '[]', true);
        if (!is_array($days) || empty($days)) {
            return [];
        }

        $parentSectionId = !empty($pointage->section_id) ? (int) $pointage->section_id : null;
        $createdAt = $pointage->created_at ?? date('Y-m-d H:i:s');
        $updatedAt = $pointage->updated_at ?? $createdAt;
        $rows = [];

        foreach ($days as $day) {
            if (!is_array($day)) {
                continue;
            }
            $dateStr = isset($day['start']) ? substr((string) $day['start'], 0, 10) : null;
            if (!$dateStr || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
                continue;
            }

            $sectionId = isset($day['section_id']) && (int) $day['section_id'] > 0
                ? (int) $day['section_id']
                : $parentSectionId;

            if ($sectionId === null) {
                continue;
            }

            $hasExplicitMontant = array_key_exists('montant', $day) && $day['montant'] !== null && $day['montant'] !== '';
            $price = $hasExplicitMontant
                ? round((float) $day['montant'], 2)
                : round((float) ($sectionDailyPrices[$sectionId] ?? 0.0), 2);

            $dayOfMonth = (int) substr($dateStr, 8, 2);
            $period = ($dayOfMonth <= 15) ? 'Q1' : 'Q2';

            $rows[] = [
                'workforce_id' => $wid,
                'date' => $dateStr,
                'fortnight_period' => $period,
                'section_id' => $sectionId,
                'corporal_id' => null, // Strict XOR: pointages belong exclusively to sections
                'price' => $price,
                'is_fixed_price' => $hasExplicitMontant ? 0 : 1,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];
        }

        return $rows;
    }

    /**
     * Parse canonical billed lines & totals strictly from bills.types_sortie or bill_providers.types_sortie (A3/A4.2).
     * Never reads origin_types_sortie.
     */
    public function extractInvoiceTypesSortieLines(object $billRow, bool $isClientBill = true): array
    {
        $items = json_decode($billRow->types_sortie ?? '[]', true);
        if (!is_array($items)) {
            $items = [];
        }

        $trackingSet = [];
        $lines = [];
        $sumWeight = 0.0;
        $sumPrice = 0.0;
        $modelHint = strtolower((string) ($billRow->model_name ?? ''));
        $typeHint = strtolower((string) ($billRow->type ?? ''));
        $isGuanoDoc = ($typeHint === 'guano' || str_contains($modelHint, 'guano'));

        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $itemModel = strtolower((string) ($it['model_name'] ?? $modelHint));
            $itemIsGuano = $isGuanoDoc || str_contains($itemModel, 'guano');

            $physWeight = (float) ($it['weight'] ?? $it['total_weight_container'] ?? $it['qte'] ?? 0);
            $billWeight = array_key_exists('weight_bill', $it) && $it['weight_bill'] !== null && $it['weight_bill'] !== ''
                ? (float) $it['weight_bill']
                : $physWeight;

            $pu = (float) ($it['pu'] ?? $it['price'] ?? 0);
            if (array_key_exists('qte', $it) && !array_key_exists('weight', $it)) {
                // Emballage purchase item: price is unit price, qte_price is total
                $pu = (float) ($it['price'] ?? $it['pu'] ?? 0);
                $lineTotal = array_key_exists('qte_price', $it) && $it['qte_price'] !== null
                    ? (float) $it['qte_price']
                    : round($billWeight * $pu, 2);
            } elseif (array_key_exists('weight', $it) && !array_key_exists('pu', $it) && array_key_exists('total_weight_price', $it)) {
                $pu = (float) ($it['price'] ?? 0);
                $lineTotal = (float) $it['total_weight_price'];
            } else {
                $lineTotal = (array_key_exists('weight_bill', $it) && $pu > 0)
                    ? round($billWeight * $pu, 2)
                    : (float) ($it['price'] ?? $it['total_weight_price'] ?? round($billWeight * $pu, 2));
            }

            if ($pu == 0.0 && $billWeight > 0 && $lineTotal > 0) {
                $pu = round($lineTotal / $billWeight, 4);
            }

            $rawType = $it['type_id'] ?? null;
            $rawPkg = $it['container_id'] ?? null;
            if (str_contains($itemModel, 'emballage') && $rawPkg === null && is_numeric((string) $rawType)) {
                $rawPkg = (int) $rawType;
            }

            $res = $this->resolveArticleDesignationAndStockable(
                $rawType,
                str_contains($itemModel, 'emballage') ? $rawPkg : null,
                $itemIsGuano,
                $it['description'] ?? ($billRow->type ?? 'Article')
            );

            $bon = trim((string) ($it['num_bon_sorties'] ?? $it['num_bon_reception'] ?? ''));
            if ($bon !== '') {
                $trackingSet[$bon] = true;
            }

            $sumWeight += $billWeight;
            $sumPrice += $lineTotal;

            $lines[] = [
                'article_description' => $res['desc'],
                'stockable_type' => $res['stockable_type'],
                'stockable_id' => $res['stockable_id'],
                'package_type_id' => ($rawPkg !== null && is_numeric((string) $rawPkg) && isset($this->packageTypesMap[(int) $rawPkg])) ? (int) $rawPkg : null,
                'nbr_box' => (float) ($it['nbr'] ?? 0),
                'weight' => round($physWeight, 2),
                'weight_invoice' => round($billWeight, 2),
                'unit_price' => round($pu, 2),
                'total_price' => round($lineTotal, 2),
                'model_name' => $itemModel,
                'source_row_id' => $it['vente_id'] ?? null,
            ];
        }

        if (empty($lines)) {
            $fallbackW = (float) ($billRow->total_weight_sortie ?? 0);
            $fallbackP = (float) ($billRow->total_price_sortie ?? 0);
            $sumWeight = $fallbackW;
            $sumPrice = $fallbackP;
        }

        return [
            'lines' => $lines,
            'total_weight' => round($sumWeight, 2),
            'total_price' => round($sumPrice, 2),
            'tracking_numbers' => array_keys($trackingSet),
        ];
    }

    /**
     * Extract ONLY genuine payment credits from provider_management / client_management (A3).
     * Never fabricates payments when credits == 0 or references_credit is empty.
     */
    public function extractProviderPayments(array $managementRows, array $activeSupplierIds, array $activeBillProviderIds): array
    {
        $payments = [];
        foreach ($managementRows as $row) {
            $credits = (float) ($row->credits ?? 0);
            $refs = json_decode($row->references_credit ?? '[]', true);
            if ($credits <= 0 || !is_array($refs) || empty($refs)) {
                continue;
            }

            $supplierId = (int) ($row->provider_id ?? 0);
            if ($supplierId <= 0 || !isset($activeSupplierIds[$supplierId])) {
                continue;
            }

            // Collect candidate active supplier_invoice_id from references_debit (FIFO matching)
            $debits = json_decode($row->references_debit ?? '[]', true);
            $candidateInvoiceId = null;
            if (is_array($debits)) {
                foreach ($debits as $d) {
                    if (!is_array($d)) {
                        continue;
                    }
                    if (($d['model_type'] ?? '') === 'BillProvider' && !empty($d['model_id'])) {
                        $mid = (int) $d['model_id'];
                        if (isset($activeBillProviderIds[$mid])) {
                            $candidateInvoiceId = $mid;
                            break;
                        }
                    }
                }
            }

            foreach ($refs as $credit) {
                if (!is_array($credit)) {
                    continue;
                }
                $amount = round((float) ($credit['value'] ?? 0), 2);
                if ($amount <= 0) {
                    continue;
                }
                $desc = strtolower(trim((string) ($credit['description'] ?? '')));
                $paymentType = match (true) {
                    str_contains($desc, 'cheq') || str_contains($desc, 'chèq') || str_contains($desc, 'check') => 'check',
                    str_contains($desc, 'virement') || str_contains($desc, 'vir') || str_contains($desc, 'transfer') => 'bank_transfer',
                    str_contains($desc, 'traite') || str_contains($desc, 'effet') || str_contains($desc, 'bill') => 'bill_of_exchange',
                    str_contains($desc, 'compens') || str_contains($desc, 'offset') => 'offset',
                    default => 'cash',
                };

                $payDate = !empty($credit['date']) ? substr((string) $credit['date'], 0, 10) : substr((string) ($row->date ?? date('Y-m-d')), 0, 10);

                $payments[] = [
                    'date' => $payDate,
                    'supplier_invoice_id' => $candidateInvoiceId,
                    'supplier_id' => $supplierId,
                    'payment_type' => $paymentType,
                    'amount' => $amount,
                    'reference' => !empty($credit['id']) ? ('PM-' . substr((string) $credit['id'], 0, 18)) : null,
                    'bank_name' => null,
                    'due_date' => null,
                    'notes' => trim((string) ($credit['description'] ?? 'Imported from provider_management')),
                    'created_at' => $row->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $row->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }
        }

        return $payments;
    }

    /**
     * Parse a single ventes.types_sortie line honoring physical weight vs weight_bill * pu (A4.2).
     */
    public function parseVentLine(array $it, bool $isGuano, bool $isExport): array
    {
        $weight = (float) ($it['weight'] ?? $it['total_weight_container'] ?? 0);
        $weightBill = (array_key_exists('weight_bill', $it) && $it['weight_bill'] !== null && $it['weight_bill'] !== '')
            ? (float) $it['weight_bill']
            : $weight;

        $pu = (float) ($it['pu'] ?? 0);
        $price = (array_key_exists('weight_bill', $it) && $pu > 0)
            ? round($weightBill * $pu, 2)
            : (float) ($it['price'] ?? round($weightBill * $pu, 2));

        $loc = $this->resolveStockAndChambre($it, null);
        $pkgRaw = $it['container_id'] ?? null;
        $pkgId = ($pkgRaw !== null && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw]))
            ? (int) $pkgRaw
            : null;

        $res = $this->resolveArticleDesignationAndStockable(
            $it['type_id'] ?? null,
            null,
            $isGuano,
            $isGuano ? 'Guano Entier' : null
        );

        // Unify GuanoType stock under WH 992 so guano_usines & ventes guano share the same physical pool
        $whId = $isGuano
            ? self::WH_GUANO
            : $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds);

        return [
            'detail_shipping_category_id' => $isExport ? 4 : ($isGuano ? 3 : 1),
            'article_description' => $res['desc'],
            'stockable_type' => $res['stockable_type'],
            'stockable_id' => $res['stockable_id'],
            'weight' => round($weight, 2),
            'weight_bill' => round($weightBill, 2),
            'unit_price' => round($pu, 2),
            'total_price' => round($price, 2),
            'package_type_id' => $isGuano ? null : $pkgId,
            'nbr_box' => $isGuano ? null : (float) ($it['nbr'] ?? 0),
            'warehouse_id' => $whId,
            'warehouse_operation' => $whId ? 'stock_out' : null,
        ];
    }

    /**
     * Parse emballage_clients using COALESCE(NULLIF(sortie,0), reception) and free-text handling (A4.2).
     */
    public function parseEmballageClientRow(object $ec): array
    {
        $ts = json_decode($ec->types_sortie ?? '[]', true);
        if (!is_array($ts)) {
            $ts = [];
        }

        $isEmballage = !empty($ec->is_emballage);
        $rawPkg = !empty($ec->container_id) ? (int) $ec->container_id : null;
        $validPkgId = ($isEmballage && $rawPkg !== null && isset($this->packageTypesMap[$rawPkg])) ? $rawPkg : null;

        $scalarWeight = (float) ($ec->total_weight_sortie ?: ($ec->total_weight_reception ?? 0));
        $scalarPrice = (float) ($ec->total_price_sortie ?: ($ec->total_price_reception ?? 0));

        $lines = [];
        if (!empty($ts)) {
            foreach ($ts as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $w = (float) ($it['weight'] ?? $it['weight_bill'] ?? $scalarWeight);
                $wb = (float) ($it['weight_bill'] ?? $w);
                $pu = (float) ($it['pu'] ?? $ec->pu_vente ?? $ec->pu ?? 0);
                $p = (float) ($it['price'] ?? ($pu > 0 ? round($wb * $pu, 2) : $scalarPrice));

                if ($pu == 0.0 && $wb > 0 && $p > 0) {
                    $pu = round($p / $wb, 4);
                }

                $freeText = trim((string) ($it['type_id'] ?? $ec->description ?? 'Emballage Client'));
                $res = $this->resolveArticleDesignationAndStockable(
                    $freeText,
                    $validPkgId,
                    false,
                    $freeText
                );

                $whId = ($res['stockable_type'] === 'PackageType') ? self::WH_PACKAGING : null;
                $lines[] = [
                    'detail_shipping_category_id' => 6,
                    'article_description' => $res['desc'],
                    'stockable_type' => $res['stockable_type'],
                    'stockable_id' => $res['stockable_id'],
                    'weight' => round($w, 2),
                    'unit_price' => round($pu, 2),
                    'total_price' => round($p, 2),
                    'package_type_id' => $validPkgId,
                    'nbr_box' => $validPkgId ? round($w, 2) : null,
                    'warehouse_id' => $whId,
                    'warehouse_operation' => $whId ? 'stock_out' : null,
                ];
            }
        } else {
            $descText = trim((string) ($ec->description ?? $ec->type_emballage ?? 'Emballage / Service Client'));
            $res = $this->resolveArticleDesignationAndStockable($descText, $validPkgId, false, $descText);
            $pu = (float) ($ec->pu_vente ?? $ec->pu ?? ($scalarWeight > 0 ? round($scalarPrice / $scalarWeight, 4) : 0));
            $whId = ($res['stockable_type'] === 'PackageType') ? self::WH_PACKAGING : null;
            $lines[] = [
                'detail_shipping_category_id' => 6,
                'article_description' => $res['desc'],
                'stockable_type' => $res['stockable_type'],
                'stockable_id' => $res['stockable_id'],
                'weight' => round($scalarWeight, 2),
                'unit_price' => round($pu, 2),
                'total_price' => round($scalarPrice, 2),
                'package_type_id' => $validPkgId,
                'nbr_box' => $validPkgId ? round($scalarWeight, 2) : null,
                'warehouse_id' => $whId,
                'warehouse_operation' => $whId ? 'stock_out' : null,
            ];
        }

        return $lines;
    }

    /**
     * Parse stock_logs row into detail_inventories items, skipping zero-delta rows (qte_new == qte_old) (A4.5).
     */
    public function parseStockLogAdjustment(object $sl): array
    {
        $qNew = (float) ($sl->qte_new ?? 0);
        $qOld = (float) ($sl->qte_old ?? 0);
        $diff = round($qNew - $qOld, 2);

        if (abs($diff) < 0.0001) {
            return [];
        }

        $isPkgContext = (($sl->type ?? '') === 'Emballage');
        $fallbackLoc = $this->resolveStockAndChambre(['chambre_id' => $sl->chambre_id ?? null], null);

        $details = json_decode($sl->types_detail ?? '[]', true);
        $itemsOut = [];

        if (is_array($details) && !empty($details)) {
            $detailSum = 0.0;
            foreach ($details as $d) {
                if (is_array($d)) {
                    $detailSum += (float) ($d['total_weight_container'] ?? 0);
                }
            }

            if (abs($detailSum) > 0.0001) {
                foreach ($details as $d) {
                    if (!is_array($d)) {
                        continue;
                    }
                    $w = round((float) ($d['total_weight_container'] ?? 0), 2);
                    if (abs($w) < 0.0001) {
                        continue;
                    }

                    $loc = $this->resolveStockAndChambre($d, $fallbackLoc['chambre_id']);
                    $rawType = $d['type_id'] ?? $sl->type_id ?? null;
                    $rawCont = $d['container_id'] ?? $sl->container_id ?? null;

                    $isExplicitGuano = is_string($rawType) && preg_match('/^(entier|hgt|hg|filet|guano)/i', trim($rawType));
                    $res = $this->resolveArticleDesignationAndStockable(
                        $rawType,
                        ($isPkgContext && !$isExplicitGuano && is_numeric((string) ($rawType ?: $rawCont))) ? ($rawType ?: $rawCont) : null,
                        (bool) $isExplicitGuano
                    );

                    if ($res['stockable_type'] === null || $res['stockable_id'] === null) {
                        continue;
                    }

                    $whId = match ($res['stockable_type']) {
                        'GuanoType' => self::WH_GUANO,
                        'PackageType' => self::WH_PACKAGING,
                        default => $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds),
                    };

                    if ($whId === null) {
                        continue;
                    }

                    $pu = (float) ($d['pu'] ?? 0);
                    $totPrice = isset($d['price']) ? round((float) $d['price'], 2) : round(abs($w) * $pu, 2);
                    $pkgId = ($res['stockable_type'] !== 'GuanoType' && is_numeric((string) $rawCont) && isset($this->packageTypesMap[(int) $rawCont]))
                        ? (int) $rawCont
                        : null;

                    $itemsOut[] = [
                        'article_description' => $res['desc'],
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => ($res['stockable_type'] === 'PackageType') ? 0.0 : abs($w),
                        'unit_price' => round($pu, 2),
                        'total_price' => abs($totPrice),
                        'package_type_id' => $pkgId,
                        'nbr_box' => ($res['stockable_type'] === 'PackageType') ? abs($w) : null,
                        'warehouse_id' => $whId,
                        'warehouse_operation' => $w > 0 ? 'stock_in' : 'stock_out',
                    ];
                }
            }
        }

        // Fallback to top-level qte_new - qte_old when types_detail has 0 weight (e.g. #3038)
        if (empty($itemsOut)) {
            $rawType = $sl->type_id ?? null;
            $rawCont = $sl->container_id ?? null;
            $isExplicitGuano = is_string($rawType) && preg_match('/^(entier|hgt|hg|filet|guano)/i', trim($rawType));
            $res = $this->resolveArticleDesignationAndStockable(
                $rawType,
                ($isPkgContext && !$isExplicitGuano && is_numeric((string) ($rawType ?: $rawCont))) ? ($rawType ?: $rawCont) : null,
                (bool) $isExplicitGuano
            );

            if ($res['stockable_type'] === null || $res['stockable_id'] === null) {
                return [];
            }

            $whId = match ($res['stockable_type']) {
                'GuanoType' => self::WH_GUANO,
                'PackageType' => self::WH_PACKAGING,
                default => $this->filterActiveWarehouseId($fallbackLoc['chambre_id'], $this->activeWarehouseIds),
            };

            if ($whId === null) {
                return [];
            }

            $pkgId = ($res['stockable_type'] !== 'GuanoType' && is_numeric((string) $rawCont) && isset($this->packageTypesMap[(int) $rawCont]))
                ? (int) $rawCont
                : null;

            $itemsOut[] = [
                'article_description' => $res['desc'],
                'stockable_type' => $res['stockable_type'],
                'stockable_id' => $res['stockable_id'],
                'weight' => ($res['stockable_type'] === 'PackageType') ? 0.0 : abs($diff),
                'unit_price' => 0.0,
                'total_price' => 0.0,
                'package_type_id' => $pkgId,
                'nbr_box' => ($res['stockable_type'] === 'PackageType') ? abs($diff) : null,
                'warehouse_id' => $whId,
                'warehouse_operation' => $diff > 0 ? 'stock_in' : 'stock_out',
            ];
        }

        return $itemsOut;
    }

    /**
     * Build a package_secondary_configs payload from legacy container.type_emballges + company prices (A2).
     */
    public function buildSecondaryPackagingConfigRow(int $packageTypeId, ?string $typeEmballagesJson, array $companyPrices, string $dateStart = '2020-01-01'): array
    {
        $items = json_decode($typeEmballagesJson ?? '[]', true);
        $qte = [
            'caisses' => 0.0,
            'cellophane' => 0.0,
            'plastique' => 0.0,
            'strapex' => 0.0,
            'palletes' => 0.0,
            'scotch' => 0.0,
        ];

        if (is_array($items)) {
            foreach ($items as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $label = strtolower(trim((string) ($row['text'] ?? '')));
                $val = (float) ($row['value'] ?? 0);
                match (true) {
                    str_contains($label, 'carton') || str_contains($label, 'caisse') => $qte['caisses'] = $val,
                    str_contains($label, 'cellophane') => $qte['cellophane'] = $val,
                    str_contains($label, 'plastique') => $qte['plastique'] = $val,
                    str_contains($label, 'feuillard') || str_contains($label, 'strapex') => $qte['strapex'] += $val,
                    str_contains($label, 'pallete') || str_contains($label, 'palette') => $qte['palletes'] = $val,
                    str_contains($label, 'scotch') => $qte['scotch'] = $val,
                    default => null,
                };
            }
        }

        $p = [
            'caisses' => (float) ($companyPrices['p_carton'] ?? 0.0),
            'cellophane' => (float) ($companyPrices['p_cellophane'] ?? 0.0),
            'plastique' => (float) ($companyPrices['p_plastique'] ?? 0.0),
            'strapex' => (float) ($companyPrices['p_strapex'] ?? $companyPrices['p_feuillard'] ?? 0.0),
            'palletes' => (float) ($companyPrices['p_palette'] ?? 0.0),
            'scotch' => (float) ($companyPrices['p_scotch'] ?? 0.0),
        ];

        $unitCost = round(
            $qte['caisses'] * $p['caisses']
            + $qte['cellophane'] * $p['cellophane']
            + $qte['plastique'] * $p['plastique']
            + $qte['strapex'] * $p['strapex']
            + $qte['palletes'] * $p['palletes']
            + $qte['scotch'] * $p['scotch'],
            4
        );

        $components = [];
        foreach (['caisses' => 'Cartons', 'cellophane' => 'Cellophane', 'plastique' => 'Plastiques', 'strapex' => 'Strapex', 'palletes' => 'Palettes', 'scotch' => 'Scotch'] as $k => $name) {
            if ($qte[$k] > 0) {
                $components[] = ['key' => $k, 'name' => $name, 'qte' => $qte[$k], 'price' => $p[$k]];
            }
        }

        return [
            'package_type_id' => $packageTypeId,
            'date_start' => $dateStart,
            'date_end' => null,
            'caisses_qte' => $qte['caisses'],
            'caisses_price' => $p['caisses'],
            'cellophane_qte' => $qte['cellophane'],
            'cellophane_price' => $p['cellophane'],
            'plastique_qte' => $qte['plastique'],
            'plastique_price' => $p['plastique'],
            'strapex_qte' => $qte['strapex'],
            'strapex_price' => $p['strapex'],
            'palletes_qte' => $qte['palletes'],
            'palletes_price' => $p['palletes'],
            'scotch_qte' => $qte['scotch'],
            'scotch_price' => $p['scotch'],
            'components' => json_encode($components, JSON_UNESCAPED_UNICODE),
            'unit_cost' => $unitCost,
        ];
    }

    /**
     * Normalize legacy transport row direction into Charge ('achat') or Shipping ('vente') (A4.2).
     */
    public function classifyTransportDirection(?string $type): string
    {
        return strtolower(trim((string) $type)) === 'vente' ? 'shipping' : 'charge';
    }

    /**
     * Build valid JSON array string (or null) for MariaDB CHECK (json_valid(...)) tracking columns.
     */
    public function parseTrackingBons($singleBon, $jsonBons = null): ?string
    {
        $bons = [];
        if (!empty($jsonBons)) {
            $decoded = is_array($jsonBons) ? $jsonBons : json_decode((string) $jsonBons, true);
            if (is_array($decoded)) {
                foreach ($decoded as $b) {
                    $bStr = trim((string) $b);
                    if ($bStr !== '' && strcasecmp($bStr, 'N/A') !== 0 && strcasecmp($bStr, 'null') !== 0) {
                        $bons[] = $bStr;
                    }
                }
            }
        }
        if (empty($bons) && !empty($singleBon)) {
            if (is_array($singleBon)) {
                foreach ($singleBon as $b) {
                    $bStr = trim((string) $b);
                    if ($bStr !== '' && strcasecmp($bStr, 'N/A') !== 0 && strcasecmp($bStr, 'null') !== 0) {
                        $bons[] = $bStr;
                    }
                }
            } else {
                $bStr = trim((string) $singleBon);
                if (str_starts_with($bStr, '[')) {
                    $decoded = json_decode($bStr, true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $b) {
                            $item = trim((string) $b);
                            if ($item !== '' && strcasecmp($item, 'N/A') !== 0 && strcasecmp($item, 'null') !== 0) {
                                $bons[] = $item;
                            }
                        }
                    } elseif ($bStr !== '' && strcasecmp($bStr, 'N/A') !== 0 && strcasecmp($bStr, 'null') !== 0) {
                        $bons[] = $bStr;
                    }
                } elseif ($bStr !== '' && strcasecmp($bStr, 'N/A') !== 0 && strcasecmp($bStr, 'null') !== 0) {
                    $bons[] = $bStr;
                }
            }
        }
        $bons = array_values(array_unique($bons));
        if (empty($bons)) {
            return null;
        }
        return json_encode($bons, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Format decoded JSON tracking arrays or scalars into <=250-char scalar strings for varchar columns.
     */
    public function formatScalarTracking($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $items = [];
        if (is_array($raw)) {
            $items = $raw;
        } else {
            $str = trim((string) $raw);
            if (str_starts_with($str, '[')) {
                $decoded = json_decode($str, true);
                $items = is_array($decoded) ? $decoded : [$str];
            } else {
                $items = [$str];
            }
        }
        $clean = [];
        foreach ($items as $it) {
            $s = trim((string) $it);
            if ($s !== '' && strcasecmp($s, 'N/A') !== 0 && strcasecmp($s, 'null') !== 0) {
                $clean[] = $s;
            }
        }
        $clean = array_values(array_unique($clean));
        if (empty($clean)) {
            return null;
        }
        $joined = implode(', ', $clean);
        return strlen($joined) > 250 ? substr($joined, 0, 247) . '...' : $joined;
    }

    /**
     * Deduplicate partner names (clients/suppliers) cleanly against UNIQUE constraints.
     */
    public function deduplicatePartnerName(string $rawName, int $id, array &$seenNames): string
    {
        $base = trim($rawName);
        if ($base === '') {
            $base = "Partner #{$id}";
        }
        $key = mb_strtolower($base);
        $resolved = isset($seenNames[$key]) ? "{$base} (#{$id})" : $base;
        while (isset($seenNames[mb_strtolower($resolved)])) {
            $resolved .= "-{$id}";
        }
        $seenNames[mb_strtolower($resolved)] = true;
        return $resolved;
    }

    /* =========================================================================
       STEP 1: FULL CLEAN WIPE (A2)
       ========================================================================= */

    public function stepClearJupiterData(): void
    {
        $this->warn("\n[1/10] Full clean wipe of non-infrastructure Jupiter tables (preserving migrations & on-disk company logos)...");

        // Snapshot existing on-disk company logo paths before truncation
        if (Schema::hasTable('company_settings')) {
            $pathRows = DB::table('company_settings')
                ->whereIn('key', ['logo_invoice_path', 'logo_invoice_body_path', 'invoice_header_image_path', 'logo_path', 'director_name', 'director_gender'])
                ->get();
            foreach ($pathRows as $pr) {
                $val = $pr->value;
                if ($val === null || $val === '') {
                    continue;
                }
                if (str_ends_with($pr->key, '_path')) {
                    $fullPath = storage_path('app/public/' . ltrim($val, '/'));
                    if (file_exists($fullPath)) {
                        $this->preservedCompanyPaths[$pr->key] = $val;
                    }
                } else {
                    $this->preservedCompanyPaths[$pr->key] = $val;
                }
            }
        }

        $driver = DB::getDriverName();
        $existingTables = $this->getExistingTableNames();

        foreach (self::ALL_TRUNCATE_TABLES as $table) {
            if (!isset($existingTables[$table])) {
                continue;
            }
            if ($driver === 'mysql') {
                DB::statement("TRUNCATE TABLE `{$table}`");
            } else {
                DB::table($table)->delete();
            }
        }

        if ($driver === 'sqlite' && isset($existingTables['sqlite_sequence'])) {
            DB::table('sqlite_sequence')->where('name', '!=', 'migrations')->delete();
        }
    }

    protected function getExistingTableNames(): array
    {
        $driver = DB::getDriverName();
        $names = [];
        if ($driver === 'mysql') {
            foreach (DB::select('SHOW TABLES') as $row) {
                $name = array_values((array) $row)[0];
                $names[$name] = true;
            }
        } elseif ($driver === 'sqlite') {
            foreach (DB::select("SELECT name FROM sqlite_master WHERE type='table'") as $row) {
                $names[$row->name] = true;
            }
        }
        return $names;
    }

    /* =========================================================================
       STEP 2: SYSTEM CATEGORIES, ROLES, USERS, SETTINGS & PACKAGING CONFIGS (A2)
       ========================================================================= */

    protected function stepSeedBaseSystem(): void
    {
        $this->warn("\n[2/10] Seeding Roles, Active Users (+ test@test.com), Company/Layout/Fortnight Settings & Categories...");
        $now = date('Y-m-d H:i:s');

        $this->seedRolesAndUsers($now);
        $this->seedCompanyAndAppSettings($now);
        $this->seedStaticCategories($now);
        $this->seedGuanoAndFishProcessTypes($now);
    }

    protected function seedRolesAndUsers(string $now): void
    {
        $allPerms = class_exists(Role::class) && method_exists(Role::class, 'allPermissionKeys')
            ? Role::allPermissionKeys()
            : [];

        $legacyRoles = DB::select('SELECT * FROM villamar.roles WHERE deleted_at IS NULL ORDER BY id');
        $seededRoleIds = [];
        foreach ($legacyRoles as $lr) {
            $name = trim((string) ($lr->role_name ?? "Role {$lr->id}"));
            $lower = strtolower($name);
            $isSuper = ($lr->id == 1 || $lower === 'super admin' || $lower === 'admin') ? 1 : 0;

            $perms = match (true) {
                $isSuper === 1 => $allPerms,
                str_contains($lower, 'humaine') => array_values(array_filter($allPerms, fn ($p) => str_starts_with($p, 'workforce.') || str_starts_with($p, 'sections.') || str_starts_with($p, 'corporals.') || $p === 'dashboard.view')),
                str_contains($lower, 'stock') => array_values(array_filter($allPerms, fn ($p) => str_starts_with($p, 'warehouses.') || str_starts_with($p, 'warehouse_transfers.') || str_starts_with($p, 'inventories.') || $p === 'dashboard.view')),
                str_contains($lower, 'observateur') => array_values(array_filter($allPerms, fn ($p) => str_ends_with($p, '.view'))),
                default => array_values(array_filter($allPerms, fn ($p) => !str_starts_with($p, 'users.') && !str_starts_with($p, 'roles.') && !str_starts_with($p, 'settings.'))),
            };

            DB::table('roles')->insert([
                'id' => $lr->id,
                'name' => substr($name, 0, 50),
                'is_super_admin' => $isSuper,
                'permissions' => json_encode($perms),
                'default_ai_model' => 'gemini-4-carbon',
                'created_at' => $lr->created_at ?? $now,
                'updated_at' => $lr->updated_at ?? $now,
            ]);
            $seededRoleIds[$lr->id] = true;
        }

        if (!isset($seededRoleIds[1])) {
            DB::table('roles')->insert([
                'id' => 1,
                'name' => 'Super Admin',
                'is_super_admin' => 1,
                'permissions' => json_encode($allPerms),
                'default_ai_model' => 'gemini-4-carbon',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $defaultAiCrud = json_encode([
            'Section' => ['create', 'read', 'update', 'delete'],
            'Activity' => ['create', 'read', 'update', 'delete'],
            'Workforce' => ['create', 'read', 'update', 'delete'],
            'Corporal' => ['create', 'read', 'update', 'delete'],
            'FortnightActivity' => ['create', 'read', 'update', 'delete'],
            'Charge' => ['create', 'read', 'update', 'delete'],
            'Payment' => ['create', 'read', 'update', 'delete'],
            'Supplier' => ['create', 'read', 'update', 'delete'],
            'Ship' => ['create', 'read', 'update', 'delete'],
        ]);

        // Active legacy users ONLY (deleted_at IS NULL), keeping their real role_id
        $legacyUsers = DB::select('SELECT * FROM villamar.users WHERE deleted_at IS NULL ORDER BY id');
        $hasTestEmail = false;
        $maxUserId = 0;

        foreach ($legacyUsers as $u) {
            $maxUserId = max($maxUserId, (int) $u->id);
            $isTest = strtolower(trim((string) $u->email)) === 'test@test.com';
            if ($isTest) {
                $hasTestEmail = true;
            }
            $roleId = ($u->role_id && isset($seededRoleIds[(int) $u->role_id])) ? (int) $u->role_id : 1;
            $uName = trim(trim((string) ($u->first_name ?? '')) . ' ' . trim((string) ($u->last_name ?? '')));
            if ($uName === '') {
                $uName = explode('@', (string) $u->email)[0] ?: "User #{$u->id}";
            }

            DB::table('users')->insert([
                'id' => $u->id,
                'name' => substr($uName, 0, 50),
                'email' => substr(trim((string) $u->email), 0, 50),
                'email_verified_at' => $u->email_verified_at ?? $now,
                'password' => $isTest ? Hash::make('password') : ($u->password ?: Hash::make('password')),
                'role_id' => $isTest ? 1 : $roleId,
                'is_active' => 1,
                'allowed_ai_crud' => $defaultAiCrud,
                'can_select_ai_model' => $roleId === 1 ? 1 : 0,
                'default_ai_model' => 'gemini-4-carbon',
                'created_at' => $u->created_at ?? $now,
                'updated_at' => $u->updated_at ?? $now,
            ]);
        }

        if (!$hasTestEmail) {
            DB::table('users')->insert([
                'id' => $maxUserId + 1,
                'name' => 'Super Admin Test',
                'email' => 'test@test.com',
                'email_verified_at' => $now,
                'password' => Hash::make('password'),
                'role_id' => 1,
                'is_active' => 1,
                'allowed_ai_crud' => $defaultAiCrud,
                'can_select_ai_model' => 1,
                'default_ai_model' => 'gemini-4-carbon',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    protected function seedCompanyAndAppSettings(string $now): void
    {
        $company = DB::selectOne('SELECT * FROM villamar.companies WHERE deleted_at IS NULL ORDER BY id LIMIT 1');
        $settings = [
            'company_name' => $company->company_name ?? 'Congelation Villamar',
            'name' => $company->name ?? 'Villamar',
            'company_city' => 'Dakhla',
            'company_origin' => 'Dakhla',
            'company_tva_regime' => 'auto',
            'company_tva_rate' => '0',
            'company_address' => $company->adress ?? 'ZI ESSALAM DAKHLA',
            'adress' => $company->adress ?? 'ZI ESSALAM DAKHLA',
            'rc' => $company->rc ?? '441 DAKHLA',
            'ice' => $company->ice ?? '001921101000053',
            'itp' => $company->itp ?? '77535070',
            'cnss' => $company->cnss ?? '6998522',
            'tva' => $company->tva ?? '20752173',
            'tva_number' => $company->tva ?? '20752173',
            'name_bank' => $company->name_bank ?? 'BANQUE POPULAIRE',
            'bank_name' => $company->name_bank ?? 'BANQUE POPULAIRE',
            'num_compte' => $company->num_compte ?? '143 53021211 7175902 0000 44',
            'bank_account_number' => $company->num_compte ?? '143 53021211 7175902 0000 44',
            'swift_code' => null,
            'capital' => $company->capital ?? '3 000 000',
            'tel' => $company->tel ?? '+212 6 61 38 44 90',
            'phone_number' => $company->tel ?? '+212 6 61 38 44 90',
            'fax' => $company->fax ?? '+212 5 48 89 73 14',
            'fax_number' => $company->fax ?? '+212 5 48 89 73 14',
            'email' => $company->email ?? 'support@congelationvillamar.com',
            'director_name' => $this->preservedCompanyPaths['director_name'] ?? null,
            'director_gender' => $this->preservedCompanyPaths['director_gender'] ?? 'male',
            'cout_electricity' => $company->cout_electricity ?? '[]',
            'p_carton' => $company->p_carton ?? '[]',
            'p_plastique' => $company->p_plastique ?? '[]',
            'p_strapex' => $company->p_strapex ?? '[]',
            'p_cellophane' => $company->p_cellophane ?? '[]',
            'p_palette' => $company->p_palette ?? '[]',
            'p_feuillard' => $company->p_feuillard ?? '[]',
            'p_scotch' => $company->p_scotch ?? '[]',
            'bill_num_name' => $company->bill_num_name ?? 'V23',
            'percentage_br' => (string) ($company->percentage_br ?? '0.95'),
            'allow_excedent_calc' => (string) ($company->allow_excedent_calc ?? '1'),
        ];

        foreach (['logo_invoice_path', 'logo_invoice_body_path', 'invoice_header_image_path', 'logo_path'] as $lk) {
            if (!empty($this->preservedCompanyPaths[$lk])) {
                $settings[$lk] = $this->preservedCompanyPaths[$lk];
            }
        }

        foreach ($settings as $k => $v) {
            DB::table('company_settings')->updateOrInsert(
                ['key' => $k],
                ['value' => $v, 'created_at' => $now, 'updated_at' => $now]
            );
        }

        // Seed static_charges from villamar.companies.charge_fix (20000 MAD)
        $fixedAmount = 20000.00;
        if ($company && !empty($company->charge_fix)) {
            $cf = json_decode($company->charge_fix, true);
            if (is_array($cf) && isset($cf[0]['value'])) {
                $fixedAmount = (float) $cf[0]['value'];
            }
        }
        DB::table('static_charges')->insert([
            'id' => 1,
            'name_en' => 'Daily Fixed Charges',
            'name_fr' => 'Charges fixes par jour',
            'name_es' => 'Cargos fijos por día',
            'amount' => $fixedAmount,
            'date_range_type' => 'ongoing',
            'description' => 'Charges fixes quotidiennes société',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('fortnight_settings')->insert([
            'id' => 1,
            'date_start' => '2026-01-01',
            'date_end' => null,
            'q1_max_salary' => 0.00,
            'q2_max_salary' => 0.00,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (['client' => ['#006064', '#4DD0E1'], 'supplier' => ['#01579B', '#4FC3F7']] as $type => $colors) {
            DB::table('invoice_layout_settings')->insert([
                'invoice_type' => $type,
                'header_divided_height' => '3cm',
                'header_strick_height' => '0.3cm',
                'header_primary_color' => $colors[0],
                'header_secondary_color' => $colors[1],
                'header_text_color' => $colors[0],
                'header_bg_color' => '#FFFFFF',
                'header_style' => 'curved',
                'header_logo_width' => '6cm',
                'header_title_size' => 'xxx-large',
                'footer_divided_height' => '3cm',
                'footer_strick_height' => '0.3cm',
                'footer_primary_color' => $colors[0],
                'footer_secondary_color' => $colors[1],
                'footer_text_color' => $colors[0],
                'footer_bg_color' => '#FFFFFF',
                'footer_style' => 'curved',
                'footer_director_size' => 'x-large',
                'footer_line_style' => 'dashed',
                'footer_show_director' => 1,
                'options' => '[]',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::table('formulas')->insert([
            'id' => 1,
            'name_fr' => 'Rendement Guano',
            'name_en' => 'Rendement Guano',
            'name_es' => 'Rendement Guano',
            'description' => 'Rendement for Guano',
            'expressions' => '[]',
            'enabled' => 1,
            'type' => 'charge',
            'created_by' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    protected function seedStaticCategories(string $now): void
    {
        foreach ([
            ['id' => 1, 'name' => 'Entrepôt Frais'],
            ['id' => 2, 'name' => 'Entrepôt Congelé'],
            ['id' => 3, 'name' => 'Entrepôt Guano'],
            ['id' => 4, 'name' => 'Entrepôt Emballage'],
        ] as $wc) {
            DB::table('warehouse_categories')->insert($wc + ['created_at' => $now, 'updated_at' => $now]);
        }

        $chargeCats = [
            ['id' => 1, 'name' => 'Du frais à la production', 'name_fr' => 'Du frais à la production', 'name_en' => 'Fresh To Production', 'name_es' => 'Du frais à la production', 'is_production' => 1],
            ['id' => 2, 'name' => 'Frais Revendue', 'name_fr' => 'Frais Revendue', 'name_en' => 'Fresh To Sell', 'name_es' => 'Frais Revendue', 'is_production' => 0],
            ['id' => 3, 'name' => 'Congele', 'name_fr' => 'Congele', 'name_en' => 'Frozen', 'name_es' => 'Congele', 'is_production' => 0],
            ['id' => 4, 'name' => 'Guano Revendue', 'name_fr' => 'Guano Revendue', 'name_en' => 'Guano To Sell', 'name_es' => 'Guano Revendue', 'is_production' => 0],
            ['id' => 5, 'name' => 'Carton', 'name_fr' => 'Carton', 'name_en' => 'Carton', 'name_es' => 'Carton', 'is_production' => 0],
            ['id' => 6, 'name' => 'RSW', 'name_fr' => 'RSW', 'name_en' => 'RSW', 'name_es' => 'RSW', 'is_production' => 0],
            ['id' => 7, 'name' => 'Glace', 'name_fr' => 'Glace', 'name_en' => 'Ice', 'name_es' => 'Glace', 'is_production' => 0],
            ['id' => 8, 'name' => 'Transport', 'name_fr' => 'Transport', 'name_en' => 'Transport', 'name_es' => 'Transport', 'is_production' => 0],
            ['id' => 9, 'name' => 'Maintenance', 'name_fr' => 'Maintenance', 'name_en' => 'Maintenance', 'name_es' => 'Maintenance', 'is_production' => 0],
            ['id' => 10, 'name' => 'Autres Charges', 'name_fr' => 'Autres Charges', 'name_en' => 'Other Charges', 'name_es' => 'Autres Charges', 'is_production' => 0],
            ['id' => 11, 'name' => 'Charges Fixes', 'name_fr' => 'Charges Fixes', 'name_en' => 'Fixed Charges', 'name_es' => 'Cargos Fijos', 'is_production' => 0],
        ];
        foreach ($chargeCats as $c) {
            DB::table('charge_categories')->insert($c + ['enable_reception_tracking_number' => 1, 'enable_tracking_onp_numbers' => 1, 'enable_fishery_id' => 1, 'enable_ship_id' => 1, 'enable_origin_id' => 1, 'enable_truck_id' => 1, 'enable_suppliers' => 1, 'enable_invoices' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Cat 7-10 MUST be article_type='text' (A2)
        $detailChargeCats = [
            ['id' => 1, 'charge_category_id' => 1, 'name_fr' => 'Frais Poisson', 'name_en' => 'Fresh Fish', 'name_es' => 'Frais Poisson', 'article_type' => 'FishType', 'fish_type_filter' => 'fresh'],
            ['id' => 2, 'charge_category_id' => 2, 'name_fr' => 'Frais Poisson', 'name_en' => 'Fresh Fish', 'name_es' => 'Frais Poisson', 'article_type' => 'FishType', 'fish_type_filter' => 'fresh'],
            ['id' => 3, 'charge_category_id' => 3, 'name_fr' => 'Congele Poisson', 'name_en' => 'Frozen Fish', 'name_es' => 'Congele Poisson', 'article_type' => 'FishType', 'fish_type_filter' => 'frozen'],
            ['id' => 4, 'charge_category_id' => 4, 'name_fr' => 'Guano', 'name_en' => 'Guano', 'name_es' => 'Guano', 'article_type' => 'GuanoType', 'fish_type_filter' => 'all'],
            ['id' => 5, 'charge_category_id' => 5, 'name_fr' => 'Emballage', 'name_en' => 'Package', 'name_es' => 'Emballage', 'article_type' => 'PackageType', 'fish_type_filter' => 'all'],
            ['id' => 6, 'charge_category_id' => 6, 'name_fr' => 'RSW', 'name_en' => 'RSW', 'name_es' => 'RSW', 'article_type' => 'FishType', 'fish_type_filter' => 'all'],
            ['id' => 7, 'charge_category_id' => 7, 'name_fr' => 'Glace', 'name_en' => 'Ice', 'name_es' => 'Glace', 'article_type' => 'text', 'fish_type_filter' => 'all'],
            ['id' => 8, 'charge_category_id' => 8, 'name_fr' => 'Transport', 'name_en' => 'Transport', 'name_es' => 'Transport', 'article_type' => 'text', 'fish_type_filter' => 'all'],
            ['id' => 9, 'charge_category_id' => 9, 'name_fr' => 'Maintenance', 'name_en' => 'Maintenance', 'name_es' => 'Maintenance', 'article_type' => 'text', 'fish_type_filter' => 'all'],
            ['id' => 10, 'charge_category_id' => 10, 'name_fr' => 'Autres Charges', 'name_en' => 'Other Charges', 'name_es' => 'Autres Charges', 'article_type' => 'text', 'fish_type_filter' => 'all'],
            ['id' => 11, 'charge_category_id' => 11, 'name_fr' => 'Charges Fixes', 'name_en' => 'Fixed Charges', 'name_es' => 'Cargos Fijos', 'article_type' => 'text', 'fish_type_filter' => 'all'],
        ];
        foreach ($detailChargeCats as $dc) {
            DB::table('detail_charge_categories')->insert($dc + ['allow_weight' => 1, 'allow_unit_price' => 1, 'allow_price' => 1, 'allow_package_type' => 1, 'allow_nbr_box' => 1, 'package_stock_operation' => 'neutre', 'allow_warehouse' => 1, 'warehouse_operation' => null, 'allow_detail_truck_id' => 0, 'include_in_invoice' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ([
            ['id' => 1, 'name' => 'Production Congélation', 'name_fr' => 'Production Congélation', 'name_en' => 'Freezing Production', 'name_es' => 'Producción Congelación', 'enable_suppliers' => 1, 'enable_clients' => 0],
            ['id' => 2, 'name' => 'Production Sous-Traitance', 'name_fr' => 'Production Sous-Traitance', 'name_en' => 'Subcontracting Production', 'name_es' => 'Producción Subcontratación', 'enable_suppliers' => 0, 'enable_clients' => 1],
            ['id' => 3, 'name' => 'Production Guano', 'name_fr' => 'Production Guano', 'name_en' => 'Guano Production', 'name_es' => 'Producción Guano', 'enable_suppliers' => 1, 'enable_clients' => 1],
        ] as $pc) {
            DB::table('production_categories')->insert($pc + ['enable_reception_tracking_number' => 1, 'enable_tracking_onp_numbers' => 1, 'enable_production_tracking_number' => 1, 'enable_production_type' => 1, 'enable_fishery_id' => 1, 'enable_ship_id' => 1, 'enable_origin_id' => 1, 'enable_truck_id' => 0, 'enable_invoices' => 1, 'enable_quality_control' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }

        // Cat 1 enables package_stock_operation='stock_out' & allow_secondary_packaging=1 (A2)
        foreach ([
            ['id' => 1, 'production_category_id' => 1, 'name_fr' => 'Poisson Congelé Produit', 'name_en' => 'Frozen Fish Output', 'name_es' => 'Producción Pescado Congelado', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_in', 'package_stock_operation' => 'stock_out', 'allow_secondary_packaging' => 1],
            ['id' => 2, 'production_category_id' => 3, 'name_fr' => 'Guano Produit', 'name_en' => 'Guano Output', 'name_es' => 'Producción Guano', 'article_type' => 'GuanoType', 'warehouse_operation' => 'stock_in', 'package_stock_operation' => 'neutre', 'allow_secondary_packaging' => 0],
            ['id' => 3, 'production_category_id' => 1, 'name_fr' => 'Emballage Consommé', 'name_en' => 'Package Consumed', 'name_es' => 'Embalaje Consumido', 'article_type' => 'PackageType', 'warehouse_operation' => 'stock_out', 'package_stock_operation' => 'stock_out', 'allow_secondary_packaging' => 0],
            ['id' => 4, 'production_category_id' => 2, 'name_fr' => 'Poisson Sous-Traitance Produit', 'name_en' => 'Subcontracting Output', 'name_es' => 'Salida Subcontratación', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_in', 'package_stock_operation' => 'neutre', 'allow_secondary_packaging' => 1],
        ] as $dpc) {
            DB::table('detail_production_categories')->insert($dpc + ['fish_type_filter' => 'all', 'allow_weight' => 1, 'allow_unit_price' => 1, 'allow_price' => 1, 'allow_package_type' => 1, 'allow_nbr_box' => 1, 'allow_warehouse' => 1, 'allow_detail_truck_id' => 0, 'include_in_invoice' => 0, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ([
            ['id' => 1, 'name' => 'Vente Locale', 'name_fr' => 'Vente Locale', 'name_en' => 'Local Sale', 'name_es' => 'Venta Local', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
            ['id' => 2, 'name' => 'Vente Export', 'name_fr' => 'Vente Export', 'name_en' => 'Export Sale', 'name_es' => 'Venta Export', 'enable_ship_id' => 1, 'enable_origin_id' => 1],
            ['id' => 3, 'name' => 'Sortie Sous-Traitance', 'name_fr' => 'Sortie Sous-Traitance', 'name_en' => 'Subcontracting Exit', 'name_es' => 'Salida Subcontratación', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
            ['id' => 4, 'name' => 'Vente Emballage', 'name_fr' => 'Vente Emballage', 'name_en' => 'Packaging Sale', 'name_es' => 'Venta Embalaje', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
            ['id' => 5, 'name' => 'Vente Transport', 'name_fr' => 'Vente Transport', 'name_en' => 'Transport Sale', 'name_es' => 'Venta Transporte', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
            ['id' => 6, 'name' => 'Vente Glace', 'name_fr' => 'Vente Glace', 'name_en' => 'Ice Sale', 'name_es' => 'Venta Hielo', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
            ['id' => 7, 'name' => 'Vente Guano Usine', 'name_fr' => 'Vente Guano Usine', 'name_en' => 'Factory Guano Sale', 'name_es' => 'Venta Guano Fábrica', 'enable_ship_id' => 0, 'enable_origin_id' => 0],
        ] as $sc) {
            DB::table('shipping_categories')->insert($sc + ['enable_shipping_tracking_number' => 1, 'enable_tracking_onp_numbers' => 0, 'enable_fishery_id' => 0, 'enable_truck_id' => 1, 'enable_clients' => 1, 'enable_direction' => 1, 'enable_invoices' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ([
            ['id' => 1, 'shipping_category_id' => 1, 'name_fr' => 'Poisson Congelé', 'name_en' => 'Frozen Fish', 'name_es' => 'Pescado Congelado', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_out'],
            ['id' => 2, 'shipping_category_id' => 1, 'name_fr' => 'Poisson Frais', 'name_en' => 'Fresh Fish', 'name_es' => 'Pescado Fresco', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_out'],
            ['id' => 3, 'shipping_category_id' => 1, 'name_fr' => 'Guano', 'name_en' => 'Guano', 'name_es' => 'Guano', 'article_type' => 'GuanoType', 'warehouse_operation' => 'stock_out'],
            ['id' => 4, 'shipping_category_id' => 2, 'name_fr' => 'Poisson Congelé Export', 'name_en' => 'Frozen Fish Export', 'name_es' => 'Pescado Congelado Export', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_out'],
            ['id' => 5, 'shipping_category_id' => 3, 'name_fr' => 'Sortie Sous-Traitance', 'name_en' => 'Subcontracting Exit', 'name_es' => 'Salida Subcontratación', 'article_type' => 'FishType', 'warehouse_operation' => 'stock_out'],
            ['id' => 6, 'shipping_category_id' => 4, 'name_fr' => 'Emballage Client', 'name_en' => 'Client Packaging', 'name_es' => 'Embalaje Cliente', 'article_type' => 'PackageType', 'warehouse_operation' => 'stock_out'],
            ['id' => 7, 'shipping_category_id' => 7, 'name_fr' => 'Guano Usine', 'name_en' => 'Factory Guano', 'name_es' => 'Guano Fábrica', 'article_type' => 'GuanoType', 'warehouse_operation' => 'stock_out'],
            ['id' => 8, 'shipping_category_id' => 5, 'name_fr' => 'Transport Client', 'name_en' => 'Client Transport', 'name_es' => 'Transporte Cliente', 'article_type' => 'text', 'warehouse_operation' => null],
            ['id' => 9, 'shipping_category_id' => 6, 'name_fr' => 'Glace Client', 'name_en' => 'Client Ice', 'name_es' => 'Hielo Cliente', 'article_type' => 'text', 'warehouse_operation' => null],
        ] as $dsc) {
            DB::table('detail_shipping_categories')->insert($dsc + ['fish_type_filter' => 'all', 'allow_weight' => 1, 'allow_unit_price' => 1, 'allow_price' => 1, 'allow_package_type' => 1, 'allow_nbr_box' => 1, 'package_stock_operation' => 'neutre', 'allow_warehouse' => 1, 'allow_detail_truck_id' => 0, 'include_in_invoice' => 1, 'created_at' => $now, 'updated_at' => $now]);
        }

        DB::table('detail_inventory_categories')->insert([
            'id' => 1,
            'name_fr' => 'Inventaire Poisson',
            'name_en' => 'Fish Inventory',
            'name_es' => 'Inventario Pescado',
            'description' => 'Inventaire physique périodique',
            'article_type' => 'FishType',
            'fish_type_filter' => 'all',
            'allow_weight' => 1,
            'allow_unit_price' => 1,
            'allow_price' => 1,
            'allow_package_type' => 1,
            'allow_nbr_box' => 1,
            'allow_warehouse' => 1,
            'warehouse_operation' => 'stock_in',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('warehouse_transfer_categories')->insert([
            'id' => 1,
            'name_fr' => 'Transfert Poisson',
            'name_en' => 'Fish Transfer',
            'name_es' => 'Transferencia Pescado',
            'description' => 'Transfert standard entre entrepôts',
            'article_type' => 'FishType',
            'fish_type_filter' => 'all',
            'allow_weight' => 1,
            'allow_package_type' => 1,
            'allow_nbr_box' => 1,
            'allow_warehouse' => 1,
            'allow_trucks' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    protected function seedGuanoAndFishProcessTypes(string $now): void
    {
        foreach ($this->guanoTypesMap as $id => $meta) {
            DB::table('guano_types')->insert([
                'id' => $id,
                'name_fr' => $meta['name_fr'],
                'name_en' => $meta['name_fr'],
                'name_es' => $meta['name_fr'],
                'name_in_invoice' => $meta['name_in_invoice'],
                'scientific_name' => $meta['name_fr'],
                'description' => $meta['name_fr'],
                'process' => $meta['process'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach ([
            ['id' => 1, 'name' => 'Entier'],
            ['id' => 2, 'name' => 'HGT'],
            ['id' => 3, 'name' => 'Filet'],
            ['id' => 4, 'name' => 'HG'],
        ] as $fpt) {
            DB::table('fish_process_types')->insert($fpt + ['created_at' => $now, 'updated_at' => $now]);
        }
    }

    /* =========================================================================
       STEP 3: PARTNERS & MASTER DATA (WHERE deleted_at IS NULL)
       ========================================================================= */

    protected function stepMigratePartnersAndMasterData(): void
    {
        $this->warn("\n[3/10] Migrating active Partners, Origins, Fisheries, Ships/Trucks, FishTypes, PackageTypes & Secondary Configs...");
        $now = date('Y-m-d H:i:s');

        // 1. Fisheries (places) & Origins
        foreach (DB::select('SELECT * FROM villamar.places WHERE deleted_at IS NULL') as $p) {
            $placeName = trim((string) ($p->name_place ?? "Pêcherie #{$p->id}"));
            DB::table('fisheries')->insert([
                'id' => $p->id,
                'name' => $placeName,
                'name_fr' => $placeName,
                'name_en' => $placeName,
                'name_es' => $placeName,
                'created_at' => $p->created_at ?? $now,
                'updated_at' => $p->updated_at ?? $now,
            ]);
        }

        foreach (DB::select('SELECT * FROM villamar.origins WHERE deleted_at IS NULL') as $o) {
            $originName = trim((string) ($o->name_origin ?? "Origine #{$o->id}"));
            DB::table('origins')->insert([
                'id' => $o->id,
                'name' => $originName,
                'created_at' => $o->created_at ?? $now,
                'updated_at' => $o->updated_at ?? $now,
            ]);
        }

        foreach (DB::select('SELECT * FROM villamar.families WHERE deleted_at IS NULL') as $fam) {
            DB::table('fish_families')->insert([
                'id' => $fam->id,
                'name_fr' => $fam->name,
                'name_en' => $fam->name,
                'name_es' => $fam->name,
                'created_at' => $fam->created_at ?? $now,
                'updated_at' => $fam->updated_at ?? $now,
            ]);
        }

        // Load all type_others into lookup map (including historical deleted labels for past `others` descriptions)
        foreach (DB::select('SELECT id, name FROM villamar.type_others') as $to) {
            $this->typeOthersMap[(int) $to->id] = trim((string) $to->name);
        }

        // 2. Partners: providers -> clients & suppliers (active ONLY)
        $originsById = [];
        foreach (DB::table('origins')->get() as $o) {
            $originsById[(int) $o->id] = $o->name;
        }

        $clientBatch = [];
        $supplierBatch = [];
        $seenClientNames = [];
        $seenSupplierNames = [];
        foreach (DB::select('SELECT * FROM villamar.providers WHERE deleted_at IS NULL ORDER BY id') as $pr) {
            $types = json_decode($pr->type ?? '[]', true);
            $types = is_array($types) ? array_map('strtolower', $types) : [];
            $isClient = empty($types) || in_array('client', $types, true);
            $isSupplier = empty($types) || in_array('fournisseur', $types, true);
            $rawName = trim((string) ($pr->name_provider ?? "Partner #{$pr->id}"));
            $city = !empty($pr->origin_id) ? ($originsById[(int) $pr->origin_id] ?? null) : null;

            $payloadBase = [
                'id' => $pr->id,
                'ice' => $pr->ice ?: null,
                'city' => $city,
                'payment_delay_days' => null,
                'active_status' => 1,
                'created_at' => $pr->created_at ?? $now,
                'updated_at' => $pr->updated_at ?? $now,
            ];

            if ($isClient) {
                $cName = $this->deduplicatePartnerName($rawName, (int) $pr->id, $seenClientNames);
                $clientBatch[] = ['name' => $cName] + $payloadBase;
                $this->activeClientIds[(int) $pr->id] = $cName;
            }
            if ($isSupplier) {
                $sName = $this->deduplicatePartnerName($rawName, (int) $pr->id, $seenSupplierNames);
                $supplierBatch[] = ['name' => $sName] + $payloadBase;
                $this->activeSupplierIds[(int) $pr->id] = $sName;
            }
        }
        foreach (array_chunk($clientBatch, 500) as $chunk) {
            DB::table('clients')->insert($chunk);
        }
        foreach (array_chunk($supplierBatch, 500) as $chunk) {
            DB::table('suppliers')->insert($chunk);
        }

        // 3. Ships vs Trucks
        $shipBatch = [];
        $truckBatch = [];
        $seenShips = [];
        $seenTrucks = [];
        foreach (DB::select('SELECT * FROM villamar.ships WHERE deleted_at IS NULL ORDER BY id') as $s) {
            $rawName = trim((string) ($s->ship_name ?? ''));
            if ($rawName === '' || $rawName === '********' || strtoupper($rawName) === 'N/A') {
                continue;
            }
            if ((int) ($s->ship ?? 1) === 1) {
                $key = strtoupper($rawName);
                if (!isset($seenShips[$key])) {
                    $seenShips[$key] = (int) $s->id;
                    $shipBatch[] = [
                        'id' => $s->id,
                        'name' => $rawName,
                        'created_at' => $s->created_at ?? $now,
                        'updated_at' => $s->updated_at ?? $now,
                    ];
                }
                $this->shipsMap[$key] = $seenShips[$key];
            } else {
                $plate = strtoupper($rawName);
                if (!isset($seenTrucks[$plate])) {
                    $seenTrucks[$plate] = (int) $s->id;
                    $truckBatch[] = [
                        'id' => $s->id,
                        'registration_plate' => $plate,
                        'created_at' => $s->created_at ?? $now,
                        'updated_at' => $s->updated_at ?? $now,
                    ];
                }
                $this->trucksMap[$plate] = $seenTrucks[$plate];
            }
        }
        foreach (array_chunk($shipBatch, 500) as $chunk) {
            DB::table('ships')->insert($chunk);
        }
        foreach (array_chunk($truckBatch, 500) as $chunk) {
            DB::table('trucks')->insert($chunk);
        }

        // 4. FishTypes (190 active rows)
        $processIds = ['Entier' => 1, 'HGT' => 2, 'Filet' => 3, 'HG' => 4];
        $fishBatch = [];
        foreach (DB::select('SELECT * FROM villamar.types WHERE deleted_at IS NULL ORDER BY id') as $t) {
            $name = trim((string) ($t->name_type ?? "Poisson #{$t->id}"));
            $jType = ($t->code_article === 'frais') ? 'fresh' : 'frozen';
            $proc = $t->process ?: null;
            $fishBatch[] = [
                'id' => $t->id,
                'name_fr' => $name,
                'name_en' => $name,
                'name_es' => $name,
                'name_in_invoice' => $name,
                'scientific_name' => $name,
                'process' => $proc,
                'type' => $jType,
                'fish_family_id' => $t->family_id ?: null,
                'fish_process_type_id' => ($proc && isset($processIds[$proc])) ? $processIds[$proc] : null,
                'created_at' => $t->created_at ?? $now,
                'updated_at' => $t->updated_at ?? $now,
            ];
            $this->fishTypesMap[(int) $t->id] = [
                'name_fr' => $name,
                'name_in_invoice' => $name,
                'type' => $jType,
            ];
        }
        DB::table('fish_types')->insert($fishBatch);

        // 5. PackageTypes (active containers ONLY) + Secondary Packaging Configs + Package Components
        $company = DB::selectOne('SELECT * FROM villamar.companies WHERE deleted_at IS NULL ORDER BY id LIMIT 1');
        $companyPrices = $this->extractLatestCompanyConsumablePrices($company);

        $pkgBatch = [];
        $secConfigBatch = [];
        foreach (DB::select('SELECT * FROM villamar.containers ORDER BY id') as $c) {
            $cName = trim((string) ($c->name_container ?? "Emballage #{$c->id}"));
            if (!empty($c->deleted_at)) {
                $this->deletedContainerNames[(int) $c->id] = $cName;
                continue;
            }
            $pkgBatch[] = [
                'id' => $c->id,
                'name_fr' => $cName,
                'name_en' => $cName,
                'name_es' => $cName,
                'name_in_invoice' => $cName,
                'size' => (int) ($c->size ?? 0),
                'type_emballage' => $c->type ?: null,
                'created_at' => $c->created_at ?? $now,
                'updated_at' => $c->updated_at ?? $now,
            ];
            $this->packageTypesMap[(int) $c->id] = [
                'name_fr' => $cName,
                'name_in_invoice' => $cName,
                'type_emballage' => $c->type ?: null,
            ];

            $cfg = $this->buildSecondaryPackagingConfigRow((int) $c->id, $c->type_emballges ?? '[]', $companyPrices);
            $cfg['created_at'] = $now;
            $cfg['updated_at'] = $now;
            $secConfigBatch[] = $cfg;
        }
        if (!empty($pkgBatch)) {
            DB::table('package_types')->insert($pkgBatch);
        }
        if (!empty($secConfigBatch)) {
            DB::table('package_secondary_configs')->insert($secConfigBatch);
        }

        // Load into memory for rapid secondary packaging cost calculation on productions
        foreach (DB::table('package_secondary_configs')->orderBy('date_start', 'desc')->get() as $sc) {
            $this->secondaryConfigs[(int) $sc->package_type_id][] = $sc;
        }

        // Map frozen Carton box sizes (#1..#4) -> primary empty Carton stock SKU (#7 FOND COUVERCL)
        if (isset($this->packageTypesMap[7])) {
            $compBatch = [];
            foreach ([1, 2, 3, 4] as $boxId) {
                if (isset($this->packageTypesMap[$boxId])) {
                    $compBatch[] = [
                        'package_type_id' => $boxId,
                        'target_package_type_id' => 7,
                        'multiplier' => 1.0000,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $this->packageComponentMap[$boxId][] = ['target_package_type_id' => 7, 'multiplier' => 1.0];
                }
            }
            if (!empty($compBatch)) {
                DB::table('package_type_components')->insert($compBatch);
            }
        }
    }

    protected function extractLatestCompanyConsumablePrices(?object $company): array
    {
        $out = [];
        foreach (['p_carton', 'p_plastique', 'p_strapex', 'p_cellophane', 'p_palette', 'p_feuillard', 'p_scotch'] as $col) {
            $arr = $company ? json_decode($company->{$col} ?? '[]', true) : [];
            $latest = 0.0;
            if (is_array($arr) && !empty($arr)) {
                $last = end($arr);
                $latest = (float) ($last['price'] ?? 0);
            }
            $out[$col] = $latest;
        }
        return $out;
    }

    /* =========================================================================
       STEP 4: DUAL WAREHOUSES & SEJOUR RATES (A4.5)
       ========================================================================= */

    protected function stepMigrateWarehouses(): void
    {
        $this->warn("\n[4/10] Migrating Warehouses (Company stock_id=1 + #56 Sejour, Third-Party stock_id=2 + client_id, Virtual 991/992/993)...");
        $now = date('Y-m-d H:i:s');

        // Determine dominant partner from active congelation_clients + stock_exits per chamber
        $partnerFreq = [];
        foreach (DB::select('SELECT provider_id, types_production FROM villamar.congelation_clients WHERE deleted_at IS NULL') as $cc) {
            $pid = (int) ($cc->provider_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $arr = json_decode($cc->types_production ?? '[]', true);
            if (!is_array($arr)) {
                continue;
            }
            foreach ($arr as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $loc = $this->resolveStockAndChambre($it, null);
                if ($loc['chambre_id']) {
                    $partnerFreq[$loc['chambre_id']][$pid] = ($partnerFreq[$loc['chambre_id']][$pid] ?? 0) + 1;
                }
            }
        }
        foreach (DB::select('SELECT provider_id, types_sortie FROM villamar.stock_exits WHERE deleted_at IS NULL') as $se) {
            $pid = (int) ($se->provider_id ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $arr = json_decode($se->types_sortie ?? '[]', true);
            if (!is_array($arr)) {
                continue;
            }
            foreach ($arr as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $loc = $this->resolveStockAndChambre($it, null);
                if ($loc['chambre_id']) {
                    $partnerFreq[$loc['chambre_id']][$pid] = ($partnerFreq[$loc['chambre_id']][$pid] ?? 0) + 1;
                }
            }
        }

        $dominantPartner = [];
        foreach ($partnerFreq as $chId => $counts) {
            arsort($counts);
            $dominantPartner[(int) $chId] = (int) array_key_first($counts);
        }

        // Virtual warehouses 991, 992, 993 (WH 993 is carton source with allow_production_effect=1)
        $virtuals = [
            ['id' => self::WH_FRESH, 'name' => 'Entrepôt Frais Principal', 'description' => 'Réception fraîcheur principale (non congelée)', 'warehouse_category_id' => 1, 'warehouse_type' => 'FishType', 'stock_type' => 'company', 'has_sejour' => 0, 'operation_service_fee' => 0.00, 'allow_production_effect' => 0, 'is_carton_source' => 0],
            ['id' => self::WH_GUANO, 'name' => 'Entrepôt Guano', 'description' => 'Entrepôt principal Guano', 'warehouse_category_id' => 3, 'warehouse_type' => 'GuanoType', 'stock_type' => 'company', 'has_sejour' => 0, 'operation_service_fee' => 0.00, 'allow_production_effect' => 0, 'is_carton_source' => 0],
            ['id' => self::WH_PACKAGING, 'name' => 'Entrepôt Emballage', 'description' => 'Entrepôt principal Emballages & Cartons', 'warehouse_category_id' => 4, 'warehouse_type' => 'PackageType', 'stock_type' => 'company', 'has_sejour' => 0, 'operation_service_fee' => 0.00, 'allow_production_effect' => 1, 'is_carton_source' => 1],
        ];
        foreach ($virtuals as $vw) {
            DB::table('warehouses')->insert($vw + ['client_id' => null, 'supplier_id' => null, 'wap_days' => 30, 'wap_sells_count' => 3, 'is_allow_price' => 1, 'total_weight' => 0, 'created_at' => $now, 'updated_at' => $now]);
            $this->activeWarehouseIds[$vw['id']] = true;
        }

        // Migrate ONLY active chambers (deleted_at IS NULL)
        $sejourBatch = [];
        foreach (DB::select('SELECT * FROM villamar.chambres WHERE deleted_at IS NULL ORDER BY id') as $ch) {
            $isThirdParty = ((int) ($ch->stock_id ?? 1) === 2);
            $stockType = $isThirdParty ? 'third_party' : 'company';
            $rawName = trim((string) ($ch->name_chambre ?? $ch->num_chambre ?? "Chambre #{$ch->id}"));
            $fullName = (!empty($ch->num_chambre) && !str_contains($rawName, (string) $ch->num_chambre))
                ? trim("{$ch->num_chambre} - {$rawName}")
                : $rawName;

            $clientId = $isThirdParty
                ? $this->classifyThirdPartyWarehousePartner((int) $ch->id, $rawName, $dominantPartner, $this->activeClientIds)
                : null;

            $hasSejour = ((int) ($ch->is_tier ?? 0) === 1 || (float) ($ch->pu ?? 0) > 0) ? 1 : 0;
            $serviceFee = round((float) ($ch->manipulation ?? 0), 4);
            $dailyRate = round((float) ($ch->pu ?? 0), 5);

            // Chamber 24 is Fresh Cold Chamber; Chamber 35 holds Guano/Dechet + Fish; rest default FishType
            $whCatId = ((int) $ch->id === 24) ? 1 : 2;

            DB::table('warehouses')->insert([
                'id' => $ch->id,
                'name' => $fullName,
                'description' => $ch->num_chambre ?: null,
                'warehouse_category_id' => $whCatId,
                'warehouse_type' => 'FishType',
                'stock_type' => $stockType,
                'client_id' => $clientId,
                'supplier_id' => null,
                'has_sejour' => $hasSejour,
                'operation_service_fee' => $serviceFee,
                'wap_days' => 30,
                'wap_sells_count' => 3,
                'is_allow_price' => (int) ($ch->allow__display_price ?? ($isThirdParty ? 0 : 1)),
                'allow_production_effect' => 0,
                'is_carton_source' => 0,
                'total_weight' => 0,
                'created_at' => $ch->created_at ?? $now,
                'updated_at' => $ch->updated_at ?? $now,
            ]);

            $this->activeWarehouseIds[(int) $ch->id] = true;
            $this->legacyChambreTargets[(int) $ch->id] = [
                'name' => $fullName,
                'stock_type' => $stockType,
                'legacy_weight' => round((float) ($ch->total_weight_chambre ?? 0), 2),
            ];

            if ($hasSejour) {
                $sejourBatch[] = [
                    'warehouse_id' => $ch->id,
                    'start_date' => '2021-01-01',
                    'end_date' => null,
                    'daily_rate_per_kg' => $dailyRate,
                    'service_unit_price' => $serviceFee,
                    'weight_unit' => 1000,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (!empty($sejourBatch)) {
            DB::table('sejour_rates')->insert($sejourBatch);
        }
    }

    /* =========================================================================
       STEP 5: WORKFORCE & STRICT-XOR POINTAGES (A4.4)
       ========================================================================= */

    protected function stepMigrateWorkforce(): void
    {
        $this->warn("\n[5/10] Migrating Sections, Corporals, Active Workforces & Strict-XOR Pointages...");
        $now = date('Y-m-d H:i:s');

        foreach (DB::select('SELECT * FROM villamar.sections WHERE deleted_at IS NULL ORDER BY id') as $sec) {
            $daily = round((float) ($sec->fixed ?? 0), 2);
            $this->sectionDailyPrices[(int) $sec->id] = $daily;
            DB::table('sections')->insert([
                'id' => $sec->id,
                'name' => trim((string) ($sec->nome_section ?? "Section #{$sec->id}")),
                'daily_price' => $daily,
                'is_price_modifiable' => (int) ($sec->edit_fixed ?? 1),
                'created_at' => $sec->created_at ?? $now,
                'updated_at' => $sec->updated_at ?? $now,
            ]);
        }

        $sectionCorporalLinks = [];
        foreach (DB::select('SELECT * FROM villamar.corporals WHERE deleted_at IS NULL ORDER BY id') as $corp) {
            $fullName = trim(trim((string) ($corp->name ?? '')) . ' ' . trim((string) ($corp->prenom ?? '')));
            DB::table('corporals')->insert([
                'id' => $corp->id,
                'full_name' => $fullName ?: "Corporal #{$corp->id}",
                'sex' => ($corp->sexe === 'femme') ? 'female' : 'male',
                'cni' => $corp->cni ?: ($corp->cnie ?: null),
                'is_quinzaine' => (int) ($corp->fortnight ?? 1),
                'daily_price' => 0.00,
                'created_at' => $corp->created_at ?? $now,
                'updated_at' => $corp->updated_at ?? $now,
            ]);

            if (!empty($corp->section_id) && isset($this->sectionDailyPrices[(int) $corp->section_id])) {
                $sectionCorporalLinks[] = [
                    'section_id' => $corp->section_id,
                    'corporal_id' => $corp->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if (!empty($sectionCorporalLinks)) {
            DB::table('section_corporals')->insert($sectionCorporalLinks);
        }

        // Active workers ONLY (deleted_at IS NULL), CNI filled, deduplicate matricule safely
        $usedMatricules = [];
        $workerBatch = [];
        foreach (DB::select('SELECT * FROM villamar.ouvriers WHERE deleted_at IS NULL ORDER BY id') as $o) {
            $fullName = trim(trim((string) ($o->name ?? '')) . ' ' . trim((string) ($o->prenom ?? '')));
            $mat = trim((string) ($o->matricule ?? $o->id));
            if (isset($usedMatricules[$mat])) {
                $mat = "{$mat}-{$o->id}";
            }
            $usedMatricules[$mat] = true;

            $cni = trim((string) ($o->cni ?: ($o->cnie ?: ($o->passport ?? ''))));
            $workerBatch[] = [
                'id' => $o->id,
                'full_name' => $fullName ?: "Ouvrier #{$o->id}",
                'matricule' => $mat,
                'nationality' => $o->nationality ?: null,
                'sex' => ($o->sexe === 'femme') ? 'female' : 'male',
                'cni' => $cni !== '' ? $cni : null,
                'daily_price' => round((float) ($this->sectionDailyPrices[(int) ($o->section_id ?? 0)] ?? 0), 2),
                'status' => 'active',
                'created_at' => $o->created_at ?? $now,
                'updated_at' => $o->updated_at ?? $now,
            ];
            $this->activeWorkerIds[(int) $o->id] = true;
            if (count($workerBatch) >= 500) {
                DB::table('workforces')->insert($workerBatch);
                $workerBatch = [];
            }
        }
        if (!empty($workerBatch)) {
            DB::table('workforces')->insert($workerBatch);
        }

        // Stream active pointages ordered by ID (strict XOR: section_id populated, corporal_id = null)
        $lastId = 0;
        $batch = [];
        $totalInserted = 0;
        while (true) {
            $chunk = DB::select(
                "SELECT id, section_id, ouvrier_id, days, created_at, updated_at
                 FROM villamar.pointages
                 WHERE deleted_at IS NULL AND id > ? AND days IS NOT NULL AND days != '[]' AND days != ''
                 ORDER BY id ASC LIMIT 2000",
                [$lastId]
            );
            if (empty($chunk)) {
                break;
            }
            foreach ($chunk as $pt) {
                $lastId = (int) $pt->id;
                foreach ($this->convertPointageToActivities($pt, $this->activeWorkerIds, $this->sectionDailyPrices) as $row) {
                    $batch[] = $row;
                    $totalInserted++;
                    if (count($batch) >= 2000) {
                        DB::table('fortnight_activities')->insert($batch);
                        $batch = [];
                    }
                }
            }
        }
        if (!empty($batch)) {
            DB::table('fortnight_activities')->insert($batch);
        }
        $this->info("  Migrated {$totalInserted} strict-XOR workforce fortnight activities.");
    }

    protected function loadActiveLegacyBillIds(): void
    {
        foreach (DB::select('SELECT id FROM villamar.bills WHERE deleted_at IS NULL') as $b) {
            $this->activeClientBillIds[(int) $b->id] = true;
        }
        foreach (DB::select('SELECT id FROM villamar.bill_providers WHERE deleted_at IS NULL') as $bp) {
            $this->activeSupplierBillIds[(int) $bp->id] = true;
        }
    }

    /* =========================================================================
       STEP 6: CHARGES & RECEPTIONS (A1, A4.1, A4.2)
       ========================================================================= */

    protected function stepMigrateChargesAndReceptions(): void
    {
        $this->warn("\n[6/10] Migrating Charges & Receptions (active only, types_reception + types_frais + rsws guano + transports achat)...");

        $this->migrateReceptionsAndFrais('villamar.frais', 0, 1, 1);
        $this->migrateReceptionsAndFrais('villamar.rsws', 10000, 6, 6);
        $this->migrateSimpleReceptionTable('villamar.achat_frais', 20000, 2, 2);
        $this->migrateReceptionsAndFrais('villamar.congelations', 30000, 1, 1);
        $this->migrateSimpleReceptionTable('villamar.congeles', 40000, 3, 3);
        $this->migrateSimpleReceptionTable('villamar.guanos', 50000, 4, 4);
        $this->migrateSimpleReceptionTable('villamar.emballages', 60000, 5, 5);
        $this->migrateSimpleReceptionTable('villamar.glaces', 70000, 7, 7);
        $this->migrateSimpleReceptionTable('villamar.transports', 80000, 8, 8, " AND (type IS NULL OR type = 'achat')");
        $this->migrateSimpleReceptionTable('villamar.maintenances', 90000, 9, 9);
        $this->migrateSimpleReceptionTable('villamar.others', 100000, 10, 10);
    }

    /**
     * Migrate frais, rsws, congelations raw fish + types_frais + guano (115/143 & rsws guano) cleanly into charges.
     */
    protected function migrateReceptionsAndFrais(string $table, int $idOffset, int $chargeCatId, int $detailCatId): void
    {
        $rows = DB::select("SELECT * FROM {$table} WHERE deleted_at IS NULL ORDER BY id");
        $chargeBatch = [];
        $detailBatch = [];
        $truckPivot = [];
        $taxSvc = new MoroccanTaxService();

        foreach ($rows as $r) {
            $chargeId = $idOffset + (int) $r->id;
            $date = $r->date_reception ?? $r->date_production ?? date('Y-m-d');
            $supplierId = !empty($r->provider_id) && isset($this->activeSupplierIds[(int) $r->provider_id]) ? (int) $r->provider_id : null;
            $billId = (!empty($r->is_facture) && !empty($r->bill_id) && isset($this->activeSupplierBillIds[(int) $r->bill_id])) ? (int) $r->bill_id : null;
            $allowInvoice = $billId ? 1 : 0;

            $bons = $this->parseTrackingBons($r->num_bon_reception ?? null, $r->num_bon_receptions ?? null);
            $onps = $this->parseTrackingBons($r->num_bon_onp ?? null, $r->num_bon_onps ?? null);
            $shipId = $this->resolveShipId($r->name_ship ?? null);
            $truckIds = $this->resolveTruckIds($r->matricules ?? ($r->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;

            $lines = [];
            // 1) Raw types_reception -> WH 991 fresh (or WH 992 guano for legacy type_id 115 / 143)
            $tr = json_decode($r->types_reception ?? '[]', true);
            if (is_array($tr)) {
                foreach ($tr as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $w = (float) ($it['weight'] ?? 0);
                    $u = (float) ($it['price'] ?? 0);
                    $p = (float) ($it['total_weight_price'] ?? round($w * $u, 2));
                    if ($w <= 0 && $p <= 0) {
                        continue;
                    }

                    $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);
                    $isGuanoItem = ($res['stockable_type'] === 'GuanoType');

                    $lines[] = [
                        'charge_id' => $chargeId,
                        'detail_charge_category_id' => $isGuanoItem ? 4 : $detailCatId,
                        'article_description' => $res['desc'],
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => round($w, 2),
                        'weight_invoice' => round($w, 2),
                        'unit_price' => round($u, 2),
                        'total_price' => round($p, 2),
                        'package_type_id' => null,
                        'nbr_box' => null,
                        'warehouse_id' => $isGuanoItem ? self::WH_GUANO : self::WH_FRESH,
                        'warehouse_operation' => $w > 0 ? 'stock_in' : null,
                        'truck_id' => $primaryTruckId,
                        'supplier_id' => $supplierId,
                        'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            // 2) types_frais (fix legacy scalar overwrite bug on frais/rsws/congelations!)
            $tf = json_decode($r->types_frais ?? '[]', true);
            if (is_array($tf)) {
                foreach ($tf as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $w = (float) ($it['total_weight_container'] ?? $it['weight'] ?? 0);
                    $u = (float) ($it['pu'] ?? 0);
                    $p = (float) ($it['price'] ?? round($w * $u, 2));
                    if ($w <= 0 && $p <= 0) {
                        continue;
                    }
                    if ($u == 0.0 && $w > 0 && $p > 0) {
                        $u = round($p / $w, 4);
                    }

                    $loc = $this->resolveStockAndChambre($it, null);
                    $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);
                    $whId = ($res['stockable_type'] === 'GuanoType')
                        ? self::WH_GUANO
                        : ($this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds) ?? self::WH_FRESH);

                    // Congelations type_id=122 at ~0.25 with num_chambre_id=0 is fresh freezing fee, not physical fish stock
                    if ($loc['chambre_id'] === null && $table === 'villamar.congelations' && $u > 0 && $u <= 0.50) {
                        $whId = null;
                    }

                    $pkgRaw = $it['container_id'] ?? null;
                    $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;

                    $lines[] = [
                        'charge_id' => $chargeId,
                        'detail_charge_category_id' => ($res['stockable_type'] === 'GuanoType') ? 4 : $detailCatId,
                        'article_description' => $res['desc'],
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => round($w, 2),
                        'weight_invoice' => round($w, 2),
                        'unit_price' => round($u, 2),
                        'total_price' => round($p, 2),
                        'package_type_id' => $pkgId,
                        'nbr_box' => isset($it['nbr']) ? (float) $it['nbr'] : null,
                        'warehouse_id' => $whId,
                        'warehouse_operation' => ($whId && $w > 0) ? 'stock_in' : null,
                        'truck_id' => $primaryTruckId,
                        'supplier_id' => $supplierId,
                        'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            // 3) rsws direct guano (324 active rows) -> WH 992 stock_in (A4.2)
            if ($table === 'villamar.rsws' && (float) ($r->total_weight_reception_guano ?? 0) > 0) {
                $gw = round((float) $r->total_weight_reception_guano, 2);
                $gTot = round((float) ($r->total_price_reception_guano ?? 0), 2);
                $gPu = (float) ($r->pu ?? ($gw > 0 ? round($gTot / $gw, 4) : 0));
                $resG = $this->resolveArticleDesignationAndStockable($r->type_guano ?? 'Entier', null, true);

                $lines[] = [
                    'charge_id' => $chargeId,
                    'detail_charge_category_id' => 4,
                    'article_description' => $resG['desc'],
                    'stockable_type' => 'GuanoType',
                    'stockable_id' => $resG['stockable_id'],
                    'weight' => $gw,
                    'weight_invoice' => $gw,
                    'unit_price' => round($gPu, 2),
                    'total_price' => $gTot,
                    'package_type_id' => null,
                    'nbr_box' => null,
                    'warehouse_id' => self::WH_GUANO,
                    'warehouse_operation' => 'stock_in',
                    'truck_id' => $primaryTruckId,
                    'supplier_id' => $supplierId,
                    'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }

            if (empty($lines)) {
                continue;
            }

            $sumW = array_sum(array_column($lines, 'weight'));
            $sumP = array_sum(array_column($lines, 'total_price'));
            $tax = $this->computeMoroccanInvoiceTaxAndDueDate($sumP, $date, null, 'local', $taxSvc, ['company_origin' => 'Dakhla', 'company_tva_regime' => 'auto', 'company_tva_rate' => 0]);

            $chargeBatch[] = [
                'id' => $chargeId,
                'date' => $date,
                'total_price' => $tax['subtotal_ht'],
                'tva_rate' => $tax['tax_percentage'],
                'tva_amount' => $tax['tva_amount'],
                'total_ttc' => $tax['total_ttc'],
                'total_weight' => round($sumW, 2),
                'charge_category_id' => $chargeCatId,
                'reception_tracking_number' => $bons,
                'tracking_onp_numbers' => $onps,
                'fishery_id' => $r->place_id ?: null,
                'ship_id' => $shipId,
                'origin_id' => $r->origin_id ?: null,
                'description' => null,
                'supplier_id' => $supplierId,
                'allow_invoice' => $allowInvoice,
                'invoice_id' => $billId,
                'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }
            foreach ($truckIds as $tid) {
                $truckPivot[] = ['charge_id' => $chargeId, 'truck_id' => $tid];
            }

            if (count($chargeBatch) >= 500) {
                DB::table('charges')->insert($chargeBatch);
                $chargeBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_charges')->insert($detailBatch);
                $detailBatch = [];
            }
            if (count($truckPivot) >= 1000) {
                DB::table('charge_truck')->insertOrIgnore($truckPivot);
                $truckPivot = [];
            }
        }

        if (!empty($chargeBatch)) {
            DB::table('charges')->insert($chargeBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_charges')->insert($detailBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('charge_truck')->insertOrIgnore($truckPivot);
        }
    }

    protected function migrateSimpleReceptionTable(string $table, int $idOffset, int $chargeCatId, int $detailCatId, string $extraWhere = ''): void
    {
        $rows = DB::select("SELECT * FROM {$table} WHERE deleted_at IS NULL {$extraWhere} ORDER BY id");
        $short = str_replace('villamar.', '', $table);
        $chargeBatch = [];
        $detailBatch = [];
        $truckPivot = [];
        $taxSvc = new MoroccanTaxService();

        foreach ($rows as $r) {
            $chargeId = $idOffset + (int) $r->id;
            $date = $r->date_reception ?? $r->date_production ?? date('Y-m-d');
            $supplierId = !empty($r->provider_id) && isset($this->activeSupplierIds[(int) $r->provider_id]) ? (int) $r->provider_id : null;
            $billId = (!empty($r->is_facture) && !empty($r->bill_id) && isset($this->activeSupplierBillIds[(int) $r->bill_id])) ? (int) $r->bill_id : null;
            $allowInvoice = $billId ? 1 : 0;

            $bons = $this->parseTrackingBons($r->num_bon_reception ?? null, $r->num_bon_receptions ?? null);
            $onps = $this->parseTrackingBons($r->num_bon_onp ?? null, $r->num_bon_onps ?? null);
            $shipId = $this->resolveShipId($r->name_ship ?? null);
            $truckIds = $this->resolveTruckIds($r->matricules ?? ($r->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;

            $lines = [];
            if ($short === 'achat_frais' || $short === 'congeles' || $short === 'emballages') {
                $jsonCol = ($short === 'congeles') ? 'types_production' : 'types_reception';
                $items = json_decode($r->{$jsonCol} ?? '[]', true);
                if (is_array($items)) {
                    foreach ($items as $it) {
                        if (!is_array($it)) {
                            continue;
                        }
                        if ($short === 'emballages') {
                            $qte = (float) ($it['qte'] ?? 0);
                            $u = (float) ($it['price'] ?? 0);
                            $tot = (float) ($it['qte_price'] ?? round($qte * $u, 2));
                            if ($qte <= 0 && $tot <= 0) {
                                continue;
                            }
                            $rawCont = $it['container_id'] ?? null;
                            $res = $this->resolveArticleDesignationAndStockable(null, $rawCont, false, 'Emballage');
                            $isValidPkg = ($res['stockable_type'] === 'PackageType' && $res['stockable_id'] !== null);

                            $lines[] = [
                                'charge_id' => $chargeId,
                                'detail_charge_category_id' => $detailCatId,
                                'article_description' => $res['desc'],
                                'stockable_type' => $res['stockable_type'],
                                'stockable_id' => $res['stockable_id'],
                                'weight' => 0.0,
                                'weight_invoice' => round($qte, 2),
                                'unit_price' => round($u, 2),
                                'total_price' => round($tot, 2),
                                'package_type_id' => $isValidPkg ? $res['stockable_id'] : null,
                                'nbr_box' => round($qte, 2),
                                'warehouse_id' => ($isValidPkg && $qte > 0) ? self::WH_PACKAGING : null,
                                'warehouse_operation' => ($isValidPkg && $qte > 0) ? 'stock_in' : null,
                                'truck_id' => $primaryTruckId,
                                'supplier_id' => $supplierId,
                                'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                                'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                            ];
                        } else {
                            $w = (float) ($it['total_weight_container'] ?? $it['weight'] ?? 0);
                            $u = (float) ($it['pu'] ?? 0);
                            $tot = (float) ($it['price'] ?? $it['total_weight_price'] ?? round($w * $u, 2));
                            if ($w <= 0 && $tot <= 0) {
                                continue;
                            }
                            if ($u == 0.0 && $w > 0 && $tot > 0) {
                                $u = round($tot / $w, 4);
                            }

                            $loc = $this->resolveStockAndChambre($it, $short === 'achat_frais' ? 24 : 13);
                            $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);
                            $whId = ($res['stockable_type'] === 'GuanoType')
                                ? self::WH_GUANO
                                : ($this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds) ?? self::WH_FRESH);

                            $pkgRaw = $it['container_id'] ?? null;
                            $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;

                            $lines[] = [
                                'charge_id' => $chargeId,
                                'detail_charge_category_id' => ($res['stockable_type'] === 'GuanoType') ? 4 : $detailCatId,
                                'article_description' => $res['desc'],
                                'stockable_type' => $res['stockable_type'],
                                'stockable_id' => $res['stockable_id'],
                                'weight' => round($w, 2),
                                'weight_invoice' => round($w, 2),
                                'unit_price' => round($u, 2),
                                'total_price' => round($tot, 2),
                                'package_type_id' => $pkgId,
                                'nbr_box' => isset($it['nbr']) ? (float) $it['nbr'] : null,
                                'warehouse_id' => $whId,
                                'warehouse_operation' => $w > 0 ? 'stock_in' : null,
                                'truck_id' => $primaryTruckId,
                                'supplier_id' => $supplierId,
                                'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                                'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                            ];
                        }
                    }
                }
            } elseif ($short === 'guanos') {
                $w = (float) ($r->total_weight_reception_guano ?? 0);
                $u = (float) ($r->pu ?? 0);
                $tot = (float) ($r->total_price_reception_guano ?? round($w * $u, 2));
                if ($w > 0 || $tot > 0) {
                    $resG = $this->resolveArticleDesignationAndStockable($r->type_guano ?? 'Entier', null, true);
                    $lines[] = [
                        'charge_id' => $chargeId,
                        'detail_charge_category_id' => 4,
                        'article_description' => $resG['desc'],
                        'stockable_type' => 'GuanoType',
                        'stockable_id' => $resG['stockable_id'],
                        'weight' => round($w, 2),
                        'weight_invoice' => round($w, 2),
                        'unit_price' => round($u, 2),
                        'total_price' => round($tot, 2),
                        'package_type_id' => null,
                        'nbr_box' => null,
                        'warehouse_id' => self::WH_GUANO,
                        'warehouse_operation' => $w > 0 ? 'stock_in' : null,
                        'truck_id' => $primaryTruckId,
                        'supplier_id' => $supplierId,
                        'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            } else {
                // Text / non-stock operational charges: glaces, transports (achat), maintenances, others
                $w = (float) ($r->total_weight_reception ?? 0);
                $tot = (float) ($r->total_price_reception ?? 0);
                $u = (float) ($r->pu ?? ($w > 0 ? round($tot / $w, 4) : $tot));
                if ($w <= 0 && $tot <= 0) {
                    continue;
                }

                $descLabel = match ($short) {
                    'glaces' => 'Glace',
                    'transports' => trim((string) ($r->description ?? 'Transport Achat')),
                    'maintenances' => trim((string) ($r->description ?? 'Maintenance / Commission')),
                    'others' => trim(($this->typeOthersMap[(int) ($r->type_other_id ?? 0)] ?? '') . (!empty($r->description) ? ' - ' . trim((string) $r->description) : '')) ?: 'Autres Charges',
                    default => 'Charge Divers',
                };

                // Strict A1: service/text items MUST have stockable_type = null, stockable_id = null!
                $lines[] = [
                    'charge_id' => $chargeId,
                    'detail_charge_category_id' => $detailCatId,
                    'article_description' => $descLabel,
                    'stockable_type' => null,
                    'stockable_id' => null,
                    'weight' => round($w > 0 ? $w : 1.0, 2),
                    'weight_invoice' => round($w > 0 ? $w : 1.0, 2),
                    'unit_price' => round($u, 2),
                    'total_price' => round($tot, 2),
                    'package_type_id' => null,
                    'nbr_box' => null,
                    'warehouse_id' => null,
                    'warehouse_operation' => null,
                    'truck_id' => $primaryTruckId,
                    'supplier_id' => $supplierId,
                    'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }

            if (empty($lines)) {
                continue;
            }

            $sumW = $short === 'emballages'
                ? array_sum(array_column($lines, 'weight_invoice'))
                : array_sum(array_column($lines, 'weight'));
            $sumP = array_sum(array_column($lines, 'total_price'));
            $tax = $this->computeMoroccanInvoiceTaxAndDueDate($sumP, $date, null, 'local', $taxSvc, ['company_origin' => 'Dakhla', 'company_tva_regime' => 'auto', 'company_tva_rate' => 0]);

            $chargeBatch[] = [
                'id' => $chargeId,
                'date' => $date,
                'total_price' => $tax['subtotal_ht'],
                'tva_rate' => $tax['tax_percentage'],
                'tva_amount' => $tax['tva_amount'],
                'total_ttc' => $tax['total_ttc'],
                'total_weight' => round($sumW, 2),
                'charge_category_id' => $chargeCatId,
                'reception_tracking_number' => $bons,
                'tracking_onp_numbers' => $onps,
                'fishery_id' => $r->place_id ?? null,
                'ship_id' => $shipId,
                'origin_id' => $r->origin_id ?? null,
                'description' => $r->description ?? null,
                'supplier_id' => $supplierId,
                'allow_invoice' => $allowInvoice,
                'invoice_id' => $billId,
                'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }
            foreach ($truckIds as $tid) {
                $truckPivot[] = ['charge_id' => $chargeId, 'truck_id' => $tid];
            }

            if (count($chargeBatch) >= 500) {
                DB::table('charges')->insert($chargeBatch);
                $chargeBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_charges')->insert($detailBatch);
                $detailBatch = [];
            }
            if (count($truckPivot) >= 1000) {
                DB::table('charge_truck')->insertOrIgnore($truckPivot);
                $truckPivot = [];
            }
        }

        if (!empty($chargeBatch)) {
            DB::table('charges')->insert($chargeBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_charges')->insert($detailBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('charge_truck')->insertOrIgnore($truckPivot);
        }
    }

    /* =========================================================================
       STEP 7: PRODUCTIONS (NO guano_usines fake inflows, NO frais bill double-count!)
       ========================================================================= */

    protected function stepMigrateProductions(): void
    {
        $this->warn("\n[7/10] Migrating Productions (frais, rsws, congelations, congelation_clients — ZERO duplicate guano_usines)...");

        $validChargeIds = array_flip(DB::table('charges')->pluck('id')->all());

        $this->migrateCompanyFreezingProductions('villamar.frais', 0, 0, $validChargeIds);
        $this->migrateCompanyFreezingProductions('villamar.rsws', 10000, 10000, $validChargeIds);
        $this->migrateCompanyFreezingProductions('villamar.congelations', 30000, 30000, $validChargeIds);
        $this->migrateSubcontractingProductions();
    }

    protected function migrateCompanyFreezingProductions(string $table, int $prodOffset, int $chargeOffset, array $validChargeIds = []): void
    {
        $short = str_replace('villamar.', '', $table);
        $rows = DB::select("SELECT * FROM {$table} WHERE deleted_at IS NULL ORDER BY id");
        $prodBatch = [];
        $detailBatch = [];

        foreach ($rows as $r) {
            $tp = json_decode($r->types_production ?? '[]', true);
            if (!is_array($tp) || empty($tp)) {
                continue;
            }

            $prodId = $prodOffset + (int) $r->id;
            $chargeId = $chargeOffset + (int) $r->id;
            $date = $r->date_production ?? $r->date_reception ?? date('Y-m-d');

            // Raw fresh weight consumed from types_reception (exclude 115/143 guano items)
            $freshWeight = 0.0;
            $tr = json_decode($r->types_reception ?? '[]', true);
            if (is_array($tr)) {
                foreach ($tr as $it) {
                    if (is_array($it) && !in_array((int) ($it['type_id'] ?? 0), [115, 143], true)) {
                        $freshWeight += (float) ($it['weight'] ?? 0);
                    }
                }
            }

            // ONLY congelations uses provider_unsin_id & bill_production_id; NEVER link frais.bill_id!
            $isCong = ($short === 'congelations');
            $supplierId = $isCong
                ? (!empty($r->provider_unsin_id) && isset($this->activeSupplierIds[(int) $r->provider_unsin_id]) ? (int) $r->provider_unsin_id : null)
                : (!empty($r->provider_id) && isset($this->activeSupplierIds[(int) $r->provider_id]) ? (int) $r->provider_id : null);

            $supInvoiceId = ($isCong && !empty($r->is_facture_production) && !empty($r->bill_production_id) && isset($this->activeSupplierBillIds[(int) $r->bill_production_id]))
                ? (int) $r->bill_production_id
                : null;
            $allowInvoice = $supInvoiceId ? 1 : 0;

            $recBons = $this->parseTrackingBons($r->num_bon_reception ?? null, $r->num_bon_receptions ?? null);
            $prodBons = $this->parseTrackingBons($r->num_bon_production ?? null, $r->num_bon_productions ?? null);
            $onps = $this->parseTrackingBons($r->num_bon_onp ?? null, $r->num_bon_onps ?? null);

            $lines = [];
            $frozenWeight = 0.0;
            $totalPrice = 0.0;
            $totalSecCost = 0.0;

            foreach ($tp as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $w = (float) ($it['total_weight_container'] ?? $it['weight'] ?? 0);
                $u = (float) ($it['pu'] ?? 0);
                $p = (float) ($it['price'] ?? round($w * $u, 2));
                if ($w <= 0 && $p <= 0) {
                    continue;
                }
                if ($u == 0.0 && $w > 0 && $p > 0) {
                    $u = round($p / $w, 4);
                }

                $loc = $this->resolveStockAndChambre($it, 13);
                $whId = $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds);
                $pkgRaw = $it['container_id'] ?? null;
                $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;
                $nbrBox = isset($it['nbr']) ? round((float) $it['nbr'], 2) : null;

                $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);
                $secPack = $this->computeDetailSecondaryPackagingInMemory($pkgId, $nbrBox ?? 0.0, $date);

                $frozenWeight += $w;
                $totalPrice += $p;
                $totalSecCost += $secPack['cost'];

                $lines[] = [
                    'production_id' => $prodId,
                    'detail_production_category_id' => 1,
                    'article_description' => $res['desc'],
                    'stockable_type' => $res['stockable_type'],
                    'stockable_id' => $res['stockable_id'],
                    'weight' => round($w, 2),
                    'unit_price' => round($u, 2),
                    'total_price' => round($p, 2),
                    'secondary_packaging_cost' => $secPack['cost'],
                    'secondary_packaging_details' => $secPack['details'] ? json_encode($secPack['details']) : null,
                    'package_type_id' => $pkgId,
                    'nbr_box' => $nbrBox,
                    'warehouse_id' => $whId,
                    'warehouse_operation' => ($whId && $w > 0) ? 'stock_in' : null,
                    'truck_id' => null,
                    'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }

            if (empty($lines)) {
                continue;
            }

            // Freezing byproduct (offal/waste -> GuanoType #1 into WH 992) reconciles Guano pool (A4.3)
            $guanoByproduct = ($freshWeight > $frozenWeight && $frozenWeight > 0)
                ? round($freshWeight - $frozenWeight, 2)
                : 0.0;

            if ($guanoByproduct > 0) {
                $lines[] = [
                    'production_id' => $prodId,
                    'detail_production_category_id' => 2, // Guano Produit
                    'article_description' => 'Guano Entier',
                    'stockable_type' => 'GuanoType',
                    'stockable_id' => 1,
                    'weight' => $guanoByproduct,
                    'unit_price' => 0.00,
                    'total_price' => 0.00,
                    'secondary_packaging_cost' => 0.00,
                    'secondary_packaging_details' => null,
                    'package_type_id' => null,
                    'nbr_box' => null,
                    'warehouse_id' => self::WH_GUANO,
                    'warehouse_operation' => 'stock_in',
                    'truck_id' => null,
                    'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }

            $chargeExists = isset($validChargeIds[$chargeId]);
            $eq = round(($frozenWeight + $guanoByproduct) - $freshWeight, 2);

            $prodBatch[] = [
                'id' => $prodId,
                'date' => $date,
                'total_price' => round($totalPrice, 2),
                'total_secondary_packaging_cost' => round($totalSecCost, 2),
                'total_weight' => round($frozenWeight + $guanoByproduct, 2),
                'fresh_reception_weight' => round($freshWeight, 2),
                'frozen_production_weight' => round($frozenWeight, 2),
                'guano_production_weight' => $guanoByproduct,
                'equilibrium' => $eq,
                'equilibrium_status' => abs($eq) < 1.0 ? 'balanced' : ($eq > 0 ? 'surplus' : 'deficit'),
                'production_category_id' => 1,
                'reception_tracking_number' => $recBons,
                'tracking_onp_numbers' => $onps,
                'production_tracking_number' => $prodBons ?: $recBons,
                'production_type' => 'congele',
                'fishery_id' => $r->place_id ?: null,
                'ship_id' => $this->resolveShipId($r->name_ship ?? null),
                'origin_id' => $r->origin_id ?: null,
                'charge_id' => $chargeExists ? $chargeId : null,
                'supplier_id' => $supplierId,
                'client_id' => null,
                'allow_invoice' => $allowInvoice,
                'supplier_invoice_id' => $supInvoiceId,
                'client_invoice_id' => null,
                'created_at' => $r->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $r->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }

            if (count($prodBatch) >= 500) {
                DB::table('productions')->insert($prodBatch);
                $prodBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_productions')->insert($detailBatch);
                $detailBatch = [];
            }
        }

        if (!empty($prodBatch)) {
            DB::table('productions')->insert($prodBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_productions')->insert($detailBatch);
        }
    }

    /**
     * Parse congelation_clients types_production & types_frais into detail_productions rows.
     * Pre-2022 types_frais entered stock_id=2 chambers, while >=2022 types_frais are non-stock
     * cooling/passage fees billed on client invoices without physical stock_in.
     */
    public function parseSubcontractingDetailLines(
        object $cc,
        int $prodId,
        string $date,
        ?int $primaryTruckId,
        string $createdAt,
        string $updatedAt
    ): array {
        $tp = json_decode($cc->types_production ?? '[]', true);
        $tf = json_decode($cc->types_frais ?? '[]', true);
        $isPost2022 = substr($date, 0, 10) >= '2022-01-01';

        $taggedSources = [
            [is_array($tp) ? $tp : [], false],
            [is_array($tf) ? $tf : [], true],
        ];

        $lines = [];
        foreach ($taggedSources as [$items, $fromTypesFrais]) {
            foreach ($items as $it) {
                if (!is_array($it)) {
                    continue;
                }
                $w = (float) ($it['total_weight_container'] ?? $it['weight'] ?? 0);
                $u = (float) ($it['pu'] ?? 0);
                $p = (float) ($it['price'] ?? round($w * $u, 2));
                if ($w <= 0 && $p <= 0) {
                    continue;
                }
                if ($u == 0.0 && $w > 0 && $p > 0) {
                    $u = round($p / $w, 4);
                }

                $isNonStockFee = ($fromTypesFrais && $isPost2022);
                $whId = null;
                if (!$isNonStockFee) {
                    $loc = $this->resolveStockAndChambre($it, null);
                    $whId = $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds);
                }

                $pkgRaw = $it['container_id'] ?? null;
                $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;
                $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);

                $lines[] = [
                    'production_id' => $prodId,
                    'detail_production_category_id' => 4, // Poisson Sous-Traitance Produit
                    'article_description' => $res['desc'],
                    'stockable_type' => $res['stockable_type'],
                    'stockable_id' => $res['stockable_id'],
                    'weight' => round($w, 2),
                    'unit_price' => round($u, 2),
                    'total_price' => round($p, 2),
                    'secondary_packaging_cost' => 0.00,
                    'secondary_packaging_details' => null,
                    'package_type_id' => $pkgId,
                    'nbr_box' => isset($it['nbr']) ? round((float) $it['nbr'], 2) : null,
                    'warehouse_id' => $whId,
                    'warehouse_operation' => ($whId && $w > 0) ? 'stock_in' : null,
                    'truck_id' => $primaryTruckId,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ];
            }
        }

        return $lines;
    }

    /**
     * Migrate congelation_clients into Productions ONLY (Cat 2 Sous-Traitance, stock_in into stock_id=2).
     * Parses BOTH types_production AND types_frais (A4.2, A4.3).
     */
    protected function migrateSubcontractingProductions(): void
    {
        $rows = DB::select('SELECT * FROM villamar.congelation_clients WHERE deleted_at IS NULL ORDER BY id');
        $prodBatch = [];
        $detailBatch = [];

        foreach ($rows as $cc) {
            $prodId = 50000 + (int) $cc->id;
            $date = $cc->date_production ?? $cc->date_reception ?? date('Y-m-d');
            $clientId = !empty($cc->provider_id) && isset($this->activeClientIds[(int) $cc->provider_id]) ? (int) $cc->provider_id : null;
            $clientInvId = (!empty($cc->is_facture) && !empty($cc->bill_id) && isset($this->activeClientBillIds[(int) $cc->bill_id])) ? (int) $cc->bill_id : null;
            $allowInvoice = $clientInvId ? 1 : 0;

            $truckIds = $this->resolveTruckIds($cc->matricules ?? ($cc->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;
            $createdAt = $cc->created_at ?? date('Y-m-d H:i:s');
            $updatedAt = $cc->updated_at ?? date('Y-m-d H:i:s');

            $lines = $this->parseSubcontractingDetailLines($cc, $prodId, (string) $date, $primaryTruckId, $createdAt, $updatedAt);
            $sumW = array_sum(array_column($lines, 'weight'));
            $sumP = array_sum(array_column($lines, 'total_price'));

            if (empty($lines)) {
                $fw = (float) ($cc->total_weight_production ?? 0);
                $fp = (float) ($cc->total_price_production ?? 0);
                if ($fw <= 0 && $fp <= 0) {
                    continue;
                }
                $sumW = $fw;
                $sumP = $fp;
                $lines[] = [
                    'production_id' => $prodId,
                    'detail_production_category_id' => 4,
                    'article_description' => 'Prestation Sous-Traitance',
                    'stockable_type' => null,
                    'stockable_id' => null,
                    'weight' => round($fw, 2),
                    'unit_price' => $fw > 0 ? round($fp / $fw, 2) : 0,
                    'total_price' => round($fp, 2),
                    'secondary_packaging_cost' => 0.00,
                    'secondary_packaging_details' => null,
                    'package_type_id' => null,
                    'nbr_box' => null,
                    'warehouse_id' => null,
                    'warehouse_operation' => null,
                    'truck_id' => $primaryTruckId,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ];
            }

            $recBons = $this->parseTrackingBons($cc->num_bon_reception ?? null, $cc->num_bon_receptions ?? null);
            $prodBons = $this->parseTrackingBons($cc->num_bon_production ?? null, $cc->num_bon_productions ?? null);

            $prodBatch[] = [
                'id' => $prodId,
                'date' => $date,
                'total_price' => round($sumP, 2),
                'total_secondary_packaging_cost' => 0.00,
                'total_weight' => round($sumW, 2),
                'fresh_reception_weight' => 0.00,
                'frozen_production_weight' => round($sumW, 2),
                'guano_production_weight' => 0.00,
                'equilibrium' => 0.00,
                'equilibrium_status' => 'balanced',
                'production_category_id' => 2,
                'reception_tracking_number' => $recBons,
                'tracking_onp_numbers' => $this->parseTrackingBons($cc->num_bon_onp ?? null, $cc->num_bon_onps ?? null),
                'production_tracking_number' => $prodBons ?: $recBons,
                'production_type' => 'sous_traitance',
                'fishery_id' => $cc->place_id ?: null,
                'ship_id' => $this->resolveShipId($cc->name_ship ?? null),
                'origin_id' => $cc->origin_id ?: null,
                'charge_id' => null,
                'supplier_id' => null,
                'client_id' => $clientId,
                'allow_invoice' => $allowInvoice,
                'supplier_invoice_id' => null,
                'client_invoice_id' => $clientInvId,
                'created_at' => $cc->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $cc->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }
            if (count($prodBatch) >= 500) {
                DB::table('productions')->insert($prodBatch);
                $prodBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_productions')->insert($detailBatch);
                $detailBatch = [];
            }
        }

        if (!empty($prodBatch)) {
            DB::table('productions')->insert($prodBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_productions')->insert($detailBatch);
        }
    }

    protected function computeDetailSecondaryPackagingInMemory(?int $packageTypeId, float $nbrBox, string $date): array
    {
        if (!$packageTypeId || $nbrBox <= 0 || empty($this->secondaryConfigs[$packageTypeId])) {
            return ['cost' => 0.00, 'details' => null];
        }

        $dateStr = substr($date, 0, 10);
        $matched = null;
        foreach ($this->secondaryConfigs[$packageTypeId] as $cfg) {
            $startOk = (!$cfg->date_start || substr((string) $cfg->date_start, 0, 10) <= $dateStr);
            $endOk = (!$cfg->date_end || substr((string) $cfg->date_end, 0, 10) >= $dateStr);
            if ($startOk && $endOk) {
                $matched = $cfg;
                break;
            }
        }
        if (!$matched) {
            return ['cost' => 0.00, 'details' => null];
        }

        $unitCost = (float) ($matched->unit_cost ?? 0);
        $cost = round($nbrBox * $unitCost, 2);

        return [
            'cost' => $cost,
            'details' => [
                'config_id' => $matched->id,
                'unit_cost' => $unitCost,
                'nbr_box' => $nbrBox,
                'components' => json_decode($matched->components ?? '[]', true) ?: [],
            ],
        ];
    }

    /* =========================================================================
       STEP 8: SHIPPINGS (ventes, stock_exits, guano_usines, emballage_clients, transports vente)
       ========================================================================= */

    protected function stepMigrateShippings(): void
    {
        $this->warn("\n[8/10] Migrating Shippings (ventes, stock_exits, guano_usines, emballage_clients, transports vente)...");

        $this->migrateVentes();
        $this->migrateStockExits();
        $this->migrateGuanoUsines();
        $this->migrateEmballageClients();
        $this->migrateVenteTransports();
    }

    protected function migrateVentes(): void
    {
        $rows = DB::select('SELECT * FROM villamar.ventes WHERE deleted_at IS NULL ORDER BY id');
        $shipBatch = [];
        $detailBatch = [];
        $truckPivot = [];
        $taxSvc = new MoroccanTaxService();

        foreach ($rows as $v) {
            $shipId = (int) $v->id;
            $date = $v->date_sortie ?? ($v->created_at ? substr((string) $v->created_at, 0, 10) : date('Y-m-d'));
            $isExport = (strtolower((string) ($v->type_vente ?? '')) === 'export');
            $isGuano = (strtolower((string) ($v->type ?? '')) === 'guano');

            $clientId = !empty($v->provider_id) && isset($this->activeClientIds[(int) $v->provider_id]) ? (int) $v->provider_id : null;
            $invId = (!empty($v->is_facture) && !empty($v->bill_id) && isset($this->activeClientBillIds[(int) $v->bill_id])) ? (int) $v->bill_id : null;
            $allowInv = $invId ? 1 : 0;

            $truckIds = $this->resolveTruckIds($v->matricules ?? ($v->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;

            $items = json_decode($v->types_sortie ?? '[]', true);
            $lines = [];
            $sumW = 0.0;
            $sumP = 0.0;

            if (is_array($items)) {
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $parsed = $this->parseVentLine($it, $isGuano, $isExport);
                    if ($parsed['weight'] <= 0 && $parsed['total_price'] <= 0) {
                        continue;
                    }

                    $sumW += $parsed['weight'];
                    $sumP += $parsed['total_price'];

                    $lines[] = [
                        'shipping_id' => $shipId,
                        'detail_shipping_category_id' => $parsed['detail_shipping_category_id'],
                        'article_description' => $parsed['article_description'],
                        'stockable_type' => $parsed['stockable_type'],
                        'stockable_id' => $parsed['stockable_id'],
                        'weight' => $parsed['weight'],
                        'unit_price' => $parsed['unit_price'],
                        'total_price' => $parsed['total_price'],
                        'package_type_id' => $parsed['package_type_id'],
                        'nbr_box' => $parsed['nbr_box'],
                        'warehouse_id' => $parsed['warehouse_id'],
                        'warehouse_operation' => $parsed['warehouse_operation'],
                        'truck_id' => $primaryTruckId,
                        'created_at' => $v->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $v->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            if (empty($lines)) {
                continue;
            }

            $delayDays = $clientId ? ($this->partnerDelayDays[$clientId] ?? null) : null;
            $tax = $this->computeMoroccanInvoiceTaxAndDueDate($sumP, $date, $delayDays, $isExport ? 'export' : 'local', $taxSvc, ['company_origin' => 'Dakhla', 'company_tva_regime' => 'auto', 'company_tva_rate' => 0]);

            $shipBatch[] = [
                'id' => $shipId,
                'date' => $date,
                'total_price' => $tax['subtotal_ht'],
                'tva_rate' => $tax['tax_percentage'],
                'tva_amount' => $tax['tva_amount'],
                'total_ttc' => $tax['total_ttc'],
                'total_weight' => round($sumW, 2),
                'shipping_category_id' => $isExport ? 2 : 1,
                'shipping_tracking_number' => $this->parseTrackingBons($v->num_bon_sortie ?? null, $v->num_bon_sorties ?? null),
                'tracking_onp_numbers' => null,
                'direction' => $isExport ? 'export' : 'local',
                'client_id' => $clientId,
                'allow_invoice' => $allowInv,
                'invoice_id' => $invId,
                'created_at' => $v->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $v->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }
            foreach ($truckIds as $tid) {
                $truckPivot[] = ['shipping_id' => $shipId, 'truck_id' => $tid];
            }

            if (count($shipBatch) >= 500) {
                DB::table('shippings')->insert($shipBatch);
                $shipBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_shippings')->insert($detailBatch);
                $detailBatch = [];
            }
            if (count($truckPivot) >= 1000) {
                DB::table('shipping_truck')->insertOrIgnore($truckPivot);
                $truckPivot = [];
            }
        }

        if (!empty($shipBatch)) {
            DB::table('shippings')->insert($shipBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_shippings')->insert($detailBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('shipping_truck')->insertOrIgnore($truckPivot);
        }
    }

    protected function migrateStockExits(): void
    {
        $rows = DB::select('SELECT * FROM villamar.stock_exits WHERE deleted_at IS NULL ORDER BY id');
        $shipBatch = [];
        $detailBatch = [];
        $truckPivot = [];

        foreach ($rows as $se) {
            $shipId = 100000 + (int) $se->id;
            $date = $se->date_sortie ?? date('Y-m-d');
            $clientId = !empty($se->provider_id) && isset($this->activeClientIds[(int) $se->provider_id]) ? (int) $se->provider_id : null;
            $truckIds = $this->resolveTruckIds($se->matricules ?? null);
            $primaryTruckId = $truckIds[0] ?? null;

            $items = json_decode($se->types_sortie ?? '[]', true);
            $lines = [];
            $sumW = 0.0;
            $sumP = 0.0;

            if (is_array($items)) {
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $w = (float) ($it['weight'] ?? $it['total_weight_container'] ?? 0);
                    $u = (float) ($it['pu'] ?? 0);
                    $p = (float) ($it['price'] ?? round($w * $u, 2));
                    if ($w <= 0 && $p <= 0) {
                        continue;
                    }

                    $loc = $this->resolveStockAndChambre($it, null);
                    $whId = $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds);
                    $pkgRaw = $it['container_id'] ?? null;
                    $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;
                    $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? null, null, false);

                    $sumW += $w;
                    $sumP += $p;
                    $lines[] = [
                        'shipping_id' => $shipId,
                        'detail_shipping_category_id' => 5,
                        'article_description' => $res['desc'],
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => round($w, 2),
                        'unit_price' => round($u, 2),
                        'total_price' => round($p, 2),
                        'package_type_id' => $pkgId,
                        'nbr_box' => isset($it['nbr']) ? (float) $it['nbr'] : null,
                        'warehouse_id' => $whId,
                        'warehouse_operation' => ($whId && $w > 0) ? 'stock_out' : null,
                        'truck_id' => $primaryTruckId,
                        'created_at' => $se->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $se->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            if (empty($lines)) {
                continue;
            }

            $shipBatch[] = [
                'id' => $shipId,
                'date' => $date,
                'total_price' => round($sumP, 2),
                'tva_rate' => 0.00,
                'tva_amount' => 0.00,
                'total_ttc' => round($sumP, 2),
                'total_weight' => round($sumW, 2),
                'shipping_category_id' => 3, // Sortie Sous-Traitance
                'shipping_tracking_number' => $this->parseTrackingBons($se->num_bon_sortie ?? null, $se->num_bon_sorties ?? null),
                'direction' => 'local',
                'client_id' => $clientId,
                'allow_invoice' => 0,
                'invoice_id' => null,
                'created_at' => $se->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $se->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l;
            }
            foreach ($truckIds as $tid) {
                $truckPivot[] = ['shipping_id' => $shipId, 'truck_id' => $tid];
            }

            if (count($shipBatch) >= 500) {
                DB::table('shippings')->insert($shipBatch);
                $shipBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_shippings')->insert($detailBatch);
                $detailBatch = [];
            }
            if (count($truckPivot) >= 1000) {
                DB::table('shipping_truck')->insertOrIgnore($truckPivot);
                $truckPivot = [];
            }
        }

        if (!empty($shipBatch)) {
            DB::table('shippings')->insert($shipBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_shippings')->insert($detailBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('shipping_truck')->insertOrIgnore($truckPivot);
        }
    }

    protected function migrateGuanoUsines(): void
    {
        $rows = DB::select('SELECT * FROM villamar.guano_usines WHERE deleted_at IS NULL ORDER BY id');
        $shipBatch = [];
        $detailBatch = [];
        $truckPivot = [];

        foreach ($rows as $gu) {
            $shipId = 200000 + (int) $gu->id;
            $date = $gu->date_sortie ?? date('Y-m-d');
            $clientId = !empty($gu->provider_id) && isset($this->activeClientIds[(int) $gu->provider_id]) ? (int) $gu->provider_id : null;
            $invId = (!empty($gu->is_facture) && !empty($gu->bill_id) && isset($this->activeClientBillIds[(int) $gu->bill_id])) ? (int) $gu->bill_id : null;
            $allowInv = $invId ? 1 : 0;

            $truckIds = $this->resolveTruckIds($gu->matricules ?? ($gu->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;

            $subItems = [];
            $ts = json_decode($gu->types_sortie ?? '[]', true);
            if (is_array($ts) && !empty($ts)) {
                foreach ($ts as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $w = (float) ($it['weight'] ?? 0);
                    $wb = (float) ($it['weight_bill'] ?? $w);
                    $u = (float) ($it['pu'] ?? 0);
                    $p = ($wb > 0 && $u > 0) ? round($wb * $u, 2) : (float) ($it['price'] ?? 0);
                    if ($w <= 0 && $p <= 0) {
                        continue;
                    }
                    $resG = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? 'Entier', null, true);
                    $subItems[] = ['gid' => $resG['stockable_id'], 'desc' => $resG['desc'], 'w' => $w, 'u' => $u, 'p' => $p];
                }
            } else {
                $cols = [
                    1 => ['w' => 'total_weight_sortie_guano_entier', 'p' => 'total_price_sortie_guano_entier', 'u' => 'pu_entier'],
                    2 => ['w' => 'total_weight_sortie_guano_hgt', 'p' => 'total_price_sortie_guano_hgt', 'u' => 'pu_hgt'],
                    3 => ['w' => 'total_weight_sortie_guano_hg', 'p' => 'total_price_sortie_guano_hg', 'u' => 'pu_hg'],
                    4 => ['w' => 'total_weight_sortie_guano_filet', 'p' => 'total_price_sortie_guano_filet', 'u' => 'pu_filet'],
                ];
                foreach ($cols as $gid => $c) {
                    $w = (float) ($gu->{$c['w']} ?? 0);
                    $u = (float) ($gu->{$c['u']} ?? 0);
                    $p = (float) ($gu->{$c['p']} ?? round($w * $u, 2));
                    if ($w > 0 || $p > 0) {
                        $desc = $this->guanoTypesMap[$gid]['name_in_invoice'] ?? 'Guano Entier';
                        $subItems[] = ['gid' => $gid, 'desc' => $desc, 'w' => $w, 'u' => $u, 'p' => $p];
                    }
                }
            }

            if (empty($subItems)) {
                continue;
            }

            $sumW = 0.0;
            $sumP = 0.0;
            foreach ($subItems as $gsi) {
                $sumW += $gsi['w'];
                $sumP += $gsi['p'];
                $detailBatch[] = [
                    'shipping_id' => $shipId,
                    'detail_shipping_category_id' => 7,
                    'article_description' => $gsi['desc'],
                    'stockable_type' => 'GuanoType',
                    'stockable_id' => $gsi['gid'],
                    'weight' => round($gsi['w'], 2),
                    'unit_price' => round($gsi['u'], 2),
                    'total_price' => round($gsi['p'], 2),
                    'package_type_id' => null,
                    'nbr_box' => null,
                    'warehouse_id' => self::WH_GUANO,
                    'warehouse_operation' => $gsi['w'] > 0 ? 'stock_out' : null,
                    'truck_id' => $primaryTruckId,
                    'created_at' => $gu->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $gu->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }

            $shipBatch[] = [
                'id' => $shipId,
                'date' => $date,
                'total_price' => round($sumP, 2),
                'tva_rate' => 0.00,
                'tva_amount' => 0.00,
                'total_ttc' => round($sumP, 2),
                'total_weight' => round($sumW, 2),
                'shipping_category_id' => 7,
                'shipping_tracking_number' => $this->parseTrackingBons($gu->num_bon_sortie ?? null),
                'direction' => 'local',
                'client_id' => $clientId,
                'allow_invoice' => $allowInv,
                'invoice_id' => $invId,
                'created_at' => $gu->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $gu->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($truckIds as $tid) {
                $truckPivot[] = ['shipping_id' => $shipId, 'truck_id' => $tid];
            }

            if (count($shipBatch) >= 500) {
                DB::table('shippings')->insert($shipBatch);
                $shipBatch = [];
            }
            if (count($detailBatch) >= 1500) {
                DB::table('detail_shippings')->insert($detailBatch);
                $detailBatch = [];
            }
            if (count($truckPivot) >= 1000) {
                DB::table('shipping_truck')->insertOrIgnore($truckPivot);
                $truckPivot = [];
            }
        }

        if (!empty($shipBatch)) {
            DB::table('shippings')->insert($shipBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_shippings')->insert($detailBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('shipping_truck')->insertOrIgnore($truckPivot);
        }
    }

    protected function migrateEmballageClients(): void
    {
        $rows = DB::select('SELECT * FROM villamar.emballage_clients WHERE deleted_at IS NULL ORDER BY id');
        $shipBatch = [];
        $detailBatch = [];

        foreach ($rows as $ec) {
            $shipId = 300000 + (int) $ec->id;
            $date = $ec->date_sortie ?? ($ec->created_at ? substr((string) $ec->created_at, 0, 10) : date('Y-m-d'));
            $clientId = !empty($ec->provider_id) && isset($this->activeClientIds[(int) $ec->provider_id]) ? (int) $ec->provider_id : null;
            $invId = (!empty($ec->is_facture) && !empty($ec->bill_id) && isset($this->activeClientBillIds[(int) $ec->bill_id])) ? (int) $ec->bill_id : null;
            $allowInv = $invId ? 1 : 0;

            $truckIds = $this->resolveTruckIds($ec->matricules ?? ($ec->matricule ?? null));
            $primaryTruckId = $truckIds[0] ?? null;

            $lines = $this->parseEmballageClientRow($ec);
            if (empty($lines)) {
                continue;
            }

            $sumW = array_sum(array_column($lines, 'weight'));
            $sumP = array_sum(array_column($lines, 'total_price'));
            if ($sumW <= 0 && $sumP <= 0) {
                continue;
            }

            $shipBatch[] = [
                'id' => $shipId,
                'date' => $date,
                'total_price' => round($sumP, 2),
                'tva_rate' => 0.00,
                'tva_amount' => 0.00,
                'total_ttc' => round($sumP, 2),
                'total_weight' => round($sumW, 2),
                'shipping_category_id' => 4,
                'shipping_tracking_number' => $this->parseTrackingBons($ec->num_bon_sortie ?? null),
                'description' => $ec->description ?: null,
                'direction' => 'local',
                'client_id' => $clientId,
                'allow_invoice' => $allowInv,
                'invoice_id' => $invId,
                'created_at' => $ec->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $ec->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detailBatch[] = $l + [
                    'shipping_id' => $shipId,
                    'truck_id' => $primaryTruckId,
                    'created_at' => $ec->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $ec->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }
        }

        if (!empty($shipBatch)) {
            DB::table('shippings')->insert($shipBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_shippings')->insert($detailBatch);
        }
    }

    protected function migrateVenteTransports(): void
    {
        $rows = DB::select("SELECT * FROM villamar.transports WHERE deleted_at IS NULL AND type = 'vente' ORDER BY id");
        $shipBatch = [];
        $detailBatch = [];

        foreach ($rows as $tr) {
            $shipId = 400000 + (int) $tr->id;
            $date = $tr->date_reception ?? date('Y-m-d');
            $clientId = !empty($tr->provider_id) && isset($this->activeClientIds[(int) $tr->provider_id]) ? (int) $tr->provider_id : null;
            $invId = (!empty($tr->is_facture) && !empty($tr->bill_id) && isset($this->activeClientBillIds[(int) $tr->bill_id])) ? (int) $tr->bill_id : null;
            $truckIds = $this->resolveTruckIds($tr->matricules ?? ($tr->matricule ?? null));

            $w = (float) ($tr->total_weight_reception ?? 0);
            $p = (float) ($tr->total_price_reception ?? 0);
            $u = $w > 0 ? round($p / $w, 2) : round($p, 2);

            $shipBatch[] = [
                'id' => $shipId,
                'date' => $date,
                'total_price' => round($p, 2),
                'tva_rate' => 0.00,
                'tva_amount' => 0.00,
                'total_ttc' => round($p, 2),
                'total_weight' => round($w, 2),
                'shipping_category_id' => 5,
                'shipping_tracking_number' => $this->parseTrackingBons($tr->num_bon_reception ?? null),
                'description' => $tr->description ?: null,
                'direction' => 'local',
                'client_id' => $clientId,
                'allow_invoice' => $invId ? 1 : 0,
                'invoice_id' => $invId,
                'created_at' => $tr->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $tr->updated_at ?? date('Y-m-d H:i:s'),
            ];

            $detailBatch[] = [
                'shipping_id' => $shipId,
                'detail_shipping_category_id' => 8,
                'article_description' => trim((string) ($tr->description ?? 'Transport Client')) ?: 'Transport Client',
                'stockable_type' => null,
                'stockable_id' => null,
                'weight' => round($w > 0 ? $w : 1.0, 2),
                'unit_price' => $u,
                'total_price' => round($p, 2),
                'package_type_id' => null,
                'nbr_box' => null,
                'warehouse_id' => null,
                'warehouse_operation' => null,
                'truck_id' => $truckIds[0] ?? null,
                'created_at' => $tr->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $tr->updated_at ?? date('Y-m-d H:i:s'),
            ];
        }

        if (!empty($shipBatch)) {
            DB::table('shippings')->insert($shipBatch);
        }
        if (!empty($detailBatch)) {
            DB::table('detail_shippings')->insert($detailBatch);
        }
    }

    /* =========================================================================
       STEP 9: TRANSFERS & INVENTORIES (A4.1, A4.5)
       ========================================================================= */

    protected function stepMigrateTransfers(): void
    {
        $this->warn("\n[9/10] Migrating Transfers (stock_movement_logs) & Inventories (stock_logs)...");

        $rows = DB::select('SELECT * FROM villamar.stock_movement_logs WHERE deleted_at IS NULL ORDER BY id');
        $trBatch = [];
        $detBatch = [];
        $truckPivot = [];

        foreach ($rows as $sm) {
            $trId = (int) $sm->id;
            $date = $sm->date ?? ($sm->created_at ? substr((string) $sm->created_at, 0, 10) : date('Y-m-d'));
            $truckIds = $this->resolveTruckIds($sm->matricules ?? null);
            $primaryTruckId = $truckIds[0] ?? null;

            $srcWhDefault = $this->filterActiveWarehouseId(!empty($sm->from_chambre_id) ? (int) $sm->from_chambre_id : null, $this->activeWarehouseIds);
            $dstWhDefault = $this->filterActiveWarehouseId(!empty($sm->to_chambre_id) ? (int) $sm->to_chambre_id : null, $this->activeWarehouseIds);

            $tp = json_decode($sm->types_production ?? '[]', true);
            $ts = json_decode($sm->types_sortie ?? '[]', true);
            $items = is_array($tp) && !empty($tp) ? $tp : (is_array($ts) ? $ts : []);

            $lines = [];
            $totW = 0.0;

            if (!empty($items)) {
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        continue;
                    }
                    $w = (float) ($it['weight'] ?? $it['total_weight_container'] ?? 0);
                    if ($w <= 0) {
                        continue;
                    }
                    $loc = $this->resolveStockAndChambre($it, $srcWhDefault);
                    $srcWh = $this->filterActiveWarehouseId($loc['chambre_id'], $this->activeWarehouseIds) ?? $srcWhDefault;
                    $dstWh = $dstWhDefault;
                    if (!$srcWh || !$dstWh) {
                        continue;
                    }

                    $res = $this->resolveArticleDesignationAndStockable($it['type_id'] ?? $sm->type_id ?? null, null, false);
                    if ($res['stockable_type'] === null || $res['stockable_id'] === null) {
                        continue;
                    }

                    $pkgRaw = $it['container_id'] ?? $sm->container_id ?? null;
                    $pkgId = ($pkgRaw && is_numeric((string) $pkgRaw) && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null;

                    $totW += $w;
                    $lines[] = [
                        'warehouse_transfer_id' => $trId,
                        'warehouse_transfer_category_id' => 1,
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => round($w, 2),
                        'source_warehouse_id' => $srcWh,
                        'source_tracking_number' => $this->formatScalarTracking($it['num_bon_reception'] ?? null),
                        'destination_warehouse_id' => $dstWh,
                        'package_type_id' => $pkgId,
                        'nbr_box' => isset($it['nbr']) ? (float) $it['nbr'] : null,
                        'truck_id' => $primaryTruckId,
                        'created_at' => $sm->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $sm->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            } elseif ((float) ($sm->qte_transfer ?? 0) > 0 && $srcWhDefault && $dstWhDefault) {
                $w = (float) $sm->qte_transfer;
                $res = $this->resolveArticleDesignationAndStockable($sm->type_id ?? null, null, false);
                if ($res['stockable_type'] && $res['stockable_id']) {
                    $totW = $w;
                    $pkgRaw = $sm->container_id ?? null;
                    $lines[] = [
                        'warehouse_transfer_id' => $trId,
                        'warehouse_transfer_category_id' => 1,
                        'stockable_type' => $res['stockable_type'],
                        'stockable_id' => $res['stockable_id'],
                        'weight' => round($w, 2),
                        'source_warehouse_id' => $srcWhDefault,
                        'source_tracking_number' => null,
                        'destination_warehouse_id' => $dstWhDefault,
                        'package_type_id' => ($pkgRaw && isset($this->packageTypesMap[(int) $pkgRaw])) ? (int) $pkgRaw : null,
                        'nbr_box' => null,
                        'truck_id' => $primaryTruckId,
                        'created_at' => $sm->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $sm->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            if (empty($lines)) {
                continue;
            }

            $trBatch[] = [
                'id' => $trId,
                'date' => $date,
                'total_weight' => round($totW, 2),
                'transfer_tracking_number' => $this->parseTrackingBons(null, $sm->num_bon_transfers ?? null),
                'created_at' => $sm->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $sm->updated_at ?? date('Y-m-d H:i:s'),
            ];
            foreach ($lines as $l) {
                $detBatch[] = $l;
            }
            foreach ($truckIds as $tid) {
                $truckPivot[] = ['warehouse_transfer_id' => $trId, 'truck_id' => $tid];
            }
        }

        if (!empty($trBatch)) {
            DB::table('warehouse_transfers')->insert($trBatch);
        }
        if (!empty($detBatch)) {
            DB::table('detail_warehouse_transfers')->insert($detBatch);
        }
        if (!empty($truckPivot)) {
            DB::table('warehouse_transfer_truck')->insertOrIgnore($truckPivot);
        }
    }

    protected function stepMigrateInventories(): void
    {
        $rows = DB::select('SELECT * FROM villamar.stock_logs WHERE deleted_at IS NULL ORDER BY id');
        $invBatch = [];
        $detBatch = [];
        $migratedCount = 0;

        foreach ($rows as $sl) {
            $lines = $this->parseStockLogAdjustment($sl);
            if (empty($lines)) {
                continue;
            }

            $invId = (int) $sl->id;
            $date = $sl->date ?? ($sl->created_at ? substr((string) $sl->created_at, 0, 10) : date('Y-m-d'));
            $totW = array_sum(array_map(fn ($l) => ($l['warehouse_operation'] === 'stock_out' ? -1 : 1) * ($l['weight'] > 0 ? $l['weight'] : ($l['nbr_box'] ?? 0)), $lines));
            $totP = array_sum(array_column($lines, 'total_price'));

            $invBatch[] = [
                'id' => $invId,
                'date' => $date,
                'inventory_tracking_number' => json_encode(["INV-{$invId}"], JSON_UNESCAPED_UNICODE),
                'description' => "Ajustement inventaire legacy #{$invId}",
                'total_weight' => round($totW, 2),
                'total_price' => round($totP, 2),
                'created_at' => $sl->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $sl->updated_at ?? date('Y-m-d H:i:s'),
            ];

            foreach ($lines as $l) {
                $detBatch[] = $l + [
                    'inventory_id' => $invId,
                    'detail_inventory_category_id' => 1,
                    'created_at' => $sl->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $sl->updated_at ?? date('Y-m-d H:i:s'),
                ];
            }
            $migratedCount++;

            if (count($invBatch) >= 500) {
                DB::table('inventories')->insert($invBatch);
                $invBatch = [];
            }
            if (count($detBatch) >= 1500) {
                DB::table('detail_inventories')->insert($detBatch);
                $detBatch = [];
            }
        }

        if (!empty($invBatch)) {
            DB::table('inventories')->insert($invBatch);
        }
        if (!empty($detBatch)) {
            DB::table('detail_inventories')->insert($detBatch);
        }

        $this->info("  Migrated {$migratedCount} non-zero stock inventory adjustments.");
    }

    /* =========================================================================
       STEP 10: INVOICES & REAL SETTLEMENTS ONLY (A1, A3 — ZERO fake payments!)
       ========================================================================= */

    protected function stepMigrateInvoicesAndSettlements(): void
    {
        $this->warn("\n[10/10] Migrating Active Client & Supplier Invoices (bills.types_sortie, TVA, due_date) + Genuine Provider Credits (0 fake payments)...");
        $taxSvc = new MoroccanTaxService();

        $this->migrateClientBills($taxSvc);
        $this->migrateSupplierBillProviders($taxSvc);
        $this->migrateRealProviderPayments();
    }

    protected function migrateClientBills(MoroccanTaxService $taxSvc): void
    {
        $bills = DB::select('SELECT * FROM villamar.bills WHERE deleted_at IS NULL ORDER BY id');
        $invBatch = [];
        $linkedClientIds = DB::table('shippings')->whereNotNull('invoice_id')->distinct()->pluck('invoice_id')->flip()->toArray()
            + DB::table('productions')->whereNotNull('client_invoice_id')->distinct()->pluck('client_invoice_id')->flip()->toArray();

        $fallbackShipBatch = [];
        $fallbackDetailBatch = [];

        foreach ($bills as $b) {
            $billId = (int) $b->id;
            $clientId = !empty($b->provider_id) && isset($this->activeClientIds[(int) $b->provider_id]) ? (int) $b->provider_id : null;
            $date = $b->date_bill ?? ($b->created_at ? substr((string) $b->created_at, 0, 10) : date('Y-m-d'));
            $invType = (strtolower((string) ($b->type_bill ?? '')) === 'export') ? 'export' : 'local';

            $parsed = $this->extractInvoiceTypesSortieLines($b, true);
            $delayDays = $clientId ? ($this->partnerDelayDays[$clientId] ?? null) : null;
            $tax = $this->computeMoroccanInvoiceTaxAndDueDate(
                $parsed['total_price'],
                $date,
                $delayDays,
                $invType,
                $taxSvc,
                ['company_origin' => 'Dakhla', 'company_tva_regime' => 'auto', 'company_tva_rate' => 0]
            );

            $trackings = !empty($parsed['tracking_numbers'])
                ? $parsed['tracking_numbers']
                : (!empty($b->num_bill) ? [$b->num_bill] : []);

            $invBatch[] = [
                'id' => $billId,
                'date' => $date,
                'due_date' => $tax['due_date'],
                'payment_delay_days' => $tax['payment_delay_days'],
                'type_invoice' => $invType,
                'tracking_numbers' => json_encode($trackings, JSON_UNESCAPED_UNICODE),
                'client_id' => $clientId,
                'client_ids' => json_encode($clientId ? [$clientId] : []),
                'total_price' => $tax['subtotal_ht'],
                'subtotal_ht' => $tax['subtotal_ht'],
                'tax_percentage' => $tax['tax_percentage'],
                'tva_amount' => $tax['tva_amount'],
                'total_ttc' => $tax['total_ttc'],
                'total_weight' => $parsed['total_weight'],
                'print_counter' => 0,
                'created_at' => $b->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $b->updated_at ?? date('Y-m-d H:i:s'),
            ];

            // For the ~7 uncovered historical bills (rebilled/unlinked), create NON-STOCK display lines only!
            if (!isset($linkedClientIds[$billId]) && !empty($parsed['lines'])) {
                $fbShipId = 700000 + $billId;
                $isSousTraitance = strtolower((string) ($b->model_name ?? '')) === 'congelation_client';
                $fallbackShipBatch[] = [
                    'id' => $fbShipId,
                    'date' => $date,
                    'total_price' => $tax['subtotal_ht'],
                    'tva_rate' => $tax['tax_percentage'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                    'total_weight' => $parsed['total_weight'],
                    'shipping_category_id' => $isSousTraitance ? 3 : ($invType === 'export' ? 2 : 1),
                    'shipping_tracking_number' => $this->parseTrackingBons($b->num_bill ?? null),
                    'direction' => $invType,
                    'client_id' => $clientId,
                    'allow_invoice' => 1,
                    'invoice_id' => $billId,
                    'created_at' => $b->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $b->updated_at ?? date('Y-m-d H:i:s'),
                ];
                foreach ($parsed['lines'] as $pl) {
                    $fallbackDetailBatch[] = [
                        'shipping_id' => $fbShipId,
                        'detail_shipping_category_id' => $isSousTraitance ? 5 : ($invType === 'export' ? 4 : 1),
                        'article_description' => $pl['article_description'],
                        'stockable_type' => $pl['stockable_type'],
                        'stockable_id' => $pl['stockable_id'],
                        'weight' => $pl['weight_invoice'],
                        'unit_price' => $pl['unit_price'],
                        'total_price' => $pl['total_price'],
                        'package_type_id' => $pl['package_type_id'],
                        'nbr_box' => $pl['nbr_box'],
                        'warehouse_id' => null, // Non-stock fallback avoids double stock deduction!
                        'warehouse_operation' => null,
                        'truck_id' => null,
                        'created_at' => $b->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $b->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            if (count($invBatch) >= 500) {
                DB::table('client_invoices')->insert($invBatch);
                $invBatch = [];
            }
        }

        if (!empty($invBatch)) {
            DB::table('client_invoices')->insert($invBatch);
        }
        if (!empty($fallbackShipBatch)) {
            DB::table('shippings')->insert($fallbackShipBatch);
        }
        if (!empty($fallbackDetailBatch)) {
            DB::table('detail_shippings')->insert($fallbackDetailBatch);
        }
    }

    protected function migrateSupplierBillProviders(MoroccanTaxService $taxSvc): void
    {
        $bills = DB::select('SELECT * FROM villamar.bill_providers WHERE deleted_at IS NULL ORDER BY id');
        $invBatch = [];
        $linkedSupIds = DB::table('charges')->whereNotNull('invoice_id')->distinct()->pluck('invoice_id')->flip()->toArray()
            + DB::table('productions')->whereNotNull('supplier_invoice_id')->distinct()->pluck('supplier_invoice_id')->flip()->toArray();

        $fallbackChargeBatch = [];
        $fallbackDetailBatch = [];

        foreach ($bills as $bp) {
            $billId = (int) $bp->id;
            $supplierId = !empty($bp->provider_id) && isset($this->activeSupplierIds[(int) $bp->provider_id]) ? (int) $bp->provider_id : null;
            $date = $bp->date_bill ?? ($bp->created_at ? substr((string) $bp->created_at, 0, 10) : date('Y-m-d'));
            $invType = (strtolower((string) ($bp->type_bill ?? '')) === 'export') ? 'export' : 'local';

            $parsed = $this->extractInvoiceTypesSortieLines($bp, false);
            $delayDays = $supplierId ? ($this->partnerDelayDays[$supplierId] ?? null) : null;
            $tax = $this->computeMoroccanInvoiceTaxAndDueDate(
                $parsed['total_price'],
                $date,
                $delayDays,
                $invType,
                $taxSvc,
                ['company_origin' => 'Dakhla', 'company_tva_regime' => 'auto', 'company_tva_rate' => 0]
            );

            $trackings = !empty($parsed['tracking_numbers'])
                ? $parsed['tracking_numbers']
                : (!empty($bp->num_bill) ? [$bp->num_bill] : []);

            $invBatch[] = [
                'id' => $billId,
                'date' => $date,
                'due_date' => $tax['due_date'],
                'payment_delay_days' => $tax['payment_delay_days'],
                'type_invoice' => $invType,
                'tracking_numbers' => json_encode($trackings, JSON_UNESCAPED_UNICODE),
                'supplier_id' => $supplierId,
                'total_price' => $tax['subtotal_ht'],
                'subtotal_ht' => $tax['subtotal_ht'],
                'tax_percentage' => $tax['tax_percentage'],
                'tva_amount' => $tax['tva_amount'],
                'total_ttc' => $tax['total_ttc'],
                'total_weight' => $parsed['total_weight'],
                'print_counter' => 0,
                'created_at' => $bp->created_at ?? date('Y-m-d H:i:s'),
                'updated_at' => $bp->updated_at ?? date('Y-m-d H:i:s'),
            ];

            // Uncovered bill_provider (e.g. #604) gets non-stock display detail line
            if (!isset($linkedSupIds[$billId]) && !empty($parsed['lines'])) {
                $fbChargeId = 700000 + $billId;
                $fallbackChargeBatch[] = [
                    'id' => $fbChargeId,
                    'date' => $date,
                    'total_price' => $tax['subtotal_ht'],
                    'tva_rate' => $tax['tax_percentage'],
                    'tva_amount' => $tax['tva_amount'],
                    'total_ttc' => $tax['total_ttc'],
                    'total_weight' => $parsed['total_weight'],
                    'charge_category_id' => 1,
                    'reception_tracking_number' => $this->parseTrackingBons($bp->num_bill ?? null),
                    'supplier_id' => $supplierId,
                    'allow_invoice' => 1,
                    'invoice_id' => $billId,
                    'created_at' => $bp->created_at ?? date('Y-m-d H:i:s'),
                    'updated_at' => $bp->updated_at ?? date('Y-m-d H:i:s'),
                ];
                foreach ($parsed['lines'] as $pl) {
                    $fallbackDetailBatch[] = [
                        'charge_id' => $fbChargeId,
                        'detail_charge_category_id' => ($pl['stockable_type'] === 'GuanoType' ? 4 : ($pl['stockable_type'] === 'PackageType' ? 5 : 1)),
                        'article_description' => $pl['article_description'],
                        'stockable_type' => $pl['stockable_type'],
                        'stockable_id' => $pl['stockable_id'],
                        'weight' => $pl['weight'],
                        'weight_invoice' => $pl['weight_invoice'],
                        'unit_price' => $pl['unit_price'],
                        'total_price' => $pl['total_price'],
                        'package_type_id' => $pl['package_type_id'],
                        'nbr_box' => $pl['nbr_box'],
                        'warehouse_id' => null, // Non-stock fallback!
                        'warehouse_operation' => null,
                        'supplier_id' => $supplierId,
                        'created_at' => $bp->created_at ?? date('Y-m-d H:i:s'),
                        'updated_at' => $bp->updated_at ?? date('Y-m-d H:i:s'),
                    ];
                }
            }

            if (count($invBatch) >= 500) {
                DB::table('supplier_invoices')->insert($invBatch);
                $invBatch = [];
            }
        }

        if (!empty($invBatch)) {
            DB::table('supplier_invoices')->insert($invBatch);
        }
        if (!empty($fallbackChargeBatch)) {
            DB::table('charges')->insert($fallbackChargeBatch);
        }
        if (!empty($fallbackDetailBatch)) {
            DB::table('detail_charges')->insert($fallbackDetailBatch);
        }
    }

    protected function migrateRealProviderPayments(): void
    {
        $provMgmtRows = DB::select('SELECT * FROM villamar.provider_management WHERE deleted_at IS NULL ORDER BY id');
        $payments = $this->extractProviderPayments($provMgmtRows, $this->activeSupplierIds, $this->activeSupplierBillIds);
        if (!empty($payments)) {
            DB::table('supplier_payments')->insert($payments);
        }
        $this->info('  Imported ' . count($payments) . ' real supplier payment(s) and 0 fake cash settlements.');
    }

    /* =========================================================================
       STEP 11: CHRONOLOGICAL FIFO STOCK SYNC + WH 991 FRESH + WH 993 CARTONS (A4.5)
       ========================================================================= */

    public function stepSyncWarehouseBalances(): void
    {
        $this->warn("\n[11/11] Replaying chronological FIFO Stock Ledger (WH 991 fresh outflow, WH 993 cartons, WarehouseTransfer, PackageTypeStocks & Reconciliation)...");
        $now = date('Y-m-d H:i:s');

        DB::table('warehouse_balance_operations')->delete();
        DB::table('warehouse_balances')->delete();
        DB::table('package_type_stocks')->delete();

        $shipMap = DB::table('ships')->pluck('name', 'id')->toArray();
        $originMap = DB::table('origins')->pluck('name', 'id')->toArray();
        $fisheryMap = DB::table('fisheries')->pluck('name', 'id')->toArray();
        $supplierMap = DB::table('suppliers')->pluck('name', 'id')->toArray();
        $clientMap = DB::table('clients')->pluck('name', 'id')->toArray();

        $events = $this->gatherChronologicalStockEvents($shipMap, $originMap, $fisheryMap, $supplierMap, $clientMap);
        $this->info('  Gathered ' . count($events) . ' chronological stock movements...');

        // Fast pure-PHP FIFO ledger simulation, flushed cleanly in batches!
        $balances = []; // key "wh_id|type|id" -> list of balance IDs
        $whBalances = []; // key "wh_id|type" -> chronological list of balance IDs (date ASC, id ASC)
        $balanceInserts = [];
        $opInserts = [];
        $nextBalanceId = 1;

        foreach ($events as $ev) {
            if ($ev['kind'] === 'in') {
                $balId = $nextBalanceId++;
                $recTrack = $this->formatScalarTracking($ev['tracking']);

                $isPkg = ($ev['stockable_type'] === 'PackageType');
                $wTotal = $isPkg ? 0.0 : round((float) $ev['weight'], 2);
                $pkgTotal = $isPkg ? round((float) ($ev['nbr_box'] ?? 0), 2) : round((float) ($ev['nbr_box'] ?? 0), 2);

                $bal = [
                    'id' => $balId,
                    'warehouse_id' => (int) $ev['warehouse_id'],
                    'stockable_type' => $ev['stockable_type'],
                    'stockable_id' => (int) $ev['stockable_id'],
                    'reception_tracking_number' => $recTrack,
                    'warehouse_operation' => 'stock_in',
                    'date' => $ev['date'],
                    'total_weight' => $wTotal,
                    'remaining_weight' => $wTotal,
                    'total_price' => round((float) $ev['total_price'], 2),
                    'unit_price' => round((float) $ev['unit_price'], 2),
                    'package_count' => $pkgTotal,
                    'remaining_packages' => $pkgTotal,
                    'package_type_id' => $ev['package_type_id'] ?? null,
                    'supplier_name' => $ev['supplier_name'] ?? null,
                    'origin_name' => $ev['origin_name'] ?? null,
                    'fishery_name' => $ev['fishery_name'] ?? null,
                    'client_name' => $ev['client_name'] ?? null,
                    'source_type' => $ev['source_type'],
                    'source_id' => (int) $ev['source_id'],
                    'is_finished' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $key = "{$bal['warehouse_id']}|{$bal['stockable_type']}|{$bal['stockable_id']}";
                $balances[$key][] = $balId;
                $whBalances["{$bal['warehouse_id']}|{$bal['stockable_type']}"][] = $balId;
                $balanceInserts[$balId] = $bal;
            } elseif ($ev['kind'] === 'out') {
                $this->applyFifoOutflow(
                    $balances,
                    $balanceInserts,
                    $opInserts,
                    (int) $ev['warehouse_id'],
                    $ev['stockable_type'],
                    (int) $ev['stockable_id'],
                    (float) $ev['weight'],
                    (float) ($ev['nbr_box'] ?? 0),
                    (float) $ev['unit_price'],
                    (float) $ev['total_price'],
                    $ev['date'],
                    $ev['source_type'],
                    (int) $ev['source_id'],
                    $ev['client_name'] ?? null,
                    $now
                );
            } elseif ($ev['kind'] === 'transfer') {
                $srcMeta = $this->applyFifoOutflow(
                    $balances,
                    $balanceInserts,
                    $opInserts,
                    (int) $ev['source_warehouse_id'],
                    $ev['stockable_type'],
                    (int) $ev['stockable_id'],
                    (float) $ev['weight'],
                    (float) ($ev['nbr_box'] ?? 0),
                    0.0,
                    0.0,
                    $ev['date'],
                    'WarehouseTransfer',
                    (int) $ev['source_id'],
                    null,
                    $now
                );

                if ($ev['destination_warehouse_id']) {
                    $balId = $nextBalanceId++;
                    $isPkg = ($ev['stockable_type'] === 'PackageType');
                    $wTotal = $isPkg ? 0.0 : round((float) $ev['weight'], 2);
                    $pkgTotal = round((float) ($ev['nbr_box'] ?? 0), 2);
                    $wapPrice = ($wTotal > 0 && $srcMeta['total_cost'] > 0)
                        ? round($srcMeta['total_cost'] / $wTotal, 2)
                        : ($isPkg && $pkgTotal > 0 && $srcMeta['total_cost'] > 0 ? round($srcMeta['total_cost'] / $pkgTotal, 2) : 0.0);

                    $bal = [
                        'id' => $balId,
                        'warehouse_id' => (int) $ev['destination_warehouse_id'],
                        'stockable_type' => $ev['stockable_type'],
                        'stockable_id' => (int) $ev['stockable_id'],
                        'reception_tracking_number' => $this->formatScalarTracking($ev['tracking']),
                        'warehouse_operation' => 'stock_in',
                        'date' => $ev['date'],
                        'total_weight' => $wTotal,
                        'remaining_weight' => $wTotal,
                        'total_price' => round($srcMeta['total_cost'], 2),
                        'unit_price' => $wapPrice,
                        'package_count' => $pkgTotal,
                        'remaining_packages' => $pkgTotal,
                        'package_type_id' => $ev['package_type_id'] ?? null,
                        'supplier_name' => $srcMeta['supplier_name'],
                        'origin_name' => $srcMeta['origin_name'],
                        'fishery_name' => $srcMeta['fishery_name'],
                        'client_name' => $srcMeta['client_name'],
                        'source_type' => 'WarehouseTransfer',
                        'source_id' => (int) $ev['source_id'],
                        'is_finished' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $key = "{$bal['warehouse_id']}|{$bal['stockable_type']}|{$bal['stockable_id']}";
                    $balances[$key][] = $balId;
                    $whBalances["{$bal['warehouse_id']}|{$bal['stockable_type']}"][] = $balId;
                    $balanceInserts[$balId] = $bal;
                }
            } elseif ($ev['kind'] === 'fresh_prod_out') {
                // Consume WH 991 fresh raw fish FIFO (matched charge_id FishTypes first, then strictly date ASC, id ASC)
                $this->consumeWarehouseTotalFifo(
                    $whBalances,
                    $balanceInserts,
                    $opInserts,
                    self::WH_FRESH,
                    'FishType',
                    (float) $ev['fresh_weight'],
                    $ev['date'],
                    'DetailProduction',
                    (int) $ev['source_id'],
                    $now,
                    $ev['preferred_fish_type_ids'] ?? []
                );
            } elseif ($ev['kind'] === 'carton_prod_out') {
                // Consume WH 993 carton PackageType FIFO upon Cat 1 freezing production
                $this->applyFifoOutflow(
                    $balances,
                    $balanceInserts,
                    $opInserts,
                    self::WH_PACKAGING,
                    'PackageType',
                    (int) $ev['target_package_type_id'],
                    0.0,
                    (float) $ev['deduct_count'],
                    0.0,
                    0.0,
                    $ev['date'],
                    'DetailProduction',
                    (int) $ev['source_id'],
                    null,
                    $now
                );
            }
        }

        // Persist finalized warehouse_balances (strip transient remaining_packages helper key)
        $whTotals = [];
        $pkgStocks = [];
        $finalBalances = [];
        foreach ($balanceInserts as $bal) {
            $remPkgs = $bal['remaining_packages'];
            $isPkg = ($bal['stockable_type'] === 'PackageType');
            $isFinished = $isPkg ? ($remPkgs <= 0.001 ? 1 : 0) : ($bal['remaining_weight'] <= 0.001 ? 1 : 0);

            if (!$isFinished && !$isPkg) {
                $whTotals[$bal['warehouse_id']] = ($whTotals[$bal['warehouse_id']] ?? 0.0) + $bal['remaining_weight'];
            }
            if ($isPkg && $remPkgs > 0) {
                $pkKey = "{$bal['warehouse_id']}|{$bal['stockable_id']}";
                $pkgStocks[$pkKey] = ($pkgStocks[$pkKey] ?? 0.0) + $remPkgs;
            }

            unset($bal['remaining_packages']);
            $bal['is_finished'] = $isFinished;
            $finalBalances[] = $bal;
        }

        foreach (array_chunk($finalBalances, 1000) as $chunk) {
            DB::table('warehouse_balances')->insert($chunk);
        }
        foreach (array_chunk($opInserts, 2000) as $chunk) {
            DB::table('warehouse_balance_operations')->insert($chunk);
        }

        // Sync warehouses.total_weight & package_type_stocks
        foreach ($whTotals as $whId => $w) {
            DB::table('warehouses')->where('id', $whId)->update(['total_weight' => round($w, 2)]);
        }

        $pkgStockRows = [];
        foreach ($pkgStocks as $pkKey => $qty) {
            [$whId, $pkgId] = explode('|', $pkKey);
            $pkgStockRows[] = [
                'warehouse_id' => (int) $whId,
                'package_type_id' => (int) $pkgId,
                'quantity' => round($qty, 2),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if (!empty($pkgStockRows)) {
            DB::table('package_type_stocks')->insert($pkgStockRows);
        }

        $this->logChamberReconciliation($whTotals);
    }

    protected function gatherChronologicalStockEvents(array $shipMap, array $originMap, array $fisheryMap, array $supplierMap, array $clientMap): array
    {
        $events = [];

        // 1) DetailCharges (stock_in)
        $dcs = DB::table('detail_charges as dc')
            ->join('charges as c', 'c.id', '=', 'dc.charge_id')
            ->whereNull('dc.deleted_at')->whereNull('c.deleted_at')
            ->whereNotNull('dc.warehouse_id')
            ->whereNotNull('dc.stockable_type')
            ->whereNotNull('dc.stockable_id')
            ->select('dc.*', 'c.date', 'c.reception_tracking_number', 'c.ship_id', 'c.origin_id', 'c.fishery_id', 'c.supplier_id as parent_supplier_id')
            ->get();

        $freshTypesByCharge = [];
        foreach ($dcs as $d) {
            if ((int) $d->warehouse_id === self::WH_FRESH && $d->stockable_type === 'FishType' && $d->stockable_id) {
                $freshTypesByCharge[(int) $d->charge_id][] = (int) $d->stockable_id;
            }
            $isPkg = ($d->stockable_type === 'PackageType');
            $w = (float) ($d->weight ?? 0);
            $pkgs = (float) ($d->nbr_box ?? 0);
            if (($isPkg ? $pkgs : $w) <= 0) {
                continue;
            }
            $supId = $d->supplier_id ?? $d->parent_supplier_id;
            $events[] = [
                'date' => substr((string) $d->date, 0, 10),
                'order' => 1,
                'id' => (int) $d->id,
                'kind' => 'in',
                'warehouse_id' => (int) $d->warehouse_id,
                'stockable_type' => $d->stockable_type,
                'stockable_id' => (int) $d->stockable_id,
                'weight' => $w,
                'nbr_box' => $pkgs,
                'unit_price' => (float) ($d->unit_price ?? 0),
                'total_price' => (float) ($d->total_price ?? 0),
                'package_type_id' => $d->package_type_id,
                'tracking' => $d->reception_tracking_number,
                'supplier_name' => $supId ? ($supplierMap[$supId] ?? null) : null,
                'origin_name' => $d->origin_id ? ($originMap[$d->origin_id] ?? null) : null,
                'fishery_name' => $d->fishery_id ? ($fisheryMap[$d->fishery_id] ?? null) : null,
                'client_name' => null,
                'source_type' => 'DetailCharge',
                'source_id' => (int) $d->id,
            ];
        }

        // 2) DetailProductions (stock_in + WH 991 fresh outflow + WH 993 carton consumption)
        $dps = DB::table('detail_productions as dp')
            ->join('productions as p', 'p.id', '=', 'dp.production_id')
            ->whereNull('dp.deleted_at')->whereNull('p.deleted_at')
            ->select('dp.*', 'p.date', 'p.production_category_id', 'p.fresh_reception_weight', 'p.production_tracking_number', 'p.reception_tracking_number', 'p.charge_id', 'p.origin_id', 'p.fishery_id', 'p.supplier_id', 'p.client_id')
            ->get();

        $prodFreshDispatched = [];
        foreach ($dps as $d) {
            $date = substr((string) $d->date, 0, 10);
            $prodId = (int) $d->production_id;

            // Emit WH 991 fresh outflow once per Cat 1 freezing production
            if ((int) $d->production_category_id === 1 && (float) $d->fresh_reception_weight > 0 && !isset($prodFreshDispatched[$prodId])) {
                $prodFreshDispatched[$prodId] = true;
                $prefFishIds = $d->charge_id ? array_values(array_unique($freshTypesByCharge[(int) $d->charge_id] ?? [])) : [];
                $events[] = [
                    'date' => $date,
                    'order' => 2,
                    'id' => (int) $d->id,
                    'kind' => 'fresh_prod_out',
                    'fresh_weight' => (float) $d->fresh_reception_weight,
                    'preferred_fish_type_ids' => $prefFishIds,
                    'source_id' => (int) $d->id,
                ];
            }

            if ($d->warehouse_id && $d->stockable_type && $d->stockable_id && (float) ($d->weight ?? 0) > 0) {
                $events[] = [
                    'date' => $date,
                    'order' => 3,
                    'id' => (int) $d->id,
                    'kind' => ($d->warehouse_operation === 'stock_out') ? 'out' : 'in',
                    'warehouse_id' => (int) $d->warehouse_id,
                    'stockable_type' => $d->stockable_type,
                    'stockable_id' => (int) $d->stockable_id,
                    'weight' => (float) $d->weight,
                    'nbr_box' => (float) ($d->nbr_box ?? 0),
                    'unit_price' => (float) ($d->unit_price ?? 0),
                    'total_price' => (float) ($d->total_price ?? 0),
                    'package_type_id' => $d->package_type_id,
                    'tracking' => $d->production_tracking_number ?: $d->reception_tracking_number,
                    'supplier_name' => $d->supplier_id ? ($supplierMap[$d->supplier_id] ?? null) : null,
                    'origin_name' => $d->origin_id ? ($originMap[$d->origin_id] ?? null) : null,
                    'fishery_name' => $d->fishery_id ? ($fisheryMap[$d->fishery_id] ?? null) : null,
                    'client_name' => $d->client_id ? ($clientMap[$d->client_id] ?? null) : null,
                    'source_type' => 'DetailProduction',
                    'source_id' => (int) $d->id,
                ];
            }

            // Carton consumption on Cat 1 frozen fish output lines via PackageTypeComponent
            if ((int) $d->detail_production_category_id === 1 && $d->package_type_id && (float) ($d->nbr_box ?? 0) > 0) {
                foreach ($this->packageComponentMap[(int) $d->package_type_id] ?? [] as $comp) {
                    $events[] = [
                        'date' => $date,
                        'order' => 4,
                        'id' => (int) $d->id,
                        'kind' => 'carton_prod_out',
                        'target_package_type_id' => (int) $comp['target_package_type_id'],
                        'deduct_count' => round((float) $d->nbr_box * (float) $comp['multiplier'], 2),
                        'source_id' => (int) $d->id,
                    ];
                }
            }
        }

        // 3) DetailInventories
        $dis = DB::table('detail_inventories as di')
            ->join('inventories as i', 'i.id', '=', 'di.inventory_id')
            ->whereNull('di.deleted_at')->whereNull('i.deleted_at')
            ->whereNotNull('di.warehouse_id')
            ->whereNotNull('di.stockable_type')
            ->whereNotNull('di.stockable_id')
            ->select('di.*', 'i.date', 'i.inventory_tracking_number')
            ->get();

        foreach ($dis as $d) {
            $isPkg = ($d->stockable_type === 'PackageType');
            $qty = $isPkg ? (float) ($d->nbr_box ?? 0) : (float) ($d->weight ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $events[] = [
                'date' => substr((string) $d->date, 0, 10),
                'order' => 5,
                'id' => (int) $d->id,
                'kind' => ($d->warehouse_operation === 'stock_out') ? 'out' : 'in',
                'warehouse_id' => (int) $d->warehouse_id,
                'stockable_type' => $d->stockable_type,
                'stockable_id' => (int) $d->stockable_id,
                'weight' => (float) ($d->weight ?? 0),
                'nbr_box' => (float) ($d->nbr_box ?? 0),
                'unit_price' => (float) ($d->unit_price ?? 0),
                'total_price' => (float) ($d->total_price ?? 0),
                'package_type_id' => $d->package_type_id,
                'tracking' => $d->inventory_tracking_number,
                'supplier_name' => null,
                'origin_name' => null,
                'fishery_name' => null,
                'client_name' => null,
                'source_type' => 'DetailInventory',
                'source_id' => (int) $d->id,
            ];
        }

        // 4) DetailWarehouseTransfers -> source_type='WarehouseTransfer', source_id=$transfer->id (A1/A4.5)
        $dts = DB::table('detail_warehouse_transfers as dt')
            ->join('warehouse_transfers as wt', 'wt.id', '=', 'dt.warehouse_transfer_id')
            ->whereNull('dt.deleted_at')->whereNull('wt.deleted_at')
            ->whereNotNull('dt.stockable_type')
            ->whereNotNull('dt.stockable_id')
            ->where('dt.weight', '>', 0)
            ->select('dt.*', 'wt.date', 'wt.transfer_tracking_number')
            ->get();

        foreach ($dts as $d) {
            $date = substr((string) $d->date, 0, 10);
            $events[] = [
                'date' => $date,
                'order' => 6,
                'id' => (int) $d->id,
                'kind' => 'transfer',
                'source_warehouse_id' => $d->source_warehouse_id ? (int) $d->source_warehouse_id : null,
                'destination_warehouse_id' => $d->destination_warehouse_id ? (int) $d->destination_warehouse_id : null,
                'stockable_type' => $d->stockable_type,
                'stockable_id' => (int) $d->stockable_id,
                'weight' => (float) $d->weight,
                'nbr_box' => (float) ($d->nbr_box ?? 0),
                'package_type_id' => $d->package_type_id,
                'tracking' => $d->source_tracking_number ?: $d->transfer_tracking_number,
                'source_id' => (int) $d->warehouse_transfer_id,
            ];
        }

        // 5) DetailShippings (stock_out)
        $dss = DB::table('detail_shippings as ds')
            ->join('shippings as s', 's.id', '=', 'ds.shipping_id')
            ->whereNull('ds.deleted_at')->whereNull('s.deleted_at')
            ->whereNotNull('ds.warehouse_id')
            ->where('ds.warehouse_operation', 'stock_out')
            ->whereNotNull('ds.stockable_type')
            ->whereNotNull('ds.stockable_id')
            ->select('ds.*', 's.date', 's.client_id')
            ->get();

        foreach ($dss as $d) {
            $isPkg = ($d->stockable_type === 'PackageType');
            $qty = $isPkg ? (float) ($d->nbr_box ?? $d->weight ?? 0) : (float) ($d->weight ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $events[] = [
                'date' => substr((string) $d->date, 0, 10),
                'order' => 8,
                'id' => (int) $d->id,
                'kind' => 'out',
                'warehouse_id' => (int) $d->warehouse_id,
                'stockable_type' => $d->stockable_type,
                'stockable_id' => (int) $d->stockable_id,
                'weight' => $isPkg ? 0.0 : $qty,
                'nbr_box' => $isPkg ? $qty : (float) ($d->nbr_box ?? 0),
                'unit_price' => (float) ($d->unit_price ?? 0),
                'total_price' => (float) ($d->total_price ?? 0),
                'source_type' => 'DetailShipping',
                'source_id' => (int) $d->id,
                'client_name' => $d->client_id ? ($clientMap[$d->client_id] ?? null) : null,
            ];
        }

        usort($events, function ($a, $b) {
            $dCmp = strcmp($a['date'], $b['date']);
            if ($dCmp !== 0) {
                return $dCmp;
            }
            $oCmp = $a['order'] <=> $b['order'];
            return $oCmp !== 0 ? $oCmp : ($a['id'] <=> $b['id']);
        });

        return $events;
    }

    protected function applyFifoOutflow(
        array &$balances,
        array &$balanceInserts,
        array &$opInserts,
        ?int $warehouseId,
        string $stockableType,
        int $stockableId,
        float $outWeight,
        float $outPkgs,
        float $unitPrice,
        float $totalPrice,
        string $date,
        string $sourceType,
        int $sourceId,
        ?string $clientName,
        string $now
    ): array {
        $meta = ['total_cost' => 0.0, 'supplier_name' => null, 'origin_name' => null, 'fishery_name' => null, 'client_name' => null];
        if (!$warehouseId) {
            return $meta;
        }
        $key = "{$warehouseId}|{$stockableType}|{$stockableId}";
        $isPkg = ($stockableType === 'PackageType');
        $remW = $isPkg ? 0.0 : $outWeight;
        $remPkgs = $outPkgs;

        foreach ($balances[$key] ?? [] as $balId) {
            $bal = &$balanceInserts[$balId];
            if ($isPkg) {
                if ($remPkgs <= 0.001) {
                    break;
                }
                if ($bal['remaining_packages'] <= 0.001) {
                    continue;
                }
                $takePkgs = min($remPkgs, $bal['remaining_packages']);
                $bal['remaining_packages'] = round($bal['remaining_packages'] - $takePkgs, 2);
                $remPkgs = round($remPkgs - $takePkgs, 2);

                $opUnitPrice = $unitPrice > 0 ? $unitPrice : $bal['unit_price'];
                $opTotalPrice = round($takePkgs * $opUnitPrice, 2);
                $meta['total_cost'] += round($takePkgs * $bal['unit_price'], 2);
                $meta['supplier_name'] = $meta['supplier_name'] ?? $bal['supplier_name'];
                $meta['origin_name'] = $meta['origin_name'] ?? $bal['origin_name'];
                $meta['fishery_name'] = $meta['fishery_name'] ?? $bal['fishery_name'];
                $meta['client_name'] = $meta['client_name'] ?? $bal['client_name'];

                $opInserts[] = [
                    'warehouse_balance_id' => $balId,
                    'date' => $date,
                    'weight' => 0.00,
                    'unit_price' => round($opUnitPrice, 2),
                    'total_price' => $opTotalPrice,
                    'wap_override' => null,
                    'package_count' => round($takePkgs, 2),
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'client_name' => $clientName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } else {
                if ($remW <= 0.001) {
                    break;
                }
                if ($bal['remaining_weight'] <= 0.001) {
                    continue;
                }
                $takeW = min($remW, $bal['remaining_weight']);
                $takePkgs = ($outWeight > 0 && $remPkgs > 0) ? round($outPkgs * ($takeW / $outWeight), 2) : 0.0;
                $bal['remaining_weight'] = round($bal['remaining_weight'] - $takeW, 2);
                $bal['remaining_packages'] = max(0.0, round($bal['remaining_packages'] - $takePkgs, 2));
                $remW = round($remW - $takeW, 2);

                $opUnitPrice = $unitPrice > 0 ? $unitPrice : $bal['unit_price'];
                $opTotalPrice = ($outWeight > 0 && $totalPrice > 0)
                    ? round($totalPrice * ($takeW / $outWeight), 2)
                    : round($takeW * $opUnitPrice, 2);

                $meta['total_cost'] += round($takeW * $bal['unit_price'], 2);
                $meta['supplier_name'] = $meta['supplier_name'] ?? $bal['supplier_name'];
                $meta['origin_name'] = $meta['origin_name'] ?? $bal['origin_name'];
                $meta['fishery_name'] = $meta['fishery_name'] ?? $bal['fishery_name'];
                $meta['client_name'] = $meta['client_name'] ?? $bal['client_name'];

                $opInserts[] = [
                    'warehouse_balance_id' => $balId,
                    'date' => $date,
                    'weight' => round($takeW, 2),
                    'unit_price' => round($opUnitPrice, 2),
                    'total_price' => $opTotalPrice,
                    'wap_override' => null,
                    'package_count' => $takePkgs,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'client_name' => $clientName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return $meta;
    }

    protected function consumeWarehouseTotalFifo(
        array &$whBalances,
        array &$balanceInserts,
        array &$opInserts,
        int $warehouseId,
        string $stockableType,
        float $weightToConsume,
        string $date,
        string $sourceType,
        int $sourceId,
        string $now,
        array $preferredStockableIds = []
    ): void {
        $rem = $weightToConsume;
        $whKey = "{$warehouseId}|{$stockableType}";
        $allLots = $whBalances[$whKey] ?? [];
        if (empty($allLots) || $rem <= 0.001) {
            return;
        }

        // First drain linked charge_id FishTypes chronologically, then remaining WH lots strictly date ASC, id ASC
        $preferredSet = !empty($preferredStockableIds) ? array_flip($preferredStockableIds) : [];
        $passes = !empty($preferredSet) ? [true, false] : [false];

        foreach ($passes as $preferredOnly) {
            foreach ($allLots as $balId) {
                if ($rem <= 0.001) {
                    return;
                }
                $bal = &$balanceInserts[$balId];
                if ($bal['remaining_weight'] <= 0.001) {
                    continue;
                }
                $isPref = isset($preferredSet[(int) $bal['stockable_id']]);
                if ($preferredOnly && !$isPref) {
                    continue;
                }
                if (!$preferredOnly && $isPref) {
                    continue;
                }
                $take = min($rem, $bal['remaining_weight']);
                $bal['remaining_weight'] = round($bal['remaining_weight'] - $take, 2);
                $rem = round($rem - $take, 2);

                $opInserts[] = [
                    'warehouse_balance_id' => $balId,
                    'date' => $date,
                    'weight' => round($take, 2),
                    'unit_price' => round($bal['unit_price'], 2),
                    'total_price' => round($take * $bal['unit_price'], 2),
                    'wap_override' => null,
                    'package_count' => 0.00,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'client_name' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
    }

    protected function logChamberReconciliation(array $whTotals): void
    {
        if (empty($this->legacyChambreTargets)) {
            return;
        }
        $this->info('  Warehouse Balance Reconciliation vs Active villamar.chambres.total_weight_chambre:');
        $variances = 0;
        foreach ($this->legacyChambreTargets as $chId => $info) {
            $jupiterW = round((float) ($whTotals[$chId] ?? 0.0), 2);
            $legacyW = (float) $info['legacy_weight'];
            $diff = round($jupiterW - $legacyW, 2);
            if (abs($diff) > 100.0) {
                $variances++;
                $this->line(sprintf('    [DIFF] WH #%d (%s | %s): Jupiter=%.2f kg, Legacy=%.2f kg, Diff=%+.2f kg', $chId, $info['name'], $info['stock_type'], $jupiterW, $legacyW, $diff));
            }
        }
        $this->info("  Total active chambers with >100 kg variance vs legacy snapshot: {$variances} / " . count($this->legacyChambreTargets));
    }

    /* =========================================================================
       SMALL NORMALIZATION HELPERS (Ships / Trucks)
       ========================================================================= */

    protected function resolveShipId(?string $nameShip): ?int
    {
        $clean = strtoupper(trim((string) $nameShip));
        if ($clean === '' || $clean === '********' || $clean === 'N/A') {
            return null;
        }
        return $this->shipsMap[$clean] ?? null;
    }

    protected function resolveTruckIds($matriculeRaw): array
    {
        if (empty($matriculeRaw)) {
            return [];
        }
        $plates = [];
        $decoded = json_decode((string) $matriculeRaw, true);
        if (is_array($decoded)) {
            $plates = $decoded;
        } else {
            $plates = explode(',', (string) $matriculeRaw);
        }

        $ids = [];
        foreach ($plates as $p) {
            $clean = strtoupper(trim((string) $p));
            if ($clean === '' || $clean === 'N/A' || $clean === '********' || $clean === 'NULL') {
                continue;
            }
            if (isset($this->trucksMap[$clean])) {
                $ids[] = $this->trucksMap[$clean];
            }
        }
        return array_values(array_unique($ids));
    }
}
