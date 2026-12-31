<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionPackage;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Notification;
use App\Models\PackageType;
use App\Models\PackageTypePrice;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Audit\AuditPermissionGuard;
use App\Services\Charges\ChargesDomainService;
use App\Services\Kpi\KpiCacheService;
use App\Services\PackagePriceService;
use App\Services\SecondaryPackagingService;
use App\Services\Shippings\ShippingsDomainService;
use App\Services\Stock\StockLotLedgerService;
use App\Services\WarehouseCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    PackageTypePrice::clearCachedRules();
    Cache::forget('auth_bootstrap_data');

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->carton = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
        'type_emballage' => 'Carton',
    ]);

    $this->tray = PackageType::create([
        'name_fr' => 'Barquette 5KG',
        'name_en' => 'Tray 5KG',
        'name_es' => 'Bandeja 5KG',
        'size' => 5,
        'type_emballage' => 'Barquette',
    ]);
});

it('supports full CRUD lifecycle via both flat and package-scoped routes with ongoing normalization', function () {
    Event::fake([ModelChanged::class]);

    // Create dated rule via nested package-scoped route
    $createDated = $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'purchase_unit_price' => 12.5,
        'selling_unit_price' => 15.75,
        'production_unit_price' => 11.25,
        'notes' => 'March seasonal rate',
    ]);

    $createDated->assertStatus(201)
        ->assertJsonPath('package_type_price.package_type_id', $this->carton->id)
        ->assertJsonPath('package_type_price.date_start', '2026-03-01')
        ->assertJsonPath('package_type_price.date_end', '2026-03-31')
        ->assertJsonPath('package_type_price.is_ongoing', false)
        ->assertJsonPath('package_type_price.purchase_unit_price', 12.5)
        ->assertJsonPath('package_type_price.selling_unit_price', 15.75)
        ->assertJsonPath('package_type_price.production_unit_price', 11.25)
        ->assertJsonPath('package_type_price.notes', 'March seasonal rate')
        ->assertJsonStructure([
            'message',
            'package_type_price',
            'recalculation' => ['productions_count', 'details_count', 'total_secondary_packaging_cost'],
            'summary_snackbar' => ['model', 'action', 'title', 'is_ongoing'],
        ]);

    $datedId = (int) $createDated->json('package_type_price.id');

    // Create ongoing rule via flat route (is_ongoing: true forces date_end = null even if date_end was sent)
    $createOngoing = $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => '2026-12-31',
        'is_ongoing' => true,
        'purchase_unit_price' => 10.0,
        'notes' => 'Baseline ongoing',
    ]);

    $createOngoing->assertStatus(201)
        ->assertJsonPath('package_type_price.date_end', null)
        ->assertJsonPath('package_type_price.is_ongoing', true)
        ->assertJsonPath('package_type_price.purchase_unit_price', 10)
        ->assertJsonPath('package_type_price.selling_unit_price', null)
        ->assertJsonPath('package_type_price.production_unit_price', null);

    $ongoingId = (int) $createOngoing->json('package_type_price.id');

    // Create rule for another package type to verify filtering
    $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->tray->id,
        'date_start' => '2026-05-01',
        'is_ongoing' => true,
        'selling_unit_price' => 4.2,
    ])->assertStatus(201);

    // List all rules ordered date_start DESC, id DESC
    $listAll = $this->getJson('/api/package-type-prices')->assertStatus(200);
    $allRows = $listAll->json('package_type_prices');
    expect($allRows)->toHaveCount(3);
    expect($allRows[0]['date_start'])->toBe('2026-05-01');
    expect($allRows[1]['id'])->toBe($datedId);
    expect($allRows[2]['id'])->toBe($ongoingId);

    // Filter by query param & nested route
    $filtered = $this->getJson("/api/package-type-prices?package_type_id={$this->carton->id}")->assertStatus(200);
    expect($filtered->json('package_type_prices'))->toHaveCount(2);

    $nested = $this->getJson("/api/package-types/{$this->carton->id}/prices")->assertStatus(200);
    expect($nested->json('package_type_prices'))->toHaveCount(2);
    expect($this->carton->prices()->count())->toBe(2);

    // Update dated rule -> switch to ongoing & update selling_unit_price
    $updateRes = $this->putJson("/api/package-type-prices/{$datedId}", [
        'date_start' => '2026-04-01',
        'date_end' => '2026-04-30',
        'is_ongoing' => true,
        'purchase_unit_price' => 13.0,
        'selling_unit_price' => null,
        'production_unit_price' => 11.5,
        'notes' => 'Updated to ongoing',
    ]);

    $updateRes->assertStatus(200)
        ->assertJsonPath('package_type_price.date_start', '2026-04-01')
        ->assertJsonPath('package_type_price.date_end', null)
        ->assertJsonPath('package_type_price.is_ongoing', true)
        ->assertJsonPath('package_type_price.purchase_unit_price', 13)
        ->assertJsonPath('package_type_price.selling_unit_price', null)
        ->assertJsonPath('package_type_price.production_unit_price', 11.5)
        ->assertJsonPath('summary_snackbar.action', 'updated');

    // Soft delete rule
    $deleteRes = $this->deleteJson("/api/package-type-prices/{$datedId}");
    $deleteRes->assertStatus(200)
        ->assertJsonPath('summary_snackbar.action', 'deleted')
        ->assertJsonStructure(['message', 'recalculation', 'summary_snackbar']);

    $this->assertSoftDeleted('package_type_prices', ['id' => $datedId]);
    expect($this->getJson("/api/package-types/{$this->carton->id}/prices")->json('package_type_prices'))->toHaveCount(1);

    Event::assertDispatched(ModelChanged::class, fn ($event) => $event->model === 'PackageTypePrice' && $event->action === 'created');
    Event::assertDispatched(ModelChanged::class, fn ($event) => $event->model === 'PackageTypePrice' && $event->action === 'updated');
    Event::assertDispatched(ModelChanged::class, fn ($event) => $event->model === 'PackageTypePrice' && $event->action === 'deleted');
});

it('validates price inputs strictly including 422 when all three prices are null', function () {
    // All 3 prices null -> 422
    $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => null,
        'selling_unit_price' => null,
        'production_unit_price' => null,
    ])->assertStatus(422);

    // Empty strings normalized to null -> 422
    $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-01-01',
        'purchase_unit_price' => '',
        'selling_unit_price' => '',
        'production_unit_price' => '',
    ])->assertStatus(422);

    // date_end before date_start -> 422
    $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-05-10',
        'date_end' => '2026-05-01',
        'purchase_unit_price' => 5.0,
    ])->assertStatus(422);

    // Negative price -> 422
    $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-05-01',
        'purchase_unit_price' => -1,
    ])->assertStatus(422);

    // Zero price is valid (non-null)
    $zeroRule = $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-05-01',
        'purchase_unit_price' => 0,
    ])->assertStatus(201);

    $ruleId = (int) $zeroRule->json('package_type_price.id');
    expect($zeroRule->json('package_type_price.purchase_unit_price'))->toBe(0);

    // Updating rule to clear all 3 prices -> 422
    $this->putJson("/api/package-type-prices/{$ruleId}", [
        'date_start' => '2026-05-01',
        'purchase_unit_price' => null,
        'selling_unit_price' => null,
        'production_unit_price' => null,
    ])->assertStatus(422);
});

it('enforces RBAC permissions for read/resolve vs settings write routes', function () {
    $existing = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => 9.5,
    ]);

    // 1. Module viewer (charges.view only) -> 200 on reads/resolve, 403 on writes
    $viewerRole = Role::create([
        'name' => 'Charges Viewer',
        'is_super_admin' => false,
        'permissions' => ['charges.view'],
    ]);
    $viewer = User::factory()->create(['role_id' => $viewerRole->id, 'is_active' => true]);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/package-type-prices')->assertStatus(200);
    $this->getJson("/api/package-types/{$this->carton->id}/prices")->assertStatus(200);
    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-02-01&type=purchase")
        ->assertStatus(200)
        ->assertJsonPath('resolved_unit_price', 9.5);

    $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-02-01',
        'purchase_unit_price' => 11.0,
    ])->assertStatus(403);

    $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-02-01',
        'purchase_unit_price' => 11.0,
    ])->assertStatus(403);

    $this->putJson("/api/package-type-prices/{$existing->id}", [
        'date_start' => '2026-01-01',
        'purchase_unit_price' => 10.5,
    ])->assertStatus(403);

    $this->deleteJson("/api/package-type-prices/{$existing->id}")->assertStatus(403);

    // 2. Unrelated permission role -> 403 on reads & resolve
    $otherRole = Role::create([
        'name' => 'Spare Parts Only',
        'is_super_admin' => false,
        'permissions' => ['spare_parts.view'],
    ]);
    $otherUser = User::factory()->create(['role_id' => $otherRole->id, 'is_active' => true]);
    Sanctum::actingAs($otherUser);

    $this->getJson('/api/package-type-prices')->assertStatus(403);
    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}")->assertStatus(403);

    // 3. Dedicated settings.packages holder -> full CRUD allowed
    $pkgSettingsRole = Role::create([
        'name' => 'Package Settings Manager',
        'is_super_admin' => false,
        'permissions' => ['settings.packages'],
    ]);
    $pkgManager = User::factory()->create(['role_id' => $pkgSettingsRole->id, 'is_active' => true]);
    Sanctum::actingAs($pkgManager);

    $created = $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-03-01',
        'selling_unit_price' => 14.0,
    ])->assertStatus(201);

    $createdId = (int) $created->json('package_type_price.id');

    $this->putJson("/api/package-type-prices/{$createdId}", [
        'date_start' => '2026-03-01',
        'selling_unit_price' => 14.5,
    ])->assertStatus(200);

    $this->deleteJson("/api/package-type-prices/{$createdId}")->assertStatus(200);
});

it('resolves dated over ongoing precedence, per-role inheritance, tie-breaking, and /resolve endpoint', function () {
    // Baseline ongoing from Jan 1 with all 3 prices
    $ongoingOld = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => 10.0,
        'selling_unit_price' => 15.0,
        'production_unit_price' => 8.5,
    ]);

    // Newer ongoing from Jul 10 overriding ONLY purchase_unit_price
    $ongoingNew = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-07-10',
        'date_end' => null,
        'purchase_unit_price' => 12.0,
        'selling_unit_price' => null,
        'production_unit_price' => null,
    ]);

    // Dated seasonal rule for July overriding ONLY purchase_unit_price (earlier date_start than ongoingNew,
    // but dated MUST strictly beat ongoing!)
    $datedFirst = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'purchase_unit_price' => 14.0,
        'selling_unit_price' => null,
        'production_unit_price' => null,
    ]);

    // Same date_start dated rule -> higher id MUST win tie-breaker
    $datedSecond = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'purchase_unit_price' => 14.75,
        'selling_unit_price' => null,
        'production_unit_price' => null,
    ]);

    // On 2026-07-15: datedSecond (14.75) beats datedFirst (14.0) & beats ongoingNew (12.0),
    // while selling (15.0) & production (8.5) inherit from ongoingOld!
    $midJuly = $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-07-15&type=purchase")
        ->assertStatus(200)
        ->assertJsonPath('purchase_unit_price', 14.75)
        ->assertJsonPath('selling_unit_price', 15)
        ->assertJsonPath('production_unit_price', 8.5)
        ->assertJsonPath('purchase_rule_id', $datedSecond->id)
        ->assertJsonPath('selling_rule_id', $ongoingOld->id)
        ->assertJsonPath('production_rule_id', $ongoingOld->id)
        ->assertJsonPath('resolved_unit_price', 14.75)
        ->assertJsonPath('resolved_rule_id', $datedSecond->id);

    // On 2026-08-01 (after dated expires): purchase uses ongoingNew (12.0), others inherit ongoingOld
    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-08-01&type=selling")
        ->assertStatus(200)
        ->assertJsonPath('purchase_unit_price', 12)
        ->assertJsonPath('purchase_rule_id', $ongoingNew->id)
        ->assertJsonPath('selling_unit_price', 15)
        ->assertJsonPath('production_unit_price', 8.5)
        ->assertJsonPath('resolved_unit_price', 15);

    // Before earliest rule (2025-12-31): all null
    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2025-12-31&type=production")
        ->assertStatus(200)
        ->assertJsonPath('purchase_unit_price', null)
        ->assertJsonPath('selling_unit_price', null)
        ->assertJsonPath('production_unit_price', null)
        ->assertJsonPath('resolved_unit_price', null);

    // Unsorted collection passed directly to resolveRuleFromCollection still obeys exact precedence
    $unsorted = collect([$ongoingNew, $datedFirst, $ongoingOld, $datedSecond]);
    $resolved = PackageTypePrice::resolveRuleFromCollection($unsorted, $this->carton->id, '2026-07-15', 'purchase_unit_price');
    expect($resolved?->id)->toBe($datedSecond->id);
});

it('evaluates detail price mismatches and attaches them to Charges and Shippings accurately', function () {
    $rule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => 10.0,
        'selling_unit_price' => 16.0,
        'production_unit_price' => 9.0,
    ]);

    // Direct evaluateDetailPrice checks
    $nonPkg = PackagePriceService::evaluateDetailPrice('FishType', $this->carton->id, 99.0, '2026-04-01', 'purchase_unit_price');
    expect($nonPkg)->toBe([
        'expected_unit_price' => null,
        'price_mismatch' => false,
        'price_difference' => null,
        'price_mismatch_direction' => null,
        'price_rule_id' => null,
        'price_rule_source' => null,
        'price_rule_is_readonly' => false,
    ]);

    $exactMatch = PackagePriceService::evaluateDetailPrice('PackageType', $this->carton->id, 10.004, '2026-04-01', 'purchase_unit_price');
    expect($exactMatch['price_mismatch'])->toBeFalse();
    expect($exactMatch['expected_unit_price'])->toBe(10.0);
    expect($exactMatch['price_rule_id'])->toBe($rule->id);
    expect($exactMatch['price_rule_source'])->toBe('package');
    expect($exactMatch['price_rule_is_readonly'])->toBeFalse();

    $higher = PackagePriceService::evaluateDetailPrice('App\\Models\\PackageType', $this->carton->id, 12.25, '2026-04-01', 'purchase_unit_price');
    expect($higher['price_mismatch'])->toBeTrue();
    expect($higher['price_difference'])->toBe(2.25);
    expect($higher['price_mismatch_direction'])->toBe('higher');

    $lower = PackagePriceService::evaluateDetailPrice('PackageType', $this->carton->id, 14.5, '2026-04-01', 'selling_unit_price');
    expect($lower['price_mismatch'])->toBeTrue();
    expect($lower['price_difference'])->toBe(-1.5);
    expect($lower['price_mismatch_direction'])->toBe('lower');

    // End-to-end Charge + DetailCharge attachment (including FishType row carrying package_type_id!)
    $supplier = Supplier::create(['name' => 'Supplier Pkg Test']);
    $chargeCat = ChargeCategory::create(['name' => 'Packaging Purchase']);
    $pkgDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'FishType',
    ]);
    $family = FishFamily::create(['name_fr' => 'Pelagique', 'name_en' => 'Pelagic', 'name_es' => 'Pelagico']);
    $fish = FishType::create([
        'name_fr' => 'Sardine',
        'name_en' => 'Sardine',
        'name_es' => 'Sardina',
        'name_in_invoice' => 'SARDINE',
        'type' => 'fresh',
        'fish_family_id' => $family->id,
    ]);

    $charge = Charge::create([
        'date' => '2026-04-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_price' => 0,
        'total_weight' => 0,
    ]);

    $dcMismatch = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $pkgDetailCat->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton->id,
        'weight' => 0,
        'nbr_box' => 10,
        'unit_price' => 11.50,
        'total_price' => 115.0,
    ]);

    $dcFishWithContainer = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $fishDetailCat->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fish->id,
        'package_type_id' => $this->carton->id,
        'weight' => 100,
        'nbr_box' => 5,
        'unit_price' => 25.00,
        'total_price' => 2500.0,
    ]);

    $freshCharge = Charge::with('detailCharges')->findOrFail($charge->id);
    $paginator = new LengthAwarePaginator(collect([$freshCharge]), 1, 15, 1);
    PackagePriceService::attachChargeMismatches($paginator);

    $chargeArr = $freshCharge->toArray();
    expect($chargeArr['has_package_price_mismatch'])->toBeTrue();
    expect($chargeArr['package_price_mismatch_count'])->toBe(1);

    $pkgLine = collect($chargeArr['detail_charges'])->firstWhere('id', $dcMismatch->id);
    $fishLine = collect($chargeArr['detail_charges'])->firstWhere('id', $dcFishWithContainer->id);

    expect($pkgLine['price_mismatch'])->toBeTrue();
    expect($pkgLine['expected_unit_price'])->toBe(10.0);
    expect($pkgLine['price_difference'])->toBe(1.5);
    expect($pkgLine['price_mismatch_direction'])->toBe('higher');
    expect($pkgLine['price_rule_id'])->toBe($rule->id);

    expect($fishLine['price_mismatch'])->toBeFalse();
    expect($fishLine['expected_unit_price'])->toBeNull();

    // End-to-end Shipping + DetailShipping attachment using selling_unit_price
    $client = Client::create(['name' => 'Client Pkg Test']);
    $shipCat = ShippingCategory::create(['name' => 'Packaging Sale']);
    $shipDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);

    $shipping = Shipping::create([
        'date' => '2026-04-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'total_price' => 140.0,
        'total_weight' => 0,
    ]);

    $dsMismatch = DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $shipDetailCat->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton->id,
        'weight' => 0,
        'nbr_box' => 10,
        'unit_price' => 14.0,
        'total_price' => 140.0,
    ]);

    $freshShipping = Shipping::findOrFail($shipping->id); // intentionally without eager load to test auto batch-load
    PackagePriceService::attachShippingMismatches($freshShipping);

    $shipArr = $freshShipping->toArray();
    expect($shipArr['has_package_price_mismatch'])->toBeTrue();
    expect($shipArr['package_price_mismatch_count'])->toBe(1);

    $shipLine = collect($shipArr['detail_shippings'])->firstWhere('id', $dsMismatch->id);
    expect($shipLine['price_mismatch'])->toBeTrue();
    expect($shipLine['expected_unit_price'])->toBe(16.0);
    expect($shipLine['price_difference'])->toBe(-2.0);
    expect($shipLine['price_mismatch_direction'])->toBe('lower');
});

it('includes package_type_prices in /api/me bootstrap and invalidates caches and plumbing cleanly', function () {
    // Verify plumbing registrations
    expect(WarehouseCacheService::isInvalidatingModel('PackageTypePrice'))->toBeTrue();
    expect(KpiCacheService::isInvalidatingModel('PackageTypePrice'))->toBeTrue();
    expect(AuditPermissionGuard::GENERAL_AUDIT_TYPE_PERMISSIONS['PackageTypePrice'] ?? null)
        ->toBe(['settings.packages', 'settings.manage']);
    expect(Notification::permissionMap()['PackageTypePrice'] ?? null)
        ->toBe('settings.packages');

    // Prime bootstrap & static caches when empty
    $meEmpty = $this->getJson('/api/me')->assertStatus(200);
    expect($meEmpty->json('package_type_prices'))->toBe([]);
    expect(PackageTypePrice::getAllRulesCached())->toHaveCount(0);

    $whVersionBefore = WarehouseCacheService::getVersion();
    $kpiVersionBefore = KpiCacheService::getVersion();

    // Create rule via controller -> must clear static cache, bump warehouse & KPI cache versions, and bust /api/me cache
    $created = $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-06-01',
        'is_ongoing' => true,
        'purchase_unit_price' => 11.25,
        'selling_unit_price' => 14.5,
        'production_unit_price' => 10.0,
    ])->assertStatus(201);

    $ruleId = (int) $created->json('package_type_price.id');

    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($whVersionBefore);
    expect(KpiCacheService::getVersion())->toBeGreaterThan($kpiVersionBefore);
    expect(PackageTypePrice::getAllRulesCached())->toHaveCount(1);
    expect(PackagePriceService::resolvePrice($this->carton->id, '2026-06-15', 'purchase_unit_price'))->toBe(11.25);

    // /api/me immediately reflects newly created rule
    $meAfterCreate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterCreate->json('package_type_prices'))->toHaveCount(1);
    expect($meAfterCreate->json('package_type_prices.0.id'))->toBe($ruleId);

    // Update rule -> /api/me reflects updated price immediately
    $this->putJson("/api/package-type-prices/{$ruleId}", [
        'date_start' => '2026-06-01',
        'is_ongoing' => true,
        'purchase_unit_price' => 13.75,
        'selling_unit_price' => 14.5,
        'production_unit_price' => 10.0,
    ])->assertStatus(200);

    expect(PackagePriceService::resolvePrice($this->carton->id, '2026-06-15', 'purchase_unit_price'))->toBe(13.75);
    $meAfterUpdate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterUpdate->json('package_type_prices.0.purchase_unit_price'))->toBe(13.75);

    // Delete rule -> cache & /api/me immediately drop it
    $this->deleteJson("/api/package-type-prices/{$ruleId}")->assertStatus(200);
    expect(PackageTypePrice::getAllRulesCached())->toHaveCount(0);
    expect($this->getJson('/api/me')->assertStatus(200)->json('package_type_prices'))->toBe([]);
});

it('exposes Charge package purchase price mismatches end-to-end across REST, GraphQL, and transient-safe model saves', function () {
    $rule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => 10.0,
    ]);

    $supplier = Supplier::create(['name' => 'Armement E2E Charge']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception & Packaging E2E']);
    $pkgDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat E2E',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat E2E',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'FishType',
    ]);
    $family = FishFamily::create(['name_fr' => 'Pelagique E2E', 'name_en' => 'Pelagic E2E', 'name_es' => 'Pelagico E2E']);
    $fish = FishType::create([
        'name_fr' => 'Sardine E2E',
        'name_en' => 'Sardine E2E',
        'name_es' => 'Sardina E2E',
        'name_in_invoice' => 'SARDINE E2E',
        'type' => 'fresh',
        'fish_family_id' => $family->id,
    ]);

    // 1. POST /api/charge with 1 mismatched PackageType line + 1 FishType line carrying package_type_id
    $storeRes = $this->postJson('/api/charge', [
        'date' => '2026-04-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-CHG-E2E-1'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 12.5,
                'total_price' => 125.0,
            ],
            [
                'detail_charge_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $fish->id,
                'package_type_id' => $this->carton->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 25.0,
                'total_price' => 2500.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1);

    $chargeId = (int) $storeRes->json('charge.id');
    $storeDetails = collect($storeRes->json('charge.detail_charges'));
    $storePkg = $storeDetails->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $storeFish = $storeDetails->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));

    expect((float) $storePkg['expected_unit_price'])->toBe(10.0);
    expect($storePkg['price_mismatch'])->toBeTrue();
    expect((float) $storePkg['price_difference'])->toBe(2.5);
    expect($storePkg['price_mismatch_direction'])->toBe('higher');
    expect($storePkg['price_rule_id'])->toBe($rule->id);

    expect($storeFish['price_mismatch'])->toBeFalse();
    expect($storeFish['expected_unit_price'])->toBeNull();
    expect($storeFish['price_rule_id'])->toBeNull();

    // 2. GET /api/charges/get_charges
    $listRes = $this->getJson('/api/charges/get_charges?all=1')->assertStatus(200);
    $listedCharge = collect($listRes->json('charges'))->firstWhere('id', $chargeId);
    expect($listedCharge)->not->toBeNull();
    expect($listedCharge['has_package_price_mismatch'])->toBeTrue();
    expect($listedCharge['package_price_mismatch_count'])->toBe(1);
    $listedPkg = collect($listedCharge['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($listedPkg['price_mismatch'])->toBeTrue();
    expect((float) $listedPkg['price_difference'])->toBe(2.5);

    // 3. GET /api/charge/{id}
    $showRes = $this->getJson("/api/charge/{$chargeId}")->assertStatus(200)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1);
    $showPkg = collect($showRes->json('charge.detail_charges'))->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect((float) $showPkg['expected_unit_price'])->toBe(10.0);
    expect($showPkg['price_mismatch_direction'])->toBe('higher');

    // 4. POST /api/graphql — BOTH charges(all: true) AND charge(id: $id)
    $gqlQuery = <<<'GQL'
query($id: ID!) {
  charges(all: true) {
    id
    has_package_price_mismatch
    package_price_mismatch_count
    detail_charges {
      id
      stockable_type
      unit_price
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
    }
  }
  charge(id: $id) {
    id
    has_package_price_mismatch
    package_price_mismatch_count
    detail_charges {
      id
      stockable_type
      unit_price
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gqlQuery,
        'variables' => ['id' => (string) $chargeId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();

    $gqlListCharge = collect($gqlRes->json('data.charges'))->first(fn ($c) => (int) $c['id'] === $chargeId);
    expect($gqlListCharge['has_package_price_mismatch'])->toBeTrue();
    expect($gqlListCharge['package_price_mismatch_count'])->toBe(1);
    $gqlListPkg = collect($gqlListCharge['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $gqlListFish = collect($gqlListCharge['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    expect((float) $gqlListPkg['expected_unit_price'])->toBe(10.0);
    expect($gqlListPkg['price_mismatch'])->toBeTrue();
    expect((float) $gqlListPkg['price_difference'])->toBe(2.5);
    expect($gqlListPkg['price_mismatch_direction'])->toBe('higher');
    expect($gqlListPkg['price_rule_id'])->toBe($rule->id);
    expect($gqlListFish['price_mismatch'])->toBeFalse();
    expect($gqlListFish['expected_unit_price'])->toBeNull();

    $gqlSingle = $gqlRes->json('data.charge');
    expect($gqlSingle['has_package_price_mismatch'])->toBeTrue();
    expect($gqlSingle['package_price_mismatch_count'])->toBe(1);
    $gqlSinglePkg = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlSinglePkg['price_mismatch'])->toBeTrue();
    expect((float) $gqlSinglePkg['price_difference'])->toBe(2.5);
    expect($gqlSinglePkg['price_rule_id'])->toBe($rule->id);

    // 5. Verify Charge::save() & DetailCharge::save() succeed cleanly AFTER attachment (no transient DB columns)
    $hydratedCharge = Charge::with('detailCharges')->findOrFail($chargeId);
    PackagePriceService::attachChargeMismatches($hydratedCharge);
    $hydratedCharge->description = 'Transient safety check';
    expect($hydratedCharge->save())->toBeTrue();
    $hydratedDetail = $hydratedCharge->detailCharges->first();
    $hydratedDetail->article_description = 'Detail transient safety check';
    expect($hydratedDetail->save())->toBeTrue();

    // 6. PUT /api/charge/{id} -> update unit_price to exact match (10.0), then lower mismatch (8.25)
    $updateMatch = $this->putJson("/api/charge/{$chargeId}", [
        'date' => '2026-04-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-CHG-E2E-1'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 10.0,
                'total_price' => 100.0,
            ],
        ],
    ]);

    $updateMatch->assertStatus(200)
        ->assertJsonPath('charge.has_package_price_mismatch', false)
        ->assertJsonPath('charge.package_price_mismatch_count', 0)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch', false)
        ->assertJsonPath('charge.detail_charges.0.price_rule_id', $rule->id);
    expect((float) $updateMatch->json('charge.detail_charges.0.expected_unit_price'))->toBe(10.0);

    $updateLower = $this->putJson("/api/charge/{$chargeId}", [
        'date' => '2026-04-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-CHG-E2E-1'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.25,
                'total_price' => 82.5,
            ],
        ],
    ]);

    $updateLower->assertStatus(200)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch_direction', 'lower');
    expect((float) $updateLower->json('charge.detail_charges.0.price_difference'))->toBe(-1.75);
});

it('exposes Shipping package selling price mismatches end-to-end across REST, GraphQL, and transient-safe model saves', function () {
    $rule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'selling_unit_price' => 16.0,
    ]);

    $client = Client::create(['name' => 'Client E2E Shipping']);
    $shipCat = ShippingCategory::create(['name' => 'Expedition & Packaging E2E']);
    $pkgDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente E2E',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Poisson Vente E2E',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'FishType',
    ]);
    $family = FishFamily::create(['name_fr' => 'Pelagique Ship E2E', 'name_en' => 'Pelagic Ship E2E', 'name_es' => 'Pelagico Ship E2E']);
    $fish = FishType::create([
        'name_fr' => 'Maquereau E2E',
        'name_en' => 'Mackerel E2E',
        'name_es' => 'Caballa E2E',
        'name_in_invoice' => 'MACKEREL E2E',
        'type' => 'frozen',
        'fish_family_id' => $family->id,
    ]);

    // 1. POST /api/shipping with 1 mismatched PackageType line (lower) + 1 FishType line with package_type_id
    $storeRes = $this->postJson('/api/shipping', [
        'date' => '2026-04-14',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-SHP-E2E-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 14.0,
                'total_price' => 140.0,
            ],
            [
                'detail_shipping_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $fish->id,
                'package_type_id' => $this->carton->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 22.0,
                'total_price' => 2200.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.package_price_mismatch_count', 1);

    $shippingId = (int) $storeRes->json('shipping.id');
    $storeDetails = collect($storeRes->json('shipping.detail_shippings'));
    $storePkg = $storeDetails->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $storeFish = $storeDetails->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));

    expect((float) $storePkg['expected_unit_price'])->toBe(16.0);
    expect($storePkg['price_mismatch'])->toBeTrue();
    expect((float) $storePkg['price_difference'])->toBe(-2.0);
    expect($storePkg['price_mismatch_direction'])->toBe('lower');
    expect($storePkg['price_rule_id'])->toBe($rule->id);

    expect($storeFish['price_mismatch'])->toBeFalse();
    expect($storeFish['expected_unit_price'])->toBeNull();
    expect($storeFish['price_rule_id'])->toBeNull();

    // 2. GET /api/shippings/get_shippings
    $listRes = $this->getJson('/api/shippings/get_shippings?all=1')->assertStatus(200);
    $listedShip = collect($listRes->json('shippings'))->firstWhere('id', $shippingId);
    expect($listedShip)->not->toBeNull();
    expect($listedShip['has_package_price_mismatch'])->toBeTrue();
    expect($listedShip['package_price_mismatch_count'])->toBe(1);
    $listedPkg = collect($listedShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($listedPkg['price_mismatch'])->toBeTrue();
    expect((float) $listedPkg['price_difference'])->toBe(-2.0);

    // 3. GET /api/shipping/{id}
    $showRes = $this->getJson("/api/shipping/{$shippingId}")->assertStatus(200)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.package_price_mismatch_count', 1);
    $showPkg = collect($showRes->json('shipping.detail_shippings'))->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect((float) $showPkg['expected_unit_price'])->toBe(16.0);
    expect($showPkg['price_mismatch_direction'])->toBe('lower');

    // 4. POST /api/graphql — BOTH shippings(all: true) AND shipping(id: $id)
    $gqlQuery = <<<'GQL'
query($id: ID!) {
  shippings(all: true) {
    id
    has_package_price_mismatch
    package_price_mismatch_count
    detail_shippings {
      id
      stockable_type
      unit_price
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
    }
  }
  shipping(id: $id) {
    id
    has_package_price_mismatch
    package_price_mismatch_count
    detail_shippings {
      id
      stockable_type
      unit_price
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gqlQuery,
        'variables' => ['id' => (string) $shippingId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();

    $gqlListShip = collect($gqlRes->json('data.shippings'))->first(fn ($s) => (int) $s['id'] === $shippingId);
    expect($gqlListShip['has_package_price_mismatch'])->toBeTrue();
    expect($gqlListShip['package_price_mismatch_count'])->toBe(1);
    $gqlListPkg = collect($gqlListShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $gqlListFish = collect($gqlListShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    expect((float) $gqlListPkg['expected_unit_price'])->toBe(16.0);
    expect($gqlListPkg['price_mismatch'])->toBeTrue();
    expect((float) $gqlListPkg['price_difference'])->toBe(-2.0);
    expect($gqlListPkg['price_mismatch_direction'])->toBe('lower');
    expect($gqlListPkg['price_rule_id'])->toBe($rule->id);
    expect($gqlListFish['price_mismatch'])->toBeFalse();
    expect($gqlListFish['expected_unit_price'])->toBeNull();

    $gqlSingle = $gqlRes->json('data.shipping');
    expect($gqlSingle['has_package_price_mismatch'])->toBeTrue();
    expect($gqlSingle['package_price_mismatch_count'])->toBe(1);
    $gqlSinglePkg = collect($gqlSingle['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlSinglePkg['price_mismatch'])->toBeTrue();
    expect((float) $gqlSinglePkg['price_difference'])->toBe(-2.0);
    expect($gqlSinglePkg['price_rule_id'])->toBe($rule->id);

    // 5. Verify Shipping::save() & DetailShipping::save() succeed cleanly AFTER attachment (no transient DB columns)
    $hydratedShipping = Shipping::with('detailShippings')->findOrFail($shippingId);
    PackagePriceService::attachShippingMismatches($hydratedShipping);
    $hydratedShipping->description = 'Transient safety check';
    expect($hydratedShipping->save())->toBeTrue();
    $hydratedDetail = $hydratedShipping->detailShippings->first();
    $hydratedDetail->article_description = 'Detail transient safety check';
    expect($hydratedDetail->save())->toBeTrue();

    // 6. PUT /api/shipping/{id} -> update unit_price to exact match (16.0), then higher mismatch (18.75)
    $updateMatch = $this->putJson("/api/shipping/{$shippingId}", [
        'date' => '2026-04-14',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-SHP-E2E-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 16.0,
                'total_price' => 160.0,
            ],
        ],
    ]);

    $updateMatch->assertStatus(200)
        ->assertJsonPath('shipping.has_package_price_mismatch', false)
        ->assertJsonPath('shipping.package_price_mismatch_count', 0)
        ->assertJsonPath('shipping.detail_shippings.0.price_mismatch', false)
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_id', $rule->id);
    expect((float) $updateMatch->json('shipping.detail_shippings.0.expected_unit_price'))->toBe(16.0);

    $updateHigher = $this->putJson("/api/shipping/{$shippingId}", [
        'date' => '2026-04-14',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-SHP-E2E-1'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 18.75,
                'total_price' => 187.5,
            ],
        ],
    ]);

    $updateHigher->assertStatus(200)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.package_price_mismatch_count', 1)
        ->assertJsonPath('shipping.detail_shippings.0.price_mismatch', true)
        ->assertJsonPath('shipping.detail_shippings.0.price_mismatch_direction', 'higher');
    expect((float) $updateHigher->json('shipping.detail_shippings.0.price_difference'))->toBe(2.75);
});

it('prioritizes configured production_unit_price over warehouse lot fallback and retroactively recalculates on create, update, and delete', function () {
    $pkgWarehouse = Warehouse::create([
        'name' => 'Magasin Emballage E2E',
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    // Seed packaging warehouse lot at 6.00 MAD/unit
    app(StockLotLedgerService::class)->recordEntry([
        'warehouse_id' => $pkgWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton->id,
        'entry_bon' => 'BON-CTN-E2E',
        'movement_date' => '2026-01-05',
        'package_count' => 500,
        'unit_price' => 6.0,
        'total_price' => 3000.0,
    ], $this->admin);

    $prodCat = ProductionCategory::create([
        'name' => 'Congelation E2E',
        'enable_detail_package' => true,
    ]);

    $production = Production::create([
        'date' => '2026-04-15',
        'production_category_id' => $prodCat->id,
        'total_packaging_consumed' => 20,
        'total_secondary_packaging_cost' => 0,
    ]);

    DetailProductionPackage::create([
        'production_id' => $production->id,
        'package_type_id' => $this->carton->id,
        'nbr_box' => 20,
        'multiplier' => 1,
        'consumed_quantity' => 20,
        'warehouse_id' => $pkgWarehouse->id,
    ]);

    // Step 1: No PackageTypePrice rule -> falls back to WarehouseBalance lot unit price (6.00 * 20 = 120.00)
    SecondaryPackagingService::recalculateProduction($production);
    $production->refresh();
    expect((float) $production->total_secondary_packaging_cost)->toBe(120.0);

    $showFallback = $this->getJson("/api/productions/{$production->id}")->assertStatus(200);
    expect((float) $showFallback->json('production.total_secondary_packaging_cost'))->toBe(120.0);
    expect((float) $showFallback->json('production.detail_production_packages.0.unit_price'))->toBe(6.0);
    expect((float) $showFallback->json('production.detail_production_packages.0.total_cost'))->toBe(120.0);

    $statsFallback = $this->getJson('/api/productions/packaging-statistics?date_start=2026-04-01&date_end=2026-04-30')->assertStatus(200);
    expect((float) $statsFallback->json('summary.total_cost'))->toBe(120.0);

    // Step 2: Create configured production_unit_price = 9.50 -> retroactively recalculates to 190.00
    $createRule = $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-04-01',
        'date_end' => '2026-04-30',
        'production_unit_price' => 9.5,
        'notes' => 'April production packaging rate',
    ]);

    $createRule->assertStatus(201);
    expect((int) $createRule->json('recalculation.productions_count'))->toBeGreaterThanOrEqual(1);
    expect((float) $createRule->json('recalculation.total_secondary_packaging_cost'))->toBe(190.0);

    $ruleId = (int) $createRule->json('package_type_price.id');
    $production->refresh();
    expect((float) $production->total_secondary_packaging_cost)->toBe(190.0);

    $showConfigured = $this->getJson("/api/productions/{$production->id}")->assertStatus(200);
    expect((float) $showConfigured->json('production.total_secondary_packaging_cost'))->toBe(190.0);
    expect((float) $showConfigured->json('production.detail_production_packages.0.unit_price'))->toBe(9.5);
    expect((float) $showConfigured->json('production.detail_production_packages.0.total_cost'))->toBe(190.0);

    $statsConfigured = $this->getJson('/api/productions/packaging-statistics?date_start=2026-04-01&date_end=2026-04-30')->assertStatus(200);
    expect((float) $statsConfigured->json('summary.total_cost'))->toBe(190.0);

    // Step 3: Update production_unit_price = 11.25 -> retroactively recalculates to 225.00
    $updateRule = $this->putJson("/api/package-type-prices/{$ruleId}", [
        'date_start' => '2026-04-01',
        'date_end' => '2026-04-30',
        'production_unit_price' => 11.25,
    ]);

    $updateRule->assertStatus(200);
    expect((int) $updateRule->json('recalculation.productions_count'))->toBeGreaterThanOrEqual(1);
    expect((float) $updateRule->json('recalculation.total_secondary_packaging_cost'))->toBe(225.0);

    $production->refresh();
    expect((float) $production->total_secondary_packaging_cost)->toBe(225.0);

    $showUpdated = $this->getJson("/api/productions/{$production->id}")->assertStatus(200);
    expect((float) $showUpdated->json('production.total_secondary_packaging_cost'))->toBe(225.0);
    expect((float) $showUpdated->json('production.detail_production_packages.0.unit_price'))->toBe(11.25);

    $statsUpdated = $this->getJson('/api/productions/packaging-statistics?date_start=2026-04-01&date_end=2026-04-30')->assertStatus(200);
    expect((float) $statsUpdated->json('summary.total_cost'))->toBe(225.0);

    // Step 4: Delete rule -> retroactively reverts cleanly back to WarehouseBalance lot fallback (120.00)
    $deleteRule = $this->deleteJson("/api/package-type-prices/{$ruleId}");
    $deleteRule->assertStatus(200);
    expect((int) $deleteRule->json('recalculation.productions_count'))->toBeGreaterThanOrEqual(1);
    expect((float) $deleteRule->json('recalculation.total_secondary_packaging_cost'))->toBe(120.0);

    $production->refresh();
    expect((float) $production->total_secondary_packaging_cost)->toBe(120.0);

    $showReverted = $this->getJson("/api/productions/{$production->id}")->assertStatus(200);
    expect((float) $showReverted->json('production.total_secondary_packaging_cost'))->toBe(120.0);
    expect((float) $showReverted->json('production.detail_production_packages.0.unit_price'))->toBe(6.0);
    expect((float) $showReverted->json('production.detail_production_packages.0.total_cost'))->toBe(120.0);

    $statsReverted = $this->getJson('/api/productions/packaging-statistics?date_start=2026-04-01&date_end=2026-04-30')->assertStatus(200);
    expect((float) $statsReverted->json('summary.total_cost'))->toBe(120.0);
});

it('persists is_readonly on POST/PUT and exposes it across /api/package-type-prices, /resolve, /api/me, and REST+GraphQL detail price_rule_is_readonly', function () {
    // 1. POST without is_readonly -> defaults to false (Optional)
    $ongoingOptional = $this->postJson('/api/package-type-prices', [
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'is_ongoing' => true,
        'purchase_unit_price' => 10.0,
        'selling_unit_price' => 15.0,
        'production_unit_price' => 8.5,
    ])->assertStatus(201)
        ->assertJsonPath('package_type_price.is_readonly', false)
        ->assertJsonPath('summary_snackbar.is_readonly', false);

    $ongoingId = (int) $ongoingOptional->json('package_type_price.id');

    // 2. POST with is_readonly = true (dated partial override covering purchase + production only)
    $datedReadonly = $this->postJson("/api/package-types/{$this->carton->id}/prices", [
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'purchase_unit_price' => 12.5,
        'production_unit_price' => 9.75,
        'is_readonly' => true,
    ])->assertStatus(201)
        ->assertJsonPath('package_type_price.is_readonly', true)
        ->assertJsonPath('summary_snackbar.is_readonly', true);

    $datedId = (int) $datedReadonly->json('package_type_price.id');

    // 3. PUT omitting is_readonly preserves existing value (true)
    $this->putJson("/api/package-type-prices/{$datedId}", [
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'purchase_unit_price' => 12.75,
        'production_unit_price' => 9.75,
    ])->assertStatus(200)
        ->assertJsonPath('package_type_price.is_readonly', true)
        ->assertJsonPath('summary_snackbar.is_readonly', true);

    // 4. GET /api/package-type-prices & /api/me expose is_readonly accurately
    $list = collect($this->getJson('/api/package-type-prices')->assertStatus(200)->json('package_type_prices'));
    expect($list->firstWhere('id', $datedId)['is_readonly'])->toBeTrue();
    expect($list->firstWhere('id', $ongoingId)['is_readonly'])->toBeFalse();

    $meRules = collect($this->getJson('/api/me')->assertStatus(200)->json('package_type_prices'));
    expect($meRules->firstWhere('id', $datedId)['is_readonly'])->toBeTrue();
    expect($meRules->firstWhere('id', $ongoingId)['is_readonly'])->toBeFalse();

    // 5. GET /api/package-type-prices/resolve returns per-role *_is_readonly AND top-level is_readonly matching ?type=
    // On 2026-03-15: purchase & production come from $datedReadonly (true), selling inherits $ongoingOptional (false)
    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-03-15&type=purchase")
        ->assertStatus(200)
        ->assertJsonPath('purchase_is_readonly', true)
        ->assertJsonPath('selling_is_readonly', false)
        ->assertJsonPath('production_is_readonly', true)
        ->assertJsonPath('is_readonly', true);

    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-03-15&type=selling")
        ->assertStatus(200)
        ->assertJsonPath('purchase_is_readonly', true)
        ->assertJsonPath('selling_is_readonly', false)
        ->assertJsonPath('production_is_readonly', true)
        ->assertJsonPath('is_readonly', false);

    $this->getJson("/api/package-type-prices/resolve?package_type_id={$this->carton->id}&date=2026-03-15&type=production")
        ->assertStatus(200)
        ->assertJsonPath('is_readonly', true);

    // Toggle ongoing rule to readonly = true for selling exposure test
    $this->putJson("/api/package-type-prices/{$ongoingId}", [
        'date_start' => '2026-01-01',
        'is_ongoing' => true,
        'purchase_unit_price' => 10.0,
        'selling_unit_price' => 15.0,
        'production_unit_price' => 8.5,
        'is_readonly' => true,
    ])->assertStatus(200)
        ->assertJsonPath('package_type_price.is_readonly', true);

    // 6. Verify detail price_rule_is_readonly = true + price_rule_source = 'package' on REST + GraphQL (Charge & Shipping)
    $supplier = Supplier::create(['name' => 'Supplier RO Meta']);
    $chargeCat = ChargeCategory::create(['name' => 'Charge RO Meta']);
    $pkgChargeCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat RO Meta',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);

    $chargeRes = $this->postJson('/api/charge', [
        'date' => '2026-03-15',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-META-C1'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 12.75,
                'total_price' => 127.5,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('charge.detail_charges.0.price_rule_source', 'package')
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true)
        ->assertJsonPath('charge.detail_charges.0.price_rule_id', $datedId);

    $chargeId = (int) $chargeRes->json('charge.id');

    $client = Client::create(['name' => 'Client RO Meta']);
    $shipCat = ShippingCategory::create(['name' => 'Shipping RO Meta']);
    $pkgShipCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente RO Meta',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);

    $shipRes = $this->postJson('/api/shipping', [
        'date' => '2026-03-15',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-META-S1'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 15.0,
                'total_price' => 150.0,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_source', 'package')
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_is_readonly', true)
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_id', $ongoingId);

    $shippingId = (int) $shipRes->json('shipping.id');

    $gql = <<<'GQL'
query($cid: ID!, $sid: ID!) {
  charge(id: $cid) {
    id
    detail_charges {
      price_rule_id
      price_rule_source
      price_rule_is_readonly
      price_mismatch
    }
  }
  shipping(id: $sid) {
    id
    detail_shippings {
      price_rule_id
      price_rule_source
      price_rule_is_readonly
      price_mismatch
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => ['cid' => (string) $chargeId, 'sid' => (string) $shippingId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.charge.detail_charges.0.price_rule_source'))->toBe('package');
    expect($gqlRes->json('data.charge.detail_charges.0.price_rule_is_readonly'))->toBeTrue();
    expect($gqlRes->json('data.shipping.detail_shippings.0.price_rule_source'))->toBe('package');
    expect($gqlRes->json('data.shipping.detail_shippings.0.price_rule_is_readonly'))->toBeTrue();
});

it('strictly enforces is_readonly package prices with HTTP 422 on Charge & Shipping POST/PUT and DomainServices with legacy multiset grandfathering', function () {
    // ── 1. CHARGE: legacy creation -> retroactive readonly rule -> strict 422 vs multiset grandfathering -> date-shift rule change ──
    $supplier = Supplier::create(['name' => 'Supplier RO Enforce']);
    $chargeCat = ChargeCategory::create(['name' => 'Charge RO Enforce']);
    $pkgChargeCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat RO',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);

    // Legacy Charge created BEFORE any readonly rule existed (price = 8.0)
    $legacyChargeRes = $this->postJson('/api/charge', [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyChargeId = (int) $legacyChargeRes->json('charge.id');

    // Configure March readonly rule (11.50) and April readonly rule (13.25)
    $marchRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'purchase_unit_price' => 11.5,
        'selling_unit_price' => 17.5,
        'is_readonly' => true,
    ]);
    $aprilRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-04-01',
        'date_end' => '2026-04-30',
        'purchase_unit_price' => 13.25,
        'selling_unit_price' => 19.25,
        'is_readonly' => true,
    ]);

    // New Charge with tampered price -> 422 on details.0.unit_price
    $badCharge = $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-BAD'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 9.0,
                'total_price' => 90.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    expect($badCharge->json('errors')['details.0.unit_price'][0])
        ->toContain('11.50')
        ->toContain("#{$marchRule->id}");

    // New Charge with null unit_price -> 422
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-NULL'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => null,
                'total_price' => 0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New Charge with exact configured price (11.50) -> 201
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-OK'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 11.5,
                'total_price' => 115.0,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('charge.has_package_price_mismatch', false)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // PUT legacy Charge editing unrelated description (same date & same legacy price 8.0) -> 200 (grandfathered!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'description' => 'Unrelated note edit on legacy package charge',
        'reception_tracking_number' => ['PKG-RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // PUT legacy Charge modifying legacy price from 8.0 to 8.5 -> 422!
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.5,
                'total_price' => 85.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // PUT legacy Charge keeping 8.0 AND adding a second line at 8.0 -> 422 on details.1.unit_price (multiset exhausted!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 5,
                'unit_price' => 8.0,
                'total_price' => 40.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.1.unit_price']);

    // PUT legacy Charge moving date into April (different readonly rule $aprilRule) -> 422 (NOT grandfathered!)
    $dateShiftCharge = $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-04-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['PKG-RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    expect($dateShiftCharge->json('errors')['details.0.unit_price'][0])
        ->toContain('13.25')
        ->toContain("#{$aprilRule->id}");

    // ChargesDomainService::normalizeAndComputeCharge enforces readonly on create & grandfathers on update
    $chargesDomain = app(ChargesDomainService::class);
    expect(fn () => $chargesDomain->normalizeAndComputeCharge([
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'details' => [[
            'detail_charge_category_id' => $pkgChargeCat->id,
            'stockable_type' => 'PackageType',
            'stockable_id' => $this->carton->id,
            'weight' => 0,
            'nbr_box' => 10,
            'unit_price' => 8.0,
        ]],
    ]))->toThrow(ValidationException::class);

    $domainGrandfathered = $chargesDomain->normalizeAndComputeCharge([
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'details' => [[
            'detail_charge_category_id' => $pkgChargeCat->id,
            'stockable_type' => 'PackageType',
            'stockable_id' => $this->carton->id,
            'weight' => 0,
            'nbr_box' => 10,
            'unit_price' => 8.0,
        ]],
    ], true, $legacyChargeId);
    expect($domainGrandfathered['details'][0]['unit_price'])->toBe(8.0);

    // ── 2. SHIPPING: legacy creation -> strict 422 vs multiset grandfathering -> date-shift rule change ──
    $client = Client::create(['name' => 'Client RO Enforce']);
    $shipCat = ShippingCategory::create(['name' => 'Shipping RO Enforce']);
    $pkgShipCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente RO',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);

    // Legacy Shipping created in Feb (before March rule) at 14.0, then we add a retroactive Feb readonly rule
    $legacyShipRes = $this->postJson('/api/shipping', [
        'date' => '2026-02-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 14.0,
                'total_price' => 140.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyShipId = (int) $legacyShipRes->json('shipping.id');

    PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-02-01',
        'date_end' => '2026-02-28',
        'selling_unit_price' => 16.0,
        'is_readonly' => true,
    ]);

    // New Shipping in March with tampered selling price (15.0 vs 17.50) -> 422
    $badShip = $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-BAD'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 15.0,
                'total_price' => 150.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    expect($badShip->json('errors')['details.0.unit_price'][0])
        ->toContain('17.50')
        ->toContain("#{$marchRule->id}");

    // New Shipping in March with null selling price -> 422
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-NULL'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => null,
                'total_price' => 0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New Shipping in March with exact configured price (17.50) -> 201
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-OK'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 17.5,
                'total_price' => 175.0,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('shipping.has_package_price_mismatch', false)
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_is_readonly', true);

    // PUT legacy Shipping keeping same date & untouched 14.0 -> 200 (grandfathered!)
    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-02-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'description' => 'Unrelated shipping note update',
        'shipping_tracking_number' => ['PKG-RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 14.0,
                'total_price' => 140.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.detail_shippings.0.price_rule_is_readonly', true);

    // PUT legacy Shipping modifying unit_price to 14.5 -> 422!
    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-02-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 14.5,
                'total_price' => 145.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // PUT legacy Shipping moving date into March (different readonly rule $marchRule) -> 422!
    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-03-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['PKG-RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 14.0,
                'total_price' => 140.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // ShippingsDomainService::normalizeAndComputeShipping enforces readonly on create & grandfathers on update
    $shippingsDomain = app(ShippingsDomainService::class);
    expect(fn () => $shippingsDomain->normalizeAndComputeShipping([
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'details' => [[
            'detail_shipping_category_id' => $pkgShipCat->id,
            'stockable_type' => 'PackageType',
            'stockable_id' => $this->carton->id,
            'weight' => 0,
            'nbr_box' => 10,
            'unit_price' => 14.0,
        ]],
    ]))->toThrow(ValidationException::class);

    $shipDomainGrandfathered = $shippingsDomain->normalizeAndComputeShipping([
        'date' => '2026-02-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'details' => [[
            'detail_shipping_category_id' => $pkgShipCat->id,
            'stockable_type' => 'PackageType',
            'stockable_id' => $this->carton->id,
            'weight' => 0,
            'nbr_box' => 10,
            'unit_price' => 14.0,
        ]],
    ], $legacyShipId);
    expect($shipDomainGrandfathered['details'][0]['unit_price'])->toBe(14.0);
});

it('enforces is_readonly package prices across BulkRecordUpdateService for Charge and Shipping (add_line, update_matching, and date shifts)', function () {
    $supplier = Supplier::create(['name' => 'Supplier Bulk Pkg RO']);
    $chargeCat = ChargeCategory::create(['name' => 'Charge Bulk Pkg RO']);
    $pkgChargeCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Bulk Achat',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);

    $client = Client::create(['name' => 'Client Bulk Pkg RO']);
    $shipCat = ShippingCategory::create(['name' => 'Shipping Bulk Pkg RO']);
    $pkgShipCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Bulk Vente',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);

    // Seed legacy Charge & Shipping on 2026-03-05 BEFORE readonly rules exist
    $charge = Charge::create([
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_price' => 80.0,
        'total_weight' => 0,
    ]);
    $dc = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $pkgChargeCat->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton->id,
        'weight' => 0,
        'nbr_box' => 10,
        'unit_price' => 8.0,
        'total_price' => 80.0,
    ]);

    $shipping = Shipping::create([
        'date' => '2026-03-05',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'total_price' => 130.0,
        'total_weight' => 0,
    ]);
    $ds = DetailShipping::create([
        'shipping_id' => $shipping->id,
        'detail_shipping_category_id' => $pkgShipCat->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $this->carton->id,
        'weight' => 0,
        'nbr_box' => 10,
        'unit_price' => 13.0,
        'total_price' => 130.0,
    ]);

    // Create March readonly rule (purchase=10.50, selling=16.50) and April readonly rule (purchase=12.00, selling=18.00)
    $marchRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'purchase_unit_price' => 10.5,
        'selling_unit_price' => 16.5,
        'is_readonly' => true,
    ]);
    $aprilRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-04-01',
        'date_end' => '2026-04-30',
        'purchase_unit_price' => 12.0,
        'selling_unit_price' => 18.0,
        'is_readonly' => true,
    ]);

    // ── CHARGE BULK OPERATIONS ──
    // 1. add_line with tampered price -> 422
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'nbr_box' => 5,
                'unit_price' => 9.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.0.unit_price']);

    // 2. add_line with exact configured price (10.50) -> 200
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_charge_category_id' => $pkgChargeCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'nbr_box' => 5,
                'unit_price' => 10.5,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_added_count', 1);

    // 3. update_matching tampering unit_price on legacy line -> 422
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [$dc->id],
            'updates' => [
                'unit_price' => 9.25,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.0.unit_price']);

    // 4. Parent date shift STAYING within the same March rule -> 200 (legacy 8.0 grandfathered!)
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'fields' => [
            'date' => '2026-03-18',
        ],
    ])->assertStatus(200)->assertJsonPath('updated_count', 1);

    // 5. Parent date shift INTO April (different readonly rule $aprilRule) -> 422 (NOT grandfathered!)
    $bulkDateReject = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'fields' => [
            'date' => '2026-04-10',
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['fields.0.unit_price']);

    expect($bulkDateReject->json('errors')['fields.0.unit_price'][0])
        ->toContain('12.00')
        ->toContain("#{$aprilRule->id}");

    // 6. update_matching aligning legacy line to exact configured March price (10.50) -> 200
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [$dc->id],
            'updates' => [
                'unit_price' => 10.5,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_updated_count', 1);

    // ── SHIPPING BULK OPERATIONS ──
    // 1. add_line with tampered selling price -> 422
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'nbr_box' => 4,
                'unit_price' => 15.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.0.unit_price']);

    // 2. add_line with exact configured selling price (16.50) -> 200
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_shipping_category_id' => $pkgShipCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'nbr_box' => 4,
                'unit_price' => 16.5,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_added_count', 1);

    // 3. update_matching tampering selling unit_price on legacy line -> 422
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [$ds->id],
            'updates' => [
                'unit_price' => 14.5,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.0.unit_price']);

    // 4. Parent date shift STAYING within the same March rule -> 200 (legacy 13.0 grandfathered!)
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'fields' => [
            'date' => '2026-03-20',
        ],
    ])->assertStatus(200)->assertJsonPath('updated_count', 1);

    // 5. Parent date shift INTO April (different readonly rule $aprilRule) -> 422!
    $shipDateReject = $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'fields' => [
            'date' => '2026-04-12',
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['fields.0.unit_price']);

    expect($shipDateReject->json('errors')['fields.0.unit_price'][0])
        ->toContain('18.00')
        ->toContain("#{$aprilRule->id}");

    // 6. update_matching aligning legacy shipping line to exact March rule price (16.50) -> 200
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$shipping->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'detail_ids' => [$ds->id],
            'updates' => [
                'unit_price' => 16.5,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_updated_count', 1);
});
