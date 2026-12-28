<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishProcessType;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Observers\ModelChangeObserver;
use App\Services\Charges\ChargesDomainService;
use App\Services\Production\ProductionDomainService;
use App\Services\Shippings\ShippingsDomainService;
use App\Support\BroadcastPayloadHelper;
use App\Support\FishProcessTypeFilterHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    Event::fake([ModelChanged::class]);

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->supplier = Supplier::create(['name' => 'Atlas Seafood SARL']);
    $this->client = Client::create(['name' => 'Iberia Cold Trading SA']);

    $this->chargeCategory = ChargeCategory::create([
        'name' => 'Reception Matiere Premiere',
        'is_production' => true,
        'is_allow_negative' => false,
    ]);
    $this->detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'Detail Charge Poisson',
        'name_en' => 'Fish Charge Detail',
        'name_es' => 'Detalle Carga Pescado',
        'charge_category_id' => $this->chargeCategory->id,
    ]);

    $this->prodCategory = ProductionCategory::create(['name' => 'Congelation Ligne A']);
    $this->detailProdCategory = DetailProductionCategory::create([
        'name_fr' => 'Detail Prod Fini',
        'name_en' => 'Finished Prod Detail',
        'name_es' => 'Detalle Prod Terminado',
        'production_category_id' => $this->prodCategory->id,
    ]);

    $this->shipCategory = ShippingCategory::create(['name' => 'Expedition Maritime']);
    $this->detailShipCategory = DetailShippingCategory::create([
        'name_fr' => 'Detail Expedition',
        'name_en' => 'Shipping Detail',
        'name_es' => 'Detalle Envio',
        'shipping_category_id' => $this->shipCategory->id,
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->ptEntier = FishProcessType::create([
        'name' => 'Entier',
        'description' => 'Whole fish',
        'productivity_color' => '#4CAF50',
    ]);
    $this->ptHgt = FishProcessType::create([
        'name' => 'HGT',
        'description' => 'Headed Gutted Tailed',
        'productivity_color' => '#FF9800',
    ]);
    $this->ptFilet = FishProcessType::create([
        'name' => 'Filet',
        'description' => 'Fillet',
        'productivity_color' => '#2196F3',
    ]);

    $this->fishEntier = FishType::create([
        'name_fr' => 'Sardine Entiere',
        'name_en' => 'Whole Sardine',
        'name_es' => 'Sardina Entera',
        'name_in_invoice' => 'SARDINE ENTIERE',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptEntier->id,
    ]);

    $this->fishHgt = FishType::create([
        'name_fr' => 'Maquereau HGT',
        'name_en' => 'Mackerel HGT',
        'name_es' => 'Caballa HGT',
        'name_in_invoice' => 'MAQUEREAU HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);

    $this->fishFilet = FishType::create([
        'name_fr' => 'Sardine Filet',
        'name_en' => 'Sardine Fillet',
        'name_es' => 'Filete Sardina',
        'name_in_invoice' => 'SARDINE FILET',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptFilet->id,
    ]);

    $this->fishNoProcess = FishType::create([
        'name_fr' => 'Anchois Sans Process',
        'name_en' => 'Anchovy No Process',
        'name_es' => 'Anchoa Sin Proceso',
        'name_in_invoice' => 'ANCHOIS NO PROC',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => null,
    ]);

    $this->fishDeleted = FishType::create([
        'name_fr' => 'Poisson Supprime',
        'name_en' => 'Deleted Fish',
        'name_es' => 'Pescado Eliminado',
        'name_in_invoice' => 'DELETED FISH',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptEntier->id,
    ]);
    $this->fishDeleted->delete();

    $this->guanoType = GuanoType::create([
        'name_fr' => 'Guano Farine',
        'name_en' => 'Guano Meal',
        'name_es' => 'Harina Guano',
        'name_in_invoice' => 'GUANO FARINE',
        'process' => 'Entier',
    ]);

    $this->packageType = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => '20KG Box',
        'name_es' => 'Caja 20KG',
        'name_in_invoice' => 'CARTON 20KG',
        'size' => 20,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

function createUserWithPermissions(array $permissions): User
{
    $role = Role::create([
        'name' => 'Role-' . implode('-', $permissions) . '-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

// =========================================================================
// 1. POLYMORPHIC EAGER LOADING ON REST LIST, SHOW, STORE & UPDATE ENDPOINTS
// =========================================================================

test('charges list, production-charges, show, store and update serialize fish_process_type safely across mixed polymorphic details', function () {
    $today = now()->format('Y-m-d');

    // Create via store() with mixed stockables: FishType (alias), FishType (FQCN), GuanoType, PackageType, and NULL
    $storePayload = [
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'details' => [
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishEntier->id,
                'weight' => 500,
                'unit_price' => 10,
                'total_price' => 5000,
            ],
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->fishHgt->id,
                'weight' => 300,
                'unit_price' => 12,
                'total_price' => 3600,
            ],
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoType->id,
                'weight' => 200,
                'unit_price' => 4,
                'total_price' => 800,
            ],
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'stockable_type' => PackageType::class,
                'stockable_id' => $this->packageType->id,
                'nbr_box' => 50,
                'unit_price' => 5,
                'total_price' => 250,
            ],
            [
                'detail_charge_category_id' => $this->detailChargeCategory->id,
                'article_description' => 'Service glace manuel',
                'stockable_type' => null,
                'stockable_id' => null,
                'weight' => 0,
                'unit_price' => 0,
                'total_price' => 150,
            ],
        ],
    ];

    $assertMixedCharge = function (array $chargeData): void {
        $details = collect($chargeData['detail_charges']);
        expect($details)->toHaveCount(5);

        $entierDetail = $details->firstWhere('stockable_id', $this->fishEntier->id);
        expect($entierDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptEntier->id,
            'name' => 'Entier',
            'productivity_color' => '#4CAF50',
        ]);

        $hgtDetail = $details->firstWhere('stockable_id', $this->fishHgt->id);
        expect($hgtDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptHgt->id,
            'name' => 'HGT',
            'productivity_color' => '#FF9800',
        ]);

        $guanoDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
        expect($guanoDetail['stockable']['id'])->toBe($this->guanoType->id);
        expect($guanoDetail['stockable'])->not->toHaveKey('fish_process_type');

        $pkgDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
        expect($pkgDetail['stockable']['id'])->toBe($this->packageType->id);
        expect($pkgDetail['stockable'])->not->toHaveKey('fish_process_type');

        $nullDetail = $details->first(fn ($d) => $d['stockable_type'] === null);
        expect($nullDetail['stockable'])->toBeNull();
    };

    // POST /api/charge
    $storeRes = $this->postJson('/api/charge', $storePayload);
    $storeRes->assertStatus(201);
    $assertMixedCharge($storeRes->json('charge'));
    $chargeId = $storeRes->json('charge.id');

    // GET /api/charges/get_charges
    $listRes = $this->getJson('/api/charges/get_charges');
    $listRes->assertStatus(200);
    $listCharge = collect($listRes->json('charges'))->firstWhere('id', $chargeId);
    expect($listCharge)->not->toBeNull();
    $assertMixedCharge($listCharge);

    // GET /api/charges/production-charges
    $prodChargesRes = $this->getJson('/api/charges/production-charges');
    $prodChargesRes->assertStatus(200);
    $prodCharge = collect($prodChargesRes->json('charges'))->firstWhere('id', $chargeId);
    expect($prodCharge)->not->toBeNull();
    $assertMixedCharge($prodCharge);

    // GET /api/charge/{charge}
    $showRes = $this->getJson("/api/charge/{$chargeId}");
    $showRes->assertStatus(200);
    $assertMixedCharge($showRes->json('charge'));

    // PUT /api/charge/{charge}
    $updatePayload = $storePayload;
    $updatePayload['description'] = 'Updated mixed charge';
    $updateRes = $this->putJson("/api/charge/{$chargeId}", $updatePayload);
    $updateRes->assertStatus(200);
    $assertMixedCharge($updateRes->json('charge'));
});

test('productions list, show, store and update serialize fish_process_type safely across mixed polymorphic details', function () {
    $today = now()->format('Y-m-d');

    $storePayload = [
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'supplier_id' => $this->supplier->id,
        'production_type' => 'standard',
        'details' => [
            [
                'detail_production_category_id' => $this->detailProdCategory->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishEntier->id,
                'weight' => 400,
                'unit_price' => 15,
                'total_price' => 6000,
            ],
            [
                'detail_production_category_id' => $this->detailProdCategory->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->fishFilet->id,
                'weight' => 250,
                'unit_price' => 22,
                'total_price' => 5500,
            ],
            [
                'detail_production_category_id' => $this->detailProdCategory->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoType->id,
                'weight' => 100,
                'unit_price' => 3,
                'total_price' => 300,
            ],
            [
                'detail_production_category_id' => $this->detailProdCategory->id,
                'stockable_type' => PackageType::class,
                'stockable_id' => $this->packageType->id,
                'nbr_box' => 10,
                'unit_price' => 5,
                'total_price' => 50,
            ],
            [
                'detail_production_category_id' => $this->detailProdCategory->id,
                'article_description' => 'Main oeuvre',
                'stockable_type' => null,
                'stockable_id' => null,
                'weight' => 0,
                'unit_price' => 0,
                'total_price' => 100,
            ],
        ],
    ];

    $assertMixedProd = function (array $prodData): void {
        $details = collect($prodData['detail_productions']);
        expect($details)->toHaveCount(5);

        $entierDetail = $details->firstWhere('stockable_id', $this->fishEntier->id);
        expect($entierDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptEntier->id,
            'name' => 'Entier',
            'productivity_color' => '#4CAF50',
        ]);

        $filetDetail = $details->firstWhere('stockable_id', $this->fishFilet->id);
        expect($filetDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptFilet->id,
            'name' => 'Filet',
            'productivity_color' => '#2196F3',
        ]);

        $guanoDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
        expect($guanoDetail['stockable'])->not->toHaveKey('fish_process_type');

        $pkgDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
        expect($pkgDetail['stockable'])->not->toHaveKey('fish_process_type');

        $nullDetail = $details->first(fn ($d) => $d['stockable_type'] === null);
        expect($nullDetail['stockable'])->toBeNull();
    };

    $storeRes = $this->postJson('/api/productions', $storePayload);
    $storeRes->assertStatus(201);
    $assertMixedProd($storeRes->json('production'));
    $prodId = $storeRes->json('production.id');

    $listRes = $this->getJson('/api/productions');
    $listRes->assertStatus(200);
    $listProd = collect($listRes->json('productions'))->firstWhere('id', $prodId);
    expect($listProd)->not->toBeNull();
    $assertMixedProd($listProd);

    $showRes = $this->getJson("/api/productions/{$prodId}");
    $showRes->assertStatus(200);
    $assertMixedProd($showRes->json('production'));

    $updateRes = $this->putJson("/api/productions/{$prodId}", $storePayload);
    $updateRes->assertStatus(200);
    $assertMixedProd($updateRes->json('production'));
});

test('shippings list, show, store and update serialize fish_process_type safely across mixed polymorphic details', function () {
    $today = now()->format('Y-m-d');

    $storePayload = [
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'direction' => 'export',
        'details' => [
            [
                'detail_shipping_category_id' => $this->detailShipCategory->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->fishHgt->id,
                'weight' => 800,
                'unit_price' => 18,
                'total_price' => 14400,
            ],
            [
                'detail_shipping_category_id' => $this->detailShipCategory->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->fishFilet->id,
                'weight' => 300,
                'unit_price' => 25,
                'total_price' => 7500,
            ],
            [
                'detail_shipping_category_id' => $this->detailShipCategory->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoType->id,
                'weight' => 150,
                'unit_price' => 4,
                'total_price' => 600,
            ],
            [
                'detail_shipping_category_id' => $this->detailShipCategory->id,
                'stockable_type' => PackageType::class,
                'stockable_id' => $this->packageType->id,
                'nbr_box' => 30,
                'unit_price' => 5,
                'total_price' => 150,
            ],
            [
                'detail_shipping_category_id' => $this->detailShipCategory->id,
                'article_description' => 'Transport frigorifique',
                'stockable_type' => null,
                'stockable_id' => null,
                'weight' => 0,
                'unit_price' => 0,
                'total_price' => 500,
            ],
        ],
    ];

    $assertMixedShipping = function (array $shippingData): void {
        $details = collect($shippingData['detail_shippings']);
        expect($details)->toHaveCount(5);

        $hgtDetail = $details->firstWhere('stockable_id', $this->fishHgt->id);
        expect($hgtDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptHgt->id,
            'name' => 'HGT',
            'productivity_color' => '#FF9800',
        ]);

        $filetDetail = $details->firstWhere('stockable_id', $this->fishFilet->id);
        expect($filetDetail['stockable']['fish_process_type'])->toMatchArray([
            'id' => $this->ptFilet->id,
            'name' => 'Filet',
            'productivity_color' => '#2196F3',
        ]);

        $guanoDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
        expect($guanoDetail['stockable'])->not->toHaveKey('fish_process_type');

        $pkgDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
        expect($pkgDetail['stockable'])->not->toHaveKey('fish_process_type');

        $nullDetail = $details->first(fn ($d) => $d['stockable_type'] === null);
        expect($nullDetail['stockable'])->toBeNull();
    };

    $storeRes = $this->postJson('/api/shipping', $storePayload);
    $storeRes->assertStatus(201);
    $assertMixedShipping($storeRes->json('shipping'));
    $shippingId = $storeRes->json('shipping.id');

    $listRes = $this->getJson('/api/shippings/get_shippings');
    $listRes->assertStatus(200);
    $listShip = collect($listRes->json('shippings'))->firstWhere('id', $shippingId);
    expect($listShip)->not->toBeNull();
    $assertMixedShipping($listShip);

    $showRes = $this->getJson("/api/shipping/{$shippingId}");
    $showRes->assertStatus(200);
    $assertMixedShipping($showRes->json('shipping'));

    $updateRes = $this->putJson("/api/shipping/{$shippingId}", $storePayload);
    $updateRes->assertStatus(200);
    $assertMixedShipping($updateRes->json('shipping'));
});

test('domain service relation constants stay scalar-only while load*Relations loads fish_process_type polymorphically', function () {
    foreach (ChargesDomainService::CHARGE_RELATIONS as $rel) {
        expect($rel)->toBeString();
    }
    foreach (ProductionDomainService::PRODUCTION_RELATIONS as $rel) {
        expect($rel)->toBeString();
    }
    foreach (ShippingsDomainService::SHIPPING_RELATIONS as $rel) {
        expect($rel)->toBeString();
    }

    $today = now()->format('Y-m-d');

    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 200,
        'total_price' => 2000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    $loadedCharge = app(ChargesDomainService::class)->loadChargeRelations($charge->fresh());
    $fishDetail = $loadedCharge->detailCharges->firstWhere('stockable_type', 'FishType');
    expect($fishDetail->stockable->relationLoaded('fish_process_type'))->toBeTrue();
    expect($fishDetail->stockable->fish_process_type->name)->toBe('Entier');

    $production = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'charge_id' => $charge->id,
        'total_weight' => 150,
        'total_price' => 1500,
    ]);
    DetailProduction::create([
        'production_id' => $production->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 150,
        'unit_price' => 10,
        'total_price' => 1500,
    ]);
    DetailProduction::create([
        'production_id' => $production->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    $loadedProd = app(ProductionDomainService::class)->loadProductionRelations($production->fresh());
    $prodFishDetail = $loadedProd->detailProductions->firstWhere('stockable_id', $this->fishHgt->id);
    expect($prodFishDetail->stockable->relationLoaded('fish_process_type'))->toBeTrue();
    expect($prodFishDetail->stockable->fish_process_type->name)->toBe('HGT');

    $shipping = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 120,
        'total_price' => 1800,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishFilet->id,
        'weight' => 120,
        'unit_price' => 15,
        'total_price' => 1800,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 10,
        'unit_price' => 5,
        'total_price' => 50,
    ]);

    $loadedShip = app(ShippingsDomainService::class)->loadShippingRelations($shipping->fresh());
    $shipFishDetail = $loadedShip->detailShippings->firstWhere('stockable_type', 'FishType');
    expect($shipFishDetail->stockable->relationLoaded('fish_process_type'))->toBeTrue();
    expect($shipFishDetail->stockable->fish_process_type->name)->toBe('Filet');
});

// =========================================================================
// 2. SERVER-SIDE FILTERING ON ALL 3 REST LIST ENDPOINTS
// =========================================================================

test('GET /api/charges/get_charges filters accurately by fish_process_type_id and fish_process_type_ids across morph variants, soft deletes, and query modes', function () {
    $today = now()->format('Y-m-d');
    $priorYearDate1 = now()->subYear()->startOfYear()->addDays(10)->format('Y-m-d');
    $priorYearDate2 = now()->subYear()->startOfYear()->addDays(40)->format('Y-m-d');

    // Charge 1: current year, FishType alias -> Entier
    $cEntierAlias = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $cEntierAlias->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    // Charge 2: current year, App\Models\FishType FQCN -> Entier
    $cEntierFqcn = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 120,
        'total_price' => 1200,
    ]);
    DetailCharge::create([
        'charge_id' => $cEntierFqcn->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishEntier->id,
        'weight' => 120,
        'unit_price' => 10,
        'total_price' => 1200,
    ]);

    // Charge 3: current year, HGT
    $cHgt = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 150,
        'total_price' => 1800,
    ]);
    DetailCharge::create([
        'charge_id' => $cHgt->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 150,
        'unit_price' => 12,
        'total_price' => 1800,
    ]);

    // Charge 4: prior year, Entier (tests default year vs all=1 vs date_start/date_end)
    $cPriorEntier = Charge::create([
        'date' => $priorYearDate1,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 200,
        'total_price' => 2000,
    ]);
    DetailCharge::create([
        'charge_id' => $cPriorEntier->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
    ]);

    // Charge 5: prior year later date, Filet
    $cPriorFilet = Charge::create([
        'date' => $priorYearDate2,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 180,
        'total_price' => 2700,
    ]);
    DetailCharge::create([
        'charge_id' => $cPriorFilet->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 180,
        'unit_price' => 15,
        'total_price' => 2700,
    ]);

    // Charge 6: soft-deleted FishType (must be excluded)
    $cSoftDeletedFish = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 90,
        'total_price' => 900,
    ]);
    DetailCharge::create([
        'charge_id' => $cSoftDeletedFish->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishDeleted->id,
        'weight' => 90,
        'unit_price' => 10,
        'total_price' => 900,
    ]);

    // Charge 7: non-fish (GuanoType + PackageType + NULL + FishType without process type)
    $cNonFish = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 50,
        'total_price' => 500,
    ]);
    DetailCharge::create([
        'charge_id' => $cNonFish->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 25,
        'unit_price' => 4,
        'total_price' => 100,
    ]);
    DetailCharge::create([
        'charge_id' => $cNonFish->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 10,
        'unit_price' => 5,
        'total_price' => 50,
    ]);
    DetailCharge::create([
        'charge_id' => $cNonFish->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 50,
    ]);
    DetailCharge::create([
        'charge_id' => $cNonFish->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishNoProcess->id,
        'weight' => 25,
        'unit_price' => 12,
        'total_price' => 300,
    ]);

    // 1. Default mode (current year) + single fish_process_type_id=Entier -> returns both alias & FQCN, excludes prior year, soft-deleted, non-fish, HGT
    $resSingle = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptEntier->id}");
    $resSingle->assertStatus(200);
    $singleIds = collect($resSingle->json('charges'))->pluck('id')->sort()->values()->all();
    expect($singleIds)->toBe(collect([$cEntierAlias->id, $cEntierFqcn->id])->sort()->values()->all());

    // 2. Default mode + multi fish_process_type_ids[] (Entier + HGT)
    $resMulti = $this->getJson("/api/charges/get_charges?fish_process_type_ids[]={$this->ptEntier->id}&fish_process_type_ids[]={$this->ptHgt->id}");
    $resMulti->assertStatus(200);
    $multiIds = collect($resMulti->json('charges'))->pluck('id')->sort()->values()->all();
    expect($multiIds)->toBe(collect([$cEntierAlias->id, $cEntierFqcn->id, $cHgt->id])->sort()->values()->all());

    // 3. all=1 mode + single fish_process_type_id=Entier -> includes prior year Entier
    $resAll = $this->getJson("/api/charges/get_charges?all=1&fish_process_type_id={$this->ptEntier->id}");
    $resAll->assertStatus(200);
    $allIds = collect($resAll->json('charges'))->pluck('id')->sort()->values()->all();
    expect($allIds)->toBe(collect([$cEntierAlias->id, $cEntierFqcn->id, $cPriorEntier->id])->sort()->values()->all());

    // 4. date_start/date_end mode + comma-separated fish_process_type_ids
    $dateRangeStart = now()->subYear()->startOfYear()->format('Y-m-d');
    $dateRangeEnd = now()->subYear()->endOfYear()->format('Y-m-d');
    $resDate = $this->getJson("/api/charges/get_charges?date_start={$dateRangeStart}&date_end={$dateRangeEnd}&fish_process_type_ids={$this->ptEntier->id},{$this->ptFilet->id}");
    $resDate->assertStatus(200);
    $dateIds = collect($resDate->json('charges'))->pluck('id')->sort()->values()->all();
    expect($dateIds)->toBe(collect([$cPriorEntier->id, $cPriorFilet->id])->sort()->values()->all());

    // 5. Paginated mode + fish_process_type_id=Entier (3 total across all dates: 2 today + 1 prior year)
    $resPage1 = $this->getJson("/api/charges/get_charges?per_page=2&page=1&fish_process_type_id={$this->ptEntier->id}");
    $resPage1->assertStatus(200);
    expect($resPage1->json('charges'))->toHaveCount(2);

    $resPage2 = $this->getJson("/api/charges/get_charges?per_page=2&page=2&fish_process_type_id={$this->ptEntier->id}");
    $resPage2->assertStatus(200);
    expect($resPage2->json('charges'))->toHaveCount(1);
    expect($resPage2->json('charges.0.id'))->toBe($cPriorEntier->id);

    // 6. Invalid/empty filter values are safely ignored (returns all current-year charges)
    $resInvalid = $this->getJson('/api/charges/get_charges?fish_process_type_id=abc&fish_process_type_ids[]=-1&fish_process_type_ids[]=0');
    $resInvalid->assertStatus(200);
    expect($resInvalid->json('charges'))->toHaveCount(5);
});

test('GET /api/productions filters accurately by fish_process_type_id and fish_process_type_ids across morph variants, soft deletes, and query modes', function () {
    $today = now()->format('Y-m-d');
    $priorYearDate = now()->subYear()->startOfYear()->addDays(15)->format('Y-m-d');

    $pEntierAlias = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    DetailProduction::create([
        'production_id' => $pEntierAlias->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    $pEntierFqcn = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 110,
        'total_price' => 1100,
    ]);
    DetailProduction::create([
        'production_id' => $pEntierFqcn->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishEntier->id,
        'weight' => 110,
        'unit_price' => 10,
        'total_price' => 1100,
    ]);

    $pHgt = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 120,
        'total_price' => 1440,
    ]);
    DetailProduction::create([
        'production_id' => $pHgt->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 120,
        'unit_price' => 12,
        'total_price' => 1440,
    ]);

    $pPriorEntier = Production::create([
        'date' => $priorYearDate,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 200,
        'total_price' => 2000,
    ]);
    DetailProduction::create([
        'production_id' => $pPriorEntier->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
    ]);

    $pDeletedFish = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 50,
        'total_price' => 500,
    ]);
    DetailProduction::create([
        'production_id' => $pDeletedFish->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishDeleted->id,
        'weight' => 50,
        'unit_price' => 10,
        'total_price' => 500,
    ]);

    $pGuanoOnly = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 80,
        'total_price' => 320,
    ]);
    DetailProduction::create([
        'production_id' => $pGuanoOnly->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 80,
        'unit_price' => 4,
        'total_price' => 320,
    ]);

    // Default year + single fish_process_type_id
    $resSingle = $this->getJson("/api/productions?fish_process_type_id={$this->ptEntier->id}");
    $resSingle->assertStatus(200);
    expect(collect($resSingle->json('productions'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$pEntierAlias->id, $pEntierFqcn->id])->sort()->values()->all());

    // Multi fish_process_type_ids[]
    $resMulti = $this->getJson("/api/productions?fish_process_type_ids[]={$this->ptEntier->id}&fish_process_type_ids[]={$this->ptHgt->id}");
    $resMulti->assertStatus(200);
    expect(collect($resMulti->json('productions'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$pEntierAlias->id, $pEntierFqcn->id, $pHgt->id])->sort()->values()->all());

    // all=1 includes prior year
    $resAll = $this->getJson("/api/productions?all=1&fish_process_type_id={$this->ptEntier->id}");
    $resAll->assertStatus(200);
    expect(collect($resAll->json('productions'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$pEntierAlias->id, $pEntierFqcn->id, $pPriorEntier->id])->sort()->values()->all());

    // date_start/date_end filters to prior year only
    $priorYearStart = now()->subYear()->startOfYear()->format('Y-m-d');
    $priorYearEnd = now()->subYear()->endOfYear()->format('Y-m-d');
    $resDate = $this->getJson("/api/productions?date_start={$priorYearStart}&date_end={$priorYearEnd}&fish_process_type_id={$this->ptEntier->id}");
    $resDate->assertStatus(200);
    expect(collect($resDate->json('productions'))->pluck('id')->all())->toBe([$pPriorEntier->id]);

    // Paginated mode
    $resPage = $this->getJson("/api/productions?per_page=1&page=2&fish_process_type_id={$this->ptEntier->id}");
    $resPage->assertStatus(200);
    expect($resPage->json('productions'))->toHaveCount(1);
});

test('GET /api/shippings/get_shippings filters accurately by fish_process_type_id and fish_process_type_ids across morph variants, soft deletes, and query modes', function () {
    $today = now()->format('Y-m-d');
    $priorYearDate = now()->subYear()->startOfYear()->addDays(20)->format('Y-m-d');

    $sEntierAlias = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 100,
        'total_price' => 1800,
    ]);
    DetailShipping::create([
        'shipping_id' => $sEntierAlias->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 18,
        'total_price' => 1800,
    ]);

    $sEntierFqcn = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 130,
        'total_price' => 2340,
    ]);
    DetailShipping::create([
        'shipping_id' => $sEntierFqcn->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishEntier->id,
        'weight' => 130,
        'unit_price' => 18,
        'total_price' => 2340,
    ]);

    $sFilet = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 140,
        'total_price' => 3500,
    ]);
    DetailShipping::create([
        'shipping_id' => $sFilet->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 140,
        'unit_price' => 25,
        'total_price' => 3500,
    ]);

    $sPriorEntier = Shipping::create([
        'date' => $priorYearDate,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 300,
        'total_price' => 5400,
    ]);
    DetailShipping::create([
        'shipping_id' => $sPriorEntier->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 300,
        'unit_price' => 18,
        'total_price' => 5400,
    ]);

    $sDeletedFish = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 60,
        'total_price' => 900,
    ]);
    DetailShipping::create([
        'shipping_id' => $sDeletedFish->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishDeleted->id,
        'weight' => 60,
        'unit_price' => 15,
        'total_price' => 900,
    ]);

    $sNonFish = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 40,
        'total_price' => 200,
    ]);
    DetailShipping::create([
        'shipping_id' => $sNonFish->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 20,
        'unit_price' => 10,
        'total_price' => 200,
    ]);

    // Default year + single fish_process_type_id
    $resSingle = $this->getJson("/api/shippings/get_shippings?fish_process_type_id={$this->ptEntier->id}");
    $resSingle->assertStatus(200);
    expect(collect($resSingle->json('shippings'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$sEntierAlias->id, $sEntierFqcn->id])->sort()->values()->all());

    // Multi fish_process_type_ids[]
    $resMulti = $this->getJson("/api/shippings/get_shippings?fish_process_type_ids[]={$this->ptEntier->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    expect(collect($resMulti->json('shippings'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$sEntierAlias->id, $sEntierFqcn->id, $sFilet->id])->sort()->values()->all());

    // all=1 includes prior year
    $resAll = $this->getJson("/api/shippings/get_shippings?all=1&fish_process_type_id={$this->ptEntier->id}");
    $resAll->assertStatus(200);
    expect(collect($resAll->json('shippings'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([$sEntierAlias->id, $sEntierFqcn->id, $sPriorEntier->id])->sort()->values()->all());

    // date_start/date_end
    $priorYearStart = now()->subYear()->startOfYear()->format('Y-m-d');
    $priorYearEnd = now()->subYear()->endOfYear()->format('Y-m-d');
    $resDate = $this->getJson("/api/shippings/get_shippings?date_start={$priorYearStart}&date_end={$priorYearEnd}&fish_process_type_id={$this->ptEntier->id}");
    $resDate->assertStatus(200);
    expect(collect($resDate->json('shippings'))->pluck('id')->all())->toBe([$sPriorEntier->id]);

    // Paginated
    $resPage = $this->getJson("/api/shippings/get_shippings?per_page=2&page=2&fish_process_type_id={$this->ptEntier->id}");
    $resPage->assertStatus(200);
    expect($resPage->json('shippings'))->toHaveCount(1);
    expect($resPage->json('shippings.0.id'))->toBe($sPriorEntier->id);
});

// =========================================================================
// 3. GRAPHQL PARITY: POLYMORPHIC STOCKABLE FIELDS + FILTERING
// =========================================================================

test('graphql charges, productions, and shippings queries expose fish_family_id, fish_process_type_id, and fish_process_type safely on mixed polymorphic details and support filtering', function () {
    $today = now()->format('Y-m-d');

    // Charge A: mixed Fish (Entier) + Guano + Package + NULL
    $chargeA = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 500,
        'total_price' => 5000,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeA->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 300,
        'unit_price' => 10,
        'total_price' => 3000,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeA->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 200,
        'unit_price' => 5,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeA->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 10,
        'unit_price' => 5,
        'total_price' => 50,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeA->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 100,
    ]);

    // Charge B: Fish (HGT)
    $chargeB = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 200,
        'total_price' => 2400,
    ]);
    DetailCharge::create([
        'charge_id' => $chargeB->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 200,
        'unit_price' => 12,
        'total_price' => 2400,
    ]);

    // Production A (Entier + Guano) and Production B (Filet)
    $prodA = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 400,
        'total_price' => 4000,
    ]);
    DetailProduction::create([
        'production_id' => $prodA->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 300,
        'unit_price' => 10,
        'total_price' => 3000,
    ]);
    DetailProduction::create([
        'production_id' => $prodA->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 100,
        'unit_price' => 4,
        'total_price' => 400,
    ]);

    $prodB = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 200,
        'total_price' => 4400,
    ]);
    DetailProduction::create([
        'production_id' => $prodB->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 200,
        'unit_price' => 22,
        'total_price' => 4400,
    ]);

    // Shipping A (HGT + Package) and Shipping B (Filet)
    $shipA = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 350,
        'total_price' => 6300,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 350,
        'unit_price' => 18,
        'total_price' => 6300,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipA->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 15,
        'unit_price' => 5,
        'total_price' => 75,
    ]);

    $shipB = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 250,
        'total_price' => 6250,
    ]);
    DetailShipping::create([
        'shipping_id' => $shipB->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 250,
        'unit_price' => 25,
        'total_price' => 6250,
    ]);

    // 1. Unfiltered query with mixed polymorphic stockable fields (also passing null optional vars like appGraphql.js)
    $queryAll = 'query($date_start: String, $date_end: String, $per_page: Int, $page: Int, $all: Boolean) {
        charges(date_start: $date_start, date_end: $date_end, per_page: $per_page, page: $page, all: $all) {
            id
            detail_charges {
                stockable_type
                stockable_id
                stockable {
                    id
                    name
                    fish_family_id
                    fish_process_type_id
                    fish_process_type { id name productivity_color }
                }
            }
        }
        productions(all: true) {
            id
            detail_productions {
                stockable_type
                stockable_id
                stockable {
                    id
                    name
                    fish_family_id
                    fish_process_type_id
                    fish_process_type { id name productivity_color }
                }
            }
        }
        shippings(all: true) {
            id
            detail_shippings {
                stockable_type
                stockable_id
                stockable {
                    id
                    name
                    fish_family_id
                    fish_process_type_id
                    fish_process_type { id name productivity_color }
                }
            }
        }
        charge(id: "' . $chargeA->id . '") {
            id
            detail_charges {
                stockable_type
                stockable { fish_family_id fish_process_type_id fish_process_type { id name productivity_color } }
            }
        }
        production(id: "' . $prodA->id . '") {
            id
            detail_productions {
                stockable_type
                stockable { fish_family_id fish_process_type_id fish_process_type { id name productivity_color } }
            }
        }
        shipping(id: "' . $shipA->id . '") {
            id
            detail_shippings {
                stockable_type
                stockable { fish_family_id fish_process_type_id fish_process_type { id name productivity_color } }
            }
        }
    }';

    $resAll = $this->postJson('/api/graphql', [
        'query' => $queryAll,
        'variables' => [
            'date_start' => null,
            'date_end' => null,
            'per_page' => null,
            'page' => null,
            'all' => true,
        ],
    ]);

    $resAll->assertStatus(200);
    expect($resAll->json('errors'))->toBeNull();

    // Verify Charge A mixed polymorphic details via GraphQL
    $gqlChargeA = collect($resAll->json('data.charges'))->firstWhere('id', (string) $chargeA->id);
    expect($gqlChargeA)->not->toBeNull();
    $gqlDetails = collect($gqlChargeA['detail_charges']);

    $gqlFish = $gqlDetails->firstWhere('stockable_type', 'FishType');
    expect($gqlFish['stockable']['fish_family_id'])->toBe($this->family->id);
    expect($gqlFish['stockable']['fish_process_type_id'])->toBe($this->ptEntier->id);
    expect($gqlFish['stockable']['fish_process_type'])->toMatchArray([
        'id' => (string) $this->ptEntier->id,
        'name' => 'Entier',
        'productivity_color' => '#4CAF50',
    ]);

    $gqlGuano = $gqlDetails->firstWhere('stockable_type', 'GuanoType');
    expect($gqlGuano['stockable']['fish_family_id'])->toBeNull();
    expect($gqlGuano['stockable']['fish_process_type_id'])->toBeNull();
    expect($gqlGuano['stockable']['fish_process_type'])->toBeNull();

    $gqlPkg = $gqlDetails->firstWhere('stockable_type', 'PackageType');
    expect($gqlPkg['stockable']['fish_family_id'])->toBeNull();
    expect($gqlPkg['stockable']['fish_process_type_id'])->toBeNull();
    expect($gqlPkg['stockable']['fish_process_type'])->toBeNull();

    $gqlNull = $gqlDetails->first(fn ($d) => $d['stockable_type'] === null);
    expect($gqlNull['stockable'])->toBeNull();

    // Verify single-item GraphQL queries (charge, production, shipping)
    $singleChargeFish = collect($resAll->json('data.charge.detail_charges'))->firstWhere('stockable_type', 'FishType');
    expect($singleChargeFish['stockable']['fish_process_type']['name'])->toBe('Entier');

    $singleProdFish = collect($resAll->json('data.production.detail_productions'))->firstWhere('stockable_type', 'FishType');
    expect($singleProdFish['stockable']['fish_process_type']['name'])->toBe('Entier');

    $singleShipFish = collect($resAll->json('data.shipping.detail_shippings'))->firstWhere('stockable_type', 'FishType');
    expect($singleShipFish['stockable']['fish_process_type']['name'])->toBe('HGT');

    // 2. Filtered GraphQL queries via fish_process_type_ids and fish_process_type_id
    $queryFiltered = 'query($cIds: [Int], $pId: Int, $sIds: [Int]) {
        charges(all: true, fish_process_type_ids: $cIds) { id }
        productions(all: true, fish_process_type_id: $pId) { id }
        shippings(all: true, fish_process_type_ids: $sIds) { id }
    }';

    $resFiltered = $this->postJson('/api/graphql', [
        'query' => $queryFiltered,
        'variables' => [
            'cIds' => [$this->ptHgt->id],
            'pId' => $this->ptFilet->id,
            'sIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);

    $resFiltered->assertStatus(200);
    expect($resFiltered->json('errors'))->toBeNull();
    expect(collect($resFiltered->json('data.charges'))->pluck('id')->all())->toBe([(string) $chargeB->id]);
    expect(collect($resFiltered->json('data.productions'))->pluck('id')->all())->toBe([(string) $prodB->id]);
    expect(collect($resFiltered->json('data.shippings'))->pluck('id')->sort()->values()->all())
        ->toBe(collect([(string) $shipA->id, (string) $shipB->id])->sort()->values()->all());
});

// =========================================================================
// 4. LEAST-PRIVILEGE PERMISSIONS ON /api/fish-process-types
// =========================================================================

test('GET /api/fish-process-types allows least-privilege view users and blocks POST with 403', function (string $permission) {
    $scopedUser = createUserWithPermissions([$permission]);
    Sanctum::actingAs($scopedUser);

    $getRes = $this->getJson('/api/fish-process-types');
    $getRes->assertStatus(200);
    expect(collect($getRes->json('fish_process_types'))->pluck('name')->all())
        ->toContain('Entier', 'HGT', 'Filet');

    $postRes = $this->postJson('/api/fish-process-types', [
        'name' => 'Unauthorized Process ' . $permission,
        'productivity_color' => '#111111',
    ]);
    $postRes->assertStatus(403);
})->with([
    'charges.view only' => ['charges.view'],
    'production.view only' => ['production.view'],
    'shippings.view only' => ['shippings.view'],
]);

test('GET /api/fish-process-types denies user without any permitted view scope', function () {
    $unrelatedUser = createUserWithPermissions(['workforce.view']);
    Sanctum::actingAs($unrelatedUser);

    $this->getJson('/api/fish-process-types')->assertStatus(403);
});

// =========================================================================
// 5. WEBSOCKET BROADCAST PAYLOAD BUDGET (< 8500 BYTES WITH fish_process_type)
// =========================================================================

test('BroadcastPayloadHelper::compact stays strictly under 8500 bytes on Charge, Production, and Shipping payloads with fish_process_type loaded', function () {
    $today = now()->format('Y-m-d');

    // Charge with 40 FishType details (triggers compaction safely while small record preserves details)
    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 4000,
        'total_price' => 40000,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);

    // Small Charge keeps fish_process_type intact on the wire
    $smallChargeLoaded = app(ChargesDomainService::class)->loadChargeRelations($charge->fresh());
    $smallCompacted = BroadcastPayloadHelper::compact('Charge', $smallChargeLoaded->toArray());
    expect($smallCompacted['detail_charges'][0]['stockable']['fish_process_type']['name'])->toBe('Entier');
    expect(BroadcastPayloadHelper::encodedBytes($smallCompacted))->toBeLessThan(8500);
    expect(BroadcastPayloadHelper::wireEscapedBytes($smallCompacted))->toBeLessThan(8500);

    // Heavy 40-detail Charge, Production, and Shipping all stay strictly < 8500 bytes
    for ($i = 0; $i < 39; $i++) {
        DetailCharge::create([
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $this->detailChargeCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishHgt->id,
            'article_description' => "Heavy line {$i}",
            'weight' => 100,
            'unit_price' => 10,
            'total_price' => 1000,
        ]);
    }
    $heavyChargeLoaded = app(ChargesDomainService::class)->loadChargeRelations($charge->fresh());
    $heavyChargeCompact = BroadcastPayloadHelper::compact('Charge', $heavyChargeLoaded->toArray());
    $chargeEvent = new ModelChanged('Charge', 'updated', $charge->id, 'Admin', $heavyChargeCompact, $this->admin->id, 'charges.view');
    expect(BroadcastPayloadHelper::encodedBytes($heavyChargeCompact))->toBeLessThan(8500);
    expect(BroadcastPayloadHelper::wireEscapedBytes($heavyChargeCompact))->toBeLessThan(8500);
    expect(strlen(json_encode($chargeEvent->broadcastWith())))->toBeLessThan(8500);

    $production = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 4000,
        'total_price' => 48000,
    ]);
    for ($i = 0; $i < 40; $i++) {
        DetailProduction::create([
            'production_id' => $production->id,
            'detail_production_category_id' => $this->detailProdCategory->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->fishFilet->id,
            'article_description' => "Prod line {$i}",
            'weight' => 100,
            'unit_price' => 12,
            'total_price' => 1200,
        ]);
    }
    $heavyProdLoaded = app(ProductionDomainService::class)->loadProductionRelations($production->fresh());
    $heavyProdCompact = BroadcastPayloadHelper::compact('Production', $heavyProdLoaded->toArray());
    $prodEvent = new ModelChanged('Production', 'updated', $production->id, 'Admin', $heavyProdCompact, $this->admin->id, 'production.view');
    expect(BroadcastPayloadHelper::encodedBytes($heavyProdCompact))->toBeLessThan(8500);
    expect(BroadcastPayloadHelper::wireEscapedBytes($heavyProdCompact))->toBeLessThan(8500);
    expect(strlen(json_encode($prodEvent->broadcastWith())))->toBeLessThan(8500);

    $shipping = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 4000,
        'total_price' => 72000,
    ]);
    for ($i = 0; $i < 40; $i++) {
        DetailShipping::create([
            'shipping_id' => $shipping->id,
            'detail_shipping_category_id' => $this->detailShipCategory->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->fishEntier->id,
            'article_description' => "Ship line {$i}",
            'weight' => 100,
            'unit_price' => 18,
            'total_price' => 1800,
        ]);
    }
    $heavyShipLoaded = app(ShippingsDomainService::class)->loadShippingRelations($shipping->fresh());
    $heavyShipCompact = BroadcastPayloadHelper::compact('Shipping', $heavyShipLoaded->toArray());
    $shipEvent = new ModelChanged('Shipping', 'updated', $shipping->id, 'Admin', $heavyShipCompact, $this->admin->id, 'shippings.view');
    expect(BroadcastPayloadHelper::encodedBytes($heavyShipCompact))->toBeLessThan(8500);
    expect(BroadcastPayloadHelper::wireEscapedBytes($heavyShipCompact))->toBeLessThan(8500);
    expect(strlen(json_encode($shipEvent->broadcastWith())))->toBeLessThan(8500);
});

// =========================================================================
// 6. DETAIL-LEVEL FILTERING ON MIXED-DETAIL PARENTS (REST + GRAPHQL)
// =========================================================================

test('Charge mixed-detail parent filters detail_charges by single and multi fish_process_type_id(s) in REST and GraphQL while preserving nested relations and FQCN support', function () {
    $today = now()->format('Y-m-d');
    $warehouse = Warehouse::create([
        'name' => 'Chambre Froide Charge',
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $fishDeletedHgt = FishType::create([
        'name_fr' => 'Maquereau HGT Supprime',
        'name_en' => 'Deleted Mackerel HGT',
        'name_es' => 'Caballa HGT Eliminada',
        'name_in_invoice' => 'DELETED HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);
    $fishDeletedHgt->delete();

    $mixedCharge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 0,
        'total_price' => 0,
    ]);

    // 1. FishType(Entier) alias
    $dEntier = DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 500,
        'unit_price' => 10,
        'total_price' => 5000,
    ]);

    // 2. FishType(HGT) alias
    $dHgt = DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 300,
        'unit_price' => 12,
        'total_price' => 3600,
    ]);

    // 3. FishType(Filet) legacy FQCN ('App\Models\FishType')
    $dFiletFqcn = DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 250,
        'unit_price' => 18,
        'total_price' => 4500,
    ]);

    // 4. GuanoType
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 200,
        'unit_price' => 4,
        'total_price' => 800,
    ]);

    // 5. PackageType
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 40,
        'unit_price' => 5,
        'total_price' => 200,
    ]);

    // 6. NULL stockable
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'article_description' => 'Service glace',
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 150,
    ]);

    // 7. Soft-deleted FishType(HGT)
    DetailCharge::create([
        'charge_id' => $mixedCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 100,
        'unit_price' => 12,
        'total_price' => 1200,
    ]);

    // Non-matching parent (Entier + soft-deleted FQCN FishType(HGT)) must be excluded by HGT / [HGT, Filet]
    $nonMatchingCharge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $nonMatchingCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);
    DetailCharge::create([
        'charge_id' => $nonMatchingCharge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 50,
        'unit_price' => 12,
        'total_price' => 600,
    ]);

    // --- REST: Unfiltered returns all 7 details unchanged ---
    $resUnfiltered = $this->getJson('/api/charges/get_charges');
    $resUnfiltered->assertStatus(200);
    $unfilteredMixed = collect($resUnfiltered->json('charges'))->firstWhere('id', $mixedCharge->id);
    expect($unfilteredMixed)->not->toBeNull();
    expect($unfilteredMixed['detail_charges'])->toHaveCount(7);

    // --- REST: Single filter HGT returns ONLY the 1 active HGT detail + all nested relations ---
    $resHgt = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptHgt->id}");
    $resHgt->assertStatus(200);
    expect(collect($resHgt->json('charges'))->pluck('id')->all())->toBe([$mixedCharge->id]);
    $hgtDetails = $resHgt->json('charges.0.detail_charges');
    expect($hgtDetails)->toHaveCount(1);
    expect($hgtDetails[0]['id'])->toBe($dHgt->id);
    expect($hgtDetails[0]['stockable']['id'])->toBe($this->fishHgt->id);
    expect($hgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($hgtDetails[0]['warehouse'])->toMatchArray([
        'id' => $warehouse->id,
        'name' => 'Chambre Froide Charge',
    ]);
    expect($hgtDetails[0]['package_type'])->toMatchArray([
        'id' => $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($hgtDetails[0]['detail_charge_category'])->toMatchArray([
        'id' => $this->detailChargeCategory->id,
        'name_fr' => 'Detail Charge Poisson',
    ]);

    // --- REST: Single filter Filet returns ONLY the 1 legacy FQCN ('App\Models\FishType') detail ---
    $resFilet = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptFilet->id}");
    $resFilet->assertStatus(200);
    expect(collect($resFilet->json('charges'))->pluck('id')->all())->toBe([$mixedCharge->id]);
    $filetDetails = $resFilet->json('charges.0.detail_charges');
    expect($filetDetails)->toHaveCount(1);
    expect($filetDetails[0]['id'])->toBe($dFiletFqcn->id);
    expect($filetDetails[0]['stockable_type'])->toBe(FishType::class);
    expect($filetDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptFilet->id,
        'name' => 'Filet',
        'productivity_color' => '#2196F3',
    ]);
    expect($filetDetails[0]['warehouse']['id'])->toBe($warehouse->id);
    expect($filetDetails[0]['package_type']['id'])->toBe($this->packageType->id);
    expect($filetDetails[0]['detail_charge_category']['id'])->toBe($this->detailChargeCategory->id);

    // --- REST: Multi-select [HGT, Filet] returns ONLY the 2 matching details (alias + FQCN) ---
    $resMulti = $this->getJson("/api/charges/get_charges?fish_process_type_ids[]={$this->ptHgt->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    expect(collect($resMulti->json('charges'))->pluck('id')->all())->toBe([$mixedCharge->id]);
    $multiDetails = collect($resMulti->json('charges.0.detail_charges'));
    expect($multiDetails)->toHaveCount(2);
    expect($multiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([$dHgt->id, $dFiletFqcn->id])->sort()->values()->all());
    foreach ($multiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([$this->ptHgt->id, $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe($warehouse->id);
        expect($detail['package_type']['id'])->toBe($this->packageType->id);
        expect($detail['detail_charge_category']['id'])->toBe($this->detailChargeCategory->id);
    }

    // --- GraphQL: Unfiltered, single HGT, single Filet (FQCN), and multi [HGT, Filet] ---
    $gql = 'query($singleId: Int, $multiIds: [Int]) {
        unfiltered: charges(all: true) {
            id
            detail_charges { id }
        }
        singleHgt: charges(all: true, fish_process_type_id: $singleId) {
            id
            detail_charges {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_charge_category { id name_fr }
            }
        }
        multi: charges(all: true, fish_process_type_ids: $multiIds) {
            id
            detail_charges {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_charge_category { id name_fr }
            }
        }
    }';

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'singleId' => $this->ptHgt->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    $gqlUnfilteredMixed = collect($gqlRes->json('data.unfiltered'))->firstWhere('id', (string) $mixedCharge->id);
    expect($gqlUnfilteredMixed['detail_charges'])->toHaveCount(7);

    expect(collect($gqlRes->json('data.singleHgt'))->pluck('id')->all())->toBe([(string) $mixedCharge->id]);
    $gqlHgtDetails = $gqlRes->json('data.singleHgt.0.detail_charges');
    expect($gqlHgtDetails)->toHaveCount(1);
    expect($gqlHgtDetails[0]['id'])->toBe((string) $dHgt->id);
    expect($gqlHgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => (string) $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($gqlHgtDetails[0]['warehouse'])->toMatchArray([
        'id' => (string) $warehouse->id,
        'name' => 'Chambre Froide Charge',
    ]);
    expect($gqlHgtDetails[0]['package_type'])->toMatchArray([
        'id' => (string) $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($gqlHgtDetails[0]['detail_charge_category'])->toMatchArray([
        'id' => (string) $this->detailChargeCategory->id,
        'name_fr' => 'Detail Charge Poisson',
    ]);

    expect(collect($gqlRes->json('data.multi'))->pluck('id')->all())->toBe([(string) $mixedCharge->id]);
    $gqlMultiDetails = collect($gqlRes->json('data.multi.0.detail_charges'));
    expect($gqlMultiDetails)->toHaveCount(2);
    expect($gqlMultiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([(string) $dHgt->id, (string) $dFiletFqcn->id])->sort()->values()->all());
    expect($gqlMultiDetails->firstWhere('id', (string) $dFiletFqcn->id)['stockable_type'])->toBe(FishType::class);
    foreach ($gqlMultiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([(string) $this->ptHgt->id, (string) $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe((string) $warehouse->id);
        expect($detail['package_type']['id'])->toBe((string) $this->packageType->id);
        expect($detail['detail_charge_category']['id'])->toBe((string) $this->detailChargeCategory->id);
    }

    // --- GraphQL: Single filter Filet specifically verifies FQCN detail row ---
    $gqlFqcnRes = $this->postJson('/api/graphql', [
        'query' => 'query($id: Int) { charges(all: true, fish_process_type_id: $id) { id detail_charges { id stockable_type stockable { fish_process_type { id name } } warehouse { id } package_type { id } detail_charge_category { id } } } }',
        'variables' => ['id' => $this->ptFilet->id],
    ]);
    $gqlFqcnRes->assertStatus(200);
    expect($gqlFqcnRes->json('errors'))->toBeNull();
    expect($gqlFqcnRes->json('data.charges.0.detail_charges'))->toHaveCount(1);
    expect($gqlFqcnRes->json('data.charges.0.detail_charges.0.id'))->toBe((string) $dFiletFqcn->id);
    expect($gqlFqcnRes->json('data.charges.0.detail_charges.0.stockable_type'))->toBe(FishType::class);
    expect($gqlFqcnRes->json('data.charges.0.detail_charges.0.stockable.fish_process_type.name'))->toBe('Filet');
});

test('Production mixed-detail parent filters detail_productions by single and multi fish_process_type_id(s) in REST and GraphQL while preserving nested relations and FQCN support', function () {
    $today = now()->format('Y-m-d');
    $warehouse = Warehouse::create([
        'name' => 'Chambre Froide Production',
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $fishDeletedHgt = FishType::create([
        'name_fr' => 'Maquereau HGT Prod Supprime',
        'name_en' => 'Deleted Prod Mackerel HGT',
        'name_es' => 'Caballa HGT Prod Eliminada',
        'name_in_invoice' => 'DELETED PROD HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);
    $fishDeletedHgt->delete();

    $mixedProd = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 1350,
        'total_price' => 15450,
    ]);

    // 1. FishType(Entier) alias
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 500,
        'unit_price' => 10,
        'total_price' => 5000,
    ]);

    // 2. FishType(HGT) alias
    $dHgt = DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 300,
        'unit_price' => 12,
        'total_price' => 3600,
    ]);

    // 3. FishType(Filet) legacy FQCN ('App\Models\FishType')
    $dFiletFqcn = DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 250,
        'unit_price' => 20,
        'total_price' => 5000,
    ]);

    // 4. GuanoType
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 200,
        'unit_price' => 4,
        'total_price' => 800,
    ]);

    // 5. PackageType
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 30,
        'unit_price' => 5,
        'total_price' => 150,
    ]);

    // 6. NULL stockable
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'article_description' => 'Main oeuvre ligne A',
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 200,
    ]);

    // 7. Soft-deleted FishType(HGT)
    DetailProduction::create([
        'production_id' => $mixedProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 100,
        'unit_price' => 7,
        'total_price' => 700,
    ]);

    // Non-matching parent (Entier + soft-deleted FQCN FishType(HGT))
    $nonMatchingProd = Production::create([
        'date' => $today,
        'production_category_id' => $this->prodCategory->id,
        'total_weight' => 150,
        'total_price' => 1600,
    ]);
    DetailProduction::create([
        'production_id' => $nonMatchingProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
    ]);
    DetailProduction::create([
        'production_id' => $nonMatchingProd->id,
        'detail_production_category_id' => $this->detailProdCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 50,
        'unit_price' => 12,
        'total_price' => 600,
    ]);

    // --- REST: Unfiltered returns all 7 details unchanged ---
    $resUnfiltered = $this->getJson('/api/productions');
    $resUnfiltered->assertStatus(200);
    $unfilteredMixed = collect($resUnfiltered->json('productions'))->firstWhere('id', $mixedProd->id);
    expect($unfilteredMixed)->not->toBeNull();
    expect($unfilteredMixed['detail_productions'])->toHaveCount(7);

    // --- REST: Single filter HGT returns ONLY the 1 active HGT detail + all nested relations ---
    $resHgt = $this->getJson("/api/productions?fish_process_type_id={$this->ptHgt->id}");
    $resHgt->assertStatus(200);
    expect(collect($resHgt->json('productions'))->pluck('id')->all())->toBe([$mixedProd->id]);
    $hgtDetails = $resHgt->json('productions.0.detail_productions');
    expect($hgtDetails)->toHaveCount(1);
    expect($hgtDetails[0]['id'])->toBe($dHgt->id);
    expect($hgtDetails[0]['stockable']['id'])->toBe($this->fishHgt->id);
    expect($hgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($hgtDetails[0]['warehouse'])->toMatchArray([
        'id' => $warehouse->id,
        'name' => 'Chambre Froide Production',
    ]);
    expect($hgtDetails[0]['package_type'])->toMatchArray([
        'id' => $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($hgtDetails[0]['detail_production_category'])->toMatchArray([
        'id' => $this->detailProdCategory->id,
        'name_fr' => 'Detail Prod Fini',
    ]);

    // --- REST: Single filter Filet returns ONLY the 1 legacy FQCN ('App\Models\FishType') detail ---
    $resFilet = $this->getJson("/api/productions?fish_process_type_id={$this->ptFilet->id}");
    $resFilet->assertStatus(200);
    expect(collect($resFilet->json('productions'))->pluck('id')->all())->toBe([$mixedProd->id]);
    $filetDetails = $resFilet->json('productions.0.detail_productions');
    expect($filetDetails)->toHaveCount(1);
    expect($filetDetails[0]['id'])->toBe($dFiletFqcn->id);
    expect($filetDetails[0]['stockable_type'])->toBe(FishType::class);
    expect($filetDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptFilet->id,
        'name' => 'Filet',
        'productivity_color' => '#2196F3',
    ]);
    expect($filetDetails[0]['warehouse']['id'])->toBe($warehouse->id);
    expect($filetDetails[0]['package_type']['id'])->toBe($this->packageType->id);
    expect($filetDetails[0]['detail_production_category']['id'])->toBe($this->detailProdCategory->id);

    // --- REST: Multi-select [HGT, Filet] returns ONLY the 2 matching details (alias + FQCN) ---
    $resMulti = $this->getJson("/api/productions?fish_process_type_ids[]={$this->ptHgt->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    expect(collect($resMulti->json('productions'))->pluck('id')->all())->toBe([$mixedProd->id]);
    $multiDetails = collect($resMulti->json('productions.0.detail_productions'));
    expect($multiDetails)->toHaveCount(2);
    expect($multiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([$dHgt->id, $dFiletFqcn->id])->sort()->values()->all());
    foreach ($multiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([$this->ptHgt->id, $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe($warehouse->id);
        expect($detail['package_type']['id'])->toBe($this->packageType->id);
        expect($detail['detail_production_category']['id'])->toBe($this->detailProdCategory->id);
    }

    // --- GraphQL: Unfiltered, single HGT, single Filet (FQCN), and multi [HGT, Filet] ---
    $gql = 'query($singleId: Int, $multiIds: [Int]) {
        unfiltered: productions(all: true) {
            id
            detail_productions { id }
        }
        singleHgt: productions(all: true, fish_process_type_id: $singleId) {
            id
            detail_productions {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_production_category { id name_fr }
            }
        }
        multi: productions(all: true, fish_process_type_ids: $multiIds) {
            id
            detail_productions {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_production_category { id name_fr }
            }
        }
    }';

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'singleId' => $this->ptHgt->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    $gqlUnfilteredMixed = collect($gqlRes->json('data.unfiltered'))->firstWhere('id', (string) $mixedProd->id);
    expect($gqlUnfilteredMixed['detail_productions'])->toHaveCount(7);

    expect(collect($gqlRes->json('data.singleHgt'))->pluck('id')->all())->toBe([(string) $mixedProd->id]);
    $gqlHgtDetails = $gqlRes->json('data.singleHgt.0.detail_productions');
    expect($gqlHgtDetails)->toHaveCount(1);
    expect($gqlHgtDetails[0]['id'])->toBe((string) $dHgt->id);
    expect($gqlHgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => (string) $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($gqlHgtDetails[0]['warehouse'])->toMatchArray([
        'id' => (string) $warehouse->id,
        'name' => 'Chambre Froide Production',
    ]);
    expect($gqlHgtDetails[0]['package_type'])->toMatchArray([
        'id' => (string) $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($gqlHgtDetails[0]['detail_production_category'])->toMatchArray([
        'id' => (string) $this->detailProdCategory->id,
        'name_fr' => 'Detail Prod Fini',
    ]);

    expect(collect($gqlRes->json('data.multi'))->pluck('id')->all())->toBe([(string) $mixedProd->id]);
    $gqlMultiDetails = collect($gqlRes->json('data.multi.0.detail_productions'));
    expect($gqlMultiDetails)->toHaveCount(2);
    expect($gqlMultiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([(string) $dHgt->id, (string) $dFiletFqcn->id])->sort()->values()->all());
    expect($gqlMultiDetails->firstWhere('id', (string) $dFiletFqcn->id)['stockable_type'])->toBe(FishType::class);
    foreach ($gqlMultiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([(string) $this->ptHgt->id, (string) $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe((string) $warehouse->id);
        expect($detail['package_type']['id'])->toBe((string) $this->packageType->id);
        expect($detail['detail_production_category']['id'])->toBe((string) $this->detailProdCategory->id);
    }

    // --- GraphQL: Single filter Filet specifically verifies FQCN detail row ---
    $gqlFqcnRes = $this->postJson('/api/graphql', [
        'query' => 'query($id: Int) { productions(all: true, fish_process_type_id: $id) { id detail_productions { id stockable_type stockable { fish_process_type { id name } } warehouse { id } package_type { id } detail_production_category { id } } } }',
        'variables' => ['id' => $this->ptFilet->id],
    ]);
    $gqlFqcnRes->assertStatus(200);
    expect($gqlFqcnRes->json('errors'))->toBeNull();
    expect($gqlFqcnRes->json('data.productions.0.detail_productions'))->toHaveCount(1);
    expect($gqlFqcnRes->json('data.productions.0.detail_productions.0.id'))->toBe((string) $dFiletFqcn->id);
    expect($gqlFqcnRes->json('data.productions.0.detail_productions.0.stockable_type'))->toBe(FishType::class);
    expect($gqlFqcnRes->json('data.productions.0.detail_productions.0.stockable.fish_process_type.name'))->toBe('Filet');
});

test('Shipping mixed-detail parent filters detail_shippings by single and multi fish_process_type_id(s) in REST and GraphQL while preserving nested relations and FQCN support', function () {
    $today = now()->format('Y-m-d');
    $warehouse = Warehouse::create([
        'name' => 'Chambre Froide Expedition',
        'warehouse_type' => 'FishType',
        'stock_type' => 'company',
    ]);

    $fishDeletedHgt = FishType::create([
        'name_fr' => 'Maquereau HGT Ship Supprime',
        'name_en' => 'Deleted Ship Mackerel HGT',
        'name_es' => 'Caballa HGT Ship Eliminada',
        'name_in_invoice' => 'DELETED SHIP HGT',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
        'fish_process_type_id' => $this->ptHgt->id,
    ]);
    $fishDeletedHgt->delete();

    $mixedShip = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 1350,
        'total_price' => 23000,
    ]);

    // 1. FishType(Entier) alias
    DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 500,
        'unit_price' => 14,
        'total_price' => 7000,
    ]);

    // 2. FishType(HGT) alias
    $dHgt = DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 300,
        'unit_price' => 18,
        'total_price' => 5400,
    ]);

    // 3. FishType(Filet) legacy FQCN ('App\Models\FishType')
    $dFiletFqcn = DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishFilet->id,
        'weight' => 250,
        'unit_price' => 26,
        'total_price' => 6500,
    ]);

    // 4. GuanoType
    DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoType->id,
        'weight' => 200,
        'unit_price' => 5,
        'total_price' => 1000,
    ]);

    // 5. PackageType
    DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->packageType->id,
        'nbr_box' => 25,
        'unit_price' => 8,
        'total_price' => 200,
    ]);

    // 6. NULL stockable
    DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'article_description' => 'Transport frigorifique',
        'stockable_type' => null,
        'stockable_id' => null,
        'weight' => 0,
        'unit_price' => 0,
        'total_price' => 1100,
    ]);

    // 7. Soft-deleted FishType(HGT)
    DetailShipping::create([
        'shipping_id' => $mixedShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'warehouse_id' => $warehouse->id,
        'package_type_id' => $this->packageType->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 100,
        'unit_price' => 18,
        'total_price' => 1800,
    ]);

    // Non-matching parent (Entier + soft-deleted FQCN FishType(HGT))
    $nonMatchingShip = Shipping::create([
        'date' => $today,
        'shipping_category_id' => $this->shipCategory->id,
        'client_id' => $this->client->id,
        'total_weight' => 150,
        'total_price' => 2300,
    ]);
    DetailShipping::create([
        'shipping_id' => $nonMatchingShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 100,
        'unit_price' => 14,
        'total_price' => 1400,
    ]);
    DetailShipping::create([
        'shipping_id' => $nonMatchingShip->id,
        'detail_shipping_category_id' => $this->detailShipCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $fishDeletedHgt->id,
        'weight' => 50,
        'unit_price' => 18,
        'total_price' => 900,
    ]);

    // --- REST: Unfiltered returns all 7 details unchanged ---
    $resUnfiltered = $this->getJson('/api/shippings/get_shippings');
    $resUnfiltered->assertStatus(200);
    $unfilteredMixed = collect($resUnfiltered->json('shippings'))->firstWhere('id', $mixedShip->id);
    expect($unfilteredMixed)->not->toBeNull();
    expect($unfilteredMixed['detail_shippings'])->toHaveCount(7);

    // --- REST: Single filter HGT returns ONLY the 1 active HGT detail + all nested relations ---
    $resHgt = $this->getJson("/api/shippings/get_shippings?fish_process_type_id={$this->ptHgt->id}");
    $resHgt->assertStatus(200);
    expect(collect($resHgt->json('shippings'))->pluck('id')->all())->toBe([$mixedShip->id]);
    $hgtDetails = $resHgt->json('shippings.0.detail_shippings');
    expect($hgtDetails)->toHaveCount(1);
    expect($hgtDetails[0]['id'])->toBe($dHgt->id);
    expect($hgtDetails[0]['stockable']['id'])->toBe($this->fishHgt->id);
    expect($hgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($hgtDetails[0]['warehouse'])->toMatchArray([
        'id' => $warehouse->id,
        'name' => 'Chambre Froide Expedition',
    ]);
    expect($hgtDetails[0]['package_type'])->toMatchArray([
        'id' => $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($hgtDetails[0]['detail_shipping_category'])->toMatchArray([
        'id' => $this->detailShipCategory->id,
        'name_fr' => 'Detail Expedition',
    ]);

    // --- REST: Single filter Filet returns ONLY the 1 legacy FQCN ('App\Models\FishType') detail ---
    $resFilet = $this->getJson("/api/shippings/get_shippings?fish_process_type_id={$this->ptFilet->id}");
    $resFilet->assertStatus(200);
    expect(collect($resFilet->json('shippings'))->pluck('id')->all())->toBe([$mixedShip->id]);
    $filetDetails = $resFilet->json('shippings.0.detail_shippings');
    expect($filetDetails)->toHaveCount(1);
    expect($filetDetails[0]['id'])->toBe($dFiletFqcn->id);
    expect($filetDetails[0]['stockable_type'])->toBe(FishType::class);
    expect($filetDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => $this->ptFilet->id,
        'name' => 'Filet',
        'productivity_color' => '#2196F3',
    ]);
    expect($filetDetails[0]['warehouse']['id'])->toBe($warehouse->id);
    expect($filetDetails[0]['package_type']['id'])->toBe($this->packageType->id);
    expect($filetDetails[0]['detail_shipping_category']['id'])->toBe($this->detailShipCategory->id);

    // --- REST: Multi-select [HGT, Filet] returns ONLY the 2 matching details (alias + FQCN) ---
    $resMulti = $this->getJson("/api/shippings/get_shippings?fish_process_type_ids[]={$this->ptHgt->id}&fish_process_type_ids[]={$this->ptFilet->id}");
    $resMulti->assertStatus(200);
    expect(collect($resMulti->json('shippings'))->pluck('id')->all())->toBe([$mixedShip->id]);
    $multiDetails = collect($resMulti->json('shippings.0.detail_shippings'));
    expect($multiDetails)->toHaveCount(2);
    expect($multiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([$dHgt->id, $dFiletFqcn->id])->sort()->values()->all());
    foreach ($multiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([$this->ptHgt->id, $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe($warehouse->id);
        expect($detail['package_type']['id'])->toBe($this->packageType->id);
        expect($detail['detail_shipping_category']['id'])->toBe($this->detailShipCategory->id);
    }

    // --- GraphQL: Unfiltered, single HGT, single Filet (FQCN), and multi [HGT, Filet] ---
    $gql = 'query($singleId: Int, $multiIds: [Int]) {
        unfiltered: shippings(all: true) {
            id
            detail_shippings { id }
        }
        singleHgt: shippings(all: true, fish_process_type_id: $singleId) {
            id
            detail_shippings {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_shipping_category { id name_fr }
            }
        }
        multi: shippings(all: true, fish_process_type_ids: $multiIds) {
            id
            detail_shippings {
                id
                stockable_type
                stockable_id
                stockable { id name fish_process_type_id fish_process_type { id name productivity_color } }
                warehouse { id name }
                package_type { id name_fr }
                detail_shipping_category { id name_fr }
            }
        }
    }';

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => [
            'singleId' => $this->ptHgt->id,
            'multiIds' => [$this->ptHgt->id, $this->ptFilet->id],
        ],
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();

    $gqlUnfilteredMixed = collect($gqlRes->json('data.unfiltered'))->firstWhere('id', (string) $mixedShip->id);
    expect($gqlUnfilteredMixed['detail_shippings'])->toHaveCount(7);

    expect(collect($gqlRes->json('data.singleHgt'))->pluck('id')->all())->toBe([(string) $mixedShip->id]);
    $gqlHgtDetails = $gqlRes->json('data.singleHgt.0.detail_shippings');
    expect($gqlHgtDetails)->toHaveCount(1);
    expect($gqlHgtDetails[0]['id'])->toBe((string) $dHgt->id);
    expect($gqlHgtDetails[0]['stockable']['fish_process_type'])->toMatchArray([
        'id' => (string) $this->ptHgt->id,
        'name' => 'HGT',
        'productivity_color' => '#FF9800',
    ]);
    expect($gqlHgtDetails[0]['warehouse'])->toMatchArray([
        'id' => (string) $warehouse->id,
        'name' => 'Chambre Froide Expedition',
    ]);
    expect($gqlHgtDetails[0]['package_type'])->toMatchArray([
        'id' => (string) $this->packageType->id,
        'name_fr' => 'Carton 20KG',
    ]);
    expect($gqlHgtDetails[0]['detail_shipping_category'])->toMatchArray([
        'id' => (string) $this->detailShipCategory->id,
        'name_fr' => 'Detail Expedition',
    ]);

    expect(collect($gqlRes->json('data.multi'))->pluck('id')->all())->toBe([(string) $mixedShip->id]);
    $gqlMultiDetails = collect($gqlRes->json('data.multi.0.detail_shippings'));
    expect($gqlMultiDetails)->toHaveCount(2);
    expect($gqlMultiDetails->pluck('id')->sort()->values()->all())
        ->toBe(collect([(string) $dHgt->id, (string) $dFiletFqcn->id])->sort()->values()->all());
    expect($gqlMultiDetails->firstWhere('id', (string) $dFiletFqcn->id)['stockable_type'])->toBe(FishType::class);
    foreach ($gqlMultiDetails as $detail) {
        expect($detail['stockable']['fish_process_type']['id'])->toBeIn([(string) $this->ptHgt->id, (string) $this->ptFilet->id]);
        expect($detail['warehouse']['id'])->toBe((string) $warehouse->id);
        expect($detail['package_type']['id'])->toBe((string) $this->packageType->id);
        expect($detail['detail_shipping_category']['id'])->toBe((string) $this->detailShipCategory->id);
    }

    // --- GraphQL: Single filter Filet specifically verifies FQCN detail row ---
    $gqlFqcnRes = $this->postJson('/api/graphql', [
        'query' => 'query($id: Int) { shippings(all: true, fish_process_type_id: $id) { id detail_shippings { id stockable_type stockable { fish_process_type { id name } } warehouse { id } package_type { id } detail_shipping_category { id } } } }',
        'variables' => ['id' => $this->ptFilet->id],
    ]);
    $gqlFqcnRes->assertStatus(200);
    expect($gqlFqcnRes->json('errors'))->toBeNull();
    expect($gqlFqcnRes->json('data.shippings.0.detail_shippings'))->toHaveCount(1);
    expect($gqlFqcnRes->json('data.shippings.0.detail_shippings.0.id'))->toBe((string) $dFiletFqcn->id);
    expect($gqlFqcnRes->json('data.shippings.0.detail_shippings.0.stockable_type'))->toBe(FishType::class);
    expect($gqlFqcnRes->json('data.shippings.0.detail_shippings.0.stockable.fish_process_type.name'))->toBe('Filet');
});

test('mixed-detail parent with both alias and legacy FQCN rows of the same process type returns both active rows and excludes soft-deleted detail and FishType rows', function () {
    $today = now()->format('Y-m-d');

    $charge = Charge::create([
        'date' => $today,
        'charge_category_id' => $this->chargeCategory->id,
        'supplier_id' => $this->supplier->id,
        'total_weight' => 0,
        'total_price' => 0,
    ]);

    $dAlias = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 100,
        'unit_price' => 12,
        'total_price' => 1200,
    ]);
    $dFqcn = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->fishHgt->id,
        'weight' => 150,
        'unit_price' => 12,
        'total_price' => 1800,
    ]);
    $dSoftDeletedDetail = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishHgt->id,
        'weight' => 80,
        'unit_price' => 12,
        'total_price' => 960,
    ]);
    $dSoftDeletedDetail->delete();

    // Unrelated Entier detail on same parent
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $this->detailChargeCategory->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->fishEntier->id,
        'weight' => 200,
        'unit_price' => 10,
        'total_price' => 2000,
    ]);

    $res = $this->getJson("/api/charges/get_charges?fish_process_type_id={$this->ptHgt->id}");
    $res->assertStatus(200);
    expect(collect($res->json('charges'))->pluck('id')->all())->toBe([$charge->id]);
    $details = collect($res->json('charges.0.detail_charges'));
    expect($details)->toHaveCount(2);
    expect($details->pluck('id')->sort()->values()->all())
        ->toBe(collect([$dAlias->id, $dFqcn->id])->sort()->values()->all());
    expect($details->pluck('stockable_type')->sort()->values()->all())
        ->toBe(collect(['FishType', FishType::class])->sort()->values()->all());
    // Parent total_weight stays intact (active details: 100 + 150 + 200 = 450)
    expect((float) $res->json('charges.0.total_weight'))->toBe(450.0);
});
