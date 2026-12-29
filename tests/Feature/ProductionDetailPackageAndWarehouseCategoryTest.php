<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\StockLotMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseCategory;
use App\Services\Ai\ImageExtraction\ImageExtractionSchemaRegistry;
use App\Services\Charges\ChargesDomainService;
use App\Services\Production\ProductionDomainService;
use App\Services\Shippings\ShippingsDomainService;
use App\Services\Stock\StockLotLedgerService;
use App\Support\DetailStockRegimeValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->supplier = Supplier::create(['name' => 'Supplier Alpha']);
    $this->client = Client::create(['name' => 'Client Alpha']);

    $this->whCatA = WarehouseCategory::create(['name' => 'Cold Chambers A']);
    $this->whCatB = WarehouseCategory::create(['name' => 'Cold Chambers B']);
    $this->whCatC = WarehouseCategory::create(['name' => 'Cold Chambers C']);

    $this->whA = Warehouse::create([
        'name' => 'Chamber A1',
        'warehouse_category_id' => $this->whCatA->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $this->whB = Warehouse::create([
        'name' => 'Chamber B1',
        'warehouse_category_id' => $this->whCatB->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $this->whC = Warehouse::create([
        'name' => 'Chamber C1',
        'warehouse_category_id' => $this->whCatC->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $this->whUncategorized = Warehouse::create([
        'name' => 'Chamber Uncategorized',
        'warehouse_category_id' => null,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $this->thirdPartyWarehouse = Warehouse::create([
        'name' => 'Client Chamber Alpha',
        'warehouse_category_id' => $this->whCatB->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'third_party',
        'client_id' => $this->client->id,
    ]);

    $this->pkgWarehouse = Warehouse::create([
        'name' => 'Packaging Store',
        'warehouse_category_id' => $this->whCatA->id,
        'warehouse_type' => 'PackageType',
        'stock_type' => 'company',
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    $this->cartonSourceOnlyWarehouse = Warehouse::create([
        'name' => 'Carton Source Store',
        'warehouse_category_id' => $this->whCatA->id,
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
        'is_carton_source' => true,
    ]);

    $this->thirdPartyPackagingWarehouse = Warehouse::create([
        'name' => 'Client Packaging Store',
        'warehouse_category_id' => $this->whCatB->id,
        'warehouse_type' => 'PackageType',
        'stock_type' => 'third_party',
        'is_carton_source' => false,
        'client_id' => $this->client->id,
    ]);

    $this->spareWarehouse = Warehouse::create([
        'name' => 'Spare Parts Store',
        'warehouse_category_id' => $this->whCatA->id,
        'stock_type' => 'spare_parts',
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->fishType = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'SARDINE FROZEN',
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

    $this->pkgPolybag = PackageType::create([
        'name_fr' => 'Sachet Plastique',
        'name_en' => 'Plastic Bag',
        'name_es' => 'Bolsa Plastica',
        'size' => 0,
        'type_emballage' => 'Sachet',
    ]);
});

// =========================================================================
// FEATURE A: ProductionCategory enable_detail_package & Auth Bootstrap
// =========================================================================

test('production category CRUD persists enable_detail_package and broadcasts ModelChanged', function () {
    Event::fake([ModelChanged::class]);

    $createRes = $this->postJson('/api/production-categories', [
        'name' => 'Freezing With Packaging',
        'name_fr' => 'Congelation Emballage',
        'name_en' => 'Freezing Packaging',
        'enable_detail_package' => true,
    ]);

    $createRes->assertStatus(201);
    $catId = $createRes->json('production_category.id');
    expect($createRes->json('production_category.enable_detail_package'))->toBeTrue();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event) use ($catId) {
        return $event->model === 'ProductionCategory'
            && $event->action === 'created'
            && $event->recordId === $catId
            && ($event->recordData['enable_detail_package'] ?? null) === true;
    });

    $updateRes = $this->putJson("/api/production-categories/{$catId}", [
        'name' => 'Freezing No Packaging',
        'enable_detail_package' => false,
    ]);

    $updateRes->assertStatus(200);
    expect($updateRes->json('production_category.enable_detail_package'))->toBeFalse();
    expect(ProductionCategory::find($catId)->enable_detail_package)->toBeFalse();

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event) use ($catId) {
        return $event->model === 'ProductionCategory'
            && $event->action === 'updated'
            && $event->recordId === $catId
            && ($event->recordData['enable_detail_package'] ?? null) === false;
    });
});

test('auth bootstrap /api/me eager-loads package_types components and parent_links', function () {
    PackageTypeComponent::create([
        'package_type_id' => $this->pkgCarton->id,
        'target_package_type_id' => $this->pkgPolybag->id,
        'multiplier' => 2.5,
    ]);

    $res = $this->getJson('/api/me');
    $res->assertStatus(200);

    $packageTypes = collect($res->json('package_types'));
    $carton = $packageTypes->firstWhere('id', $this->pkgCarton->id);
    $polybag = $packageTypes->firstWhere('id', $this->pkgPolybag->id);

    expect($carton)->not->toBeNull();
    expect($carton['components'])->toHaveCount(1);
    expect((float) $carton['components'][0]['multiplier'])->toBe(2.5);
    expect($carton['components'][0]['target_package_type']['id'])->toBe($this->pkgPolybag->id);

    expect($polybag)->not->toBeNull();
    expect($polybag['parent_links'])->toHaveCount(1);
    expect($polybag['parent_links'][0]['package_type']['id'])->toBe($this->pkgCarton->id);
});

// =========================================================================
// FEATURE A: Production Detail Package CRUD, Isolation, GraphQL & Stock Ledger
// =========================================================================

test('production create, show, index, update, and GraphQL persist detail_production_packages and isolate totals', function () {
    $prodCat = ProductionCategory::create([
        'name' => 'Frozen With Pkg',
        'enable_detail_package' => true,
    ]);
    $detailCat = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
    ]);

    $payload = [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'supplier_id' => $this->supplier->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 500,
                'unit_price' => 10,
                'total_price' => 5000,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 25,
                // default multiplier = 1
                'notes' => 'Master cartons',
            ],
            [
                'package_type_id' => $this->pkgPolybag->id,
                'nbr_box' => 10,
                'multiplier' => 2.5,
                'warehouse_id' => $this->pkgWarehouse->id,
                'notes' => 'Inner liners',
            ],
        ],
    ];

    // Create without pre-seeded carton balances -> must succeed (best-effort stock deduction)
    $createRes = $this->postJson('/api/productions', $payload);
    $createRes->assertStatus(201);

    $prodId = $createRes->json('production.id');
    expect((float) $createRes->json('production.total_weight'))->toBe(500.0);
    expect((float) $createRes->json('production.total_price'))->toBe(5000.0);
    expect((float) $createRes->json('production.total_packaging_consumed'))->toBe(50.0); // 25*1 + 10*2.5

    $pkgs = $createRes->json('production.detail_production_packages');
    expect($pkgs)->toHaveCount(2);
    expect((float) $pkgs[0]['nbr_box'])->toBe(25.0);
    expect((float) $pkgs[0]['multiplier'])->toBe(1.0);
    expect((float) $pkgs[0]['consumed_quantity'])->toBe(25.0);
    expect($pkgs[0]['package_type']['id'])->toBe($this->pkgCarton->id);
    expect((float) $pkgs[1]['consumed_quantity'])->toBe(25.0);
    expect($pkgs[1]['warehouse']['id'])->toBe($this->pkgWarehouse->id);

    // Show endpoint
    $showRes = $this->getJson("/api/productions/{$prodId}");
    $showRes->assertStatus(200);
    expect($showRes->json('production.detail_production_packages'))->toHaveCount(2);
    expect((float) $showRes->json('production.total_packaging_consumed'))->toBe(50.0);

    // Index endpoint
    $indexRes = $this->getJson('/api/productions?all=1');
    $indexRes->assertStatus(200);
    $listed = collect($indexRes->json('productions'))->firstWhere('id', $prodId);
    expect($listed)->not->toBeNull();
    expect($listed['detail_production_packages'])->toHaveCount(2);
    expect((float) $listed['total_packaging_consumed'])->toBe(50.0);

    // GraphQL query (including extended PackageType size & type_emballage + DetailProductionCategory allowed_stock_regimes)
    $gqlQuery = <<<'GQL'
query($id: ID!) {
    production(id: $id) {
        id
        total_weight
        total_price
        total_packaging_consumed
        production_category {
            id
            enable_detail_package
        }
        detail_productions {
            id
            detail_production_category {
                id
                allowed_stock_regimes
            }
        }
        detail_production_packages {
            id
            production_id
            package_type_id
            nbr_box
            multiplier
            consumed_quantity
            warehouse_id
            notes
            package_type {
                id
                name
                name_fr
                name_en
                name_es
                size
                type_emballage
            }
            warehouse {
                id
                name
            }
        }
    }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gqlQuery,
        'variables' => ['id' => (string) $prodId],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.production.production_category.enable_detail_package'))->toBeTrue();
    expect((float) $gqlRes->json('data.production.total_packaging_consumed'))->toBe(50.0);
    expect($gqlRes->json('data.production.detail_production_packages'))->toHaveCount(2);
    expect($gqlRes->json('data.production.detail_production_packages.0.package_type.type_emballage'))->toBe('Carton');
    expect((float) $gqlRes->json('data.production.detail_production_packages.0.package_type.size'))->toBe(20.0);

    // Update package_details -> recalculates cleanly
    $payload['package_details'] = [
        [
            'package_type_id' => $this->pkgCarton->id,
            'nbr_box' => 40,
            'multiplier' => 1.5,
            'notes' => 'Updated count',
        ],
    ];
    $updateRes = $this->putJson("/api/productions/{$prodId}", $payload);
    $updateRes->assertStatus(200);
    expect((float) $updateRes->json('production.total_packaging_consumed'))->toBe(60.0);
    expect($updateRes->json('production.detail_production_packages'))->toHaveCount(1);
    expect((float) $updateRes->json('production.total_weight'))->toBe(500.0);
});

test('production ignores package_details and zeroes total_packaging_consumed when enable_detail_package is false', function () {
    $prodCat = ProductionCategory::create([
        'name' => 'Frozen Without Pkg',
        'enable_detail_package' => false,
    ]);
    $detailCat = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_price' => true,
    ]);

    $res = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 200,
                'unit_price' => 15,
                'total_price' => 3000,
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 30,
                'multiplier' => 2,
            ],
        ],
    ]);

    $res->assertStatus(201);
    expect((float) $res->json('production.total_packaging_consumed'))->toBe(0.0);
    expect($res->json('production.detail_production_packages'))->toBe([]);
    expect(DetailProductionPackage::where('production_id', $res->json('production.id'))->count())->toBe(0);
});

test('production rejects non-packaging or spare-parts warehouse on package_details', function () {
    $prodCat = ProductionCategory::create([
        'name' => 'Frozen With Pkg',
        'enable_detail_package' => true,
    ]);
    $detailCat = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
    ]);

    $basePayload = [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
            ],
        ],
    ];

    // Spare parts warehouse rejected
    $resSpare = $this->postJson('/api/productions', array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 5,
                'warehouse_id' => $this->spareWarehouse->id,
            ],
        ],
    ]));
    $resSpare->assertStatus(422)->assertJsonValidationErrors(['package_details.0.warehouse_id']);

    // Fish-only chamber (not PackageType and not is_carton_source) rejected
    $resFishWh = $this->postJson('/api/productions', array_merge($basePayload, [
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 5,
                'warehouse_id' => $this->whA->id,
            ],
        ],
    ]));
    $resFishWh->assertStatus(422)->assertJsonValidationErrors(['package_details.0.warehouse_id']);
});

test('detail_production_packages deducts packaging stock cleanly without double-deduction and reverses on update & delete', function () {
    $ledger = app(StockLotLedgerService::class);
    $entry = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->pkgCarton->id,
        'entry_bon' => 'BON-PKG-100',
        'movement_date' => now()->format('Y-m-d'),
        'package_count' => 100,
        'unit_price' => 5,
        'total_price' => 500,
    ], $this->user);

    $lotId = $entry['lot']->id;

    $prodCat = ProductionCategory::create([
        'name' => 'Frozen With Pkg Ledger',
        'enable_detail_package' => true,
    ]);
    $detailCat = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
        'allow_weight' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
    ]);

    // Note: detail_productions ALSO has package_type_id + nbr_box=10,
    // while explicit package_details has nbr_box=12 -> MUST deduct ONLY 12 (NOT 22)!
    $payload = [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 200,
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $this->pkgCarton->id,
                'nbr_box' => 12,
                'multiplier' => 1,
                'warehouse_id' => $this->pkgWarehouse->id,
            ],
        ],
    ];

    $createRes = $this->postJson('/api/productions', $payload);
    $createRes->assertStatus(201);
    $prodId = $createRes->json('production.id');

    $remainingAfterCreate = (float) StockLotMovement::where('warehouse_balance_id', $lotId)->sum('signed_packages');
    expect($remainingAfterCreate)->toBe(88.0); // 100 - 12 (no double-deduction of 10!)
    expect(StockLotMovement::where('source_type', 'DetailProduction')->where('warehouse_balance_id', $lotId)->count())->toBe(0);
    expect(StockLotMovement::where('source_type', 'DetailProductionPackage')->where('warehouse_balance_id', $lotId)->count())->toBe(1);

    // Update: change nbr_box from 12 to 20 -> reverses 12, deducts 20 => remaining 80
    $payload['package_details'][0]['nbr_box'] = 20;
    $updateRes = $this->putJson("/api/productions/{$prodId}", $payload);
    $updateRes->assertStatus(200);
    expect((float) $updateRes->json('production.total_packaging_consumed'))->toBe(20.0);

    $remainingAfterUpdate = (float) StockLotMovement::where('warehouse_balance_id', $lotId)->sum('signed_packages');
    expect($remainingAfterUpdate)->toBe(80.0);

    // Delete: reverses 20 => remaining restored to 100
    $deleteRes = $this->deleteJson('/api/productions', ['ids' => [$prodId]]);
    $deleteRes->assertStatus(200);

    $remainingAfterDelete = (float) StockLotMovement::where('warehouse_balance_id', $lotId)->sum('signed_packages');
    expect($remainingAfterDelete)->toBe(100.0);
});

// =========================================================================
// FEATURE B: DetailStockRegimeValidator 3-Regime Contract & Normalization
// =========================================================================

test('DetailStockRegimeValidator resolves mutually exclusive warehouse regimes and normalizes allowed regimes', function () {
    expect(DetailStockRegimeValidator::ALLOWED_REGIMES)->toBe(['company', 'third_party', 'packaging']);

    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->whA))->toBe('company');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->thirdPartyWarehouse))->toBe('third_party');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->pkgWarehouse))->toBe('packaging');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->cartonSourceOnlyWarehouse))->toBe('packaging');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->thirdPartyPackagingWarehouse))->toBe('packaging');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime($this->spareWarehouse))->toBe('spare_parts');

    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->pkgWarehouse))->toBeTrue();
    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->cartonSourceOnlyWarehouse))->toBeTrue();
    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->thirdPartyPackagingWarehouse))->toBeTrue();
    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->whA))->toBeFalse();
    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->thirdPartyWarehouse))->toBeFalse();
    expect(DetailStockRegimeValidator::isPackagingWarehouse($this->spareWarehouse))->toBeFalse();

    // Array metadata compatibility (StockLotLedgerService / WarehouseValuationService)
    expect(DetailStockRegimeValidator::resolveWarehouseRegime([
        'stock_type' => 'company',
        'warehouse_type' => 'PackageType',
        'is_carton_source' => false,
    ]))->toBe('packaging');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime([
        'stock_type' => 'third_party',
        'warehouse_type' => 'FishType',
        'is_carton_source' => false,
    ]))->toBe('third_party');
    expect(DetailStockRegimeValidator::resolveWarehouseRegime([
        'stock_type' => 'spare_parts',
        'warehouse_type' => 'PackageType',
        'is_carton_source' => true,
    ]))->toBe('spare_parts');

    // Normalization helper
    expect(DetailStockRegimeValidator::normalizeAllowedRegimes(null, true))->toBeNull();
    expect(DetailStockRegimeValidator::normalizeAllowedRegimes([], true))->toBeNull();
    expect(DetailStockRegimeValidator::normalizeAllowedRegimes(['company', 'packaging'], false))->toBeNull();
    expect(DetailStockRegimeValidator::normalizeAllowedRegimes(['spare_parts', 'unknown'], true))->toBeNull();
    expect(DetailStockRegimeValidator::normalizeAllowedRegimes(['COMPANY', 'third_party', 'company', 'packaging'], true))
        ->toBe(['company', 'third_party', 'packaging']);
});

// =========================================================================
// FEATURE B: Detail Category CRUD with allowed_stock_regimes
// =========================================================================

test('detail charge, production, and shipping category CRUD validates and normalizes allowed_stock_regimes', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Reception Cat']);
    $prodCat = ProductionCategory::create(['name' => 'Production Cat']);
    $shipCat = ShippingCategory::create(['name' => 'Shipping Cat']);

    $cases = [
        [
            'endpoint' => '/api/detail-charge-categories',
            'json_key' => 'detail_charge_category',
            'parent_fk' => 'charge_category_id',
            'parent_id' => $chargeCat->id,
            'model_name' => 'DetailChargeCategory',
        ],
        [
            'endpoint' => '/api/detail-production-categories',
            'json_key' => 'detail_production_category',
            'parent_fk' => 'production_category_id',
            'parent_id' => $prodCat->id,
            'model_name' => 'DetailProductionCategory',
        ],
        [
            'endpoint' => '/api/detail-shipping-categories',
            'json_key' => 'detail_shipping_category',
            'parent_fk' => 'shipping_category_id',
            'parent_id' => $shipCat->id,
            'model_name' => 'DetailShippingCategory',
        ],
    ];

    foreach ($cases as $c) {
        Event::fake([ModelChanged::class]);

        // 1. Valid regimes with allow_warehouse = true
        $resCreate = $this->postJson($c['endpoint'], [
            'name_fr' => 'Cat With Regime Filter',
            'article_type' => 'FishType',
            'allow_warehouse' => true,
            'warehouse_operation' => 'stock_in',
            'allowed_stock_regimes' => ['company', 'third_party'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resCreate->assertStatus(201);
        $id = $resCreate->json("{$c['json_key']}.id");
        expect($resCreate->json("{$c['json_key']}.allowed_stock_regimes"))
            ->toBe(['company', 'third_party']);

        Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($c, $id) {
            return $ev->model === $c['model_name']
                && $ev->action === 'created'
                && $ev->recordId === $id
                && ($ev->recordData['allowed_stock_regimes'] ?? null) === ['company', 'third_party'];
        });

        // 2. Single packaging regime persists cleanly
        $resPkg = $this->putJson("{$c['endpoint']}/{$id}", [
            'name_fr' => 'Cat Packaging Only',
            'article_type' => 'PackageType',
            'allow_warehouse' => true,
            'warehouse_operation' => 'stock_out',
            'allowed_stock_regimes' => ['packaging'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resPkg->assertStatus(200);
        expect($resPkg->json("{$c['json_key']}.allowed_stock_regimes"))->toBe(['packaging']);

        // 3. Empty array clears to null (unrestricted)
        $resEmpty = $this->putJson("{$c['endpoint']}/{$id}", [
            'name_fr' => 'Cat Unrestricted',
            'article_type' => 'FishType',
            'allow_warehouse' => true,
            'warehouse_operation' => 'stock_in',
            'allowed_stock_regimes' => [],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resEmpty->assertStatus(200);
        expect($resEmpty->json("{$c['json_key']}.allowed_stock_regimes"))->toBeNull();

        // 4. allow_warehouse = false clears allowed_stock_regimes to null even if regimes supplied
        $resOff = $this->putJson("{$c['endpoint']}/{$id}", [
            'name_fr' => 'Cat Wh Disabled',
            'article_type' => 'FishType',
            'allow_warehouse' => false,
            'allowed_stock_regimes' => ['company'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resOff->assertStatus(200);
        expect($resOff->json("{$c['json_key']}.allowed_stock_regimes"))->toBeNull();

        // 5. spare_parts is strictly rejected (422)
        $resSpare = $this->postJson($c['endpoint'], [
            'name_fr' => 'Spare Parts Not Allowed',
            'article_type' => 'FishType',
            'allow_warehouse' => true,
            'allowed_stock_regimes' => ['spare_parts'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resSpare->assertStatus(422)->assertJsonValidationErrors(['allowed_stock_regimes.0']);

        // 6. Unknown regime rejected (422)
        $resUnknown = $this->postJson($c['endpoint'], [
            'name_fr' => 'Unknown Regime',
            'article_type' => 'FishType',
            'allow_warehouse' => true,
            'allowed_stock_regimes' => ['custom_regime'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resUnknown->assertStatus(422)->assertJsonValidationErrors(['allowed_stock_regimes.0']);

        // 7. Duplicate regimes rejected (422)
        $resDup = $this->postJson($c['endpoint'], [
            'name_fr' => 'Duplicate Regimes',
            'article_type' => 'FishType',
            'allow_warehouse' => true,
            'allowed_stock_regimes' => ['company', 'company'],
            $c['parent_fk'] => $c['parent_id'],
        ]);
        $resDup->assertStatus(422);

        // 8. Destroy succeeds and broadcasts integer id
        $resDel = $this->deleteJson("{$c['endpoint']}/{$id}");
        $resDel->assertStatus(200);
    }
});

// =========================================================================
// FEATURE B: Charge, Production, Shipping Validation + Grandfathering
// =========================================================================

test('charge create/update enforces allowed_stock_regimes across company/third_party/packaging and grandfathers historical pairs', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Reception Cat']);
    $companyOnlyCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Société',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['company'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $packagingOnlyCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Seulement',
        'article_type' => 'PackageType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['packaging'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $thirdPartyOnlyCat = DetailChargeCategory::create([
        'name_fr' => 'Sous-Traitance Tiers',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['third_party'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $unrestrictedDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Libre',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => null,
        'charge_category_id' => $chargeCat->id,
    ]);

    // company-only rejects third_party warehouse -> 422
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // company-only rejects packaging warehouse (even though stock_type='company') -> 422
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // company-only rejects carton-source-only warehouse -> 422
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'warehouse_id' => $this->cartonSourceOnlyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // packaging-only rejects regular company fish warehouse -> 422
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $packagingOnlyCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgCarton->id,
                'nbr_box' => 20,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // packaging-only accepts pkgWarehouse & thirdPartyPackagingWarehouse -> 201
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $packagingOnlyCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgCarton->id,
                'nbr_box' => 20,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
            [
                'detail_charge_category_id' => $packagingOnlyCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgPolybag->id,
                'nbr_box' => 15,
                'warehouse_id' => $this->thirdPartyPackagingWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(201);

    // third_party-only rejects company warehouse -> 422
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $thirdPartyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // third_party-only accepts thirdPartyWarehouse -> 201
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $thirdPartyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(201);

    // Unrestricted category accepts all merchandise regimes (company, third_party, packaging) -> 201
    $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [
            [
                'detail_charge_category_id' => $unrestrictedDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 50,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
            [
                'detail_charge_category_id' => $unrestrictedDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 50,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
            [
                'detail_charge_category_id' => $unrestrictedDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 50,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(201);

    // Allowed company warehouse -> 201
    $createdRes = $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'reception_tracking_number' => ['REC-REGIME-1'],
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 100,
                'unit_price' => 10,
                'total_price' => 1000,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);
    $createdRes->assertStatus(201);
    $chargeId = $createdRes->json('charge.id');

    // Admin changes allowed regimes to ['third_party'] ONLY
    $companyOnlyCat->update(['allowed_stock_regimes' => ['third_party']]);

    // Grandfathering: editing weight/price while keeping historical (companyOnlyCat, whA) -> 200
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'reception_tracking_number' => ['REC-REGIME-1'],
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 150,
                'unit_price' => 12,
                'total_price' => 1800,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(200);

    // Changing warehouse to disallowed pkgWarehouse (not historical & not third_party) -> 422
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'reception_tracking_number' => ['REC-REGIME-1'],
        'details' => [
            [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 150,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // BulkRecordUpdateService: add_line with disallowed packaging warehouse -> 422
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$chargeId],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_charge_category_id' => $companyOnlyCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 50,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.warehouse_id']);

    // BulkRecordUpdateService: update_matching changing warehouse to disallowed whB (company, not grandfathered) -> 422
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$chargeId],
        'detail_operations' => [
            'mode' => 'update_matching',
            'updates' => [
                'warehouse_id' => $this->whB->id,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.warehouse_id']);

    // BulkRecordUpdateService: update_matching changing unit_price on grandfathered row (whA) -> 200
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$chargeId],
        'detail_operations' => [
            'mode' => 'update_matching',
            'updates' => [
                'unit_price' => 14,
            ],
        ],
    ])->assertStatus(200);
});

test('production create/update enforces allowed_stock_regimes and grandfathers historical pairs on update', function () {
    $prodCat = ProductionCategory::create(['name' => 'Prod Regime Filter']);
    $detailCat = DetailProductionCategory::create([
        'name_fr' => 'Congelé Société',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['company'],
        'production_category_id' => $prodCat->id,
    ]);
    $pkgDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Emballage Prod',
        'article_type' => 'PackageType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['packaging'],
        'production_category_id' => $prodCat->id,
    ]);

    // Disallowed third_party -> 422
    $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 300,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Disallowed packaging on company-only -> 422
    $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 300,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Disallowed company fish warehouse on packaging-only -> 422
    $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [
            [
                'detail_production_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->pkgCarton->id,
                'nbr_box' => 10,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Allowed company warehouse -> 201
    $createdRes = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PROD-REGIME-1'],
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 300,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);
    $createdRes->assertStatus(201);
    $prodId = $createdRes->json('production.id');

    // Restrict to third_party only
    $detailCat->update(['allowed_stock_regimes' => ['third_party']]);

    // Grandfathering update keeps whA -> 200
    $this->putJson("/api/productions/{$prodId}", [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PROD-REGIME-1'],
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 350,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(200);

    // Changing to disallowed whC (company, not grandfathered) -> 422
    $this->putJson("/api/productions/{$prodId}", [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PROD-REGIME-1'],
        'details' => [
            [
                'detail_production_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 350,
                'warehouse_id' => $this->whC->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);
});

test('shipping create/update enforces allowed_stock_regimes and grandfathers historical pairs on update', function () {
    $shipCat = ShippingCategory::create(['name' => 'Ship Regime Filter']);
    $detailCat = DetailShippingCategory::create([
        'name_fr' => 'Expédition Sous-Traitance',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'allowed_stock_regimes' => ['third_party'],
        'shipping_category_id' => $shipCat->id,
    ]);

    // Disallowed company -> 422
    $this->postJson('/api/shipping', [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'details' => [
            [
                'detail_shipping_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 120,
                'warehouse_id' => $this->whA->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);

    // Allowed third_party -> 201
    $createdRes = $this->postJson('/api/shipping', [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'shipping_tracking_number' => ['SHIP-REGIME-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 120,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ]);
    $createdRes->assertStatus(201);
    $shipId = $createdRes->json('shipping.id');

    // Restrict to company only
    $detailCat->update(['allowed_stock_regimes' => ['company']]);

    // Grandfathering update keeps thirdPartyWarehouse -> 200
    $this->putJson("/api/shipping/{$shipId}", [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'shipping_tracking_number' => ['SHIP-REGIME-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 180,
                'warehouse_id' => $this->thirdPartyWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(200);

    // Changing to disallowed packaging warehouse -> 422
    $this->putJson("/api/shipping/{$shipId}", [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'shipping_tracking_number' => ['SHIP-REGIME-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $detailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishType->id,
                'weight' => 180,
                'warehouse_id' => $this->pkgWarehouse->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.warehouse_id']);
});

test('domain services enforce allowed_stock_regimes and grandfather historical pairs on draft updates', function () {
    // Charge Domain Service
    $chargeCat = ChargeCategory::create(['name' => 'DS Charge']);
    $chargeDetCat = DetailChargeCategory::create([
        'name_fr' => 'DS Charge Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['company'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $chargeSvc = app(ChargesDomainService::class);
    expect(fn () => $chargeSvc->normalizeAndComputeCharge([
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [[
            'detail_charge_category_id' => $chargeDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 50,
            'warehouse_id' => $this->thirdPartyWarehouse->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]))->toThrow(ValidationException::class);

    // Production Domain Service + package_details
    $prodCat = ProductionCategory::create(['name' => 'DS Prod', 'enable_detail_package' => true]);
    $prodDetCat = DetailProductionCategory::create([
        'name_fr' => 'DS Prod Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['company'],
        'production_category_id' => $prodCat->id,
    ]);
    $prodSvc = app(ProductionDomainService::class);
    expect(fn () => $prodSvc->normalizeAndComputeProduction([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [[
            'detail_production_category_id' => $prodDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 50,
            'warehouse_id' => $this->pkgWarehouse->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]))->toThrow(ValidationException::class);

    $createdDraft = $prodSvc->createDraftProduction([
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [[
            'detail_production_category_id' => $prodDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 100,
            'warehouse_id' => $this->whA->id,
            'warehouse_operation' => 'stock_in',
        ]],
        'package_details' => [[
            'package_type_id' => $this->pkgCarton->id,
            'nbr_box' => 10,
            'multiplier' => 2,
        ]],
    ], $this->user, ['skip_broadcast' => true]);

    expect((float) $createdDraft['production']->total_packaging_consumed)->toBe(20.0);
    expect($createdDraft['production']->detailProductionPackages)->toHaveCount(1);

    // Restrict detail category -> updateDraftProduction grandfathers historical whA
    $prodDetCat->update(['allowed_stock_regimes' => ['third_party']]);
    $updatedDraft = $prodSvc->updateDraftProduction($createdDraft['production'], [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [[
            'detail_production_category_id' => $prodDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 125,
            'warehouse_id' => $this->whA->id,
            'warehouse_operation' => 'stock_in',
        ]],
        'package_details' => [[
            'package_type_id' => $this->pkgCarton->id,
            'nbr_box' => 15,
            'multiplier' => 2,
        ]],
    ], $this->user, ['skip_broadcast' => true]);
    expect((float) $updatedDraft['production']->total_packaging_consumed)->toBe(30.0);

    // Shipping Domain Service
    $shipCat = ShippingCategory::create(['name' => 'DS Ship']);
    $shipDetCat = DetailShippingCategory::create([
        'name_fr' => 'DS Ship Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['third_party'],
        'shipping_category_id' => $shipCat->id,
    ]);
    $shipSvc = app(ShippingsDomainService::class);
    expect(fn () => $shipSvc->normalizeAndComputeShipping([
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'details' => [[
            'detail_shipping_category_id' => $shipDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 50,
            'warehouse_id' => $this->whA->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]))->toThrow(ValidationException::class);
});

// =========================================================================
// FEATURE B: StockLotController::selectable, GraphQL & AI Extraction Schema
// =========================================================================

test('GET /api/stock-lots/selectable filters lots by stock_regimes and returns stock_regime on every lot', function () {
    // StockLotPermissionGuard requires explicit role permissions (no super_admin bypass)
    $lotRole = Role::create([
        'name' => 'Stock Lot Viewer',
        'is_super_admin' => false,
        'permissions' => ['warehouses.view', 'production.create', 'shippings.create'],
    ]);
    $lotUser = User::factory()->create(['role_id' => $lotRole->id, 'is_active' => true]);
    Sanctum::actingAs($lotUser);

    $ledger = app(StockLotLedgerService::class);

    $lotCompany = $ledger->recordEntry([
        'warehouse_id' => $this->whA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'entry_bon' => 'BON-REG-COMP',
        'movement_date' => now()->format('Y-m-d'),
        'weight' => 500,
    ], $this->user)['lot'];

    $lotThirdParty = $ledger->recordEntry([
        'warehouse_id' => $this->thirdPartyWarehouse->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'entry_bon' => 'BON-REG-3P',
        'movement_date' => now()->format('Y-m-d'),
        'weight' => 400,
    ], $this->user)['lot'];

    $lotPackaging = $ledger->recordEntry([
        'warehouse_id' => $this->pkgWarehouse->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'entry_bon' => 'BON-REG-PKG',
        'movement_date' => now()->format('Y-m-d'),
        'weight' => 300,
    ], $this->user)['lot'];

    // Unfiltered -> returns all 3 with exact stock_regime field
    $allRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
    ]));
    $allRes->assertStatus(200);
    $allLots = collect($allRes->json('lots'))->keyBy('warehouse_balance_id');
    expect($allLots->keys()->all())->toContain($lotCompany->id, $lotThirdParty->id, $lotPackaging->id);
    expect($allLots[$lotCompany->id]['stock_regime'])->toBe('company');
    expect($allLots[$lotThirdParty->id]['stock_regime'])->toBe('third_party');
    expect($allLots[$lotPackaging->id]['stock_regime'])->toBe('packaging');

    // Array query param stock_regimes[]=company -> ONLY company (excludes packaging & third_party!)
    $compRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'stock_regimes' => ['company'],
    ]));
    $compRes->assertStatus(200);
    expect(collect($compRes->json('lots'))->pluck('warehouse_balance_id')->all())
        ->toBe([$lotCompany->id]);
    expect($compRes->json('lots.0.stock_regime'))->toBe('company');

    // Array query param stock_regimes[]=third_party -> ONLY third_party
    $tpRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'stock_regimes' => ['third_party'],
    ]));
    $tpRes->assertStatus(200);
    expect(collect($tpRes->json('lots'))->pluck('warehouse_balance_id')->all())
        ->toBe([$lotThirdParty->id]);
    expect($tpRes->json('lots.0.stock_regime'))->toBe('third_party');

    // Array query param stock_regimes[]=packaging -> ONLY packaging
    $pkgRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'stock_regimes' => ['packaging'],
    ]));
    $pkgRes->assertStatus(200);
    expect(collect($pkgRes->json('lots'))->pluck('warehouse_balance_id')->all())
        ->toBe([$lotPackaging->id]);
    expect($pkgRes->json('lots.0.stock_regime'))->toBe('packaging');

    // Comma-separated string stock_regimes=company,packaging -> company + packaging
    $comboRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'stock_regimes' => 'company,packaging',
    ]));
    $comboRes->assertStatus(200);
    expect(collect($comboRes->json('lots'))->pluck('warehouse_balance_id')->all())
        ->toBe([$lotCompany->id, $lotPackaging->id]);

    // Excluded / invalid regime stock_regimes[]=spare_parts -> empty array (never leaks all lots)
    $spareRes = $this->getJson('/api/stock-lots/selectable?' . http_build_query([
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishType->id,
        'stock_regimes' => ['spare_parts'],
    ]));
    $spareRes->assertStatus(200);
    expect($spareRes->json('lots'))->toBe([]);
});

test('GraphQL returns allowed_stock_regimes string arrays across Charge, Production, and Shipping', function () {
    $chargeCat = ChargeCategory::create(['name' => 'GQL Charge Cat']);
    $chargeDetCat = DetailChargeCategory::create([
        'name_fr' => 'GQL Charge Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['company', 'packaging'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $chargeId = $this->postJson('/api/charge', [
        'date' => now()->format('Y-m-d'),
        'charge_category_id' => $chargeCat->id,
        'details' => [[
            'detail_charge_category_id' => $chargeDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 100,
            'warehouse_id' => $this->whA->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(201)->json('charge.id');

    $prodCat = ProductionCategory::create(['name' => 'GQL Prod Cat']);
    $prodDetCat = DetailProductionCategory::create([
        'name_fr' => 'GQL Prod Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['company'],
        'production_category_id' => $prodCat->id,
    ]);
    $prodId = $this->postJson('/api/productions', [
        'date' => now()->format('Y-m-d'),
        'production_category_id' => $prodCat->id,
        'details' => [[
            'detail_production_category_id' => $prodDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 100,
            'warehouse_id' => $this->whA->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(201)->json('production.id');

    $shipCat = ShippingCategory::create(['name' => 'GQL Ship Cat']);
    $shipDetCat = DetailShippingCategory::create([
        'name_fr' => 'GQL Ship Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['third_party'],
        'shipping_category_id' => $shipCat->id,
    ]);
    $shipId = $this->postJson('/api/shipping', [
        'date' => now()->format('Y-m-d'),
        'shipping_category_id' => $shipCat->id,
        'details' => [[
            'detail_shipping_category_id' => $shipDetCat->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishType->id,
            'weight' => 100,
            'warehouse_id' => $this->thirdPartyWarehouse->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ])->assertStatus(201)->json('shipping.id');

    $gql = <<<'GQL'
query($cId: ID!, $pId: ID!, $sId: ID!) {
    charge(id: $cId) {
        id
        detail_charges {
            detail_charge_category {
                id
                allowed_stock_regimes
            }
        }
    }
    production(id: $pId) {
        id
        detail_productions {
            detail_production_category {
                id
                allowed_stock_regimes
            }
        }
    }
    shipping(id: $sId) {
        id
        detail_shippings {
            detail_shipping_category {
                id
                allowed_stock_regimes
            }
        }
    }
}
GQL;

    $res = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'cId' => (string) $chargeId,
            'pId' => (string) $prodId,
            'sId' => (string) $shipId,
        ],
    ]);

    $res->assertStatus(200);
    expect($res->json('errors'))->toBeNull();
    expect($res->json('data.charge.detail_charges.0.detail_charge_category.allowed_stock_regimes'))
        ->toBe(['company', 'packaging']);
    expect($res->json('data.production.detail_productions.0.detail_production_category.allowed_stock_regimes'))
        ->toBe(['company']);
    expect($res->json('data.shipping.detail_shippings.0.detail_shipping_category.allowed_stock_regimes'))
        ->toBe(['third_party']);
});

test('ImageExtractionSchemaRegistry includes allowed_stock_regimes on detail categories and is_carton_source on warehouses', function () {
    $chargeCat = ChargeCategory::create(['name' => 'AI Charge Cat']);
    $chargeDetCat = DetailChargeCategory::create([
        'name_fr' => 'AI Charge Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['company'],
        'charge_category_id' => $chargeCat->id,
    ]);
    $prodCat = ProductionCategory::create(['name' => 'AI Prod Cat']);
    $prodDetCat = DetailProductionCategory::create([
        'name_fr' => 'AI Prod Det',
        'article_type' => 'PackageType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['packaging'],
        'production_category_id' => $prodCat->id,
    ]);
    $shipCat = ShippingCategory::create(['name' => 'AI Ship Cat']);
    $shipDetCat = DetailShippingCategory::create([
        'name_fr' => 'AI Ship Det',
        'article_type' => 'FishType',
        'allow_warehouse' => true,
        'allowed_stock_regimes' => ['third_party'],
        'shipping_category_id' => $shipCat->id,
    ]);

    $aiRole = Role::create([
        'name' => 'AI Extractor',
        'is_super_admin' => false,
        'permissions' => ['charges.create', 'production.create', 'shippings.create'],
    ]);
    $aiUser = User::factory()->create(['role_id' => $aiRole->id, 'is_active' => true]);

    $registry = app(ImageExtractionSchemaRegistry::class);

    $chargeOpts = $registry->getReferenceOptionsForModule($aiUser, 'charges');
    $prodOpts = $registry->getReferenceOptionsForModule($aiUser, 'production');
    $shipOpts = $registry->getReferenceOptionsForModule($aiUser, 'shippings');

    $cDet = collect($chargeOpts['detail_charge_categories'])->firstWhere('id', $chargeDetCat->id);
    $pDet = collect($prodOpts['detail_production_categories'])->firstWhere('id', $prodDetCat->id);
    $sDet = collect($shipOpts['detail_shipping_categories'])->firstWhere('id', $shipDetCat->id);

    expect($cDet['allowed_stock_regimes'])->toBe(['company']);
    expect($pDet['allowed_stock_regimes'])->toBe(['packaging']);
    expect($sDet['allowed_stock_regimes'])->toBe(['third_party']);

    $whList = collect($chargeOpts['warehouses']);
    $pkgWh = $whList->firstWhere('id', $this->pkgWarehouse->id);
    $compWh = $whList->firstWhere('id', $this->whA->id);
    expect($pkgWh['is_carton_source'])->toBeTrue();
    expect($compWh['is_carton_source'])->toBeFalse();
});

test('GET /api/warehouse-categories is accessible to settings and view permissions for charges, production, and shippings', function () {
    $allowedPerms = [
        'settings.charges',
        'settings.production',
        'settings.shippings',
        'charges.view',
        'production.view',
        'shippings.view',
    ];

    foreach ($allowedPerms as $perm) {
        $role = Role::create([
            'name' => "Role {$perm}",
            'is_super_admin' => false,
            'permissions' => [$perm],
        ]);
        $u = User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
        Sanctum::actingAs($u);

        $this->getJson('/api/warehouse-categories')
            ->assertStatus(200);
    }

    // Unrelated permission -> 403
    $otherRole = Role::create([
        'name' => 'Workforce Only',
        'is_super_admin' => false,
        'permissions' => ['workforce.view'],
    ]);
    $otherUser = User::factory()->create(['role_id' => $otherRole->id, 'is_active' => true]);
    Sanctum::actingAs($otherUser);

    $this->getJson('/api/warehouse-categories')->assertStatus(403);
});
