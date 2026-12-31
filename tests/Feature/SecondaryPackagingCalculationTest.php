<?php

use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\ShippingCategory;
use App\Models\StockLotMovement;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Services\Production\ProductionDomainService;
use App\Services\SecondaryPackagingService;
use App\Services\Stock\StockLotLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->supplier = Supplier::create(['name' => 'Armement Test']);
    $this->client = Client::create(['name' => 'Client Export Test']);

    // Fish cold-storage chamber (company, NOT packaging)
    $this->fishChamber = Warehouse::create([
        'name' => 'Chambre Congelé 1',
        'warehouse_type' => 'FishType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => false,
        'allow_production_effect' => false,
    ]);

    // Dedicated Packaging Warehouse (active merchandise packaging warehouse with allow_production_effect)
    $this->pkgWarehouse = Warehouse::create([
        'name' => 'Magasin Emballage Principal',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $this->freshFish = FishType::create([
        'name_fr' => 'Sardine Fraîche',
        'name_en' => 'Fresh Sardine',
        'name_es' => 'Sardina Fresca',
        'name_in_invoice' => 'FRESH SARDINE',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);

    $this->frozenFish = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'FROZEN SARDINE',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->pkgCarton = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
        'type_emballage' => 'Carton',
    ]);

    $this->pkgCellophane = PackageType::create([
        'name_fr' => 'Cellophane',
        'name_en' => 'Cellophane',
        'name_es' => 'Celofán',
        'size' => 1,
        'type_emballage' => 'Film',
    ]);

    $this->pkgRawTape = PackageType::create([
        'name_fr' => 'Ruban Adhésif',
        'name_en' => 'Packing Tape',
        'name_es' => 'Cinta',
        'size' => 1,
        'type_emballage' => 'Scotch',
    ]);

    $this->prodCatManualEnabled = ProductionCategory::create([
        'name' => 'Congélation Complète',
        'enable_detail_package' => true,
    ]);

    $this->detailCatAutoEnabled = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini Congelé (SecPkg ON)',
        'production_category_id' => $this->prodCatManualEnabled->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allow_secondary_packaging' => true,
    ]);

    $this->detailCatAutoDisabled = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini Congelé (SecPkg OFF)',
        'production_category_id' => $this->prodCatManualEnabled->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allow_secondary_packaging' => false,
    ]);

    $this->detailCatFreshInput = DetailProductionCategory::create([
        'name_fr' => 'Matière Première Fraîche (Stock Out)',
        'production_category_id' => $this->prodCatManualEnabled->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_out',
        'allow_secondary_packaging' => true, // even if mistakenly toggled true, stock_out MUST NOT auto-consume!
    ]);

    // Seed packaging stock in Packaging Warehouse via StockLotLedgerService
    $ledger = app(StockLotLedgerService::class);
    $this->cartonLot = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-CARTON-01',
        'movement_date' => now()->subDays(5)->format('Y-m-d'),
        'package_count' => 200,
        'unit_price' => 6.0,
        'total_price' => 1200.0,
    ], $this->user)['lot'];

    $this->cellophaneLot = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCellophane->id,
        'entry_bon' => 'BON-CELLO-01',
        'movement_date' => now()->subDays(5)->format('Y-m-d'),
        'package_count' => 100,
        'unit_price' => 10.0,
        'total_price' => 1000.0,
    ], $this->user)['lot'];

    $this->tapeLot = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgRawTape->id,
        'entry_bon' => 'BON-TAPE-01',
        'movement_date' => now()->subDays(5)->format('Y-m-d'),
        'package_count' => 80,
        'unit_price' => 4.5,
        'total_price' => 360.0,
    ], $this->user)['lot'];

    // Seed an existing frozen fish lot in Fish Chamber carrying package_type_id = Carton
    // to prove packaging deductions NEVER touch Fish lots via package_type_id!
    $this->existingFishLot = $ledger->recordEntry([
        'warehouse_id' => $this->fishChamber->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->frozenFish->id,
        'entry_bon' => 'BON-FISH-PRE-01',
        'movement_date' => now()->subDays(3)->format('Y-m-d'),
        'weight' => 1000,
        'package_count' => 50,
        'package_type_id' => $this->pkgCarton->id,
        'unit_price' => 20.0,
        'total_price' => 20000.0,
    ], $this->user)['lot'];

    // Active secondary packaging config for Carton 20KG:
    // 1 Carton @ 6.0 + 0.5 Cellophane @ 10.0 = 11.0 MAD per box
    $this->cartonConfig = PackageSecondaryConfig::create([
        'package_type_id' => $this->pkgCarton->id,
        'date_start' => now()->subMonth()->format('Y-m-d'),
        'date_end' => null,
        'components' => [
            [
                'key' => 'caisses',
                'name' => 'Carton 20KG',
                'unit' => 'U',
                'qte' => 1.0,
                'price' => 6.0,
                'is_custom' => false,
                'package_type_id' => $this->pkgCarton->id,
            ],
            [
                'key' => 'cellophane',
                'name' => 'Cellophane',
                'unit' => 'Kg',
                'qte' => 0.5,
                'price' => 10.0,
                'is_custom' => false,
                'package_type_id' => $this->pkgCellophane->id,
            ],
        ],
        'unit_cost' => 11.0,
    ]);
});

// =========================================================================
// 1. STRICT MANUAL-ONLY GUARD: WITHOUT detail_production_packages -> ZERO COST & ZERO DEDUCTION
// =========================================================================

test('without user-entered detail_production_packages, production has mode none, zero cost, and ZERO packaging deduction even when legacy PackageSecondaryConfig and PackageTypeComponent exist', function () {
    // Legacy PackageTypeComponent row in DB MUST be completely ignored
    PackageTypeComponent::create([
        'package_type_id' => $this->pkgCarton->id,
        'target_package_type_id' => $this->pkgCellophane->id,
        'multiplier' => 0.5,
    ]);

    $res = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'supplier_id' => $this->supplier->id,
        'production_tracking_number' => ['PROD-NO-MANUAL-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 400,
                'unit_price' => 25,
                'total_price' => 10000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 20,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);

    $res->assertStatus(201);

    // Strictly 'none' mode and 0 cost when user did not enter detail_production_packages
    expect($res->json('production.secondary_packaging_mode'))->toBe('none');
    expect((float) $res->json('production.total_secondary_packaging_cost'))->toBe(0.0);
    expect((float) $res->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect($res->json('production.detail_productions.0.secondary_packaging_details'))->toBeNull();
    expect($res->json('production.secondary_packaging_breakdown'))->toBe([
        'mode' => 'none',
        'nbr_box' => 0,
        'consumed_quantity' => 0,
        'total_cost' => 0,
        'components' => [],
    ]);

    // Service predicates permanently disable auto secondary packaging & implicit deductions
    $createdProd = Production::with('detailProductions.detailProductionCategory')->findOrFail($res->json('production.id'));
    $dp = $createdProd->detailProductions->firstOrFail();
    expect(SecondaryPackagingService::isDetailEligibleForAutoSecondaryPackaging($dp))->toBeFalse();
    expect(SecondaryPackagingService::getAutoPackagingDeductions($dp))->toBe([]);

    // ZERO packaging stock deduction in Packaging Warehouse!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->tapeLot->id)->sum('signed_packages'))->toBe(80.0);

    // ZERO Fish-lot corruption! Pre-existing Fish lot with package_type_id = Carton is 100% untouched!
    expect(WarehouseBalanceOperation::where('warehouse_balance_id', $this->existingFishLot->id)->count())->toBe(0);
    $this->existingFishLot->refresh();
    expect((float) $this->existingFishLot->remaining_weight)->toBe(1000.0);
    expect((float) $this->existingFishLot->package_count)->toBe(50.0);

    // Newly created Fish stock_in balance in Fish Chamber also has zero bogus exits
    $newFishLot = WarehouseBalance::where('source_type', 'DetailProduction')
        ->where('warehouse_id', $this->fishChamber->id)
        ->first();
    expect($newFishLot)->not->toBeNull();
    expect(WarehouseBalanceOperation::where('warehouse_balance_id', $newFishLot->id)->count())->toBe(0);
});

test('fresh fish stock_out input line NEVER triggers automatic secondary packaging cost or packaging deduction', function () {
    $ledger = app(StockLotLedgerService::class);
    $freshLot = $ledger->recordEntry([
        'warehouse_id' => $this->fishChamber->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->freshFish->id,
        'entry_bon' => 'BON-FRESH-IN-01',
        'movement_date' => now()->subDay()->format('Y-m-d'),
        'weight' => 500,
        'package_count' => 25,
        'package_type_id' => $this->pkgCarton->id,
        'unit_price' => 10,
        'total_price' => 5000,
    ], $this->user)['lot'];

    $res = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatFreshInput->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->freshFish->id,
                'weight' => 200,
                'unit_price' => 10,
                'total_price' => 2000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $freshLot->id,
            ],
        ],
    ]);

    $res->assertStatus(201);
    expect($res->json('production.secondary_packaging_mode'))->toBe('none');
    expect((float) $res->json('production.total_secondary_packaging_cost'))->toBe(0.0);
    expect((float) $res->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);

    // Carton and Cellophane stocks in Packaging Warehouse completely untouched
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
});

// =========================================================================
// 2. DISABLED MODE (allow_secondary_packaging = false even when allow_package_type & allow_nbr_box = true)
// =========================================================================

test('when allow_secondary_packaging is false, ZERO cost and ZERO packaging deduction occur even if allow_package_type and allow_nbr_box are true', function () {
    $res = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['PROD-NO-SECPKG-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoDisabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 300,
                'unit_price' => 20,
                'total_price' => 6000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 15,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);

    $res->assertStatus(201);

    expect($res->json('production.secondary_packaging_mode'))->toBe('none');
    expect((float) $res->json('production.total_secondary_packaging_cost'))->toBe(0.0);
    expect((float) $res->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect($res->json('production.detail_productions.0.secondary_packaging_details'))->toBeNull();
    expect($res->json('production.secondary_packaging_breakdown'))->toBe([
        'mode' => 'none',
        'nbr_box' => 0,
        'consumed_quantity' => 0,
        'total_cost' => 0,
        'components' => [],
    ]);

    // ZERO packaging deduction in Packaging Warehouse!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
    expect(WarehouseBalanceOperation::where('warehouse_balance_id', $this->existingFishLot->id)->count())->toBe(0);
});

// =========================================================================
// 3. MANUAL detail_production_packages OVERRIDE (User Priority, Zero Double-Counting)
// =========================================================================

test('manual detail_production_packages takes priority over auto calculation, prices directly from WarehouseBalance (not PackageSecondaryConfig), and deducts stock with zero double-counting', function () {
    // Detail line has allow_secondary_packaging=true and nbr_box=10 (legacy auto would be 10 * 11 = 110 MAD),
    // while user manually enters 12 Cartons (priced directly from WarehouseBalance unit_price 6.0 => 72 MAD, NOT PackageSecondaryConfig 11.0!)
    // + 4 Tape rolls (warehouse_id=null -> fallback to packaging warehouse balance unit_price 4.5 => 18 MAD)
    // Total expected manual cost = 72 + 18 = 90 MAD; detail_productions.secondary_packaging_cost MUST be 0!
    $res = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['PROD-MANUAL-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'unit_price' => 25,
                'total_price' => 5000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 12,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
            [
                'package_type_id' => $this->pkgRawTape->id,
                'nbr_box' => 2,
                'multiplier' => 2, // consumed_quantity = 4
                'warehouse_id' => null, // must fall back to default packaging warehouse!
            ],
        ],
    ]);

    $res->assertStatus(201);

    expect($res->json('production.secondary_packaging_mode'))->toBe('manual');
    expect((float) $res->json('production.total_packaging_consumed'))->toBe(16.0); // 12 + 4
    expect((float) $res->json('production.total_secondary_packaging_cost'))->toBe(90.0); // 12*6.0 + 4*4.5 (WarehouseBalance, NOT PackageSecondaryConfig!)
    // detail_productions auto cost MUST be 0 (zero double-counting!)
    expect((float) $res->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect($res->json('production.detail_productions.0.secondary_packaging_details'))->toBeNull();

    $breakdown = $res->json('production.secondary_packaging_breakdown');
    expect($breakdown['mode'])->toBe('manual');
    expect((float) $breakdown['nbr_box'])->toBe(14.0); // 12 + 2
    expect((float) $breakdown['consumed_quantity'])->toBe(16.0); // 12 + 4
    expect((float) $breakdown['total_cost'])->toBe(90.0);
    expect($breakdown['components'])->toHaveCount(2);

    // Must NOT expand Carton via PackageSecondaryConfig into caisses/cellophane
    expect(collect($breakdown['components'])->firstWhere('key', 'caisses'))->toBeNull();
    expect(collect($breakdown['components'])->firstWhere('key', 'cellophane'))->toBeNull();

    $cartonComp = collect($breakdown['components'])->firstWhere('key', 'pkg_' . $this->pkgCarton->id);
    expect($cartonComp)->not->toBeNull();
    expect($cartonComp['unit'])->toBe('pcs');
    expect($cartonComp['is_custom'])->toBeTrue();
    expect((float) $cartonComp['qte'])->toBe(12.0);
    expect((float) $cartonComp['unit_price'])->toBe(6.0);
    expect((float) $cartonComp['total_cost'])->toBe(72.0);
    expect((int) $cartonComp['package_type_id'])->toBe($this->pkgCarton->id);

    $tapeComp = collect($breakdown['components'])->firstWhere('key', 'pkg_' . $this->pkgRawTape->id);
    expect($tapeComp)->not->toBeNull();
    expect($tapeComp['unit'])->toBe('pcs');
    expect($tapeComp['is_custom'])->toBeTrue();
    expect((float) $tapeComp['qte'])->toBe(4.0);
    expect((float) $tapeComp['unit_price'])->toBe(4.5);
    expect((float) $tapeComp['total_cost'])->toBe(18.0);
    expect((int) $tapeComp['package_type_id'])->toBe($this->pkgRawTape->id);

    // Packaging stock reduced strictly by user's detail_production_packages (12 cartons, 4 tape, 0 auto-deduction!)
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(188.0); // 200 - 12 (NOT 200 - 22!)
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->tapeLot->id)->sum('signed_packages'))->toBe(76.0);      // 80 - 4 (via null warehouse fallback!)
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0); // auto skipped!
    expect(StockLotMovement::where('source_type', 'DetailProduction')->where('warehouse_balance_id', $this->cartonLot->id)->count())->toBe(0);
    expect(StockLotMovement::where('source_type', 'DetailProductionPackage')->where('warehouse_balance_id', $this->cartonLot->id)->count())->toBe(1);
});

// =========================================================================
// 4. MODE TRANSITIONS ON EDIT (manual -> none -> manual)
// =========================================================================

test('editing a production switches cleanly between manual and none modes with exact cost and stock reversal', function () {
    $basePayload = [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['PROD-SWITCH-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'unit_price' => 25,
                'total_price' => 5000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ];

    // Step 1: Create in MANUAL mode (12 cartons)
    $createRes = $this->postJson('/api/productions', array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 12,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ]));
    $createRes->assertStatus(201);
    $prodId = $createRes->json('production.id');

    expect($createRes->json('production.secondary_packaging_mode'))->toBe('manual');
    expect((float) $createRes->json('production.total_secondary_packaging_cost'))->toBe(72.0); // 12 * 6.0 (WarehouseBalance)
    expect((float) $createRes->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(188.0); // 200 - 12

    // Step 2: Edit removing package_details -> switches cleanly to NONE mode with 0 cost & full stock reversal
    $toNoneRes = $this->putJson("/api/productions/{$prodId}", array_merge($basePayload, [
        'package_details' => [],
    ]));
    $toNoneRes->assertStatus(200);

    expect($toNoneRes->json('production.secondary_packaging_mode'))->toBe('none');
    expect((float) $toNoneRes->json('production.total_packaging_consumed'))->toBe(0.0);
    expect((float) $toNoneRes->json('production.total_secondary_packaging_cost'))->toBe(0.0);
    expect((float) $toNoneRes->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect($toNoneRes->json('production.secondary_packaging_breakdown'))->toBe([
        'mode' => 'none',
        'nbr_box' => 0,
        'consumed_quantity' => 0,
        'total_cost' => 0,
        'components' => [],
    ]);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0); // restored!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0); // untouched!

    // Step 3: Edit re-adding package_details (15 cartons) -> switches cleanly back to MANUAL mode
    $toManualRes = $this->putJson("/api/productions/{$prodId}", array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 15,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ]));
    $toManualRes->assertStatus(200);

    expect($toManualRes->json('production.secondary_packaging_mode'))->toBe('manual');
    expect((float) $toManualRes->json('production.total_secondary_packaging_cost'))->toBe(90.0); // 15 * 6.0 (WarehouseBalance)
    expect((float) $toManualRes->json('production.detail_productions.0.secondary_packaging_cost'))->toBe(0.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(185.0); // 200 - 15
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0); // untouched!
});

// =========================================================================
// 5. RECALCULATION HELPERS (Clears Stale Legacy Auto Costs & Reprices Manual Rows from WarehouseBalance)
// =========================================================================

test('recalculateForDetailCategory and recalculateForPackageTypesAndRanges zero legacy non-manual costs and reprice manual productions from WarehouseBalance only', function () {
    // Create one production WITHOUT manual detail_production_packages
    $noPkgRes = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);
    $noPkgRes->assertStatus(201);
    $noPkgProd = Production::with('detailProductions')->findOrFail($noPkgRes->json('production.id'));
    expect((float) $noPkgProd->total_secondary_packaging_cost)->toBe(0.0);

    // Simulate legacy stale auto DB values on the non-manual production
    $noPkgProd->update(['total_secondary_packaging_cost' => 110.0]);
    $noPkgProd->detailProductions->first()->update([
        'secondary_packaging_cost' => 110.0,
        'secondary_packaging_details' => ['config_id' => $this->cartonConfig->id, 'unit_cost' => 11.0, 'nbr_box' => 10],
    ]);

    // Create one manual production WITH user-entered detail_production_packages
    $manualRes = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 8,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ]);
    $manualRes->assertStatus(201);
    $manualProd = Production::findOrFail($manualRes->json('production.id'));
    expect((float) $manualProd->total_secondary_packaging_cost)->toBe(48.0); // 8 * 6.0 (WarehouseBalance)

    // Recalculate by detail category: clears stale legacy auto costs to 0/null while keeping manual 48.0
    $catRecalc = SecondaryPackagingService::recalculateForDetailCategory($this->detailCatAutoEnabled->id);
    expect($catRecalc['productions_count'])->toBe(2);

    $noPkgFresh = $noPkgProd->fresh(['detailProductions']);
    expect((float) $noPkgFresh->total_secondary_packaging_cost)->toBe(0.0);
    expect($noPkgFresh->secondary_packaging_mode)->toBe('none');
    expect((float) $noPkgFresh->detailProductions->first()->secondary_packaging_cost)->toBe(0.0);
    expect($noPkgFresh->detailProductions->first()->secondary_packaging_details)->toBeNull();
    expect((float) $manualProd->fresh()->total_secondary_packaging_cost)->toBe(48.0);
    expect($manualProd->fresh()->secondary_packaging_mode)->toBe('manual');

    // Updating legacy PackageSecondaryConfig price from 11 -> 15 MAD has ZERO effect on either production
    $this->cartonConfig->update([
        'components' => [
            ['key' => 'caisses', 'name' => 'Carton 20KG', 'unit' => 'U', 'qte' => 1.0, 'price' => 10.0, 'is_custom' => false, 'package_type_id' => $this->pkgCarton->id],
            ['key' => 'cellophane', 'name' => 'Cellophane', 'unit' => 'Kg', 'qte' => 0.5, 'price' => 10.0, 'is_custom' => false, 'package_type_id' => $this->pkgCellophane->id],
        ],
        'unit_cost' => 15.0,
    ]);

    $rangeRecalc = SecondaryPackagingService::recalculateForPackageTypesAndRanges([
        ['package_type_id' => $this->pkgCarton->id, 'date_start' => now()->subMonth()->format('Y-m-d'), 'date_end' => null],
    ]);
    expect($rangeRecalc['productions_count'])->toBe(2);
    expect((float) $noPkgProd->fresh()->total_secondary_packaging_cost)->toBe(0.0);
    expect((float) $manualProd->fresh()->total_secondary_packaging_cost)->toBe(48.0); // STILL 8 * 6.0 from WarehouseBalance, ignoring PackageSecondaryConfig!

    // Record a newer WarehouseBalance lot for Carton at 8.5 MAD and recalculate -> manual production picks up new balance price!
    app(StockLotLedgerService::class)->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-CARTON-NEW-02',
        'movement_date' => now()->format('Y-m-d'),
        'package_count' => 50,
        'unit_price' => 8.5,
        'total_price' => 425.0,
    ], $this->user);

    SecondaryPackagingService::recalculateForPackageTypesAndRanges([
        ['package_type_id' => $this->pkgCarton->id, 'date_start' => now()->subMonth()->format('Y-m-d'), 'date_end' => null],
    ]);
    expect((float) $noPkgProd->fresh()->total_secondary_packaging_cost)->toBe(0.0);
    expect((float) $manualProd->fresh()->total_secondary_packaging_cost)->toBe(68.0); // 8 * 8.5 from latest WarehouseBalance!
});

// =========================================================================
// 6. SHIPPING STOCK-OUT PROTECTION (Direct PackageType ONCE, Frozen Fish Zero Carton Re-Deduction)
// =========================================================================

test('shipping explicit PackageType stock_out reduces packaging stock ONCE and shipping frozen fish does NOT re-deduct cartons', function () {
    $shipCat = ShippingCategory::create(['name' => 'Expédition Standard']);
    $detailShipPkg = DetailShippingCategory::create([
        'name_fr' => 'Sortie Emballage',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
        'allow_nbr_box' => true,
        'allow_package_type' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_out',
    ]);
    $detailShipFish = DetailShippingCategory::create([
        'name_fr' => 'Vente Poisson Congelé',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_nbr_box' => true,
        'allow_package_type' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_out',
    ]);

    // A) Explicit PackageType stock_out of 30 cartons (even with package_type_id ALSO populated!)
    $pkgShipRes = $this->postJson('/api/shipping', [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'client_id' => $this->client->id,
        'direction' => 'local',
        'details' => [
            [
                'detail_shipping_category_id' => $detailShipPkg->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgCarton->id,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 30,
                'unit_price' => 6,
                'total_price' => 180,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $this->cartonLot->id,
            ],
        ],
    ]);
    $pkgShipRes->assertStatus(201);

    // Must deduct 30 ONCE (200 - 30 = 170, NOT 140!) and ZERO cellophane deducted!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(170.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
    expect(StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->where('source_type', 'DetailShipping')->count())->toBe(1);

    // B) Shipping frozen fish (500 kg, 25 cartons) from Fish Chamber -> deducts ONLY fish lot, NEVER re-deducts cartons or cellophane!
    $fishShipRes = $this->postJson('/api/shipping', [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'client_id' => $this->client->id,
        'direction' => 'export',
        'details' => [
            [
                'detail_shipping_category_id' => $detailShipFish->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 500,
                'unit_price' => 25,
                'total_price' => 12500,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 25,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $this->existingFishLot->id,
            ],
        ],
    ]);
    $fishShipRes->assertStatus(201);

    expect((float) $this->existingFishLot->fresh()->remaining_weight)->toBe(500.0);
    // Packaging warehouse completely untouched by fish shipping!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(170.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
});

// =========================================================================
// 7. CHARGE EXPLICIT PackageType STOCK-IN PROTECTION
// =========================================================================

test('charge explicit PackageType stock_in adds cleanly to packaging warehouse stock', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Achat Emballage']);
    $detailChargePkg = DetailChargeCategory::create([
        'name_fr' => 'Réception Cartons',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
        'allow_nbr_box' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
    ]);

    $res = $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $this->supplier->id,
        'reception_tracking_number' => ['REC-EMB-500'],
        'details' => [
            [
                'detail_charge_category_id' => $detailChargePkg->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgCarton->id,
                'nbr_box' => 150,
                'unit_price' => 6.2,
                'total_price' => 930,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);

    $res->assertStatus(201);

    $newPkgLot = WarehouseBalance::where('source_type', 'DetailCharge')
        ->where('warehouse_id', $this->pkgWarehouse->id)
        ->where('stockable_id', $this->pkgCarton->id)
        ->first();

    expect($newPkgLot)->not->toBeNull();
    expect((float) $newPkgLot->package_count)->toBe(150.0);
    expect((float) $newPkgLot->unit_price)->toBe(6.2);
    expect((int) $newPkgLot->package_type_id)->toBe($this->pkgCarton->id);
    expect((float) StockLotMovement::where('warehouse_balance_id', $newPkgLot->id)->sum('signed_packages'))->toBe(150.0);
});

// =========================================================================
// 8. PRODUCTION DOMAIN SERVICE PARITY (Manual Override + Ledger Reversal)
// =========================================================================

test('ProductionDomainService enforces manual override, strict auto gating, and reverses StockLotMovements cleanly', function () {
    $domain = app(ProductionDomainService::class);

    // Create draft production in MANUAL mode via domain service
    $created = $domain->createDraftProduction([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['AI-PROD-MANUAL-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'unit_price' => 20,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 7,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ], $this->user);

    /** @var Production $prod */
    $prod = $created['production'];
    expect($prod->secondary_packaging_mode)->toBe('manual');
    expect((float) $prod->total_secondary_packaging_cost)->toBe(42.0); // 7 * 6.0 (WarehouseBalance)
    expect((float) $prod->detailProductions->first()->secondary_packaging_cost)->toBe(0.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(193.0);

    // Update removing package_details -> switches cleanly to NONE mode with 0 cost & full stock reversal
    $updated = $domain->updateDraftProduction($prod, [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['AI-PROD-MANUAL-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'unit_price' => 20,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [],
    ], $this->user);

    $prodUpdated = $updated['production'];
    expect($prodUpdated->secondary_packaging_mode)->toBe('none');
    expect((float) $prodUpdated->total_secondary_packaging_cost)->toBe(0.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0); // restored!
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0); // untouched!

    // Update re-adding package_details (10 cartons) -> switches back to MANUAL mode, then cancel reverses cleanly!
    $reAdded = $domain->updateDraftProduction($prodUpdated, [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['AI-PROD-MANUAL-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 200,
                'unit_price' => 20,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ], $this->user);

    $prodReAdded = $reAdded['production'];
    expect($prodReAdded->secondary_packaging_mode)->toBe('manual');
    expect((float) $prodReAdded->total_secondary_packaging_cost)->toBe(60.0); // 10 * 6.0
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(190.0); // 200 - 10

    // Cancel production -> reverses DetailProductionPackage StockLotMovements cleanly!
    $domain->cancelDraftProduction($prodReAdded, $this->user, 'Test cancel');
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
});

// =========================================================================
// 9. MULTI-ARTICLE USER "ADD PACKAGING ARTICLE" + WAREHOUSE-SPECIFIC PRICING + UPDATE/DELETE REVERSAL
// =========================================================================

test('multi-article Add Packaging Article prices each PackageType from its own packaging warehouse balance, deducts stock, and reverses cleanly on update and delete', function () {
    $ledger = app(StockLotLedgerService::class);

    // Second packaging warehouse with distinct unit price for Cellophane (12.5 vs 10.0 in primary warehouse)
    $secondaryPkgWarehouse = Warehouse::create([
        'name' => 'Magasin Emballage Annexe',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => false,
    ]);

    $celloLotWh2 = $ledger->recordEntry([
        'warehouse_id' => $secondaryPkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCellophane->id,
        'entry_bon' => 'BON-CELLO-WH2-01',
        'movement_date' => now()->subDays(2)->format('Y-m-d'),
        'package_count' => 60,
        'unit_price' => 12.5,
        'total_price' => 750.0,
    ], $this->user)['lot'];

    // Third packaging article priced strictly via total_price / package_count (unit_price = 0 => 300 / 40 = 7.5 MAD)
    $pkgStrap = PackageType::create([
        'name_fr' => 'Feuillard Strapex',
        'name_en' => 'Strapex Roll',
        'name_es' => 'Fleje Strapex',
        'size' => 1,
        'type_emballage' => 'Strapex',
    ]);

    $strapLot = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $pkgStrap->id,
        'entry_bon' => 'BON-STRAP-01',
        'movement_date' => now()->subDays(2)->format('Y-m-d'),
        'package_count' => 40,
        'unit_price' => 0,
        'total_price' => 300.0,
    ], $this->user)['lot'];

    $basePayload = [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $this->prodCatManualEnabled->id,
        'production_tracking_number' => ['PROD-MULTI-PKG-01'],
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoDisabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 600,
                'unit_price' => 22,
                'total_price' => 13200,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 30,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ];

    // 1) CREATE with 3 distinct packaging articles:
    // - Carton 20KG: 20 * 1 = 20 pcs from pkgWarehouse @ 6.0 = 120.0 MAD
    // - Cellophane:  10 * 0.5 = 5 pcs from secondaryPkgWarehouse @ 12.5 = 62.5 MAD (prefers row warehouse_id!)
    // - Strapex:     4 * 1 = 4 pcs with warehouse_id=null -> fallback to active packaging warehouse @ (300/40 = 7.5) = 30.0 MAD
    // Total expected cost = 120.0 + 62.5 + 30.0 = 212.5 MAD
    $createRes = $this->postJson('/api/productions', array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 20,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
                'notes' => 'Master cartons',
            ],
            [
                'package_type_id' => $this->pkgCellophane->id,
                'nbr_box' => 10,
                'multiplier' => 0.5,
                'warehouse_id' => $secondaryPkgWarehouse->id,
                'notes' => 'Wrapping film WH2',
            ],
            [
                'package_type_id' => $pkgStrap->id,
                'nbr_box' => 4,
                'multiplier' => 1,
                'warehouse_id' => null,
                'notes' => 'Strapex fallback warehouse',
            ],
        ],
    ]));

    $createRes->assertStatus(201);
    $prodId = $createRes->json('production.id');

    expect($createRes->json('production.secondary_packaging_mode'))->toBe('manual');
    expect((float) $createRes->json('production.total_packaging_consumed'))->toBe(29.0); // 20 + 5 + 4
    expect((float) $createRes->json('production.total_secondary_packaging_cost'))->toBe(212.5);

    $breakdown = $createRes->json('production.secondary_packaging_breakdown');
    expect($breakdown['mode'])->toBe('manual');
    expect((float) $breakdown['nbr_box'])->toBe(34.0); // 20 + 10 + 4
    expect((float) $breakdown['consumed_quantity'])->toBe(29.0);
    expect((float) $breakdown['total_cost'])->toBe(212.5);
    expect($breakdown['components'])->toHaveCount(3);

    $componentsByKey = collect($breakdown['components'])->keyBy('key');

    expect($componentsByKey->get('pkg_' . $this->pkgCarton->id))->toMatchArray([
        'key' => 'pkg_' . $this->pkgCarton->id,
        'unit' => 'pcs',
        'is_custom' => true,
        'package_type_id' => $this->pkgCarton->id,
    ]);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCarton->id)['qte'])->toBe(20.0);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCarton->id)['unit_price'])->toBe(6.0);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCarton->id)['total_cost'])->toBe(120.0);

    expect($componentsByKey->get('pkg_' . $this->pkgCellophane->id))->toMatchArray([
        'key' => 'pkg_' . $this->pkgCellophane->id,
        'unit' => 'pcs',
        'is_custom' => true,
        'package_type_id' => $this->pkgCellophane->id,
    ]);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCellophane->id)['qte'])->toBe(5.0);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCellophane->id)['unit_price'])->toBe(12.5);
    expect((float) $componentsByKey->get('pkg_' . $this->pkgCellophane->id)['total_cost'])->toBe(62.5);

    expect($componentsByKey->get('pkg_' . $pkgStrap->id))->toMatchArray([
        'key' => 'pkg_' . $pkgStrap->id,
        'unit' => 'pcs',
        'is_custom' => true,
        'package_type_id' => $pkgStrap->id,
    ]);
    expect((float) $componentsByKey->get('pkg_' . $pkgStrap->id)['qte'])->toBe(4.0);
    expect((float) $componentsByKey->get('pkg_' . $pkgStrap->id)['unit_price'])->toBe(7.5);
    expect((float) $componentsByKey->get('pkg_' . $pkgStrap->id)['total_cost'])->toBe(30.0);

    // Exact stock-out deduction per warehouse/lot (primary cellophane lot untouched since WH2 was chosen!)
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(180.0); // 200 - 20
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0); // untouched!
    expect((float) StockLotMovement::where('warehouse_balance_id', $celloLotWh2->id)->sum('signed_packages'))->toBe(55.0); // 60 - 5
    expect((float) StockLotMovement::where('warehouse_balance_id', $strapLot->id)->sum('signed_packages'))->toBe(36.0); // 40 - 4

    // 2) UPDATE: adjust Carton to 15, move Cellophane to primary warehouse (8 pcs @ 10.0), remove Strapex
    // Expected total = 15 * 6.0 (90.0) + 8 * 10.0 (80.0) = 170.0 MAD
    $updateRes = $this->putJson("/api/productions/{$prodId}", array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 15,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
            [
                'package_type_id' => $this->pkgCellophane->id,
                'nbr_box' => 8,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ]));

    $updateRes->assertStatus(200);
    expect((float) $updateRes->json('production.total_packaging_consumed'))->toBe(23.0); // 15 + 8
    expect((float) $updateRes->json('production.total_secondary_packaging_cost'))->toBe(170.0); // 90 + 80
    expect($updateRes->json('production.secondary_packaging_breakdown.components'))->toHaveCount(2);

    // Clean reversal + re-deduction across all 4 lots
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(185.0); // 200 - 15
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(92.0); // 100 - 8
    expect((float) StockLotMovement::where('warehouse_balance_id', $celloLotWh2->id)->sum('signed_packages'))->toBe(60.0); // restored!
    expect((float) StockLotMovement::where('warehouse_balance_id', $strapLot->id)->sum('signed_packages'))->toBe(40.0); // restored!

    // 3) DELETE: reverses every DetailProductionPackage movement cleanly back to original balances
    $deleteRes = $this->deleteJson('/api/productions', ['ids' => [$prodId]]);
    $deleteRes->assertStatus(200);

    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cartonLot->id)->sum('signed_packages'))->toBe(200.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $this->cellophaneLot->id)->sum('signed_packages'))->toBe(100.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $celloLotWh2->id)->sum('signed_packages'))->toBe(60.0);
    expect((float) StockLotMovement::where('warehouse_balance_id', $strapLot->id)->sum('signed_packages'))->toBe(40.0);
});

// =========================================================================
// 10. JUPITER DASHBOARD SECONDARY PACKAGING STATS (ZERO LEGACY SEEDING + SORTING)
// =========================================================================

test('jupiter dashboard secondary packaging stats omits zeroed legacy components and returns only active articles sorted by total_cost DESC, qte DESC', function () {
    $today = now()->format('Y-m-d');

    // A) Empty range: must return [] for components/items (NO 6 zeroed legacy rows) while preserving all top-level keys
    $emptyRes = $this->getJson("/api/jupiter-dashboard/chart-data?start={$today}&end={$today}&periodicity=daily");
    $emptyRes->assertOk();

    $emptyStats = $emptyRes->json('statistics.secondary_packaging');
    expect($emptyStats)->toHaveKeys([
        'components',
        'items',
        'grand_total',
        'total_cost',
        'total_boxes',
        'productions_count',
        'manual_count',
        'auto_count',
        'manual_total_cost',
        'auto_total_cost',
    ]);
    expect($emptyStats['components'])->toBe([]);
    expect($emptyStats['items'])->toBe([]);
    expect((float) $emptyStats['grand_total'])->toBe(0.0);
    expect((float) $emptyStats['total_cost'])->toBe(0.0);

    // B1) Also create a production WITHOUT detail_production_packages (even with allow_secondary_packaging=true & legacy config)
    //     to prove Jupiter Dashboard reflects ONLY user-entered detail_production_packages!
    $this->postJson('/api/productions', [
        'date' => $today,
        'production_category_id' => $this->prodCatManualEnabled->id,
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoEnabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 400,
                'unit_price' => 20,
                'total_price' => 8000,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 20,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(201);

    // B2) Create a manual production with 3 packaging articles:
    // - Cellophane: 15 pcs @ 10.0 = 150.0 MAD (highest cost -> #1)
    // - Carton:     10 pcs @ 6.0  = 60.0 MAD  (tied cost with Tape? No, let's test tie-breaker on qte!)
    //   Let's make Carton 9 pcs @ 6.0 = 54.0 MAD and Tape 12 pcs @ 4.5 = 54.0 MAD (same total_cost=54.0, Tape qte=12 > Carton qte=9 -> Tape #2, Carton #3!)
    $this->postJson('/api/productions', [
        'date' => $today,
        'production_category_id' => $this->prodCatManualEnabled->id,
        'details' => [
            [
                'detail_production_category_id' => $this->detailCatAutoDisabled->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->frozenFish->id,
                'weight' => 400,
                'unit_price' => 20,
                'total_price' => 8000,
                'warehouse_id' => $this->fishChamber->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 9,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
            [
                'package_type_id' => $this->pkgCellophane->id,
                'nbr_box' => 15,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
            [
                'package_type_id' => $this->pkgRawTape->id,
                'nbr_box' => 12,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ])->assertStatus(201);

    $res = $this->getJson("/api/jupiter-dashboard/chart-data?start={$today}&end={$today}&periodicity=daily");
    $res->assertOk();

    $stats = $res->json('statistics.secondary_packaging');
    expect((float) $stats['grand_total'])->toBe(258.0); // 150 + 54 + 54
    expect((float) $stats['total_cost'])->toBe(258.0);
    expect((float) $stats['manual_total_cost'])->toBe(258.0);
    expect((float) $stats['auto_total_cost'])->toBe(0.0);
    expect((int) $stats['productions_count'])->toBe(1);
    expect((int) $stats['manual_count'])->toBe(1);
    expect((int) $stats['auto_count'])->toBe(0);
    expect((float) $stats['total_boxes'])->toBe(36.0); // 9 + 15 + 12

    $components = $stats['components'];
    expect($components)->toHaveCount(3);
    expect($stats['items'])->toBe($components);

    // Verify sort order: total_cost DESC, then qte DESC
    expect($components[0]['key'])->toBe('pkg_' . $this->pkgCellophane->id);
    expect((float) $components[0]['total_cost'])->toBe(150.0);
    expect((float) $components[0]['qte'])->toBe(15.0);

    expect($components[1]['key'])->toBe('pkg_' . $this->pkgRawTape->id);
    expect((float) $components[1]['total_cost'])->toBe(54.0);
    expect((float) $components[1]['qte'])->toBe(12.0);

    expect($components[2]['key'])->toBe('pkg_' . $this->pkgCarton->id);
    expect((float) $components[2]['total_cost'])->toBe(54.0);
    expect((float) $components[2]['qte'])->toBe(9.0);
});
