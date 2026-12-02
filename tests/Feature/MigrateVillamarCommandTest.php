<?php

use App\Console\Commands\MigrateVillamarToJupiterCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(RefreshDatabase::class);

function makeVillamarCommandHarness(array $overrides = []): MigrateVillamarToJupiterCommand
{
    $cmd = new class extends MigrateVillamarToJupiterCommand {
        public function configureMaps(array $data): void
        {
            foreach ($data as $prop => $val) {
                $this->{$prop} = $val;
            }
        }
    };

    $cmd->setOutput(new \Illuminate\Console\OutputStyle(new ArrayInput([]), new BufferedOutput()));

    $cmd->configureMaps(array_merge([
        'fishTypesMap' => [
            40 => ['name_fr' => 'MAQUEREAU ENTIER', 'name_in_invoice' => 'MAQUEREAU ENTIER INV', 'type' => 'frozen'],
            52 => ['name_fr' => 'SARDINE SOUL 12 kg', 'name_in_invoice' => 'SARDINE SOUL INV', 'type' => 'frozen'],
            93 => ['name_fr' => 'MAQUEREAU FRAIS', 'name_in_invoice' => 'MAQUEREAU FRAIS', 'type' => 'fresh'],
        ],
        'packageTypesMap' => [
            1 => ['name_fr' => '20 KG CARTON', 'name_in_invoice' => 'Carton 20kg', 'type_emballage' => 'Cartons'],
            7 => ['name_fr' => 'FOND COUVERCL', 'name_in_invoice' => 'Fond Couvercle', 'type_emballage' => 'Cartons'],
        ],
        'deletedContainerNames' => [
            14 => 'COUV H 140 DF ECRU',
        ],
        'activeWarehouseIds' => [
            13 => true,
            24 => true,
            56 => true,
            73 => true,
            991 => true,
            992 => true,
            993 => true,
        ],
        'activeClientIds' => [
            112 => 'PESCACIS SARL',
            153 => 'SARGUS PECHE',
        ],
        'activeSupplierIds' => [
            30 => 'ARMEMENT TEST',
            63 => 'SENIOR RSW',
        ],
        'activeSupplierBillIds' => [
            704 => true,
        ],
        'packageComponentMap' => [
            1 => [['target_package_type_id' => 7, 'multiplier' => 1.0]],
        ],
    ], $overrides));

    return $cmd;
}

test('resolves legacy num_chambre_id swap and rejects deleted chambers', function () {
    $cmd = makeVillamarCommandHarness();

    // Legacy bug: stock_id omitted, stock_id placed into chambre_id, real chambre into num_chambre_id
    $swapped = $cmd->resolveStockAndChambre(['chambre_id' => 1, 'num_chambre_id' => 24]);
    expect($swapped)->toBe(['stock_id' => 1, 'chambre_id' => 24]);

    // Legacy row with num_chambre_id = 0 falls back safely to null (no phantom chamber #0/#1)
    $zeroNum = $cmd->resolveStockAndChambre(['chambre_id' => 1, 'num_chambre_id' => 0]);
    expect($zeroNum)->toBe(['stock_id' => 1, 'chambre_id' => null]);

    // Standard schema with explicit stock_id preserves chamber
    $normal = $cmd->resolveStockAndChambre(['stock_id' => 2, 'chambre_id' => 73]);
    expect($normal)->toBe(['stock_id' => 2, 'chambre_id' => 73]);

    // Active vs deleted warehouse filter
    expect($cmd->filterActiveWarehouseId(24, [24 => true]))->toBe(24);
    expect($cmd->filterActiveWarehouseId(50, [24 => true]))->toBeNull();
});

test('resolves exact short morph keys and invoice designations without FQCN or fake FishType fallback', function () {
    $cmd = makeVillamarCommandHarness();

    // Regular fish uses name_in_invoice & short key
    $fish = $cmd->resolveArticleDesignationAndStockable(40);
    expect($fish)->toBe([
        'desc' => 'MAQUEREAU ENTIER INV',
        'stockable_type' => 'FishType',
        'stockable_id' => 40,
    ]);

    // Legacy Guano fish type_id 115 / 143 & string aliases resolve to short GuanoType
    expect($cmd->resolveArticleDesignationAndStockable(115))->toBe([
        'desc' => 'Guano Entier',
        'stockable_type' => 'GuanoType',
        'stockable_id' => 1,
    ]);
    expect($cmd->resolveArticleDesignationAndStockable('HGT', null, true))->toBe([
        'desc' => 'Guano HGT',
        'stockable_type' => 'GuanoType',
        'stockable_id' => 2,
    ]);

    // Active package type vs soft-deleted package type
    expect($cmd->resolveArticleDesignationAndStockable(null, 7))->toBe([
        'desc' => 'Fond Couvercle',
        'stockable_type' => 'PackageType',
        'stockable_id' => 7,
    ]);
    expect($cmd->resolveArticleDesignationAndStockable(null, 14))->toBe([
        'desc' => 'COUV H 140 DF ECRU',
        'stockable_type' => null,
        'stockable_id' => null,
    ]);

    // Pure text/service items MUST have null, null (never FishType + null!)
    expect($cmd->resolveArticleDesignationAndStockable('LOCATION BUREAUX CASA', null, false))->toBe([
        'desc' => 'LOCATION BUREAUX CASA',
        'stockable_type' => null,
        'stockable_id' => null,
    ]);
});

test('parses bills using canonical types_sortie (ignoring corrupted origin_types_sortie) with exact TVA and real credits only', function () {
    $cmd = makeVillamarCommandHarness();

    $bill = (object) [
        'id' => 164,
        'date_bill' => '2024-06-15',
        'num_bill' => '240164',
        'type_bill' => 'local',
        'model_name' => 'vente',
        'type' => 'espece',
        'types_sortie' => json_encode([
            ['type_id' => 52, 'weight' => 1000, 'weight_bill' => 980, 'pu' => 10, 'price' => 9800, 'container_id' => 1, 'nbr' => 80, 'num_bon_sorties' => 'BL-101'],
        ]),
        // Corrupted pre-merge array in legacy Villamar MUST be ignored
        'origin_types_sortie' => json_encode([
            ['type_id' => 52, 'weight' => 1000, 'weight_bill' => 980, 'pu' => 10, 'price' => 9800],
            ['type_id' => 52, 'weight' => 500, 'weight_bill' => 500, 'pu' => 10, 'price' => 5000],
        ]),
    ];

    $parsed = $cmd->extractInvoiceTypesSortieLines($bill, true);
    expect($parsed['total_weight'])->toBe(980.0);
    expect($parsed['total_price'])->toBe(9800.0);
    expect($parsed['tracking_numbers'])->toBe(['BL-101']);
    expect($parsed['lines'][0]['stockable_type'])->toBe('FishType');
    expect($parsed['lines'][0]['article_description'])->toBe('SARDINE SOUL INV');

    // Dakhla 0% TVA + due_date calculation
    $tax = $cmd->computeMoroccanInvoiceTaxAndDueDate(9800.0, '2024-06-15', 30, 'local', null, [
        'company_origin' => 'Dakhla',
        'company_tva_regime' => 'auto',
        'company_tva_rate' => 0.0,
    ]);
    expect($tax)->toBe([
        'subtotal_ht' => 9800.0,
        'tax_percentage' => 0.0,
        'tva_amount' => 0.0,
        'total_ttc' => 9800.0,
        'due_date' => '2024-07-15',
        'payment_delay_days' => 30,
    ]);

    // Real credits ONLY from provider_management (0 fake payments!)
    $payments = $cmd->extractProviderPayments([
        (object) [
            'provider_id' => 63,
            'credits' => 0,
            'references_credit' => '[]',
            'references_debit' => '[]',
            'date' => '2024-01-01',
        ],
        (object) [
            'provider_id' => 30,
            'credits' => 1000000,
            'date' => '2024-01-01',
            'references_debit' => json_encode([
                ['model_type' => 'BillProvider', 'model_id' => '704', 'value' => 1820653.62],
            ]),
            'references_credit' => json_encode([
                ['id' => 'b2b066e0-8d7d', 'date' => '2024-05-29', 'description' => 'cheque', 'value' => '1000000'],
            ]),
        ],
    ], [30 => 'ARMEMENT TEST', 63 => 'SENIOR RSW'], [704 => true]);

    expect($payments)->toHaveCount(1);
    expect($payments[0]['supplier_id'])->toBe(30);
    expect($payments[0]['supplier_invoice_id'])->toBe(704);
    expect($payments[0]['payment_type'])->toBe('check');
    expect($payments[0]['amount'])->toBe(1000000.0);
    expect($payments[0]['date'])->toBe('2024-05-29');
});

test('resolves third-party sous-traitance chamber partner client_id reliably', function () {
    $cmd = makeVillamarCommandHarness();
    $clients = [
        112 => 'PESCACIS SARL',
        27 => 'STE BOUDRAR FISH',
        313 => 'ATLANTIC KAN',
    ];

    // Dominant history wins
    expect($cmd->classifyThirdPartyWarehousePartner(73, 'CH 44 Random Name', [73 => 112], $clients))->toBe(112);

    // Name normalized fallback works without history
    expect($cmd->classifyThirdPartyWarehousePartner(72, 'STOCK BOUDRAR', [], $clients))->toBe(27);

    // Magasin Consomation & Divers stay unlinked (null)
    expect($cmd->classifyThirdPartyWarehousePartner(36, 'Magasin Consomation', [], $clients))->toBeNull();
    expect($cmd->classifyThirdPartyWarehousePartner(86, 'DIVERS Clt', [], $clients))->toBeNull();
});

test('converts pointages into strict-XOR fortnight_activities preserving zero montant and Q1/Q2', function () {
    $cmd = makeVillamarCommandHarness();

    $activeWorkers = [10 => true, 11 => true];
    $sectionPrices = [6 => 95.00, 8 => 110.00];

    $pointage = (object) [
        'ouvrier_id' => 10,
        'section_id' => 6,
        'days' => json_encode([
            ['start' => '2025-03-04', 'montant' => 80, 'section_id' => 8],  // cross-section day + Q1
            ['start' => '2025-03-16', 'montant' => 0],                       // explicit 0 MUST NOT fallback + Q2
            ['start' => '2025-03-20', 'montant' => null],                    // null uses section default 95 + Q2
        ]),
    ];

    $rows = $cmd->convertPointageToActivities($pointage, $activeWorkers, $sectionPrices);
    expect($rows)->toHaveCount(3);

    expect($rows[0]['section_id'])->toBe(8);
    expect($rows[0]['corporal_id'])->toBeNull();
    expect($rows[0]['fortnight_period'])->toBe('Q1');
    expect($rows[0]['price'])->toBe(80.0);
    expect($rows[0]['is_fixed_price'])->toBe(0);

    expect($rows[1]['section_id'])->toBe(6);
    expect($rows[1]['corporal_id'])->toBeNull();
    expect($rows[1]['fortnight_period'])->toBe('Q2');
    expect($rows[1]['price'])->toBe(0.0);
    expect($rows[1]['is_fixed_price'])->toBe(0);

    expect($rows[2]['section_id'])->toBe(6);
    expect($rows[2]['corporal_id'])->toBeNull();
    expect($rows[2]['price'])->toBe(95.0);
    expect($rows[2]['is_fixed_price'])->toBe(1);

    // Deleted workers are filtered out cleanly
    $deletedWorkerPt = (object) ['ouvrier_id' => 177, 'section_id' => 6, 'days' => json_encode([['start' => '2025-03-01', 'montant' => 100]])];
    expect($cmd->convertPointageToActivities($deletedWorkerPt, $activeWorkers, $sectionPrices))->toBe([]);
});

test('parses ventes, emballage_clients, transports, stock_logs and secondary packaging configs accurately', function () {
    $cmd = makeVillamarCommandHarness();

    // 1. Ventes weight vs weight_bill and Guano mapping
    $ventFish = $cmd->parseVentLine([
        'type_id' => 40,
        'weight' => 1679,
        'weight_bill' => 1536,
        'pu' => 4.5,
        'container_id' => 1,
        'nbr' => 84,
        'stock_id' => 1,
        'chambre_id' => 13,
    ], false, false);
    expect($ventFish['weight'])->toBe(1679.0);
    expect($ventFish['total_price'])->toBe(6912.0);
    expect($ventFish['warehouse_id'])->toBe(13);
    expect($ventFish['stockable_type'])->toBe('FishType');

    $ventGuano = $cmd->parseVentLine([
        'type_id' => 'Entier',
        'weight' => 5000,
        'pu' => 2.1,
        'chambre_id' => 35,
    ], true, false);
    expect($ventGuano['stockable_type'])->toBe('GuanoType');
    expect($ventGuano['stockable_id'])->toBe(1);
    expect($ventGuano['warehouse_id'])->toBe(992);

    // 2. Emballage clients free-text vs is_emballage=1
    $ecFree = (object) [
        'is_emballage' => 0,
        'container_id' => null,
        'total_weight_sortie' => null,
        'total_price_sortie' => null,
        'total_weight_reception' => 700,
        'total_price_reception' => 6650,
        'types_sortie' => json_encode([['type_id' => 'FOND COUVERCL', 'weight' => 700, 'weight_bill' => 700, 'price' => 6650, 'pu' => 9.5]]),
    ];
    $ecFreeLines = $cmd->parseEmballageClientRow($ecFree);
    expect($ecFreeLines[0]['stockable_type'])->toBeNull();
    expect($ecFreeLines[0]['warehouse_id'])->toBeNull();
    expect($ecFreeLines[0]['total_price'])->toBe(6650.0);

    $ecPkg = (object) [
        'is_emballage' => 1,
        'container_id' => 7,
        'total_weight_sortie' => 500,
        'total_price_sortie' => 4000,
        'types_sortie' => '[]',
    ];
    $ecPkgLines = $cmd->parseEmballageClientRow($ecPkg);
    expect($ecPkgLines[0]['stockable_type'])->toBe('PackageType');
    expect($ecPkgLines[0]['stockable_id'])->toBe(7);
    expect($ecPkgLines[0]['warehouse_id'])->toBe(993);

    // 3. Transport split
    expect($cmd->classifyTransportDirection('achat'))->toBe('charge');
    expect($cmd->classifyTransportDirection('vente'))->toBe('shipping');

    // 4. Stock_logs skips zero-delta and routes #3038 Emballage+Entier to GuanoType WH 992
    expect($cmd->parseStockLogAdjustment((object) ['qte_new' => 500, 'qte_old' => 500, 'type_id' => 40, 'chambre_id' => 13]))->toBe([]);
    $sl3038 = $cmd->parseStockLogAdjustment((object) [
        'qte_new' => 1679,
        'qte_old' => 0,
        'type' => 'Emballage',
        'type_id' => 'Entier',
        'container_id' => 1,
        'chambre_id' => 35,
        'types_detail' => json_encode([['total_weight_container' => '000', 'type_id' => 'Entier', 'chambre_id' => 1, 'num_chambre_id' => 35]]),
    ]);
    expect($sl3038)->toHaveCount(1);
    expect($sl3038[0]['stockable_type'])->toBe('GuanoType');
    expect($sl3038[0]['warehouse_id'])->toBe(992);
    expect($sl3038[0]['weight'])->toBe(1679.0);

    // 5. Secondary packaging config mapping (Cartons + Plastiques + Feuillard)
    $sec = $cmd->buildSecondaryPackagingConfigRow(
        1,
        json_encode([['text' => 'Cartons', 'value' => '1'], ['text' => 'Plastiques', 'value' => '1'], ['text' => 'Feuillard', 'value' => '0.02']]),
        ['p_carton' => 7.41, 'p_plastique' => 23.5, 'p_strapex' => 370]
    );
    expect((float) $sec['caisses_qte'])->toBe(1.0);
    expect((float) $sec['caisses_price'])->toBe(7.41);
    expect((float) $sec['strapex_qte'])->toBe(0.02);
    expect((float) $sec['unit_cost'])->toBe(round(7.41 + 23.5 + (0.02 * 370), 4));

    // 6. Tracking JSON normalization + scalar flattening + partner name deduplication
    expect($cmd->parseTrackingBons('BL-42', null))->toBe('["BL-42"]');
    expect($cmd->parseTrackingBons('BL-42', '["BL-1","N/A","BL-2","BL-1"]'))->toBe('["BL-1","BL-2"]');
    expect($cmd->parseTrackingBons('N/A', null))->toBeNull();
    expect($cmd->formatScalarTracking('["BL-1","BL-2"]'))->toBe('BL-1, BL-2');

    $seen = [];
    expect($cmd->deduplicatePartnerName('GOLDEN GLACE', 62, $seen))->toBe('GOLDEN GLACE');
    expect($cmd->deduplicatePartnerName('golden glace', 146, $seen))->toBe('golden glace (#146)');
});

test('replays chronological FIFO on SQLite for WH 991 matched-charge + date-ASC order, WH 993 carton consumption, WarehouseTransfer, and third-party client_name', function () {
    $cmd = makeVillamarCommandHarness();
    $now = now()->toDateTimeString();

    DB::table('suppliers')->insert(['id' => 10, 'name' => 'Armement Frais', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('clients')->insert(['id' => 112, 'name' => 'PESCACIS SARL', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('fish_types')->insert([
        ['id' => 93, 'name_fr' => 'MAQUEREAU FRAIS', 'name_en' => 'MAQUEREAU FRAIS', 'name_es' => 'MAQUEREAU FRAIS', 'name_in_invoice' => 'MAQUEREAU FRAIS', 'type' => 'fresh', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 94, 'name_fr' => 'SARDINE FRAIS', 'name_en' => 'SARDINE FRAIS', 'name_es' => 'SARDINE FRAIS', 'name_in_invoice' => 'SARDINE FRAIS', 'type' => 'fresh', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 40, 'name_fr' => 'MAQUEREAU CONGELE', 'name_en' => 'MAQUEREAU CONGELE', 'name_es' => 'MAQUEREAU CONGELE', 'name_in_invoice' => 'MAQUEREAU CONGELE', 'type' => 'frozen', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('package_types')->insert([
        ['id' => 1, 'name_fr' => 'Carton 20kg', 'name_en' => 'Carton 20kg', 'name_es' => 'Carton 20kg', 'name_in_invoice' => 'Carton 20kg', 'size' => 20, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 7, 'name_fr' => 'Fond Couvercle', 'name_en' => 'Fond Couvercle', 'name_es' => 'Fond Couvercle', 'name_in_invoice' => 'Fond Couvercle', 'size' => 1, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('guano_types')->insert([
        ['id' => 1, 'name_fr' => 'GUANO ENTIER', 'name_en' => 'GUANO ENTIER', 'name_es' => 'GUANO ENTIER', 'name_in_invoice' => 'GUANO ENTIER', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('warehouses')->insert([
        ['id' => 991, 'name' => 'WH Fresh', 'warehouse_type' => 'FishType', 'stock_type' => 'company', 'client_id' => null, 'has_sejour' => 0, 'operation_service_fee' => 0.0, 'is_carton_source' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 992, 'name' => 'WH Guano', 'warehouse_type' => 'GuanoType', 'stock_type' => 'company', 'client_id' => null, 'has_sejour' => 0, 'operation_service_fee' => 0.0, 'is_carton_source' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 993, 'name' => 'WH Emballage', 'warehouse_type' => 'PackageType', 'stock_type' => 'company', 'client_id' => null, 'has_sejour' => 0, 'operation_service_fee' => 0.0, 'is_carton_source' => 1, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 13, 'name' => 'CH 1 Villamar', 'warehouse_type' => 'FishType', 'stock_type' => 'company', 'client_id' => null, 'has_sejour' => 0, 'operation_service_fee' => 0.0, 'is_carton_source' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 56, 'name' => 'CH 4 Golden', 'warehouse_type' => 'FishType', 'stock_type' => 'company', 'client_id' => null, 'has_sejour' => 1, 'operation_service_fee' => 0.063, 'is_carton_source' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 73, 'name' => 'Pescacis', 'warehouse_type' => 'FishType', 'stock_type' => 'third_party', 'client_id' => 112, 'has_sejour' => 0, 'operation_service_fee' => 0.0, 'is_carton_source' => 0, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('charge_categories')->insert(['id' => 1, 'name' => 'Frais', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('detail_charge_categories')->insert([
        ['id' => 1, 'charge_category_id' => 1, 'name_fr' => 'Frais', 'article_type' => 'FishType', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 3, 'charge_category_id' => 1, 'name_fr' => 'Guano', 'article_type' => 'GuanoType', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 5, 'charge_category_id' => 1, 'name_fr' => 'Emballage', 'article_type' => 'PackageType', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('production_categories')->insert([
        ['id' => 1, 'name' => 'Congelation', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'name' => 'Sous-Traitance', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('detail_production_categories')->insert([
        ['id' => 1, 'production_category_id' => 1, 'name_fr' => 'Congele', 'article_type' => 'FishType', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 4, 'production_category_id' => 2, 'name_fr' => 'Sous-Traitance', 'article_type' => 'FishType', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('shipping_categories')->insert(['id' => 1, 'name' => 'Vente Locale', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('detail_shipping_categories')->insert([
        ['id' => 3, 'shipping_category_id' => 1, 'name_fr' => 'Guano', 'article_type' => 'GuanoType', 'warehouse_operation' => 'stock_out', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('detail_inventory_categories')->insert([
        ['id' => 1, 'name_fr' => 'Inventaire Poisson', 'article_type' => 'FishType', 'created_at' => $now, 'updated_at' => $now],
    ]);

    // Charges:
    // #4 arrives EARLIER (2025-04-30): 300kg FishType #94 into WH 991
    // #1 arrives LATER (2025-05-01): 1,000kg FishType #93 into WH 991 (linked to Production #1 via charge_id=1!)
    // #2: 100 empty cartons (#7) into WH 993; #3: 2,000kg Guano into WH 992
    DB::table('charges')->insert([
        ['id' => 4, 'date' => '2025-04-30', 'charge_category_id' => 1, 'supplier_id' => 10, 'reception_tracking_number' => '["BL-FRESH-OLD"]', 'total_weight' => 300, 'total_price' => 1200, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 1, 'date' => '2025-05-01', 'charge_category_id' => 1, 'supplier_id' => 10, 'reception_tracking_number' => '["BL-FRESH-1","BL-FRESH-2"]', 'total_weight' => 1000, 'total_price' => 5000, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'date' => '2025-05-01', 'charge_category_id' => 1, 'supplier_id' => 10, 'reception_tracking_number' => '["BL-CARTON-1"]', 'total_weight' => 100, 'total_price' => 741, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 3, 'date' => '2025-05-01', 'charge_category_id' => 1, 'supplier_id' => 10, 'reception_tracking_number' => '["BL-GUANO-1"]', 'total_weight' => 2000, 'total_price' => 1400, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('detail_charges')->insert([
        ['id' => 4, 'charge_id' => 4, 'detail_charge_category_id' => 1, 'stockable_type' => 'FishType', 'stockable_id' => 94, 'weight' => 300, 'nbr_box' => null, 'unit_price' => 4.0, 'total_price' => 1200, 'package_type_id' => null, 'warehouse_id' => 991, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 1, 'charge_id' => 1, 'detail_charge_category_id' => 1, 'stockable_type' => 'FishType', 'stockable_id' => 93, 'weight' => 1000, 'nbr_box' => null, 'unit_price' => 5.0, 'total_price' => 5000, 'package_type_id' => null, 'warehouse_id' => 991, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'charge_id' => 2, 'detail_charge_category_id' => 5, 'stockable_type' => 'PackageType', 'stockable_id' => 7, 'weight' => 0, 'nbr_box' => 100, 'unit_price' => 7.41, 'total_price' => 741, 'package_type_id' => 7, 'warehouse_id' => 993, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 3, 'charge_id' => 3, 'detail_charge_category_id' => 3, 'stockable_type' => 'GuanoType', 'stockable_id' => 1, 'weight' => 2000, 'nbr_box' => null, 'unit_price' => 0.7, 'total_price' => 1400, 'package_type_id' => null, 'warehouse_id' => 992, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
    ]);

    // Productions: Cat 1 freezes 1,100kg fresh (linked to charge_id=1 -> drains FishType #93's 1,000kg FIRST, then 100kg from older #94 lot!) -> 800kg frozen (40 boxes of #1) into CH 13; Cat 2 Sous-Traitance puts 500kg into CH 73 for PESCACIS
    DB::table('productions')->insert([
        ['id' => 1, 'date' => '2025-05-02', 'production_category_id' => 1, 'charge_id' => 1, 'fresh_reception_weight' => 1100, 'frozen_production_weight' => 800, 'production_tracking_number' => '["PROD-1"]', 'supplier_id' => 10, 'client_id' => null, 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'date' => '2025-05-02', 'production_category_id' => 2, 'charge_id' => null, 'fresh_reception_weight' => 0, 'frozen_production_weight' => 500, 'production_tracking_number' => '["ST-1","ST-2"]', 'supplier_id' => null, 'client_id' => 112, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('detail_productions')->insert([
        ['id' => 1, 'production_id' => 1, 'detail_production_category_id' => 1, 'stockable_type' => 'FishType', 'stockable_id' => 40, 'weight' => 800, 'unit_price' => 8.0, 'total_price' => 6400, 'package_type_id' => 1, 'nbr_box' => 40, 'warehouse_id' => 13, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'production_id' => 2, 'detail_production_category_id' => 4, 'stockable_type' => 'FishType', 'stockable_id' => 40, 'weight' => 500, 'unit_price' => 1.5, 'total_price' => 750, 'package_type_id' => 1, 'nbr_box' => 25, 'warehouse_id' => 73, 'warehouse_operation' => 'stock_in', 'created_at' => $now, 'updated_at' => $now],
    ]);

    // Inventory: +50kg FishType #40 stock_in into CH 13 on 2025-05-02
    DB::table('inventories')->insert([
        'id' => 5,
        'date' => '2025-05-02',
        'inventory_tracking_number' => '["INV-5"]',
        'total_weight' => 50,
        'total_price' => 400,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    DB::table('detail_inventories')->insert([
        'id' => 5,
        'inventory_id' => 5,
        'detail_inventory_category_id' => 1,
        'stockable_type' => 'FishType',
        'stockable_id' => 40,
        'weight' => 50,
        'nbr_box' => 2,
        'unit_price' => 8.0,
        'total_price' => 400,
        'package_type_id' => 1,
        'warehouse_id' => 13,
        'warehouse_operation' => 'stock_in',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Shipping: 1,250kg Guano stock_out from WH 992 on 2025-05-04
    DB::table('shippings')->insert([
        'id' => 20,
        'date' => '2025-05-04',
        'shipping_category_id' => 1,
        'client_id' => 112,
        'shipping_tracking_number' => '["BL-VENTE-20"]',
        'total_weight' => 1250,
        'total_price' => 1000,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    DB::table('detail_shippings')->insert([
        'id' => 20,
        'shipping_id' => 20,
        'detail_shipping_category_id' => 3,
        'stockable_type' => 'GuanoType',
        'stockable_id' => 1,
        'weight' => 1250,
        'unit_price' => 0.8,
        'total_price' => 1000,
        'warehouse_id' => 992,
        'warehouse_operation' => 'stock_out',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // WarehouseTransfer: transfer 300kg of FishType #40 from CH 13 -> CH 56 GOLDEN LOGISTICS
    DB::table('warehouse_transfers')->insert([
        'id' => 10,
        'date' => '2025-05-03',
        'total_weight' => 300,
        'transfer_tracking_number' => '["TR-10"]',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    DB::table('detail_warehouse_transfers')->insert([
        'id' => 1,
        'warehouse_transfer_id' => 10,
        'stockable_type' => 'FishType',
        'stockable_id' => 40,
        'weight' => 300,
        'source_warehouse_id' => 13,
        'destination_warehouse_id' => 56,
        'source_tracking_number' => 'PROD-1',
        'package_type_id' => 1,
        'nbr_box' => 15,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $cmd->stepSyncWarehouseBalances();

    // Verify zero FQCN morph leaks across all balance & operation rows
    expect(DB::table('warehouse_balances')->where('stockable_type', 'like', '%App%')->count())->toBe(0);
    expect(DB::table('warehouse_balances')->where('source_type', 'like', '%App%')->count())->toBe(0);
    expect(DB::table('warehouse_balance_operations')->where('source_type', 'like', '%App%')->count())->toBe(0);

    // Verify WH 991 fresh FIFO: charge_id=1's FishType #93 (1,000kg) drains FIRST completely,
    // and only 100kg of earlier FishType #94 drains leaving 200kg remaining! Also multi-item JSON tracking joined with ', '.
    $freshMatched = DB::table('warehouse_balances')->where('warehouse_id', 991)->where('stockable_id', 93)->first();
    $freshOlder = DB::table('warehouse_balances')->where('warehouse_id', 991)->where('stockable_id', 94)->first();
    expect((float) $freshMatched->remaining_weight)->toBe(0.0);
    expect((int) $freshMatched->is_finished)->toBe(1);
    expect($freshMatched->reception_tracking_number)->toBe('BL-FRESH-1, BL-FRESH-2');
    expect((float) $freshOlder->remaining_weight)->toBe(200.0);
    expect((int) $freshOlder->is_finished)->toBe(0);
    expect((float) DB::table('warehouses')->where('id', 991)->value('total_weight'))->toBe(200.0);
    expect(DB::table('warehouse_balance_operations')->where('warehouse_balance_id', $freshMatched->id)->value('source_type'))->toBe('DetailProduction');

    // Verify WH 992 Guano inflow (2,000kg) - DetailShipping outflow (1,250kg) = 750kg remaining
    $guanoBal = DB::table('warehouse_balances')->where('warehouse_id', 992)->first();
    expect($guanoBal->stockable_type)->toBe('GuanoType');
    expect((float) $guanoBal->remaining_weight)->toBe(750.0);
    expect(DB::table('warehouse_balance_operations')->where('warehouse_balance_id', $guanoBal->id)->value('source_type'))->toBe('DetailShipping');
    expect((float) DB::table('warehouses')->where('id', 992)->value('total_weight'))->toBe(750.0);

    // Verify WH 993 carton consumption: 100 - 40 = 60 remaining in package_type_stocks & open balance
    $cartonBal = DB::table('warehouse_balances')->where('warehouse_id', 993)->first();
    expect((int) $cartonBal->is_finished)->toBe(0);
    expect((float) DB::table('warehouse_balance_operations')->where('warehouse_balance_id', $cartonBal->id)->value('weight'))->toBe(0.0);
    expect((float) DB::table('warehouse_balance_operations')->where('warehouse_balance_id', $cartonBal->id)->value('package_count'))->toBe(40.0);
    expect((float) DB::table('package_type_stocks')->where('warehouse_id', 993)->where('package_type_id', 7)->value('quantity'))->toBe(60.0);

    // Verify Inventory lot uses short source_type='DetailInventory' into CH 13 (800 + 50 - 300 = 550kg remaining)
    $invLot = DB::table('warehouse_balances')->where('warehouse_id', 13)->where('source_type', 'DetailInventory')->first();
    expect($invLot)->not->toBeNull();
    expect((int) $invLot->source_id)->toBe(5);
    expect((float) $invLot->remaining_weight)->toBe(50.0);

    // Verify WarehouseTransfer uses short source_type='WarehouseTransfer' & source_id=10 and preserves FIFO unit_price=8.0 into WH 56
    $trDest = DB::table('warehouse_balances')->where('warehouse_id', 56)->first();
    expect($trDest->source_type)->toBe('WarehouseTransfer');
    expect((int) $trDest->source_id)->toBe(10);
    expect((float) $trDest->remaining_weight)->toBe(300.0);
    expect((float) $trDest->unit_price)->toBe(8.0);
    expect((float) DB::table('warehouses')->where('id', 13)->value('total_weight'))->toBe(550.0);
    expect((float) DB::table('warehouses')->where('id', 56)->value('total_weight'))->toBe(300.0);

    // Verify Sous-Traitance WH 73 lot has client_name & null supplier_name & scalar joined tracking
    $stBal = DB::table('warehouse_balances')->where('warehouse_id', 73)->first();
    expect($stBal->client_name)->toBe('PESCACIS SARL');
    expect($stBal->supplier_name)->toBeNull();
    expect($stBal->reception_tracking_number)->toBe('ST-1, ST-2');
});

test('stepClearJupiterData clears all operational and setting tables cleanly on SQLite while preserving migrations', function () {
    $cmd = makeVillamarCommandHarness();
    $now = now()->toDateTimeString();

    DB::table('company_settings')->insert(['key' => 'company_name', 'value' => 'Old', 'created_at' => $now, 'updated_at' => $now]);
    DB::table('supplier_payment_orders')->insert([
        'order_number' => 'OP-1',
        'date' => '2026-01-01',
        'beneficiary_name' => 'Old Beneficiary',
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    DB::table('fortnight_settings')->insert(['date_start' => '2026-01-01', 'q1_max_salary' => 10, 'q2_max_salary' => 10, 'created_at' => $now, 'updated_at' => $now]);

    expect(DB::table('company_settings')->count())->toBeGreaterThanOrEqual(1);
    expect(DB::table('supplier_payment_orders')->count())->toBeGreaterThanOrEqual(1);
    expect(DB::table('fortnight_settings')->count())->toBeGreaterThanOrEqual(1);

    $cmd->stepClearJupiterData();

    expect(DB::table('company_settings')->count())->toBe(0);
    expect(DB::table('supplier_payment_orders')->count())->toBe(0);
    expect(DB::table('fortnight_settings')->count())->toBe(0);
    expect(DB::table('migrations')->count())->toBeGreaterThan(0);

    // Verify constant includes all key tables mandated in A2
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('supplier_payment_orders');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('supplier_payment_order_invoices');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('chat_conversations');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('company_settings');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('fortnight_settings');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('invoice_layout_settings');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('package_secondary_configs');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->toContain('storage_invoices');
    expect(MigrateVillamarToJupiterCommand::ALL_TRUNCATE_TABLES)->not->toContain('migrations');
});

test('keeps pre-2022 congelation_clients types_frais stocked while treating >=2022 types_frais as non-stock fee lines', function () {
    $cmd = makeVillamarCommandHarness();
    $now = now()->toDateTimeString();

    $cc2021 = (object) [
        'types_production' => json_encode([
            ['type_id' => 40, 'container_id' => 1, 'nbr' => 50, 'weight' => 1000, 'pu' => 1.5, 'price' => 1500, 'chambre_id' => 73],
        ]),
        'types_frais' => json_encode([
            ['type_id' => 93, 'weight' => 5000, 'pu' => 0.25, 'price' => 1250, 'chambre_id' => 73],
        ]),
    ];
    $lines2021 = $cmd->parseSubcontractingDetailLines($cc2021, 50062, '2021-11-15', null, $now, $now);
    expect($lines2021)->toHaveCount(2);
    expect($lines2021[0]['warehouse_id'])->toBe(73);
    expect($lines2021[0]['warehouse_operation'])->toBe('stock_in');
    expect($lines2021[1]['warehouse_id'])->toBe(73);
    expect($lines2021[1]['warehouse_operation'])->toBe('stock_in');
    expect($lines2021[1]['stockable_type'])->toBe('FishType');
    expect((int) $lines2021[1]['stockable_id'])->toBe(93);
    expect((float) $lines2021[1]['weight'])->toBe(5000.0);

    $cc2024 = (object) [
        'types_production' => json_encode([
            ['type_id' => 40, 'container_id' => 1, 'nbr' => 20, 'weight' => 400, 'pu' => 1.5, 'price' => 600, 'chambre_id' => 73],
        ]),
        'types_frais' => json_encode([
            ['type_id' => 93, 'weight' => 25000, 'pu' => 0.22, 'price' => 5500, 'chambre_id' => 73],
        ]),
    ];
    $lines2024 = $cmd->parseSubcontractingDetailLines($cc2024, 50250, '2024-06-10', null, $now, $now);
    expect($lines2024)->toHaveCount(2);
    expect($lines2024[0]['warehouse_id'])->toBe(73);
    expect($lines2024[0]['warehouse_operation'])->toBe('stock_in');

    expect($lines2024[1]['warehouse_id'])->toBeNull();
    expect($lines2024[1]['warehouse_operation'])->toBeNull();
    expect($lines2024[1]['stockable_type'])->toBe('FishType');
    expect((int) $lines2024[1]['stockable_id'])->toBe(93);
    expect($lines2024[1]['article_description'])->toBe('MAQUEREAU FRAIS');
    expect((float) $lines2024[1]['weight'])->toBe(25000.0);
    expect((float) $lines2024[1]['total_price'])->toBe(5500.0);
});
