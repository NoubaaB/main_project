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
use App\Models\FishType;
use App\Models\FishTypePrice;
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
use App\Services\Audit\AuditPermissionGuard;
use App\Services\FishPriceService;
use App\Services\Kpi\KpiCacheService;
use App\Services\PackagePriceService;
use App\Services\WarehouseCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    FishTypePrice::clearCachedRules();
    PackageTypePrice::clearCachedRules();
    Cache::forget('auth_bootstrap_data');

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelagico',
    ]);

    $this->sardine = FishType::create([
        'name_fr' => 'Sardine',
        'name_en' => 'Sardine',
        'name_es' => 'Sardina',
        'name_in_invoice' => 'SARDINE',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);

    $this->mackerel = FishType::create([
        'name_fr' => 'Maquereau',
        'name_en' => 'Mackerel',
        'name_es' => 'Caballa',
        'name_in_invoice' => 'MACKEREL',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->carton = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
        'type_emballage' => 'Carton',
    ]);
});

it('supports full CRUD lifecycle via flat and fish-scoped routes with ongoing and category_ids normalization', function () {
    Event::fake([ModelChanged::class]);

    $chargeCatA = ChargeCategory::create(['name' => 'Achat Port A']);
    $chargeCatB = ChargeCategory::create(['name' => 'Achat Port B']);

    // 1. Create dated category-specific readonly rule via nested fish-scoped route (unsorted + duplicate category_ids)
    $createDated = $this->postJson("/api/fish-types/{$this->sardine->id}/prices", [
        'module' => 'charge',
        'category_ids' => [$chargeCatB->id, $chargeCatA->id, $chargeCatB->id],
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'unit_price' => 14.25,
        'is_readonly' => true,
        'notes' => 'March locked port tariff',
    ]);

    $expectedSortedCats = [$chargeCatA->id, $chargeCatB->id];
    sort($expectedSortedCats);

    $createDated->assertStatus(201)
        ->assertJsonPath('fish_type_price.fish_type_id', $this->sardine->id)
        ->assertJsonPath('fish_type_price.module', 'charge')
        ->assertJsonPath('fish_type_price.category_ids', $expectedSortedCats)
        ->assertJsonPath('fish_type_price.scope', 'categories')
        ->assertJsonPath('fish_type_price.date_start', '2026-03-01')
        ->assertJsonPath('fish_type_price.date_end', '2026-03-31')
        ->assertJsonPath('fish_type_price.is_ongoing', false)
        ->assertJsonPath('fish_type_price.unit_price', 14.25)
        ->assertJsonPath('fish_type_price.is_readonly', true)
        ->assertJsonPath('fish_type_price.notes', 'March locked port tariff')
        ->assertJsonStructure([
            'message',
            'fish_type_price',
            'summary_snackbar' => ['model', 'action', 'title', 'module', 'scope', 'is_ongoing', 'unit_price', 'is_readonly'],
        ]);

    $datedId = (int) $createDated->json('fish_type_price.id');

    // 2. Create ongoing global rule via flat route (is_ongoing: true forces date_end = null; category_ids: [] -> null)
    $createOngoing = $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [],
        'date_start' => '2026-01-01',
        'date_end' => '2026-12-31',
        'is_ongoing' => true,
        'unit_price' => 11.5,
        'is_readonly' => false,
        'notes' => 'Global charge baseline',
    ]);

    $createOngoing->assertStatus(201)
        ->assertJsonPath('fish_type_price.category_ids', null)
        ->assertJsonPath('fish_type_price.scope', 'global')
        ->assertJsonPath('fish_type_price.date_end', null)
        ->assertJsonPath('fish_type_price.is_ongoing', true)
        ->assertJsonPath('fish_type_price.is_readonly', false)
        ->assertJsonPath('fish_type_price.unit_price', 11.5);

    $ongoingId = (int) $createOngoing->json('fish_type_price.id');

    // 3. Create shipping rule for another fish to verify filtering & ordering
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->mackerel->id,
        'module' => 'shipping',
        'date_start' => '2026-04-01',
        'is_ongoing' => true,
        'unit_price' => 28.0,
    ])->assertStatus(201);

    // List all ordered date_start DESC, id DESC
    $listAll = $this->getJson('/api/fish-type-prices')->assertStatus(200);
    $allRows = $listAll->json('fish_type_prices');
    expect($allRows)->toHaveCount(3);
    expect($allRows[0]['date_start'])->toBe('2026-04-01');
    expect($allRows[1]['id'])->toBe($datedId);
    expect($allRows[2]['id'])->toBe($ongoingId);

    // Filter by fish_type_id, module, and nested route
    expect($this->getJson("/api/fish-type-prices?fish_type_id={$this->sardine->id}")->assertStatus(200)->json('fish_type_prices'))
        ->toHaveCount(2);
    expect($this->getJson('/api/fish-type-prices?module=shipping')->assertStatus(200)->json('fish_type_prices'))
        ->toHaveCount(1);
    expect($this->getJson("/api/fish-types/{$this->sardine->id}/prices")->assertStatus(200)->json('fish_type_prices'))
        ->toHaveCount(2);
    expect($this->sardine->prices()->count())->toBe(2);

    // 4. Update rule -> switch to ongoing, global, optional
    $updateRes = $this->putJson("/api/fish-type-prices/{$datedId}", [
        'module' => 'charge',
        'category_ids' => [],
        'date_start' => '2026-03-15',
        'date_end' => '2026-03-31',
        'is_ongoing' => true,
        'unit_price' => 15.0,
        'is_readonly' => false,
        'notes' => 'Converted to global optional',
    ]);

    $updateRes->assertStatus(200)
        ->assertJsonPath('fish_type_price.date_start', '2026-03-15')
        ->assertJsonPath('fish_type_price.date_end', null)
        ->assertJsonPath('fish_type_price.is_ongoing', true)
        ->assertJsonPath('fish_type_price.category_ids', null)
        ->assertJsonPath('fish_type_price.scope', 'global')
        ->assertJsonPath('fish_type_price.unit_price', 15)
        ->assertJsonPath('fish_type_price.is_readonly', false)
        ->assertJsonPath('summary_snackbar.action', 'updated');

    // 5. Soft delete rule
    $this->deleteJson("/api/fish-type-prices/{$datedId}")
        ->assertStatus(200)
        ->assertJsonPath('summary_snackbar.action', 'deleted');

    $this->assertSoftDeleted('fish_type_prices', ['id' => $datedId]);
    expect($this->getJson("/api/fish-types/{$this->sardine->id}/prices")->json('fish_type_prices'))->toHaveCount(1);

    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'FishTypePrice' && $e->action === 'created');
    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'FishTypePrice' && $e->action === 'updated');
    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'FishTypePrice' && $e->action === 'deleted');
});

it('validates module, dates, unit_price, and module-scoped category_ids strictly', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Active Charge Cat']);
    $deletedChargeCat = ChargeCategory::create(['name' => 'Deleted Charge Cat']);
    $deletedChargeCat->delete();

    // Create multiple production categories so production ID does not collide with charge_categories IDs
    ProductionCategory::create(['name' => 'Prod Filler 1']);
    ProductionCategory::create(['name' => 'Prod Filler 2']);
    $prodCatOnly = ProductionCategory::create(['name' => 'Prod Only Cat']);

    $shipCat = ShippingCategory::create(['name' => 'Active Ship Cat']);
    $deletedShipCat = ShippingCategory::create(['name' => 'Deleted Ship Cat']);
    $deletedShipCat->delete();

    // Invalid module -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'warehouse',
        'date_start' => '2026-01-01',
        'unit_price' => 10.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['module']);

    // Cross-module / non-existent category_id for module=charge -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$prodCatOnly->id],
        'date_start' => '2026-01-01',
        'unit_price' => 10.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // Soft-deleted charge category -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$deletedChargeCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 10.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // Soft-deleted shipping category -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'shipping',
        'category_ids' => [$deletedShipCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 10.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // date_end before date_start -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$chargeCat->id],
        'date_start' => '2026-05-10',
        'date_end' => '2026-05-01',
        'unit_price' => 10.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['date_end']);

    // Negative unit_price -> 422
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'production',
        'category_ids' => [$prodCatOnly->id],
        'date_start' => '2026-01-01',
        'unit_price' => -0.5,
    ])->assertStatus(422)->assertJsonValidationErrors(['unit_price']);

    // Zero unit_price with valid shipping category -> 201
    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'shipping',
        'category_ids' => [$shipCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 0,
    ])->assertStatus(201)->assertJsonPath('fish_type_price.unit_price', 0);
});

it('enforces RBAC permissions for read/resolve vs settings.fish and settings.manage write routes', function () {
    $existing = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 12.5,
        'is_readonly' => false,
    ]);

    // 1. Module viewer (production.view only) -> 200 on reads/resolve, 403 on writes
    $viewerRole = Role::create([
        'name' => 'Production Viewer',
        'is_super_admin' => false,
        'permissions' => ['production.view'],
    ]);
    $viewer = User::factory()->create(['role_id' => $viewerRole->id, 'is_active' => true]);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/fish-type-prices')->assertStatus(200);
    $this->getJson("/api/fish-types/{$this->sardine->id}/prices")->assertStatus(200);
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&date=2026-02-01")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 12.5)
        ->assertJsonPath('rule_id', $existing->id);

    $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'date_start' => '2026-02-01',
        'unit_price' => 14.0,
    ])->assertStatus(403);

    $this->postJson("/api/fish-types/{$this->sardine->id}/prices", [
        'module' => 'charge',
        'date_start' => '2026-02-01',
        'unit_price' => 14.0,
    ])->assertStatus(403);

    $this->putJson("/api/fish-type-prices/{$existing->id}", [
        'module' => 'charge',
        'date_start' => '2026-01-01',
        'unit_price' => 13.0,
    ])->assertStatus(403);

    $this->deleteJson("/api/fish-type-prices/{$existing->id}")->assertStatus(403);

    // 2. Unrelated permission role -> 403 on reads, resolve, and writes
    $otherRole = Role::create([
        'name' => 'Spare Parts Only',
        'is_super_admin' => false,
        'permissions' => ['spare_parts.view'],
    ]);
    $otherUser = User::factory()->create(['role_id' => $otherRole->id, 'is_active' => true]);
    Sanctum::actingAs($otherUser);

    $this->getJson('/api/fish-type-prices')->assertStatus(403);
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge")->assertStatus(403);

    // 3. Dedicated settings.fish holder -> full CRUD allowed
    $fishSettingsRole = Role::create([
        'name' => 'Fish Settings Manager',
        'is_super_admin' => false,
        'permissions' => ['settings.fish'],
    ]);
    $fishManager = User::factory()->create(['role_id' => $fishSettingsRole->id, 'is_active' => true]);
    Sanctum::actingAs($fishManager);

    $created = $this->postJson("/api/fish-types/{$this->sardine->id}/prices", [
        'module' => 'shipping',
        'date_start' => '2026-03-01',
        'unit_price' => 24.0,
        'is_readonly' => true,
    ])->assertStatus(201);

    $createdId = (int) $created->json('fish_type_price.id');

    $this->putJson("/api/fish-type-prices/{$createdId}", [
        'module' => 'shipping',
        'date_start' => '2026-03-01',
        'unit_price' => 25.5,
        'is_readonly' => false,
    ])->assertStatus(200);

    $this->deleteJson("/api/fish-type-prices/{$createdId}")->assertStatus(200);
});

it('resolves exact 4-tier precedence, multi-category matching, tie-breaking, module isolation, and /resolve endpoint', function () {
    $catA = ChargeCategory::create(['name' => 'Charge Cat A']);
    $catB = ChargeCategory::create(['name' => 'Charge Cat B']);
    $catC = ChargeCategory::create(['name' => 'Charge Cat C']);

    // Tier 4: Global ongoing (older + newer)
    $tier4Old = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 10.0,
        'is_readonly' => false,
    ]);
    $tier4New = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-07-10',
        'date_end' => null,
        'unit_price' => 11.0,
        'is_readonly' => false,
    ]);

    // Tier 3: Global dated (July) — must beat Tier 4 even though Tier 4 has a newer date_start (Jul 10)
    $tier3GlobalDated = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 13.0,
        'is_readonly' => false,
    ]);

    // Tier 2: Category-specific ongoing for [catA, catB] — must beat Tier 3 global dated!
    $tier2CatOngoing = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$catA->id, $catB->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 16.0,
        'is_readonly' => true,
    ]);

    // Tier 1: Category-specific dated for [catA] with tie-break (same date_start -> higher id wins)
    $tier1CatDatedFirst = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$catA->id],
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 18.0,
        'is_readonly' => false,
    ]);
    $tier1CatDatedSecond = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$catA->id],
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 19.5,
        'is_readonly' => true,
    ]);

    // 1. catA on 2026-07-15 -> Tier 1 tie-break winner ($tier1CatDatedSecond, 19.5, readonly)
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catA->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 19.5)
        ->assertJsonPath('is_readonly', true)
        ->assertJsonPath('rule_id', $tier1CatDatedSecond->id)
        ->assertJsonPath('scope', 'categories')
        ->assertJsonPath('matched_category_ids', [$catA->id]);

    // 2. catB on 2026-07-15 -> Tier 2 category ongoing ($tier2CatOngoing, 16.0, readonly) beats Tier 3 global dated!
    $sortedAB = [$catA->id, $catB->id];
    sort($sortedAB);
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catB->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 16)
        ->assertJsonPath('is_readonly', true)
        ->assertJsonPath('rule_id', $tier2CatOngoing->id)
        ->assertJsonPath('scope', 'categories')
        ->assertJsonPath('matched_category_ids', $sortedAB);

    // 3. catA on 2026-08-05 (after Tier 1 expired) -> Tier 2 category ongoing ($tier2CatOngoing, 16.0)
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catA->id}&date=2026-08-05")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 16)
        ->assertJsonPath('rule_id', $tier2CatOngoing->id);

    // 4. catC (unmatched category) on 2026-07-15 -> Tier 3 global dated ($tier3GlobalDated, 13.0) beats Tier 4 newer ongoing!
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catC->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 13)
        ->assertJsonPath('is_readonly', false)
        ->assertJsonPath('rule_id', $tier3GlobalDated->id)
        ->assertJsonPath('scope', 'global')
        ->assertJsonPath('matched_category_ids', []);

    // 5. catC (or null category) on 2026-08-05 -> Tier 4 newest global ongoing ($tier4New, 11.0)
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catC->id}&date=2026-08-05")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 11)
        ->assertJsonPath('rule_id', $tier4New->id)
        ->assertJsonPath('scope', 'global');

    // 6. null category on 2026-03-01 -> Tier 4 older global ongoing ($tier4Old, 10.0)
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&date=2026-03-01")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 10)
        ->assertJsonPath('rule_id', $tier4Old->id);

    // 7. Module isolation: production/shipping do NOT match charge rules
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=production&category_id={$catA->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('rule', null)
        ->assertJsonPath('unit_price', null)
        ->assertJsonPath('is_readonly', false)
        ->assertJsonPath('rule_id', null)
        ->assertJsonPath('scope', null)
        ->assertJsonPath('matched_category_ids', []);

    // 8. Before earliest rule -> null
    $this->getJson("/api/fish-type-prices/resolve?fish_type_id={$this->sardine->id}&module=charge&category_id={$catA->id}&date=2025-12-31")
        ->assertStatus(200)
        ->assertJsonPath('rule', null)
        ->assertJsonPath('unit_price', null);

    // 9. Unsorted collection passed directly to FishTypePrice::resolveRuleFromCollection obeys exact 4-tier precedence
    $unsorted = collect([
        $tier4Old,
        $tier1CatDatedFirst,
        $tier3GlobalDated,
        $tier4New,
        $tier2CatOngoing,
        $tier1CatDatedSecond,
    ]);
    expect(FishTypePrice::resolveRuleFromCollection($unsorted, $this->sardine->id, 'charge', $catA->id, '2026-07-15')?->id)
        ->toBe($tier1CatDatedSecond->id);
    expect(FishTypePrice::resolveRuleFromCollection($unsorted, $this->sardine->id, 'charge', $catB->id, '2026-07-15')?->id)
        ->toBe($tier2CatOngoing->id);
    expect(FishTypePrice::resolveRuleFromCollection($unsorted, $this->sardine->id, 'charge', $catC->id, '2026-07-15')?->id)
        ->toBe($tier3GlobalDated->id);
    expect(FishTypePrice::resolveRuleFromCollection($unsorted, $this->sardine->id, 'charge', $catC->id, '2026-08-05')?->id)
        ->toBe($tier4New->id);
});

it('includes fish_type_prices in /api/me bootstrap and invalidates caches, audit guard, and notifications cleanly', function () {
    expect(WarehouseCacheService::isInvalidatingModel('FishTypePrice'))->toBeTrue();
    expect(KpiCacheService::isInvalidatingModel('FishTypePrice'))->toBeTrue();
    expect(AuditPermissionGuard::GENERAL_AUDIT_TYPE_PERMISSIONS['FishTypePrice'] ?? null)
        ->toBe(['settings.fish', 'settings.manage']);
    expect(Notification::permissionMap()['FishTypePrice'] ?? null)
        ->toBe('settings.fish');
    expect(Notification::routeMap()['FishTypePrice'] ?? null)
        ->toBe('fish_management');

    // Prime bootstrap & static caches when empty
    $meEmpty = $this->getJson('/api/me')->assertStatus(200);
    expect($meEmpty->json('fish_type_prices'))->toBe([]);
    expect(FishTypePrice::getAllRulesCached())->toHaveCount(0);

    $whVersionBefore = WarehouseCacheService::getVersion();
    $kpiVersionBefore = KpiCacheService::getVersion();

    // Create rule -> invalidates static cache, bumps warehouse & KPI versions, busts /api/me cache
    $created = $this->postJson('/api/fish-type-prices', [
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'date_start' => '2026-03-01',
        'is_ongoing' => true,
        'unit_price' => 17.25,
        'is_readonly' => true,
    ])->assertStatus(201);

    $ruleId = (int) $created->json('fish_type_price.id');

    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($whVersionBefore);
    expect(KpiCacheService::getVersion())->toBeGreaterThan($kpiVersionBefore);
    expect(FishTypePrice::getAllRulesCached())->toHaveCount(1);
    expect(FishPriceService::resolvePrice($this->sardine->id, 'charge', null, '2026-03-15'))->toBe(17.25);

    $meAfterCreate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterCreate->json('fish_type_prices'))->toHaveCount(1);
    expect($meAfterCreate->json('fish_type_prices.0.id'))->toBe($ruleId);
    expect($meAfterCreate->json('fish_type_prices.0.is_readonly'))->toBeTrue();

    // Update -> immediately reflected
    $this->putJson("/api/fish-type-prices/{$ruleId}", [
        'module' => 'charge',
        'date_start' => '2026-03-01',
        'is_ongoing' => true,
        'unit_price' => 19.0,
        'is_readonly' => false,
    ])->assertStatus(200);

    expect(FishPriceService::resolvePrice($this->sardine->id, 'charge', null, '2026-03-15'))->toBe(19.0);
    $meAfterUpdate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterUpdate->json('fish_type_prices.0.unit_price'))->toBe(19);
    expect($meAfterUpdate->json('fish_type_prices.0.is_readonly'))->toBeFalse();

    // Delete -> immediately dropped
    $this->deleteJson("/api/fish-type-prices/{$ruleId}")->assertStatus(200);
    expect(FishTypePrice::getAllRulesCached())->toHaveCount(0);
    expect($this->getJson('/api/me')->assertStatus(200)->json('fish_type_prices'))->toBe([]);
});

it('exposes UNIFIED Fish + Package mismatches on the SAME Charge across REST, GraphQL, and transient-safe saves', function () {
    $supplier = Supplier::create(['name' => 'Armement Unified Charge']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception Unified Charge']);
    $pkgDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat Unified',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat Unified',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'FishType',
    ]);

    $pkgRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'purchase_unit_price' => 10.0,
    ]);
    $fishRule = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$chargeCat->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 20.0,
        'is_readonly' => false,
    ]);

    // 1. POST /api/charge with BOTH a mismatched PackageType line (lower: 8.0 vs 10.0) AND a mismatched FishType line (higher: 23.5 vs 20.0)
    $storeRes = $this->postJson('/api/charge', [
        'date' => '2026-03-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['UNI-CHG-01'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
            [
                'detail_charge_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'package_type_id' => $this->carton->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 23.5,
                'total_price' => 2350.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 2)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1)
        ->assertJsonPath('charge.has_fish_price_mismatch', true)
        ->assertJsonPath('charge.fish_price_mismatch_count', 1);

    $chargeId = (int) $storeRes->json('charge.id');
    $details = collect($storeRes->json('charge.detail_charges'));
    $pkgLine = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $fishLine = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));

    expect((float) $pkgLine['expected_unit_price'])->toBe(10.0);
    expect($pkgLine['price_mismatch'])->toBeTrue();
    expect((float) $pkgLine['price_difference'])->toBe(-2.0);
    expect($pkgLine['price_mismatch_direction'])->toBe('lower');
    expect($pkgLine['price_rule_id'])->toBe($pkgRule->id);
    expect($pkgLine['price_rule_source'])->toBe('package');
    expect($pkgLine['price_rule_is_readonly'])->toBeFalse();

    expect((float) $fishLine['expected_unit_price'])->toBe(20.0);
    expect($fishLine['price_mismatch'])->toBeTrue();
    expect((float) $fishLine['price_difference'])->toBe(3.5);
    expect($fishLine['price_mismatch_direction'])->toBe('higher');
    expect($fishLine['price_rule_id'])->toBe($fishRule->id);
    expect($fishLine['price_rule_source'])->toBe('fish');
    expect($fishLine['price_rule_is_readonly'])->toBeFalse();

    // 2. GET /api/charges/get_charges?all=1 & GET /api/charge/{id}
    $listed = collect($this->getJson('/api/charges/get_charges?all=1')->assertStatus(200)->json('charges'))
        ->firstWhere('id', $chargeId);
    expect($listed['has_price_mismatch'])->toBeTrue();
    expect($listed['price_mismatch_count'])->toBe(2);
    expect($listed['package_price_mismatch_count'])->toBe(1);
    expect($listed['fish_price_mismatch_count'])->toBe(1);

    $this->getJson("/api/charge/{$chargeId}")
        ->assertStatus(200)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 2)
        ->assertJsonPath('charge.fish_price_mismatch_count', 1);

    // 3. POST /api/graphql (charges list AND single charge)
    $gql = <<<'GQL'
query($id: ID!) {
  charges(all: true) {
    id
    has_price_mismatch
    price_mismatch_count
    has_package_price_mismatch
    package_price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    detail_charges {
      stockable_type
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
      price_rule_source
      price_rule_is_readonly
    }
  }
  charge(id: $id) {
    id
    has_price_mismatch
    price_mismatch_count
    has_package_price_mismatch
    package_price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    detail_charges {
      stockable_type
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
      price_rule_source
      price_rule_is_readonly
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => ['id' => (string) $chargeId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();
    $gqlSingle = $gqlRes->json('data.charge');
    expect($gqlSingle['has_price_mismatch'])->toBeTrue();
    expect($gqlSingle['price_mismatch_count'])->toBe(2);
    expect($gqlSingle['has_package_price_mismatch'])->toBeTrue();
    expect($gqlSingle['package_price_mismatch_count'])->toBe(1);
    expect($gqlSingle['has_fish_price_mismatch'])->toBeTrue();
    expect($gqlSingle['fish_price_mismatch_count'])->toBe(1);

    $gqlFish = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $gqlPkg = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlFish['price_rule_source'])->toBe('fish');
    expect($gqlFish['price_mismatch'])->toBeTrue();
    expect((float) $gqlFish['price_difference'])->toBe(3.5);
    expect($gqlPkg['price_rule_source'])->toBe('package');
    expect($gqlPkg['price_mismatch'])->toBeTrue();
    expect((float) $gqlPkg['price_difference'])->toBe(-2.0);

    // 4. Transient-safe save() after attachment
    $hydrated = Charge::with('detailCharges')->findOrFail($chargeId);
    PackagePriceService::attachChargeMismatches($hydrated);
    $hydrated->description = 'Transient safety check unified';
    expect($hydrated->save())->toBeTrue();
    $detail = $hydrated->detailCharges->first();
    $detail->article_description = 'Detail transient safety unified';
    expect($detail->save())->toBeTrue();

    // 5. PUT /api/charge/{id} aligning Fish to 20.0 keeps Package mismatch = 1, Fish mismatch = 0
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => '2026-03-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['UNI-CHG-01'],
        'details' => [
            [
                'detail_charge_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 8.0,
                'total_price' => 80.0,
            ],
            [
                'detail_charge_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 20.0,
                'total_price' => 2000.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 1)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1)
        ->assertJsonPath('charge.has_fish_price_mismatch', false)
        ->assertJsonPath('charge.fish_price_mismatch_count', 0);
});

it('exposes Production fish price mismatches end-to-end across REST, GraphQL, paginator attachment, and transient-safe saves', function () {
    $prodCat = ProductionCategory::create(['name' => 'Congelation Fish Price']);
    $fishDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Poisson Production',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
    ]);

    $prodRule = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 15.0,
        'is_readonly' => false,
    ]);

    // 1. POST /api/productions with lower fish unit_price (12.75 vs 15.0)
    $storeRes = $this->postJson('/api/productions', [
        'date' => '2026-03-14',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-FISH-01'],
        'details' => [
            [
                'detail_production_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 12.75,
                'total_price' => 1275.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('production.has_price_mismatch', true)
        ->assertJsonPath('production.price_mismatch_count', 1)
        ->assertJsonPath('production.has_fish_price_mismatch', true)
        ->assertJsonPath('production.fish_price_mismatch_count', 1);

    $prodId = (int) $storeRes->json('production.id');
    $detail = $storeRes->json('production.detail_productions.0');
    expect((float) $detail['expected_unit_price'])->toBe(15.0);
    expect($detail['price_mismatch'])->toBeTrue();
    expect((float) $detail['price_difference'])->toBe(-2.25);
    expect($detail['price_mismatch_direction'])->toBe('lower');
    expect($detail['price_rule_id'])->toBe($prodRule->id);
    expect($detail['price_rule_source'])->toBe('fish');
    expect($detail['price_rule_is_readonly'])->toBeFalse();

    // 2. GET /api/productions?all=1 & GET /api/productions/{id}
    $listed = collect($this->getJson('/api/productions?all=1')->assertStatus(200)->json('productions'))
        ->firstWhere('id', $prodId);
    expect($listed['has_price_mismatch'])->toBeTrue();
    expect($listed['fish_price_mismatch_count'])->toBe(1);

    $this->getJson("/api/productions/{$prodId}")
        ->assertStatus(200)
        ->assertJsonPath('production.has_price_mismatch', true)
        ->assertJsonPath('production.has_fish_price_mismatch', true)
        ->assertJsonPath('production.fish_price_mismatch_count', 1);

    // 3. POST /api/graphql (productions list AND single production)
    $gql = <<<'GQL'
query($id: ID!) {
  productions(all: true) {
    id
    has_price_mismatch
    price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    detail_productions {
      stockable_type
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
      price_rule_source
      price_rule_is_readonly
    }
  }
  production(id: $id) {
    id
    has_price_mismatch
    price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    detail_productions {
      stockable_type
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
      price_rule_source
      price_rule_is_readonly
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => ['id' => (string) $prodId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();
    $gqlSingle = $gqlRes->json('data.production');
    expect($gqlSingle['has_price_mismatch'])->toBeTrue();
    expect($gqlSingle['price_mismatch_count'])->toBe(1);
    expect($gqlSingle['has_fish_price_mismatch'])->toBeTrue();
    expect($gqlSingle['fish_price_mismatch_count'])->toBe(1);
    expect($gqlSingle['detail_productions'][0]['price_rule_source'])->toBe('fish');
    expect($gqlSingle['detail_productions'][0]['price_mismatch_direction'])->toBe('lower');
    expect((float) $gqlSingle['detail_productions'][0]['price_difference'])->toBe(-2.25);

    // 4. Paginator attachment without preloaded relation + transient-safe save()
    $freshProd = Production::findOrFail($prodId);
    $paginator = new LengthAwarePaginator(collect([$freshProd]), 1, 15, 1);
    FishPriceService::attachProductionMismatches($paginator);
    expect($freshProd->toArray()['has_fish_price_mismatch'])->toBeTrue();
    $freshProd->production_type = 'intern';
    expect($freshProd->save())->toBeTrue();
    $freshDetail = $freshProd->detailProductions->first();
    $freshDetail->article_description = 'Prod transient safety';
    expect($freshDetail->save())->toBeTrue();

    // 5. PUT /api/productions/{id} matching configured price (15.0) clears mismatch
    $this->putJson("/api/productions/{$prodId}", [
        'date' => '2026-03-14',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-FISH-01'],
        'details' => [
            [
                'detail_production_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 15.0,
                'total_price' => 1500.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('production.has_price_mismatch', false)
        ->assertJsonPath('production.price_mismatch_count', 0)
        ->assertJsonPath('production.has_fish_price_mismatch', false)
        ->assertJsonPath('production.fish_price_mismatch_count', 0)
        ->assertJsonPath('production.detail_productions.0.price_mismatch', false);
});

it('exposes UNIFIED Fish + Package mismatches on the SAME Shipping across REST, GraphQL, and transient-safe saves', function () {
    $client = Client::create(['name' => 'Client Unified Shipping']);
    $shipCat = ShippingCategory::create(['name' => 'Expedition Unified']);
    $pkgDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente Unified',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Poisson Vente Unified',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'FishType',
    ]);

    $pkgRule = PackageTypePrice::create([
        'package_type_id' => $this->carton->id,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'selling_unit_price' => 16.0,
    ]);
    $fishRule = FishTypePrice::create([
        'fish_type_id' => $this->mackerel->id,
        'module' => 'shipping',
        'category_ids' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 30.0,
        'is_readonly' => false,
    ]);

    // POST /api/shipping with BOTH mismatched PackageType (higher: 19.0 vs 16.0) AND mismatched FishType (lower: 28.0 vs 30.0)
    $storeRes = $this->postJson('/api/shipping', [
        'date' => '2026-03-16',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['UNI-SHP-01'],
        'details' => [
            [
                'detail_shipping_category_id' => $pkgDetailCat->id,
                'stockable_type' => 'PackageType',
                'stockable_id' => $this->carton->id,
                'weight' => 0,
                'nbr_box' => 10,
                'unit_price' => 19.0,
                'total_price' => 190.0,
            ],
            [
                'detail_shipping_category_id' => $fishDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'package_type_id' => $this->carton->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 28.0,
                'total_price' => 2800.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('shipping.has_price_mismatch', true)
        ->assertJsonPath('shipping.price_mismatch_count', 2)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.package_price_mismatch_count', 1)
        ->assertJsonPath('shipping.has_fish_price_mismatch', true)
        ->assertJsonPath('shipping.fish_price_mismatch_count', 1);

    $shippingId = (int) $storeRes->json('shipping.id');

    // Verify GraphQL unified fields
    $gql = <<<'GQL'
query($id: ID!) {
  shipping(id: $id) {
    id
    has_price_mismatch
    price_mismatch_count
    has_package_price_mismatch
    package_price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    detail_shippings {
      stockable_type
      expected_unit_price
      price_mismatch
      price_difference
      price_mismatch_direction
      price_rule_id
      price_rule_source
      price_rule_is_readonly
    }
  }
}
GQL;

    $gqlRes = $this->postJson('/api/graphql', [
        'query' => $gql,
        'variables' => ['id' => (string) $shippingId],
    ])->assertStatus(200);

    expect($gqlRes->json('errors'))->toBeNull();
    $gqlShip = $gqlRes->json('data.shipping');
    expect($gqlShip['has_price_mismatch'])->toBeTrue();
    expect($gqlShip['price_mismatch_count'])->toBe(2);
    expect($gqlShip['package_price_mismatch_count'])->toBe(1);
    expect($gqlShip['fish_price_mismatch_count'])->toBe(1);

    $gqlFish = collect($gqlShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $gqlPkg = collect($gqlShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlFish['price_rule_id'])->toBe($fishRule->id);
    expect($gqlFish['price_rule_source'])->toBe('fish');
    expect((float) $gqlFish['price_difference'])->toBe(-2.0);
    expect($gqlPkg['price_rule_id'])->toBe($pkgRule->id);
    expect($gqlPkg['price_rule_source'])->toBe('package');
    expect((float) $gqlPkg['price_difference'])->toBe(3.0);

    // Transient-safe save()
    $hydrated = Shipping::with('detailShippings')->findOrFail($shippingId);
    PackagePriceService::attachShippingMismatches($hydrated);
    $hydrated->description = 'Transient shipping unified check';
    expect($hydrated->save())->toBeTrue();
    $detail = $hydrated->detailShippings->first();
    $detail->article_description = 'Detail shipping transient safety';
    expect($detail->save())->toBeTrue();
});

it('strictly enforces is_readonly fish prices with HTTP 422 on create/update and grandfathers untouched legacy lines across Charge, Production, and Shipping', function () {
    // ── 1. CHARGE: legacy grandfathering + strict 422 enforcement + category/date transition enforcement ──
    $supplier = Supplier::create(['name' => 'Armement Readonly']);
    $chargeCatA = ChargeCategory::create(['name' => 'Charge Readonly Cat A']);
    $chargeCatB = ChargeCategory::create(['name' => 'Charge Readonly Cat B']);
    $chargeDetailCatA = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat RO A',
        'charge_category_id' => $chargeCatA->id,
        'article_type' => 'FishType',
    ]);
    $chargeDetailCatB = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat RO B',
        'charge_category_id' => $chargeCatB->id,
        'article_type' => 'FishType',
    ]);

    // Legacy charge created BEFORE any readonly rule existed (price = 18.0)
    $legacyCharge = $this->postJson('/api/charge', [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 18.0,
                'total_price' => 1800.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyChargeId = (int) $legacyCharge->json('charge.id');

    // Now configure retroactive readonly rule covering Cat A (global charge) at 25.00, AND a distinct Cat B readonly rule at 30.00
    $chargeRoRule = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 25.0,
        'is_readonly' => true,
    ]);
    FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'charge',
        'category_ids' => [$chargeCatB->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 30.0,
        'is_readonly' => true,
    ]);

    // New Charge with wrong unit_price -> 422 on details.0.unit_price
    $rejectCharge = $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-NEW-BAD'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => 18.0,
                'total_price' => 900.0,
            ],
        ],
    ]);
    $rejectCharge->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);
    expect($rejectCharge->json('errors')['details.0.unit_price'][0])
        ->toContain('25.00')
        ->toContain("#{$chargeRoRule->id}");

    // New Charge with null unit_price -> 422
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-NEW-NULL'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => null,
                'total_price' => 0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New Charge with exact configured readonly price (25.0) -> 201
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-NEW-OK'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => 25.0,
                'total_price' => 1250.0,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('charge.has_fish_price_mismatch', false)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // Update legacy Charge's description WITHOUT changing date/category or legacy line price -> 200 (grandfathered!)
    $grandfatheredUpdate = $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'description' => 'Updated unrelated note on legacy charge',
        'reception_tracking_number' => ['RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 18.0,
                'total_price' => 1800.0,
            ],
        ],
    ]);
    $grandfatheredUpdate->assertStatus(200)
        ->assertJsonPath('charge.has_fish_price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // Update legacy Charge modifying legacy price from 18.0 to 19.0 -> 422!
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 19.0,
                'total_price' => 1900.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // Update legacy Charge keeping 18.0 AND adding a second line at 18.0 -> 422 on details.1.unit_price (multiset count=1 exhausted!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 18.0,
                'total_price' => 1800.0,
            ],
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 40,
                'nbr_box' => 2,
                'unit_price' => 18.0,
                'total_price' => 720.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.1.unit_price']);

    // Moving legacy Charge into Cat B (where a DIFFERENT readonly rule applies at 30.00) -> 422 (NOT grandfathered!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatB->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['RO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatB->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 18.0,
                'total_price' => 1800.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // ── 2. PRODUCTION: strict 422 + legacy grandfathering ──
    $prodCat = ProductionCategory::create(['name' => 'Production Readonly Cat']);
    $prodDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Poisson Prod RO',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
    ]);

    $legacyProd = $this->postJson('/api/productions', [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['RO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 16.0,
                'total_price' => 1600.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyProdId = (int) $legacyProd->json('production.id');

    FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 22.0,
        'is_readonly' => true,
    ]);

    // New production with wrong price -> 422
    $this->postJson('/api/productions', [
        'date' => '2026-03-11',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['RO-PRD-BAD'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 80,
                'nbr_box' => 4,
                'unit_price' => 19.0,
                'total_price' => 1520.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New production with exact readonly price (22.0) -> 201
    $this->postJson('/api/productions', [
        'date' => '2026-03-11',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['RO-PRD-OK'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 80,
                'nbr_box' => 4,
                'unit_price' => 22.0,
                'total_price' => 1760.0,
            ],
        ],
    ])->assertStatus(201);

    // Update legacy production keeping untouched 16.0 -> 200 (grandfathered), modifying to 17.0 -> 422
    $this->putJson("/api/productions/{$legacyProdId}", [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_type' => 'intern',
        'production_tracking_number' => ['RO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 16.0,
                'total_price' => 1600.0,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('production.has_fish_price_mismatch', true);

    $this->putJson("/api/productions/{$legacyProdId}", [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['RO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->sardine->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 17.0,
                'total_price' => 1700.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // ── 3. SHIPPING: strict 422 + legacy grandfathering ──
    $client = Client::create(['name' => 'Client Readonly']);
    $shipCat = ShippingCategory::create(['name' => 'Shipping Readonly Cat']);
    $shipDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Poisson Ship RO',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'FishType',
    ]);

    $legacyShip = $this->postJson('/api/shipping', [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 29.0,
                'total_price' => 2900.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyShipId = (int) $legacyShip->json('shipping.id');

    FishTypePrice::create([
        'fish_type_id' => $this->mackerel->id,
        'module' => 'shipping',
        'category_ids' => [$shipCat->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 35.0,
        'is_readonly' => true,
    ]);

    // New shipping with wrong price -> 422
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['RO-SHP-BAD'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'weight' => 60,
                'nbr_box' => 3,
                'unit_price' => 31.0,
                'total_price' => 1860.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New shipping with exact readonly price (35.0) -> 201
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['RO-SHP-OK'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'weight' => 60,
                'nbr_box' => 3,
                'unit_price' => 35.0,
                'total_price' => 2100.0,
            ],
        ],
    ])->assertStatus(201);

    // Update legacy shipping keeping untouched 29.0 -> 200 (grandfathered), modifying to 30.0 -> 422
    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'description' => 'Updated unrelated shipping note',
        'shipping_tracking_number' => ['RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 29.0,
                'total_price' => 2900.0,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('shipping.has_fish_price_mismatch', true);

    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['RO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $this->mackerel->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 30.0,
                'total_price' => 3000.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);
});
