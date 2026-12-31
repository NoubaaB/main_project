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
use App\Models\GuanoType;
use App\Models\GuanoTypePrice;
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
use App\Services\GuanoPriceService;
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
    GuanoTypePrice::clearCachedRules();
    FishTypePrice::clearCachedRules();
    PackageTypePrice::clearCachedRules();
    Cache::forget('auth_bootstrap_data');

    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);

    $this->family = FishFamily::create([
        'name_fr' => 'Pelagique Guano',
        'name_en' => 'Pelagic Guano',
        'name_es' => 'Pelagico Guano',
    ]);

    $this->sardine = FishType::create([
        'name_fr' => 'Sardine Guano Test',
        'name_en' => 'Sardine Guano Test',
        'name_es' => 'Sardina Guano Test',
        'name_in_invoice' => 'SARDINE GUANO TEST',
        'type' => 'fresh',
        'fish_family_id' => $this->family->id,
    ]);

    $this->mackerel = FishType::create([
        'name_fr' => 'Maquereau Guano Test',
        'name_en' => 'Mackerel Guano Test',
        'name_es' => 'Caballa Guano Test',
        'name_in_invoice' => 'MACKEREL GUANO TEST',
        'type' => 'frozen',
        'fish_family_id' => $this->family->id,
    ]);

    $this->carton = PackageType::create([
        'name_fr' => 'Carton 20KG Guano Test',
        'name_en' => 'Box 20KG Guano Test',
        'name_es' => 'Caja 20KG Guano Test',
        'size' => 20,
        'type_emballage' => 'Carton',
    ]);

    $this->guanoMeal = GuanoType::create([
        'name_fr' => 'Farine de Poisson',
        'name_en' => 'Fish Meal',
        'name_es' => 'Harina de Pescado',
        'name_in_invoice' => 'FISH MEAL',
    ]);

    $this->guanoOil = GuanoType::create([
        'name_fr' => 'Huile de Poisson',
        'name_en' => 'Fish Oil',
        'name_es' => 'Aceite de Pescado',
        'name_in_invoice' => 'FISH OIL',
    ]);
});

it('supports full CRUD lifecycle via flat and guano-scoped routes with ongoing and category_ids normalization', function () {
    Event::fake([ModelChanged::class]);

    $chargeCatA = ChargeCategory::create(['name' => 'Achat Guano Port A']);
    $chargeCatB = ChargeCategory::create(['name' => 'Achat Guano Port B']);

    // 1. Create dated category-specific readonly rule via nested guano-scoped route (unsorted + duplicate category_ids)
    $createDated = $this->postJson("/api/guano-types/{$this->guanoMeal->id}/prices", [
        'module' => 'charge',
        'category_ids' => [$chargeCatB->id, $chargeCatA->id, $chargeCatB->id],
        'date_start' => '2026-03-01',
        'date_end' => '2026-03-31',
        'unit_price' => 4.25,
        'is_readonly' => true,
        'notes' => 'March locked guano port tariff',
    ]);

    $expectedSortedCats = [$chargeCatA->id, $chargeCatB->id];
    sort($expectedSortedCats);

    $createDated->assertStatus(201)
        ->assertJsonPath('guano_type_price.guano_type_id', $this->guanoMeal->id)
        ->assertJsonPath('guano_type_price.module', 'charge')
        ->assertJsonPath('guano_type_price.category_ids', $expectedSortedCats)
        ->assertJsonPath('guano_type_price.scope', 'categories')
        ->assertJsonPath('guano_type_price.date_start', '2026-03-01')
        ->assertJsonPath('guano_type_price.date_end', '2026-03-31')
        ->assertJsonPath('guano_type_price.is_ongoing', false)
        ->assertJsonPath('guano_type_price.unit_price', 4.25)
        ->assertJsonPath('guano_type_price.is_readonly', true)
        ->assertJsonPath('guano_type_price.notes', 'March locked guano port tariff')
        ->assertJsonPath('summary_snackbar.model', 'GuanoTypePrice')
        ->assertJsonPath('summary_snackbar.action', 'created')
        ->assertJsonStructure([
            'message',
            'guano_type_price',
            'summary_snackbar' => ['model', 'action', 'title', 'guano_type_id', 'module', 'scope', 'is_ongoing', 'unit_price', 'is_readonly'],
        ]);

    $datedId = (int) $createDated->json('guano_type_price.id');

    // 2. Create ongoing global rule via flat route (is_ongoing: true forces date_end = null; category_ids: [] -> null)
    $createOngoing = $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [],
        'date_start' => '2026-01-01',
        'date_end' => '2026-12-31',
        'is_ongoing' => true,
        'unit_price' => 3.5,
        'is_readonly' => false,
        'notes' => 'Global guano charge baseline',
    ]);

    $createOngoing->assertStatus(201)
        ->assertJsonPath('guano_type_price.category_ids', null)
        ->assertJsonPath('guano_type_price.scope', 'global')
        ->assertJsonPath('guano_type_price.date_end', null)
        ->assertJsonPath('guano_type_price.is_ongoing', true)
        ->assertJsonPath('guano_type_price.is_readonly', false)
        ->assertJsonPath('guano_type_price.unit_price', 3.5);

    $ongoingId = (int) $createOngoing->json('guano_type_price.id');

    // 3. Create shipping rule for another guano type to verify filtering & ordering
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoOil->id,
        'module' => 'shipping',
        'date_start' => '2026-04-01',
        'is_ongoing' => true,
        'unit_price' => 11.75,
    ])->assertStatus(201);

    // List all ordered date_start DESC, id DESC
    $listAll = $this->getJson('/api/guano-type-prices')->assertStatus(200);
    $allRows = $listAll->json('guano_type_prices');
    expect($allRows)->toHaveCount(3);
    expect($allRows[0]['date_start'])->toBe('2026-04-01');
    expect($allRows[1]['id'])->toBe($datedId);
    expect($allRows[2]['id'])->toBe($ongoingId);

    // Filter by guano_type_id, module, and nested route
    expect($this->getJson("/api/guano-type-prices?guano_type_id={$this->guanoMeal->id}")->assertStatus(200)->json('guano_type_prices'))
        ->toHaveCount(2);
    expect($this->getJson('/api/guano-type-prices?module=shipping')->assertStatus(200)->json('guano_type_prices'))
        ->toHaveCount(1);
    expect($this->getJson("/api/guano-types/{$this->guanoMeal->id}/prices")->assertStatus(200)->json('guano_type_prices'))
        ->toHaveCount(2);
    expect($this->guanoMeal->prices()->count())->toBe(2);

    // 4. Update rule -> switch to ongoing, global, optional
    $updateRes = $this->putJson("/api/guano-type-prices/{$datedId}", [
        'module' => 'charge',
        'category_ids' => [],
        'date_start' => '2026-03-15',
        'date_end' => '2026-03-31',
        'is_ongoing' => true,
        'unit_price' => 5.0,
        'is_readonly' => false,
        'notes' => 'Converted to global optional',
    ]);

    $updateRes->assertStatus(200)
        ->assertJsonPath('guano_type_price.date_start', '2026-03-15')
        ->assertJsonPath('guano_type_price.date_end', null)
        ->assertJsonPath('guano_type_price.is_ongoing', true)
        ->assertJsonPath('guano_type_price.category_ids', null)
        ->assertJsonPath('guano_type_price.scope', 'global')
        ->assertJsonPath('guano_type_price.unit_price', 5)
        ->assertJsonPath('guano_type_price.is_readonly', false)
        ->assertJsonPath('summary_snackbar.action', 'updated');

    // 5. Soft delete rule
    $this->deleteJson("/api/guano-type-prices/{$datedId}")
        ->assertStatus(200)
        ->assertJsonPath('summary_snackbar.action', 'deleted');

    $this->assertSoftDeleted('guano_type_prices', ['id' => $datedId]);
    expect($this->getJson("/api/guano-types/{$this->guanoMeal->id}/prices")->json('guano_type_prices'))->toHaveCount(1);

    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'GuanoTypePrice' && $e->action === 'created');
    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'GuanoTypePrice' && $e->action === 'updated');
    Event::assertDispatched(ModelChanged::class, fn ($e) => $e->model === 'GuanoTypePrice' && $e->action === 'deleted');
});

it('validates module, dates, unit_price, and module-scoped category_ids strictly', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Active Guano Charge Cat']);
    $deletedChargeCat = ChargeCategory::create(['name' => 'Deleted Guano Charge Cat']);
    $deletedChargeCat->delete();

    // Create multiple production categories so production ID does not collide with charge_categories IDs
    ProductionCategory::create(['name' => 'Guano Prod Filler 1']);
    ProductionCategory::create(['name' => 'Guano Prod Filler 2']);
    $prodCatOnly = ProductionCategory::create(['name' => 'Guano Prod Only Cat']);

    $shipCat = ShippingCategory::create(['name' => 'Active Guano Ship Cat']);
    $deletedShipCat = ShippingCategory::create(['name' => 'Deleted Guano Ship Cat']);
    $deletedShipCat->delete();

    // Invalid module -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'warehouse',
        'date_start' => '2026-01-01',
        'unit_price' => 4.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['module']);

    // Cross-module / non-existent category_id for module=charge -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$prodCatOnly->id],
        'date_start' => '2026-01-01',
        'unit_price' => 4.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // Soft-deleted charge category -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$deletedChargeCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 4.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // Soft-deleted shipping category -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'shipping',
        'category_ids' => [$deletedShipCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 4.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['category_ids.0']);

    // date_end before date_start -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$chargeCat->id],
        'date_start' => '2026-05-10',
        'date_end' => '2026-05-01',
        'unit_price' => 4.0,
    ])->assertStatus(422)->assertJsonValidationErrors(['date_end']);

    // Negative unit_price -> 422
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'production',
        'category_ids' => [$prodCatOnly->id],
        'date_start' => '2026-01-01',
        'unit_price' => -0.5,
    ])->assertStatus(422)->assertJsonValidationErrors(['unit_price']);

    // Zero unit_price with valid shipping category -> 201
    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'shipping',
        'category_ids' => [$shipCat->id],
        'date_start' => '2026-01-01',
        'unit_price' => 0,
    ])->assertStatus(201)->assertJsonPath('guano_type_price.unit_price', 0);
});

it('enforces RBAC permissions for read/resolve vs settings.guano and settings.manage write routes', function () {
    $existing = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 4.5,
        'is_readonly' => false,
    ]);

    // 1. Module viewer (production.view only) -> 200 on reads/resolve, 403 on writes
    $viewerRole = Role::create([
        'name' => 'Guano Production Viewer',
        'is_super_admin' => false,
        'permissions' => ['production.view'],
    ]);
    $viewer = User::factory()->create(['role_id' => $viewerRole->id, 'is_active' => true]);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/guano-type-prices')->assertStatus(200);
    $this->getJson("/api/guano-types/{$this->guanoMeal->id}/prices")->assertStatus(200);
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&date=2026-02-01")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 4.5)
        ->assertJsonPath('rule_id', $existing->id);

    $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'date_start' => '2026-02-01',
        'unit_price' => 5.0,
    ])->assertStatus(403);

    $this->postJson("/api/guano-types/{$this->guanoMeal->id}/prices", [
        'module' => 'charge',
        'date_start' => '2026-02-01',
        'unit_price' => 5.0,
    ])->assertStatus(403);

    $this->putJson("/api/guano-type-prices/{$existing->id}", [
        'module' => 'charge',
        'date_start' => '2026-01-01',
        'unit_price' => 4.75,
    ])->assertStatus(403);

    $this->deleteJson("/api/guano-type-prices/{$existing->id}")->assertStatus(403);

    // 2. Unrelated permission role -> 403 on reads, resolve, and writes
    $otherRole = Role::create([
        'name' => 'Guano Spare Parts Only',
        'is_super_admin' => false,
        'permissions' => ['spare_parts.view'],
    ]);
    $otherUser = User::factory()->create(['role_id' => $otherRole->id, 'is_active' => true]);
    Sanctum::actingAs($otherUser);

    $this->getJson('/api/guano-type-prices')->assertStatus(403);
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge")->assertStatus(403);

    // 3. Dedicated settings.guano holder -> full CRUD allowed
    $guanoSettingsRole = Role::create([
        'name' => 'Guano Settings Manager',
        'is_super_admin' => false,
        'permissions' => ['settings.guano'],
    ]);
    $guanoManager = User::factory()->create(['role_id' => $guanoSettingsRole->id, 'is_active' => true]);
    Sanctum::actingAs($guanoManager);

    $created = $this->postJson("/api/guano-types/{$this->guanoMeal->id}/prices", [
        'module' => 'shipping',
        'date_start' => '2026-03-01',
        'unit_price' => 9.0,
        'is_readonly' => true,
    ])->assertStatus(201);

    $createdId = (int) $created->json('guano_type_price.id');

    $this->putJson("/api/guano-type-prices/{$createdId}", [
        'module' => 'shipping',
        'date_start' => '2026-03-01',
        'unit_price' => 9.5,
        'is_readonly' => false,
    ])->assertStatus(200);

    $this->deleteJson("/api/guano-type-prices/{$createdId}")->assertStatus(200);

    // 4. settings.manage holder -> full CRUD allowed
    $settingsManageRole = Role::create([
        'name' => 'General Settings Manager',
        'is_super_admin' => false,
        'permissions' => ['settings.manage'],
    ]);
    $settingsManager = User::factory()->create(['role_id' => $settingsManageRole->id, 'is_active' => true]);
    Sanctum::actingAs($settingsManager);

    $createdByManage = $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'production',
        'date_start' => '2026-04-01',
        'unit_price' => 6.0,
    ])->assertStatus(201);

    $this->deleteJson('/api/guano-type-prices/' . (int) $createdByManage->json('guano_type_price.id'))
        ->assertStatus(200);
});

it('resolves exact 4-tier precedence, multi-category matching, tie-breaking, module isolation, and /resolve endpoint', function () {
    $catA = ChargeCategory::create(['name' => 'Guano Charge Cat A']);
    $catB = ChargeCategory::create(['name' => 'Guano Charge Cat B']);
    $catC = ChargeCategory::create(['name' => 'Guano Charge Cat C']);

    // Tier 4: Global ongoing (older + newer)
    $tier4Old = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 2.0,
        'is_readonly' => false,
    ]);
    $tier4New = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-07-10',
        'date_end' => null,
        'unit_price' => 2.5,
        'is_readonly' => false,
    ]);

    // Tier 3: Global dated (July) — must beat Tier 4 even though Tier 4 has a newer date_start (Jul 10)
    $tier3GlobalDated = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 3.0,
        'is_readonly' => false,
    ]);

    // Tier 2: Category-specific ongoing for [catA, catB] — must beat Tier 3 global dated!
    $tier2CatOngoing = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$catA->id, $catB->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 4.0,
        'is_readonly' => true,
    ]);

    // Tier 1: Category-specific dated for [catA] with tie-break (same date_start -> higher id wins)
    $tier1CatDatedFirst = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$catA->id],
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 5.0,
        'is_readonly' => false,
    ]);
    $tier1CatDatedSecond = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$catA->id],
        'date_start' => '2026-07-01',
        'date_end' => '2026-07-31',
        'unit_price' => 5.75,
        'is_readonly' => true,
    ]);

    // 1. catA on 2026-07-15 -> Tier 1 tie-break winner ($tier1CatDatedSecond, 5.75, readonly)
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catA->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 5.75)
        ->assertJsonPath('is_readonly', true)
        ->assertJsonPath('rule_id', $tier1CatDatedSecond->id)
        ->assertJsonPath('scope', 'categories')
        ->assertJsonPath('matched_category_ids', [$catA->id]);

    // 2. catB on 2026-07-15 -> Tier 2 category ongoing ($tier2CatOngoing, 4.0, readonly) beats Tier 3 global dated!
    $sortedAB = [$catA->id, $catB->id];
    sort($sortedAB);
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catB->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 4)
        ->assertJsonPath('is_readonly', true)
        ->assertJsonPath('rule_id', $tier2CatOngoing->id)
        ->assertJsonPath('scope', 'categories')
        ->assertJsonPath('matched_category_ids', $sortedAB);

    // 3. catA on 2026-08-05 (after Tier 1 expired) -> Tier 2 category ongoing ($tier2CatOngoing, 4.0)
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catA->id}&date=2026-08-05")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 4)
        ->assertJsonPath('rule_id', $tier2CatOngoing->id);

    // 4. catC (unmatched category) on 2026-07-15 -> Tier 3 global dated ($tier3GlobalDated, 3.0) beats Tier 4 newer ongoing!
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catC->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 3)
        ->assertJsonPath('is_readonly', false)
        ->assertJsonPath('rule_id', $tier3GlobalDated->id)
        ->assertJsonPath('scope', 'global')
        ->assertJsonPath('matched_category_ids', []);

    // 5. catC (or null category) on 2026-08-05 -> Tier 4 newest global ongoing ($tier4New, 2.5)
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catC->id}&date=2026-08-05")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 2.5)
        ->assertJsonPath('rule_id', $tier4New->id)
        ->assertJsonPath('scope', 'global');

    // 6. null category on 2026-03-01 -> Tier 4 older global ongoing ($tier4Old, 2.0)
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&date=2026-03-01")
        ->assertStatus(200)
        ->assertJsonPath('unit_price', 2)
        ->assertJsonPath('rule_id', $tier4Old->id);

    // 7. Module isolation: production/shipping do NOT match charge rules
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=production&category_id={$catA->id}&date=2026-07-15")
        ->assertStatus(200)
        ->assertJsonPath('rule', null)
        ->assertJsonPath('unit_price', null)
        ->assertJsonPath('is_readonly', false)
        ->assertJsonPath('rule_id', null)
        ->assertJsonPath('scope', null)
        ->assertJsonPath('matched_category_ids', []);

    // 8. Before earliest rule -> null
    $this->getJson("/api/guano-type-prices/resolve?guano_type_id={$this->guanoMeal->id}&module=charge&category_id={$catA->id}&date=2025-12-31")
        ->assertStatus(200)
        ->assertJsonPath('rule', null)
        ->assertJsonPath('unit_price', null);

    // 9. Unsorted collection passed directly to GuanoTypePrice::resolveRuleFromCollection obeys exact 4-tier precedence
    $unsorted = collect([
        $tier4Old,
        $tier1CatDatedFirst,
        $tier3GlobalDated,
        $tier4New,
        $tier2CatOngoing,
        $tier1CatDatedSecond,
    ]);
    expect(GuanoTypePrice::resolveRuleFromCollection($unsorted, $this->guanoMeal->id, 'charge', $catA->id, '2026-07-15')?->id)
        ->toBe($tier1CatDatedSecond->id);
    expect(GuanoTypePrice::resolveRuleFromCollection($unsorted, $this->guanoMeal->id, 'charge', $catB->id, '2026-07-15')?->id)
        ->toBe($tier2CatOngoing->id);
    expect(GuanoTypePrice::resolveRuleFromCollection($unsorted, $this->guanoMeal->id, 'charge', $catC->id, '2026-07-15')?->id)
        ->toBe($tier3GlobalDated->id);
    expect(GuanoTypePrice::resolveRuleFromCollection($unsorted, $this->guanoMeal->id, 'charge', $catC->id, '2026-08-05')?->id)
        ->toBe($tier4New->id);
});

it('includes guano_type_prices in /api/me bootstrap and invalidates caches, audit guard, and notifications cleanly', function () {
    expect(WarehouseCacheService::isInvalidatingModel('GuanoTypePrice'))->toBeTrue();
    expect(KpiCacheService::isInvalidatingModel('GuanoTypePrice'))->toBeTrue();
    expect(AuditPermissionGuard::GENERAL_AUDIT_TYPE_PERMISSIONS['GuanoTypePrice'] ?? null)
        ->toBe(['settings.guano', 'settings.manage']);
    expect(Notification::permissionMap()['GuanoTypePrice'] ?? null)
        ->toBe('settings.guano');
    expect(Notification::routeMap()['GuanoTypePrice'] ?? null)
        ->toBe('guano_management');

    // Prime bootstrap & static caches when empty
    $meEmpty = $this->getJson('/api/me')->assertStatus(200);
    expect($meEmpty->json('guano_type_prices'))->toBe([]);
    expect(GuanoTypePrice::getAllRulesCached())->toHaveCount(0);

    $whVersionBefore = WarehouseCacheService::getVersion();
    $kpiVersionBefore = KpiCacheService::getVersion();

    // Create rule -> invalidates static cache, bumps warehouse & KPI versions, busts /api/me cache
    $created = $this->postJson('/api/guano-type-prices', [
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'date_start' => '2026-03-01',
        'is_ongoing' => true,
        'unit_price' => 6.25,
        'is_readonly' => true,
    ])->assertStatus(201);

    $ruleId = (int) $created->json('guano_type_price.id');

    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($whVersionBefore);
    expect(KpiCacheService::getVersion())->toBeGreaterThan($kpiVersionBefore);
    expect(GuanoTypePrice::getAllRulesCached())->toHaveCount(1);
    expect(GuanoPriceService::resolvePrice($this->guanoMeal->id, 'charge', null, '2026-03-15'))->toBe(6.25);

    $meAfterCreate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterCreate->json('guano_type_prices'))->toHaveCount(1);
    expect($meAfterCreate->json('guano_type_prices.0.id'))->toBe($ruleId);
    expect($meAfterCreate->json('guano_type_prices.0.is_readonly'))->toBeTrue();

    // Update -> immediately reflected
    $this->putJson("/api/guano-type-prices/{$ruleId}", [
        'module' => 'charge',
        'date_start' => '2026-03-01',
        'is_ongoing' => true,
        'unit_price' => 7.0,
        'is_readonly' => false,
    ])->assertStatus(200);

    expect(GuanoPriceService::resolvePrice($this->guanoMeal->id, 'charge', null, '2026-03-15'))->toBe(7.0);
    $meAfterUpdate = $this->getJson('/api/me')->assertStatus(200);
    expect($meAfterUpdate->json('guano_type_prices.0.unit_price'))->toBe(7);
    expect($meAfterUpdate->json('guano_type_prices.0.is_readonly'))->toBeFalse();

    // Delete -> immediately dropped
    $this->deleteJson("/api/guano-type-prices/{$ruleId}")->assertStatus(200);
    expect(GuanoTypePrice::getAllRulesCached())->toHaveCount(0);
    expect($this->getJson('/api/me')->assertStatus(200)->json('guano_type_prices'))->toBe([]);
});

it('exposes UNIFIED Guano + Fish + Package mismatches on the SAME Charge across REST, GraphQL, and transient-safe saves', function () {
    $supplier = Supplier::create(['name' => 'Armement Unified Tri-Charge']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception Unified Tri-Charge']);
    $pkgDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Emballage Achat Tri-Unified',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson Achat Tri-Unified',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'FishType',
    ]);
    $guanoDetailCat = DetailChargeCategory::create([
        'name_fr' => 'Guano Achat Tri-Unified',
        'charge_category_id' => $chargeCat->id,
        'article_type' => 'GuanoType',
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
    $guanoRule = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$chargeCat->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 5.5,
        'is_readonly' => false,
    ]);

    // 1. POST /api/charge with mismatched PackageType (8.0 vs 10.0), FishType (23.5 vs 20.0), AND GuanoType (4.25 vs 5.5)
    $storeRes = $this->postJson('/api/charge', [
        'date' => '2026-03-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['TRI-CHG-01'],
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
            [
                'detail_charge_category_id' => $guanoDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 200,
                'nbr_box' => 4,
                'unit_price' => 4.25,
                'total_price' => 850.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 3)
        ->assertJsonPath('charge.has_package_price_mismatch', true)
        ->assertJsonPath('charge.package_price_mismatch_count', 1)
        ->assertJsonPath('charge.has_fish_price_mismatch', true)
        ->assertJsonPath('charge.fish_price_mismatch_count', 1)
        ->assertJsonPath('charge.has_guano_price_mismatch', true)
        ->assertJsonPath('charge.guano_price_mismatch_count', 1);

    $chargeId = (int) $storeRes->json('charge.id');
    $details = collect($storeRes->json('charge.detail_charges'));
    $pkgLine = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    $fishLine = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $guanoLine = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));

    expect((float) $pkgLine['expected_unit_price'])->toBe(10.0);
    expect($pkgLine['price_mismatch'])->toBeTrue();
    expect((float) $pkgLine['price_difference'])->toBe(-2.0);
    expect($pkgLine['price_mismatch_direction'])->toBe('lower');
    expect($pkgLine['price_rule_id'])->toBe($pkgRule->id);
    expect($pkgLine['price_rule_source'])->toBe('package');

    expect((float) $fishLine['expected_unit_price'])->toBe(20.0);
    expect($fishLine['price_mismatch'])->toBeTrue();
    expect((float) $fishLine['price_difference'])->toBe(3.5);
    expect($fishLine['price_mismatch_direction'])->toBe('higher');
    expect($fishLine['price_rule_id'])->toBe($fishRule->id);
    expect($fishLine['price_rule_source'])->toBe('fish');

    expect((float) $guanoLine['expected_unit_price'])->toBe(5.5);
    expect($guanoLine['price_mismatch'])->toBeTrue();
    expect((float) $guanoLine['price_difference'])->toBe(-1.25);
    expect($guanoLine['price_mismatch_direction'])->toBe('lower');
    expect($guanoLine['price_rule_id'])->toBe($guanoRule->id);
    expect($guanoLine['price_rule_source'])->toBe('guano');
    expect($guanoLine['price_rule_is_readonly'])->toBeFalse();

    // 2. GET /api/charges/get_charges?all=1 & GET /api/charge/{id}
    $listed = collect($this->getJson('/api/charges/get_charges?all=1')->assertStatus(200)->json('charges'))
        ->firstWhere('id', $chargeId);
    expect($listed['has_price_mismatch'])->toBeTrue();
    expect($listed['price_mismatch_count'])->toBe(3);
    expect($listed['package_price_mismatch_count'])->toBe(1);
    expect($listed['fish_price_mismatch_count'])->toBe(1);
    expect($listed['has_guano_price_mismatch'])->toBeTrue();
    expect($listed['guano_price_mismatch_count'])->toBe(1);

    $this->getJson("/api/charge/{$chargeId}")
        ->assertStatus(200)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 3)
        ->assertJsonPath('charge.has_guano_price_mismatch', true)
        ->assertJsonPath('charge.guano_price_mismatch_count', 1);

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
    has_guano_price_mismatch
    guano_price_mismatch_count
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
    has_guano_price_mismatch
    guano_price_mismatch_count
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
    expect($gqlSingle['price_mismatch_count'])->toBe(3);
    expect($gqlSingle['package_price_mismatch_count'])->toBe(1);
    expect($gqlSingle['fish_price_mismatch_count'])->toBe(1);
    expect($gqlSingle['has_guano_price_mismatch'])->toBeTrue();
    expect($gqlSingle['guano_price_mismatch_count'])->toBe(1);

    $gqlGuano = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
    $gqlFish = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $gqlPkg = collect($gqlSingle['detail_charges'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlGuano['price_rule_source'])->toBe('guano');
    expect($gqlGuano['price_mismatch'])->toBeTrue();
    expect((float) $gqlGuano['price_difference'])->toBe(-1.25);
    expect($gqlFish['price_rule_source'])->toBe('fish');
    expect($gqlPkg['price_rule_source'])->toBe('package');

    // 4. Transient-safe save() after attachment
    $hydrated = Charge::with('detailCharges')->findOrFail($chargeId);
    PackagePriceService::attachChargeMismatches($hydrated);
    $hydrated->description = 'Transient safety check tri-unified';
    expect($hydrated->save())->toBeTrue();
    $detail = $hydrated->detailCharges->first();
    $detail->article_description = 'Detail transient safety tri-unified';
    expect($detail->save())->toBeTrue();

    // 5. PUT /api/charge/{id} aligning Guano to 5.5 keeps Package (1) + Fish (1) = 2, Guano = 0
    $this->putJson("/api/charge/{$chargeId}", [
        'date' => '2026-03-12',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['TRI-CHG-01'],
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
                'unit_price' => 23.5,
                'total_price' => 2350.0,
            ],
            [
                'detail_charge_category_id' => $guanoDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 200,
                'nbr_box' => 4,
                'unit_price' => 5.5,
                'total_price' => 1100.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('charge.has_price_mismatch', true)
        ->assertJsonPath('charge.price_mismatch_count', 2)
        ->assertJsonPath('charge.package_price_mismatch_count', 1)
        ->assertJsonPath('charge.fish_price_mismatch_count', 1)
        ->assertJsonPath('charge.has_guano_price_mismatch', false)
        ->assertJsonPath('charge.guano_price_mismatch_count', 0);
});

it('exposes UNIFIED Guano + Fish mismatches on the SAME Production across REST, GraphQL, paginator attachment, and transient-safe saves', function () {
    $prodCat = ProductionCategory::create(['name' => 'Congelation Unified Fish Guano']);
    $fishDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Poisson Production Unified',
        'production_category_id' => $prodCat->id,
        'article_type' => 'FishType',
    ]);
    $guanoDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Guano Production Unified',
        'production_category_id' => $prodCat->id,
        'article_type' => 'GuanoType',
    ]);

    $fishProdRule = FishTypePrice::create([
        'fish_type_id' => $this->sardine->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 15.0,
        'is_readonly' => false,
    ]);
    $guanoProdRule = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 6.0,
        'is_readonly' => false,
    ]);

    // 1. POST /api/productions with mismatched FishType (12.75 vs 15.0) AND mismatched GuanoType (7.5 vs 6.0)
    $storeRes = $this->postJson('/api/productions', [
        'date' => '2026-03-14',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-GUANO-FISH-01'],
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
            [
                'detail_production_category_id' => $guanoDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 150,
                'nbr_box' => 3,
                'unit_price' => 7.5,
                'total_price' => 1125.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('production.has_price_mismatch', true)
        ->assertJsonPath('production.price_mismatch_count', 2)
        ->assertJsonPath('production.has_fish_price_mismatch', true)
        ->assertJsonPath('production.fish_price_mismatch_count', 1)
        ->assertJsonPath('production.has_guano_price_mismatch', true)
        ->assertJsonPath('production.guano_price_mismatch_count', 1);

    $prodId = (int) $storeRes->json('production.id');
    $details = collect($storeRes->json('production.detail_productions'));
    $fishDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $guanoDetail = $details->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));

    expect((float) $fishDetail['expected_unit_price'])->toBe(15.0);
    expect($fishDetail['price_mismatch'])->toBeTrue();
    expect((float) $fishDetail['price_difference'])->toBe(-2.25);
    expect($fishDetail['price_mismatch_direction'])->toBe('lower');
    expect($fishDetail['price_rule_id'])->toBe($fishProdRule->id);
    expect($fishDetail['price_rule_source'])->toBe('fish');

    expect((float) $guanoDetail['expected_unit_price'])->toBe(6.0);
    expect($guanoDetail['price_mismatch'])->toBeTrue();
    expect((float) $guanoDetail['price_difference'])->toBe(1.5);
    expect($guanoDetail['price_mismatch_direction'])->toBe('higher');
    expect($guanoDetail['price_rule_id'])->toBe($guanoProdRule->id);
    expect($guanoDetail['price_rule_source'])->toBe('guano');
    expect($guanoDetail['price_rule_is_readonly'])->toBeFalse();

    // 2. GET /api/productions?all=1 & GET /api/productions/{id}
    $listed = collect($this->getJson('/api/productions?all=1')->assertStatus(200)->json('productions'))
        ->firstWhere('id', $prodId);
    expect($listed['has_price_mismatch'])->toBeTrue();
    expect($listed['price_mismatch_count'])->toBe(2);
    expect($listed['fish_price_mismatch_count'])->toBe(1);
    expect($listed['has_guano_price_mismatch'])->toBeTrue();
    expect($listed['guano_price_mismatch_count'])->toBe(1);

    $this->getJson("/api/productions/{$prodId}")
        ->assertStatus(200)
        ->assertJsonPath('production.has_price_mismatch', true)
        ->assertJsonPath('production.has_fish_price_mismatch', true)
        ->assertJsonPath('production.has_guano_price_mismatch', true)
        ->assertJsonPath('production.guano_price_mismatch_count', 1);

    // 3. POST /api/graphql (productions list AND single production)
    $gql = <<<'GQL'
query($id: ID!) {
  productions(all: true) {
    id
    has_price_mismatch
    price_mismatch_count
    has_fish_price_mismatch
    fish_price_mismatch_count
    has_guano_price_mismatch
    guano_price_mismatch_count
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
    has_guano_price_mismatch
    guano_price_mismatch_count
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
    expect($gqlSingle['price_mismatch_count'])->toBe(2);
    expect($gqlSingle['has_fish_price_mismatch'])->toBeTrue();
    expect($gqlSingle['fish_price_mismatch_count'])->toBe(1);
    expect($gqlSingle['has_guano_price_mismatch'])->toBeTrue();
    expect($gqlSingle['guano_price_mismatch_count'])->toBe(1);

    $gqlGuano = collect($gqlSingle['detail_productions'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
    expect($gqlGuano['price_rule_source'])->toBe('guano');
    expect($gqlGuano['price_mismatch_direction'])->toBe('higher');
    expect((float) $gqlGuano['price_difference'])->toBe(1.5);

    // 4. Paginator attachment without preloaded relation + transient-safe save()
    $freshProd = Production::findOrFail($prodId);
    $paginator = new LengthAwarePaginator(collect([$freshProd]), 1, 15, 1);
    FishPriceService::attachProductionMismatches($paginator);
    expect($freshProd->toArray()['has_guano_price_mismatch'])->toBeTrue();
    expect($freshProd->toArray()['guano_price_mismatch_count'])->toBe(1);
    $freshProd->production_type = 'intern';
    expect($freshProd->save())->toBeTrue();
    $freshDetail = $freshProd->detailProductions->first();
    $freshDetail->article_description = 'Prod guano transient safety';
    expect($freshDetail->save())->toBeTrue();

    // 5. PUT /api/productions/{id} aligning Guano to 6.0 clears guano mismatch while keeping fish mismatch = 1
    $this->putJson("/api/productions/{$prodId}", [
        'date' => '2026-03-14',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-GUANO-FISH-01'],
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
            [
                'detail_production_category_id' => $guanoDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 150,
                'nbr_box' => 3,
                'unit_price' => 6.0,
                'total_price' => 900.0,
            ],
        ],
    ])->assertStatus(200)
        ->assertJsonPath('production.has_price_mismatch', true)
        ->assertJsonPath('production.price_mismatch_count', 1)
        ->assertJsonPath('production.has_fish_price_mismatch', true)
        ->assertJsonPath('production.fish_price_mismatch_count', 1)
        ->assertJsonPath('production.has_guano_price_mismatch', false)
        ->assertJsonPath('production.guano_price_mismatch_count', 0);
});

it('exposes UNIFIED Guano + Fish + Package mismatches on the SAME Shipping across REST, GraphQL, and transient-safe saves', function () {
    $client = Client::create(['name' => 'Client Unified Tri-Shipping']);
    $shipCat = ShippingCategory::create(['name' => 'Expedition Unified Tri']);
    $pkgDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Emballage Vente Tri-Unified',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'PackageType',
    ]);
    $fishDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Poisson Vente Tri-Unified',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'FishType',
    ]);
    $guanoDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Guano Vente Tri-Unified',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'GuanoType',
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
    $guanoRule = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoOil->id,
        'module' => 'shipping',
        'category_ids' => null,
        'date_start' => '2026-01-01',
        'date_end' => null,
        'unit_price' => 11.0,
        'is_readonly' => false,
    ]);

    // POST /api/shipping with mismatched Package (19.0 vs 16.0), Fish (28.0 vs 30.0), AND Guano (13.5 vs 11.0)
    $storeRes = $this->postJson('/api/shipping', [
        'date' => '2026-03-16',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['TRI-SHP-01'],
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
            [
                'detail_shipping_category_id' => $guanoDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 120,
                'nbr_box' => 6,
                'unit_price' => 13.5,
                'total_price' => 1620.0,
            ],
        ],
    ]);

    $storeRes->assertStatus(201)
        ->assertJsonPath('shipping.has_price_mismatch', true)
        ->assertJsonPath('shipping.price_mismatch_count', 3)
        ->assertJsonPath('shipping.has_package_price_mismatch', true)
        ->assertJsonPath('shipping.package_price_mismatch_count', 1)
        ->assertJsonPath('shipping.has_fish_price_mismatch', true)
        ->assertJsonPath('shipping.fish_price_mismatch_count', 1)
        ->assertJsonPath('shipping.has_guano_price_mismatch', true)
        ->assertJsonPath('shipping.guano_price_mismatch_count', 1);

    $shippingId = (int) $storeRes->json('shipping.id');

    // Verify REST listing + show
    $listed = collect($this->getJson('/api/shippings/get_shippings?all=1')->assertStatus(200)->json('shippings'))
        ->firstWhere('id', $shippingId);
    expect($listed['has_price_mismatch'])->toBeTrue();
    expect($listed['price_mismatch_count'])->toBe(3);
    expect($listed['has_guano_price_mismatch'])->toBeTrue();
    expect($listed['guano_price_mismatch_count'])->toBe(1);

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
    has_guano_price_mismatch
    guano_price_mismatch_count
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
    expect($gqlShip['price_mismatch_count'])->toBe(3);
    expect($gqlShip['package_price_mismatch_count'])->toBe(1);
    expect($gqlShip['fish_price_mismatch_count'])->toBe(1);
    expect($gqlShip['has_guano_price_mismatch'])->toBeTrue();
    expect($gqlShip['guano_price_mismatch_count'])->toBe(1);

    $gqlGuano = collect($gqlShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'GuanoType'));
    $gqlFish = collect($gqlShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'FishType'));
    $gqlPkg = collect($gqlShip['detail_shippings'])->first(fn ($d) => str_contains((string) ($d['stockable_type'] ?? ''), 'PackageType'));
    expect($gqlGuano['price_rule_id'])->toBe($guanoRule->id);
    expect($gqlGuano['price_rule_source'])->toBe('guano');
    expect((float) $gqlGuano['price_difference'])->toBe(2.5);
    expect($gqlFish['price_rule_id'])->toBe($fishRule->id);
    expect($gqlFish['price_rule_source'])->toBe('fish');
    expect($gqlPkg['price_rule_id'])->toBe($pkgRule->id);
    expect($gqlPkg['price_rule_source'])->toBe('package');

    // Transient-safe save()
    $hydrated = Shipping::with('detailShippings')->findOrFail($shippingId);
    PackagePriceService::attachShippingMismatches($hydrated);
    $hydrated->description = 'Transient shipping tri-unified check';
    expect($hydrated->save())->toBeTrue();
    $detail = $hydrated->detailShippings->first();
    $detail->article_description = 'Detail shipping guano transient safety';
    expect($detail->save())->toBeTrue();
});

it('strictly enforces is_readonly guano prices with HTTP 422 on create/update and grandfathers untouched legacy lines across Charge, Production, and Shipping', function () {
    // ── 1. CHARGE: legacy grandfathering + strict 422 enforcement + category/date transition enforcement ──
    $supplier = Supplier::create(['name' => 'Armement Guano Readonly']);
    $chargeCatA = ChargeCategory::create(['name' => 'Guano Charge Readonly Cat A']);
    $chargeCatB = ChargeCategory::create(['name' => 'Guano Charge Readonly Cat B']);
    $chargeDetailCatA = DetailChargeCategory::create([
        'name_fr' => 'Guano Achat RO A',
        'charge_category_id' => $chargeCatA->id,
        'article_type' => 'GuanoType',
    ]);
    $chargeDetailCatB = DetailChargeCategory::create([
        'name_fr' => 'Guano Achat RO B',
        'charge_category_id' => $chargeCatB->id,
        'article_type' => 'GuanoType',
    ]);

    // Legacy charge created BEFORE any readonly rule existed (price = 4.0)
    $legacyCharge = $this->postJson('/api/charge', [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 4.0,
                'total_price' => 400.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyChargeId = (int) $legacyCharge->json('charge.id');

    // Configure retroactive readonly rule covering Cat A (global charge) at 6.50, AND a distinct Cat B readonly rule at 8.00
    $chargeRoRule = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => null,
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 6.5,
        'is_readonly' => true,
    ]);
    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$chargeCatB->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 8.0,
        'is_readonly' => true,
    ]);

    // New Charge with wrong unit_price -> 422 on details.0.unit_price
    $rejectCharge = $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-NEW-BAD'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => 4.0,
                'total_price' => 200.0,
            ],
        ],
    ]);
    $rejectCharge->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);
    expect($rejectCharge->json('errors')['details.0.unit_price'][0])
        ->toContain('6.50')
        ->toContain("#{$chargeRoRule->id}");

    // New Charge with null unit_price -> 422
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-NEW-NULL'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => null,
                'total_price' => 0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New Charge with exact configured readonly price (6.5) -> 201
    $this->postJson('/api/charge', [
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-NEW-OK'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 50,
                'nbr_box' => 2,
                'unit_price' => 6.5,
                'total_price' => 325.0,
            ],
        ],
    ])->assertStatus(201)
        ->assertJsonPath('charge.has_guano_price_mismatch', false)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // Update legacy Charge's description WITHOUT changing date/category or legacy line price -> 200 (grandfathered!)
    $grandfatheredUpdate = $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'description' => 'Updated unrelated note on legacy guano charge',
        'reception_tracking_number' => ['GRO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 4.0,
                'total_price' => 400.0,
            ],
        ],
    ]);
    $grandfatheredUpdate->assertStatus(200)
        ->assertJsonPath('charge.has_guano_price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_mismatch', true)
        ->assertJsonPath('charge.detail_charges.0.price_rule_is_readonly', true);

    // Update legacy Charge modifying legacy price from 4.0 to 4.5 -> 422!
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 4.5,
                'total_price' => 450.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // Update legacy Charge keeping 4.0 AND adding a second line at 4.0 -> 422 on details.1.unit_price (multiset count=1 exhausted!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 4.0,
                'total_price' => 400.0,
            ],
            [
                'detail_charge_category_id' => $chargeDetailCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 40,
                'nbr_box' => 2,
                'unit_price' => 4.0,
                'total_price' => 160.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.1.unit_price']);

    // Moving legacy Charge into Cat B (where a DIFFERENT readonly rule applies at 8.00) -> 422 (NOT grandfathered!)
    $this->putJson("/api/charge/{$legacyChargeId}", [
        'date' => '2026-03-05',
        'charge_category_id' => $chargeCatB->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['GRO-CHG-LEG'],
        'details' => [
            [
                'detail_charge_category_id' => $chargeDetailCatB->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 4.0,
                'total_price' => 400.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // ── 2. PRODUCTION: strict 422 + legacy grandfathering ──
    $prodCat = ProductionCategory::create(['name' => 'Guano Production Readonly Cat']);
    $prodDetailCat = DetailProductionCategory::create([
        'name_fr' => 'Guano Prod RO',
        'production_category_id' => $prodCat->id,
        'article_type' => 'GuanoType',
    ]);

    $legacyProd = $this->postJson('/api/productions', [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['GRO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 5.0,
                'total_price' => 500.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyProdId = (int) $legacyProd->json('production.id');

    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 7.25,
        'is_readonly' => true,
    ]);

    // New production with wrong price -> 422
    $this->postJson('/api/productions', [
        'date' => '2026-03-11',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['GRO-PRD-BAD'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 80,
                'nbr_box' => 4,
                'unit_price' => 6.0,
                'total_price' => 480.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New production with exact readonly price (7.25) -> 201
    $this->postJson('/api/productions', [
        'date' => '2026-03-11',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['GRO-PRD-OK'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 80,
                'nbr_box' => 4,
                'unit_price' => 7.25,
                'total_price' => 580.0,
            ],
        ],
    ])->assertStatus(201);

    // Update legacy production keeping untouched 5.0 -> 200 (grandfathered), modifying to 5.5 -> 422
    $this->putJson("/api/productions/{$legacyProdId}", [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_type' => 'intern',
        'production_tracking_number' => ['GRO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 5.0,
                'total_price' => 500.0,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('production.has_guano_price_mismatch', true);

    $this->putJson("/api/productions/{$legacyProdId}", [
        'date' => '2026-03-06',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['GRO-PRD-LEG'],
        'details' => [
            [
                'detail_production_category_id' => $prodDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 5.5,
                'total_price' => 550.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // ── 3. SHIPPING: strict 422 + legacy grandfathering ──
    $client = Client::create(['name' => 'Client Guano Readonly']);
    $shipCat = ShippingCategory::create(['name' => 'Guano Shipping Readonly Cat']);
    $shipDetailCat = DetailShippingCategory::create([
        'name_fr' => 'Guano Ship RO',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'GuanoType',
    ]);

    $legacyShip = $this->postJson('/api/shipping', [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['GRO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 10.0,
                'total_price' => 1000.0,
            ],
        ],
    ])->assertStatus(201);
    $legacyShipId = (int) $legacyShip->json('shipping.id');

    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoOil->id,
        'module' => 'shipping',
        'category_ids' => [$shipCat->id],
        'date_start' => '2026-03-01',
        'date_end' => null,
        'unit_price' => 14.0,
        'is_readonly' => true,
    ]);

    // New shipping with wrong price -> 422
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['GRO-SHP-BAD'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 60,
                'nbr_box' => 3,
                'unit_price' => 12.0,
                'total_price' => 720.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);

    // New shipping with exact readonly price (14.0) -> 201
    $this->postJson('/api/shipping', [
        'date' => '2026-03-12',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['GRO-SHP-OK'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 60,
                'nbr_box' => 3,
                'unit_price' => 14.0,
                'total_price' => 840.0,
            ],
        ],
    ])->assertStatus(201);

    // Update legacy shipping keeping untouched 10.0 -> 200 (grandfathered), modifying to 11.0 -> 422
    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'description' => 'Updated unrelated guano shipping note',
        'shipping_tracking_number' => ['GRO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 10.0,
                'total_price' => 1000.0,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('shipping.has_guano_price_mismatch', true);

    $this->putJson("/api/shipping/{$legacyShipId}", [
        'date' => '2026-03-07',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'shipping_tracking_number' => ['GRO-SHP-LEG'],
        'details' => [
            [
                'detail_shipping_category_id' => $shipDetailCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 100,
                'nbr_box' => 5,
                'unit_price' => 11.0,
                'total_price' => 1100.0,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['details.0.unit_price']);
});

it('strictly enforces is_readonly guano prices and legacy grandfathering in BulkRecordUpdateService across Charge, Production, and Shipping', function () {
    // ── 1. CHARGE BULK UPDATE ──
    $supplier = Supplier::create(['name' => 'Supplier Bulk Guano RO']);
    $chargeCatA = ChargeCategory::create(['name' => 'Charge Bulk Guano Cat A']);
    $chargeCatB = ChargeCategory::create(['name' => 'Charge Bulk Guano Cat B']);
    $chargeDetCatA = DetailChargeCategory::create([
        'name_fr' => 'Guano Bulk Charge A',
        'charge_category_id' => $chargeCatA->id,
        'article_type' => 'GuanoType',
    ]);

    $charge = Charge::create([
        'date' => '2026-05-10',
        'charge_category_id' => $chargeCatA->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 100,
        'total_price' => 400,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 400,
    ]);
    $chargeDetail = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $chargeDetCatA->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoMeal->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 4.0,
        'total_price' => 400,
    ]);

    // Retroactive readonly rule on Charge Cat A (6.00) and Charge Cat B (8.50)
    $chargeRoRuleA = GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$chargeCatA->id],
        'date_start' => '2026-05-01',
        'date_end' => null,
        'unit_price' => 6.0,
        'is_readonly' => true,
    ]);
    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'charge',
        'category_ids' => [$chargeCatB->id],
        'date_start' => '2026-05-01',
        'date_end' => null,
        'unit_price' => 8.5,
        'is_readonly' => true,
    ]);

    // Unrelated parent field update keeps untouched legacy 4.0 grandfathered -> 200
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'fields' => ['description' => 'Grandfathered bulk note'],
    ])->assertStatus(200);

    // Shifting parent category into Cat B (different readonly rule ID) -> 422!
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'fields' => ['charge_category_id' => $chargeCatB->id],
    ])->assertStatus(422)->assertJsonValidationErrors(['fields.0.unit_price']);

    // update_matching modifying legacy line unit_price to wrong value (5.0 != 6.0) -> 422!
    $badBulkUpdate = $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$chargeDetail->id],
            'updates' => ['unit_price' => 5.0],
        ],
    ]);
    $badBulkUpdate->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.0.unit_price']);
    expect($badBulkUpdate->json('errors')['detail_operations.updates.0.unit_price'][0])
        ->toContain('6.00')
        ->toContain("#{$chargeRoRuleA->id}");

    // add_line with wrong guano price -> 422!
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $chargeDetCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 50,
                'unit_price' => 5.25,
                'total_price' => 262.5,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.0.unit_price']);

    // add_line with exact readonly price (6.0) -> 200!
    $this->postJson('/api/charge/bulk-update', [
        'ids' => [$charge->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $chargeDetCatA->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 50,
                'unit_price' => 6.0,
                'total_price' => 300.0,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_added_count', 1);

    // ── 2. PRODUCTION BULK UPDATE ──
    $prodCat = ProductionCategory::create(['name' => 'Prod Bulk Guano Cat']);
    $prodDetCat = DetailProductionCategory::create([
        'name_fr' => 'Guano Bulk Prod',
        'production_category_id' => $prodCat->id,
        'article_type' => 'GuanoType',
    ]);
    $prod = Production::create([
        'date' => '2026-05-12',
        'production_category_id' => $prodCat->id,
        'total_weight' => 100,
        'total_price' => 500,
    ]);
    $prodDetail = DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $prodDetCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoMeal->id,
        'weight' => 100,
        'unit_price' => 5.0,
        'total_price' => 500,
    ]);

    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoMeal->id,
        'module' => 'production',
        'category_ids' => [$prodCat->id],
        'date_start' => '2026-05-01',
        'date_end' => null,
        'unit_price' => 7.5,
        'is_readonly' => true,
    ]);

    // update_matching wrong price -> 422
    $this->postJson('/api/productions/bulk-update', [
        'ids' => [$prod->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$prodDetail->id],
            'updates' => ['unit_price' => 6.25],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.0.unit_price']);

    // add_line wrong price -> 422, exact readonly price (7.5) -> 200
    $this->postJson('/api/productions/bulk-update', [
        'ids' => [$prod->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $prodDetCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 40,
                'unit_price' => 6.5,
                'total_price' => 260,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.0.unit_price']);

    $this->postJson('/api/productions/bulk-update', [
        'ids' => [$prod->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $prodDetCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoMeal->id,
                'weight' => 40,
                'unit_price' => 7.5,
                'total_price' => 300,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_added_count', 1);

    // ── 3. SHIPPING BULK UPDATE ──
    $client = Client::create(['name' => 'Client Bulk Guano RO']);
    $shipCat = ShippingCategory::create(['name' => 'Ship Bulk Guano Cat']);
    $shipDetCat = DetailShippingCategory::create([
        'name_fr' => 'Guano Bulk Ship',
        'shipping_category_id' => $shipCat->id,
        'article_type' => 'GuanoType',
    ]);
    $ship = Shipping::create([
        'date' => '2026-05-14',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 1000,
    ]);
    $shipDetail = DetailShipping::create([
        'shipping_id' => $ship->id,
        'detail_shipping_category_id' => $shipDetCat->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $this->guanoOil->id,
        'weight' => 100,
        'weight_invoice' => 100,
        'unit_price' => 10.0,
        'total_price' => 1000,
    ]);

    GuanoTypePrice::create([
        'guano_type_id' => $this->guanoOil->id,
        'module' => 'shipping',
        'category_ids' => [$shipCat->id],
        'date_start' => '2026-05-01',
        'date_end' => null,
        'unit_price' => 13.0,
        'is_readonly' => true,
    ]);

    // update_matching wrong price -> 422
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$ship->id],
        'detail_operations' => [
            'mode' => 'update_matching',
            'recalculate_prices' => true,
            'detail_ids' => [$shipDetail->id],
            'updates' => ['unit_price' => 11.5],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.updates.0.unit_price']);

    // add_line wrong price -> 422, exact readonly price (13.0) -> 200
    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$ship->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $shipDetCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 20,
                'unit_price' => 12.0,
                'total_price' => 240,
            ],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['detail_operations.new_detail.0.unit_price']);

    $this->postJson('/api/shipping/bulk-update', [
        'ids' => [$ship->id],
        'detail_operations' => [
            'mode' => 'add_line',
            'new_detail' => [
                'detail_category_id' => $shipDetCat->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $this->guanoOil->id,
                'weight' => 20,
                'unit_price' => 13.0,
                'total_price' => 260,
            ],
        ],
    ])->assertStatus(200)->assertJsonPath('detail_added_count', 1);
});
