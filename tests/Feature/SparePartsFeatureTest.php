<?php

use App\Events\ModelChanged;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Section;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

function spareRoleUser(array $permissions): User
{
    $role = Role::create([
        'name' => 'SpareRole-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

function seedSpareDependencies(): array
{
    $category = SparePartCategory::create([
        'name_fr' => 'Roulements & Paliers',
        'name_en' => 'Bearings',
        'name_es' => 'Rodamientos',
        'code' => 'BRG-' . uniqid(),
    ]);

    $supplier = Supplier::create([
        'name' => 'SKF Maroc ' . uniqid(),
    ]);

    $warehouse = Warehouse::create([
        'name' => 'Magasin Technique A',
        'stock_type' => 'spare_parts',
    ]);

    $section = Section::create([
        'name' => 'Maintenance Ligne 1',
        'daily_price' => 200,
    ]);

    $workforce = Workforce::create([
        'full_name' => 'Hassan Technician',
        'matricule' => 'TECH-' . rand(100, 999),
        'status' => 'active',
    ]);

    return compact('category', 'supplier', 'warehouse', 'section', 'workforce');
}

test('role permissions and notification maps include spare parts module', function () {
    $keys = Role::allPermissionKeys();
    $groups = Role::permissionGroups();

    $expected = [
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.delete',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
    ];

    foreach ($expected as $perm) {
        expect($keys)->toContain($perm);
    }

    expect($groups)->toHaveKey('spare_parts')
        ->and($groups['spare_parts'])->toBe($expected);

    $permMap = Notification::permissionMap();
    $routeMap = Notification::routeMap();

    foreach (['SparePart', 'SparePartCategory', 'SparePartMovement'] as $model) {
        expect($permMap[$model] ?? null)->toBe('spare_parts.view')
            ->and($routeMap[$model] ?? null)->toBe('spare_parts_management');
    }
});

test('strict RBAC enforces 403 and 200 across spare parts endpoints', function () {
    $deps = seedSpareDependencies();
    $part = SparePart::create([
        'name' => 'Roulement 6205-2RS',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'current_stock' => 10,
        'min_stock' => 3,
        'unit_price' => 120,
    ]);

    // 1. User with no spare_parts permissions -> 403 everywhere
    $noAccess = spareRoleUser(['charges.view']);
    Sanctum::actingAs($noAccess);

    $this->getJson('/api/spare-parts')->assertStatus(403);
    $this->getJson('/api/spare-parts/summary')->assertStatus(403);
    $this->getJson('/api/spare-parts/next-reference')->assertStatus(403);
    $this->getJson("/api/spare-parts/{$part->id}")->assertStatus(403);
    $this->getJson('/api/spare-part-categories')->assertStatus(403);
    $this->getJson('/api/spare-part-movements')->assertStatus(403);
    $this->postJson('/api/spare-parts', ['name' => 'Test'])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/stock-in", ['quantity' => 5])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/stock-out", ['quantity' => 2])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/adjust", ['type' => 'return', 'quantity' => 1])->assertStatus(403);

    // 2. View-only user -> 200 GET, 403 mutations
    $viewer = spareRoleUser(['spare_parts.view']);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/spare-parts')->assertOk();
    $this->getJson('/api/spare-parts/summary')->assertOk();
    $this->getJson('/api/spare-parts/next-reference')->assertOk();
    $this->getJson("/api/spare-parts/{$part->id}")->assertOk();
    $this->getJson('/api/spare-part-categories')->assertOk();
    $this->getJson('/api/spare-part-movements')->assertOk();

    $this->postJson('/api/spare-part-categories', ['name_fr' => 'Blocked'])->assertStatus(403);
    $this->postJson('/api/spare-parts', ['name' => 'Blocked'])->assertStatus(403);
    $this->putJson("/api/spare-parts/{$part->id}", ['name' => 'Blocked'])->assertStatus(403);
    $this->deleteJson("/api/spare-parts/{$part->id}")->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/stock-in", ['quantity' => 5])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/stock-out", ['quantity' => 2])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/adjust", ['type' => 'return', 'quantity' => 1])->assertStatus(403);

    // 3. Stock-in-only user -> can stock_in & adjust, blocked on stock_out & create/delete
    $stockInUser = spareRoleUser(['spare_parts.view', 'spare_parts.stock_in']);
    Sanctum::actingAs($stockInUser);

    $this->postJson("/api/spare-parts/{$part->id}/stock-in", ['quantity' => 4])->assertStatus(201);
    $this->postJson("/api/spare-parts/{$part->id}/stock-out", ['quantity' => 1])->assertStatus(403);
    $this->postJson('/api/spare-parts', ['name' => 'Blocked'])->assertStatus(403);
    $this->deleteJson("/api/spare-parts/{$part->id}")->assertStatus(403);

    // 4. Stock-out-only user -> can stock_out & adjust, blocked on stock_in
    $stockOutUser = spareRoleUser(['spare_parts.view', 'spare_parts.stock_out']);
    Sanctum::actingAs($stockOutUser);

    $this->postJson("/api/spare-parts/{$part->id}/stock-out", ['quantity' => 2])->assertStatus(201);
    $this->postJson("/api/spare-parts/{$part->id}/stock-in", ['quantity' => 2])->assertStatus(403);
    $this->postJson("/api/spare-parts/{$part->id}/adjust", ['type' => 'return', 'quantity' => 1])->assertStatus(201);
});

test('can perform full categories CRUD with trilingual name sync', function () {
    $user = $this->createAdminUser();
    Sanctum::actingAs($user);

    // Reject completely blank names
    $this->postJson('/api/spare-part-categories', ['code' => 'EMPTY'])->assertStatus(422);

    // Create using only name_fr -> auto-syncs name, name_en, name_es
    $createRes = $this->postJson('/api/spare-part-categories', [
        'name_fr' => 'Courroies & Transmission',
        'code' => 'BELT',
        'description' => 'Courroies industrielles',
    ])->assertStatus(201);

    $catId = $createRes->json('category.id');
    expect($createRes->json('category.name'))->toBe('Courroies & Transmission')
        ->and($createRes->json('category.name_en'))->toBe('Courroies & Transmission')
        ->and($createRes->json('category.name_es'))->toBe('Courroies & Transmission')
        ->and($createRes->json('category.color'))->toBe('#2563EB');

    // Create using only name (AI style)
    $aiCat = $this->postJson('/api/spare-part-categories', [
        'name' => 'Hydraulique',
    ])->assertStatus(201);
    expect($aiCat->json('category.name_fr'))->toBe('Hydraulique')
        ->and($aiCat->json('category.name_en'))->toBe('Hydraulique');

    // List with parts count
    $listRes = $this->getJson('/api/spare-part-categories')->assertOk();
    expect($listRes->json('categories'))->toHaveCount(2);

    // Update
    $updRes = $this->putJson("/api/spare-part-categories/{$catId}", [
        'name_fr' => 'Courroies & Chaînes',
        'name_en' => 'Belts & Chains',
        'code' => 'BELT-01',
    ])->assertOk();
    expect($updRes->json('category.name_en'))->toBe('Belts & Chains')
        ->and($updRes->json('category.name'))->toBe('Courroies & Chaînes');

    // Delete
    $this->deleteJson("/api/spare-part-categories/{$catId}")->assertOk();
    expect(SparePartCategory::find($catId))->toBeNull();
});

test('spare parts CRUD auto-generates references, records initial stock movement, ignores direct current_stock edits, and filters catalog', function () {
    $user = $this->createAdminUser();
    Sanctum::actingAs($user);
    $deps = seedSpareDependencies();

    $nextRes = $this->getJson('/api/spare-parts/next-reference')->assertOk();
    expect($nextRes->json('next_reference'))->toBe('PR-0001');

    // Create part with initial stock = 8 -> generates PR-0001 + opening BE-YYYY-0001 movement
    $createRes = $this->postJson('/api/spare-parts', [
        'name' => 'Filtre à huile Compresseur',
        'oem_reference' => 'OEM-FLT-99',
        'barcode' => '611000001234',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'bin_location' => 'A01-R2-B05',
        'brand' => 'Atlas Copco',
        'machine_compatibility' => 'Compresseur Vis 1, Tunnel 2',
        'unit' => 'pcs',
        'current_stock' => 8,
        'min_stock' => 5,
        'max_stock' => 30,
        'unit_price' => 250,
        'condition' => 'new',
    ])->assertStatus(201);

    $partId = $createRes->json('spare_part.id');
    expect($createRes->json('spare_part.reference'))->toBe('PR-0001')
        ->and((float) $createRes->json('spare_part.current_stock'))->toBe(8.0)
        ->and((float) $createRes->json('spare_part.stock_value'))->toBe(2000.0)
        ->and($createRes->json('spare_part.stock_status'))->toBe('in_stock');

    $openingMvt = SparePartMovement::where('spare_part_id', $partId)->first();
    expect($openingMvt)->not->toBeNull()
        ->and($openingMvt->type)->toBe('stock_in')
        ->and($openingMvt->reference)->toStartWith('BE-' . date('Y') . '-')
        ->and((float) $openingMvt->stock_before)->toBe(0.0)
        ->and((float) $openingMvt->stock_after)->toBe(8.0)
        ->and((float) $openingMvt->total_cost)->toBe(2000.0)
        ->and($openingMvt->reason)->toBe('Initial stock');

    expect($this->getJson('/api/spare-parts/next-reference')->json('next_reference'))->toBe('PR-0002');

    // Create low-stock & out-of-stock critical parts for filtering
    $this->postJson('/api/spare-parts', [
        'name' => 'Joint spi 45x65',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 2,
        'min_stock' => 5,
        'unit_price' => 50,
        'condition' => 'critical',
    ])->assertStatus(201);

    $this->postJson('/api/spare-parts', [
        'name' => 'Capteur pression NH3',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 0,
        'min_stock' => 2,
        'unit_price' => 800,
        'condition' => 'refurbished',
    ])->assertStatus(201);

    // Update metadata while trying to tamper current_stock directly -> current_stock MUST remain 8
    $updRes = $this->putJson("/api/spare-parts/{$partId}", [
        'name' => 'Filtre à huile Compresseur Pro',
        'bin_location' => 'A02-R1-B01',
        'current_stock' => 999,
    ])->assertOk();

    expect($updRes->json('spare_part.name'))->toBe('Filtre à huile Compresseur Pro')
        ->and($updRes->json('spare_part.bin_location'))->toBe('A02-R1-B01')
        ->and((float) $updRes->json('spare_part.current_stock'))->toBe(8.0);

    // Show part includes movements
    $showRes = $this->getJson("/api/spare-parts/{$partId}")->assertOk();
    expect($showRes->json('spare_part.movements'))->toHaveCount(1);

    // Filters
    expect($this->getJson('/api/spare-parts?search=OEM-FLT-99')->json('spare_parts'))->toHaveCount(1);
    expect($this->getJson('/api/spare-parts?stock_status=low_stock')->json('spare_parts'))->toHaveCount(1);
    expect($this->getJson('/api/spare-parts?stock_status=out_of_stock')->json('spare_parts'))->toHaveCount(1);
    expect($this->getJson('/api/spare-parts?stock_status=alerts')->json('spare_parts'))->toHaveCount(2);
    expect($this->getJson('/api/spare-parts?condition=critical')->json('spare_parts'))->toHaveCount(1);

    // Also record a stock-out before delete so both stock_in and stock_out summary exclusions are tested
    $this->postJson("/api/spare-parts/{$partId}/stock-out", [
        'quantity' => 2,
        'machine_name' => 'Compresseur Vis 1',
    ])->assertStatus(201);

    // Note: PR-0002 ('Joint spi 45x65') also created 1 opening stock_in movement (2 * 50 = 100)
    $preDeleteSummary = $this->getJson('/api/spare-parts')->json('summary');
    expect($preDeleteSummary['period_stock_in_count'])->toBe(2)
        ->and((float) $preDeleteSummary['period_stock_in_value'])->toBe(2100.0)
        ->and($preDeleteSummary['period_stock_out_count'])->toBe(1)
        ->and((float) $preDeleteSummary['period_stock_out_qty'])->toBe(2.0)
        ->and((float) $preDeleteSummary['period_stock_out_value'])->toBe(500.0)
        ->and($this->getJson('/api/spare-part-movements')->json('movements'))->toHaveCount(3);

    Event::fake([ModelChanged::class]);
    $this->deleteJson("/api/spare-parts/{$partId}")->assertOk();

    expect(SparePart::find($partId))->toBeNull()
        ->and(SparePartMovement::where('spare_part_id', $partId)->count())->toBe(0)
        ->and(SparePartMovement::withTrashed()->where('spare_part_id', $partId)->count())->toBe(2)
        ->and(SparePartMovement::withTrashed()->where('spare_part_id', $partId)->whereNotNull('deleted_at')->count())->toBe(2);

    $dispatched = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    expect($dispatched->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'deleted' && $e->recordId === $partId))->not->toBeNull()
        ->and($dispatched->filter(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'deleted'))->toHaveCount(2);

    // Only PR-0002's movement remains active in journal and summary
    $remainingMovements = $this->getJson('/api/spare-part-movements')->json('movements');
    expect($remainingMovements)->toHaveCount(1)
        ->and($remainingMovements[0]['spare_part_id'])->not->toBe($partId);

    $postDeleteSummary = $this->getJson('/api/spare-parts')->json('summary');
    expect($postDeleteSummary['period_stock_in_count'])->toBe(1)
        ->and((float) $postDeleteSummary['period_stock_in_value'])->toBe(100.0)
        ->and($postDeleteSummary['period_stock_out_count'])->toBe(0)
        ->and((float) $postDeleteSummary['period_stock_out_qty'])->toBe(0.0)
        ->and((float) $postDeleteSummary['period_stock_out_value'])->toBe(0.0);

    // Even if a spare part is soft-deleted directly without touching its movement row, whereHas('sparePart') excludes orphans
    $orphanPart = SparePart::where('name', 'Joint spi 45x65')->firstOrFail();
    $orphanPart->delete();
    expect($this->getJson('/api/spare-part-movements')->json('movements'))->toHaveCount(0);
    $orphanSummary = $this->getJson('/api/spare-parts')->json('summary');
    expect($orphanSummary['period_stock_in_count'])->toBe(0)
        ->and((float) $orphanSummary['period_stock_in_value'])->toBe(0.0);
});

test('atomic stock_in, stock_out, insufficient stock 422 guard, return, adjustment, and low-stock summary work accurately', function () {
    $user = $this->createAdminUser();
    Sanctum::actingAs($user);
    $deps = seedSpareDependencies();

    $part = SparePart::create([
        'reference' => 'PR-0100',
        'name' => 'Roulement SKF 6308',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'current_stock' => 5,
        'min_stock' => 4,
        'unit' => 'pcs',
        'unit_price' => 100,
        'condition' => 'critical',
    ]);

    // 1. Stock In (+10, update unit price to 120)
    $inRes = $this->postJson("/api/spare-parts/{$part->id}/stock-in", [
        'quantity' => 10,
        'unit_cost' => 120,
        'update_unit_price' => true,
        'date' => date('Y-m-d'),
        'reason' => 'Réapprovisionnement trimestriel',
    ])->assertStatus(201);

    expect((float) $inRes->json('spare_part.current_stock'))->toBe(15.0)
        ->and((float) $inRes->json('spare_part.unit_price'))->toBe(120.0)
        ->and($inRes->json('low_stock_alert'))->toBeFalse()
        ->and($inRes->json('movement.reference'))->toStartWith('BE-' . date('Y') . '-')
        ->and((float) $inRes->json('movement.quantity_delta'))->toBe(10.0)
        ->and((float) $inRes->json('movement.stock_before'))->toBe(5.0)
        ->and((float) $inRes->json('movement.stock_after'))->toBe(15.0)
        ->and((float) $inRes->json('movement.total_cost'))->toBe(1200.0);

    // 2. Stock Out (-12 -> remaining 3 <= min_stock 4 -> triggers low_stock_alert, auto-fills recipient_name from workforce)
    $outRes = $this->postJson("/api/spare-parts/{$part->id}/stock-out", [
        'quantity' => 12,
        'workforce_id' => $deps['workforce']->id,
        'section_id' => $deps['section']->id,
        'machine_name' => 'Tunnel Congélation #2',
        'work_order_ref' => 'OT-2026-44',
        'date' => date('Y-m-d'),
        'reason' => 'Remplacement roulement',
    ])->assertStatus(201);

    expect((float) $outRes->json('spare_part.current_stock'))->toBe(3.0)
        ->and($outRes->json('spare_part.stock_status'))->toBe('low_stock')
        ->and($outRes->json('low_stock_alert'))->toBeTrue()
        ->and($outRes->json('movement.reference'))->toStartWith('BS-' . date('Y') . '-')
        ->and((float) $outRes->json('movement.quantity_delta'))->toBe(-12.0)
        ->and((float) $outRes->json('movement.total_cost'))->toBe(1440.0)
        ->and($outRes->json('movement.recipient_name'))->toBe('Hassan Technician');

    // 3. Negative Stock Guard: requesting 10 when only 3 remain -> 422 and zero mutation
    Event::fake([ModelChanged::class]);
    $movementsCountBefore = SparePartMovement::count();

    $failOut = $this->postJson("/api/spare-parts/{$part->id}/stock-out", [
        'quantity' => 10,
        'machine_name' => 'Tunnel Congélation #2',
    ])->assertStatus(422);

    expect((float) $failOut->json('available_stock'))->toBe(3.0)
        ->and((float) $failOut->json('requested_quantity'))->toBe(10.0)
        ->and((float) $part->fresh()->current_stock)->toBe(3.0)
        ->and(SparePartMovement::count())->toBe($movementsCountBefore);

    Event::assertNotDispatched(ModelChanged::class);

    // Reset Event facade to normal before continuing
    Event::swap(app('events'));

    // 4. Return (+2 -> stock 5, BR-YYYY-0001)
    $retRes = $this->postJson("/api/spare-parts/{$part->id}/adjust", [
        'type' => 'return',
        'quantity' => 2,
        'workforce_id' => $deps['workforce']->id,
        'reason' => 'Pièce non utilisée',
    ])->assertStatus(201);

    expect((float) $retRes->json('spare_part.current_stock'))->toBe(5.0)
        ->and($retRes->json('spare_part.stock_status'))->toBe('in_stock')
        ->and($retRes->json('movement.reference'))->toStartWith('BR-' . date('Y') . '-')
        ->and((float) $retRes->json('movement.quantity_delta'))->toBe(2.0);

    // 5. Inventory Adjustment via new_stock (5 -> 4, BA-YYYY-0001)
    $adjRes = $this->postJson("/api/spare-parts/{$part->id}/adjust", [
        'type' => 'adjustment',
        'new_stock' => 4,
        'reason' => 'Inventaire physique',
    ])->assertStatus(201);

    expect((float) $adjRes->json('spare_part.current_stock'))->toBe(4.0)
        ->and($adjRes->json('movement.reference'))->toStartWith('BA-' . date('Y') . '-')
        ->and((float) $adjRes->json('movement.quantity'))->toBe(1.0)
        ->and((float) $adjRes->json('movement.quantity_delta'))->toBe(-1.0);

    // Reject zero-delta or negative adjustment
    $this->postJson("/api/spare-parts/{$part->id}/adjust", [
        'type' => 'adjustment',
        'new_stock' => 4,
    ])->assertStatus(422);

    $this->postJson("/api/spare-parts/{$part->id}/adjust", [
        'type' => 'adjustment',
        'quantity' => 99,
        'direction' => 'decrease',
    ])->assertStatus(422);

    // 6. Movements Journal Filtering
    expect($this->getJson('/api/spare-part-movements')->json('movements'))->toHaveCount(4);
    expect($this->getJson('/api/spare-part-movements?type=stock_out')->json('movements'))->toHaveCount(1);
    expect($this->getJson('/api/spare-part-movements?search=OT-2026-44')->json('movements'))->toHaveCount(1);
    expect($this->getJson("/api/spare-part-movements?section_id={$deps['section']->id}")->json('movements'))->toHaveCount(1);

    // 7. Summary KPIs
    $summaryRes = $this->getJson('/api/spare-parts/summary')->assertOk();
    $summary = $summaryRes->json('summary');

    expect($summary['total_skus'])->toBe(1)
        ->and($summary['active_skus'])->toBe(1)
        ->and((float) $summary['total_units'])->toBe(4.0)
        ->and((float) $summary['total_stock_value'])->toBe(480.0)
        ->and($summary['low_stock_count'])->toBe(1)
        ->and($summary['out_of_stock_count'])->toBe(0)
        ->and($summary['critical_count'])->toBe(1)
        ->and($summary['period_stock_in_count'])->toBe(1)
        ->and((float) $summary['period_stock_in_value'])->toBe(1200.0)
        ->and($summary['period_stock_out_count'])->toBe(1)
        ->and((float) $summary['period_stock_out_qty'])->toBe(12.0)
        ->and((float) $summary['period_stock_out_value'])->toBe(1440.0)
        ->and($summary['low_stock_parts'])->toHaveCount(1);
});

test('broadcasts ModelChanged, persists notifications for eligible peers, and writes audit logs', function () {
    $actor = spareRoleUser(['spare_parts.view', 'spare_parts.create', 'spare_parts.stock_out']);
    $peerViewer = spareRoleUser(['spare_parts.view']);
    $nonViewer = spareRoleUser(['charges.view']);
    $deps = seedSpareDependencies();

    Sanctum::actingAs($actor);

    // Verify notification persistence + audit log without Event::fake
    $createRes = $this->postJson('/api/spare-parts', [
        'name' => 'Électrovanne Danfoss',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'current_stock' => 6,
        'min_stock' => 2,
        'unit_price' => 300,
    ])->assertStatus(201);

    $partId = $createRes->json('spare_part.id');

    // Peer with spare_parts.view got notifications (SparePart + opening SparePartMovement); actor & nonViewer got 0
    expect(Notification::where('user_id', $peerViewer->id)->where('type', 'SparePart')->count())->toBe(1)
        ->and(Notification::where('user_id', $peerViewer->id)->where('type', 'SparePartMovement')->count())->toBe(1)
        ->and(Notification::where('user_id', $actor->id)->whereIn('type', ['SparePart', 'SparePartMovement'])->count())->toBe(0)
        ->and(Notification::where('user_id', $nonViewer->id)->whereIn('type', ['SparePart', 'SparePartMovement'])->count())->toBe(0);

    expect(AuditLog::where('auditable_type', 'SparePart')->where('auditable_id', $partId)->where('action', 'created')->exists())->toBeTrue();

    // Verify WebSocket ModelChanged event dispatch on stockOut
    Event::fake([ModelChanged::class]);

    $this->postJson("/api/spare-parts/{$partId}/stock-out", [
        'quantity' => 2,
        'machine_name' => 'Évaporateur A',
    ])->assertStatus(201);

    $dispatched = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $mvtEvent = $dispatched->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'created');
    $partEvent = $dispatched->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'updated');

    expect($mvtEvent)->not->toBeNull()
        ->and($mvtEvent->permissionKey)->toBe('spare_parts.view')
        ->and($partEvent)->not->toBeNull()
        ->and($partEvent->permissionKey)->toBe('spare_parts.view')
        ->and((float) $partEvent->recordData['current_stock'])->toBe(4.0);
});

test('bulk delete spare parts and categories enforces RBAC, validates ids, cascades movement soft-deletes atomically, and broadcasts bulk ModelChanged', function () {
    $deps = seedSpareDependencies();

    $viewer = spareRoleUser(['spare_parts.view', 'spare_parts.create', 'spare_parts.edit']);
    $deleter = spareRoleUser(['spare_parts.view', 'spare_parts.create', 'spare_parts.delete', 'spare_parts.stock_out']);
    $peerViewer = spareRoleUser(['spare_parts.view']);
    $nonViewer = spareRoleUser(['charges.view']);

    Sanctum::actingAs($deleter);

    $catA = SparePartCategory::create(['name_fr' => 'Cat Alpha', 'code' => 'ALPHA']);
    $catB = SparePartCategory::create(['name_fr' => 'Cat Beta', 'code' => 'BETA']);

    $p1 = $this->postJson('/api/spare-parts', [
        'name' => 'Pompe Centrifuge 1',
        'spare_part_category_id' => $catA->id,
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 100,
    ])->assertStatus(201)->json('spare_part');

    $p2 = $this->postJson('/api/spare-parts', [
        'name' => 'Vanne Papillon 2',
        'spare_part_category_id' => $catB->id,
        'current_stock' => 5,
        'min_stock' => 1,
        'unit_price' => 200,
    ])->assertStatus(201)->json('spare_part');

    $p3 = $this->postJson('/api/spare-parts', [
        'name' => 'Courroie Survivante 3',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 4,
        'min_stock' => 1,
        'unit_price' => 50,
    ])->assertStatus(201)->json('spare_part');

    $this->postJson("/api/spare-parts/{$p1['id']}/stock-out", [
        'quantity' => 3,
        'machine_name' => 'Ligne A',
    ])->assertStatus(201);

    // RBAC 403 for user without spare_parts.delete
    Sanctum::actingAs($viewer);
    $this->postJson('/api/spare-parts/bulk-delete', ['ids' => [$p1['id']]])->assertStatus(403);
    $this->postJson('/api/spare-part-categories/bulk-delete', ['ids' => [$catA->id]])->assertStatus(403);

    // Validation 422 for empty / non-existent ids
    Sanctum::actingAs($deleter);
    $this->postJson('/api/spare-parts/bulk-delete', ['ids' => []])->assertStatus(422);
    $this->postJson('/api/spare-parts/bulk-delete', ['ids' => [999999]])->assertStatus(422);
    $this->postJson('/api/spare-part-categories/bulk-delete', ['ids' => []])->assertStatus(422);

    // Reset notification baseline before testing bulk delete notification & broadcast behavior
    Notification::query()->delete();

    Event::fake([ModelChanged::class]);

    // Bulk delete p1 and p2 (which together have 3 movements: p1 opening, p2 opening, p1 stock_out)
    $bulkRes = $this->postJson('/api/spare-parts/bulk-delete', [
        'ids' => [$p1['id'], $p2['id'], $p1['id']],
    ])->assertOk();

    expect($bulkRes->json('deleted_count'))->toBe(2)
        ->and($bulkRes->json('deleted_ids'))->toMatchArray([$p1['id'], $p2['id']]);

    // Parts & their movements are soft-deleted while p3 & its opening movement survive
    expect(SparePart::find($p1['id']))->toBeNull()
        ->and(SparePart::find($p2['id']))->toBeNull()
        ->and(SparePart::find($p3['id']))->not->toBeNull()
        ->and(SparePartMovement::whereIn('spare_part_id', [$p1['id'], $p2['id']])->count())->toBe(0)
        ->and(SparePartMovement::withTrashed()->whereIn('spare_part_id', [$p1['id'], $p2['id']])->count())->toBe(3)
        ->and(SparePartMovement::where('spare_part_id', $p3['id'])->count())->toBe(1);

    // Broadcast verification: 2 _is_bulk_part deletes + 1 summary delete (recordId = 0) + 3 _is_bulk_part movement deletes
    $dispatched = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $partEvents = $dispatched->filter(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'deleted');
    $summaryEvent = $partEvents->first(fn (ModelChanged $e) => $e->recordId === 0);
    $mvtEvents = $dispatched->filter(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'deleted');

    expect($partEvents)->toHaveCount(3)
        ->and($summaryEvent)->not->toBeNull()
        ->and($summaryEvent->permissionKey)->toBe('spare_parts.view')
        ->and($summaryEvent->recordData['deleted_count'] ?? null)->toBe(2)
        ->and($summaryEvent->recordData['deleted_ids'] ?? [])->toMatchArray([$p1['id'], $p2['id']])
        ->and($mvtEvents)->toHaveCount(3);

    // Peer receives ONE consolidated notification (not N individual notifications), actor & nonViewer receive 0
    expect(Notification::where('user_id', $peerViewer->id)->where('type', 'SparePart')->where('action', 'deleted')->count())->toBe(1)
        ->and(Notification::where('user_id', $deleter->id)->where('type', 'SparePart')->count())->toBe(0)
        ->and(Notification::where('user_id', $nonViewer->id)->where('type', 'SparePart')->count())->toBe(0);

    // AuditLog entries created for both deleted parts
    expect(AuditLog::where('auditable_type', 'SparePart')->where('auditable_id', $p1['id'])->where('action', 'deleted')->exists())->toBeTrue()
        ->and(AuditLog::where('auditable_type', 'SparePart')->where('auditable_id', $p2['id'])->where('action', 'deleted')->exists())->toBeTrue();

    // Summary reflects only surviving p3 (stock=4, unit_price=50 => 200)
    $summary = $this->getJson('/api/spare-parts/summary')->assertOk()->json('summary');
    expect($summary['total_skus'])->toBe(1)
        ->and((float) $summary['total_stock_value'])->toBe(200.0)
        ->and($summary['period_stock_out_count'])->toBe(0);

    // Deleting already-deleted ids fails validation (422)
    $this->postJson('/api/spare-parts/bulk-delete', ['ids' => [$p1['id']]])->assertStatus(422);

    // Bulk delete categories
    Event::fake([ModelChanged::class]);
    $catBulkRes = $this->postJson('/api/spare-part-categories/bulk-delete', [
        'ids' => [$catA->id, $catB->id],
    ])->assertOk();

    expect($catBulkRes->json('deleted_count'))->toBe(2)
        ->and(SparePartCategory::find($catA->id))->toBeNull()
        ->and(SparePartCategory::find($catB->id))->toBeNull()
        ->and(SparePartCategory::find($deps['category']->id))->not->toBeNull();

    $catDispatched = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $catSummary = $catDispatched->first(fn (ModelChanged $e) => $e->model === 'SparePartCategory' && $e->action === 'deleted' && $e->recordId === 0);
    expect($catSummary)->not->toBeNull()
        ->and($catSummary->recordData['deleted_count'] ?? null)->toBe(2);
});
