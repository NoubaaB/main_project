<?php

use App\Models\Client;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\DetailWarehouseTransfer;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\ShippingCategory;
use App\Models\StockLotMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseTransferCategory;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function makeUserWithPermissions(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $roleName . ' ' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

beforeEach(function () {
    $this->operator = makeUserWithPermissions('Warehouse Operator', [
        'warehouses.view',
        'warehouses.create',
        'warehouses.edit',
        'warehouses.delete',
        'shippings.view',
        'shippings.create',
        'shippings.edit',
        'production.view',
        'production.create',
        'production.edit',
        'warehouse_transfers.view',
        'warehouse_transfers.create',
        'warehouse_transfers.edit',
        'inventory.create',
        'inventory.edit',
    ], false, true);

    Sanctum::actingAs($this->operator);

    $this->warehouseA = Warehouse::create([
        'name' => 'Cold Room A',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'warehouse_type' => 'FishType',
    ]);

    $this->warehouseB = Warehouse::create([
        'name' => 'Cold Room B',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'warehouse_type' => 'FishType',
    ]);

    $this->sparePartsWarehouse = Warehouse::create([
        'name' => 'Spare Parts Store',
        'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS,
    ]);

    $this->family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $this->sardine = FishType::create([
        'name_fr' => 'Sardine Fraîche',
        'name_en' => 'Fresh Sardine',
        'name_es' => 'Sardina Fresca',
        'name_in_invoice' => 'FRESH SARDINE',
        'fish_family_id' => $this->family->id,
    ]);

    $this->mackerel = FishType::create([
        'name_fr' => 'Maquereau Congelé',
        'name_en' => 'Frozen Mackerel',
        'name_es' => 'Caballa Congelada',
        'name_in_invoice' => 'FROZEN MACKEREL',
        'fish_family_id' => $this->family->id,
    ]);
});

// =========================================================================
// 1. LOT ENTRY & VALIDATION GUARDS
// =========================================================================

test('1a. valid lot entry creates WarehouseBalance and immutable opening StockLotMovement with audit fields', function () {
    $response = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => '  BON-2026-001  ',
        'movement_date' => '2026-12-01',
        'weight' => 1250.5,
        'package_count' => 50,
        'unit_price' => 14.0,
        'supplier_name' => 'Atlantique Pêche',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('lot.entry_bon', 'BON-2026-001')
        ->assertJsonPath('lot.bon_resolution_status', WarehouseBalance::BON_STATUS_RESOLVED)
        ->assertJsonPath('lot.lock_version', 1)
        ->assertJsonPath('lot.created_by', $this->operator->id)
        ->assertJsonPath('movement.movement_type', StockLotMovement::TYPE_ENTRY)
        ->assertJsonPath('movement.entry_bon', 'BON-2026-001')
        ->assertJsonPath('movement.actor_id', $this->operator->id);

    $lotId = $response->json('lot.id');
    $lot = WarehouseBalance::findOrFail($lotId);
    expect((float) $lot->total_weight)->toBe(1250.5)
        ->and((float) $lot->remaining_weight)->toBe(1250.5)
        ->and((bool) $lot->is_finished)->toBeFalse()
        ->and($lot->bon_uniqueness_key)->not->toBeNull();

    $movement = StockLotMovement::where('warehouse_balance_id', $lotId)->firstOrFail();
    expect($movement->movement_type)->toBe(StockLotMovement::TYPE_ENTRY)
        ->and((float) $movement->signed_weight)->toBe(1250.5)
        ->and((float) $movement->signed_packages)->toBe(50.0)
        ->and((float) $movement->balance_after_weight)->toBe(1250.5)
        ->and((float) $movement->balance_after_packages)->toBe(50.0)
        ->and($movement->actor_id)->toBe($this->operator->id)
        ->and($movement->movement_date->format('Y-m-d'))->toBe('2026-12-01')
        ->and($movement->is_backfilled)->toBeFalse();
});

test('1b. duplicate bon for same warehouse and fish type (including case/whitespace normalization) is rejected with 422 and creates nothing', function () {
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-DUP-100',
        'movement_date' => '2026-12-01',
        'weight' => 500,
    ])->assertStatus(201);

    $beforeLots = WarehouseBalance::count();
    $beforeMovements = StockLotMovement::count();

    // Same bon with lowercase + extra internal/surrounding spaces
    $dupResponse = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => '   bon-dup-100   ',
        'movement_date' => '2026-12-02',
        'weight' => 300,
    ]);

    $dupResponse->assertStatus(422)
        ->assertJsonValidationErrors(['entry_bon']);

    expect(WarehouseBalance::count())->toBe($beforeLots)
        ->and(StockLotMovement::count())->toBe($beforeMovements);
});

test('1c. same bon is allowed in a different warehouse or for a different fish type', function () {
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-SHARED-50',
        'movement_date' => '2026-12-01',
        'weight' => 400,
    ])->assertStatus(201);

    // Different warehouse, same fish type & bon
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseB->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-SHARED-50',
        'movement_date' => '2026-12-01',
        'weight' => 600,
    ])->assertStatus(201);

    // Same warehouse, different fish type & same bon
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->mackerel->id,
        'entry_bon' => 'BON-SHARED-50',
        'movement_date' => '2026-12-01',
        'weight' => 700,
    ])->assertStatus(201);

    expect(WarehouseBalance::count())->toBe(3)
        ->and(StockLotMovement::count())->toBe(3);
});

test('1d. entry rejects invalid fish type, blank entry_bon, and spare_parts warehouse with 422', function () {
    // Non-existent fish type
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => 999999,
        'entry_bon' => 'BON-INVALID-FISH',
        'weight' => 100,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['stockable_id']);

    // Blank / whitespace-only bon
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => '    ',
        'weight' => 100,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['entry_bon']);

    // Spare parts warehouse
    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->sparePartsWarehouse->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-SPARE-REJECT',
        'weight' => 100,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['warehouse_id']);

    expect(WarehouseBalance::count())->toBe(0)
        ->and(StockLotMovement::count())->toBe(0);
});

// =========================================================================
// 2. PARTIAL EXIT, MULTIPLE EXITS, FULL EXIT & OVER-EXIT REJECTION (8a-8c)
// =========================================================================

test('2a. partial exit, multiple exits, full exit transition to depleted, and hides from selectable lots (checks 8a & 8b)', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-FLOW-01',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
        'package_count' => 40,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');

    // Check 8a: Partial exit (sale_exit) of 350 kg -> remaining 650 kg under same bon
    $exit1 = $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 350,
        'package_count' => 14,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-02',
        'reference_code' => 'SALE-001',
        'client_name' => 'Client Alpha',
    ])->assertStatus(201);

    expect((float) $exit1->json('lot.remaining_weight'))->toBe(650.0)
        ->and($exit1->json('lot.entry_bon'))->toBe('BON-FLOW-01')
        ->and($exit1->json('lot.is_finished'))->toBeFalse()
        ->and((float) $exit1->json('movement.signed_weight'))->toBe(-350.0)
        ->and((float) $exit1->json('movement.balance_after_weight'))->toBe(650.0);

    // Check 8b: Second exit (production_consumption) of 250 kg -> total exited 600 kg, remaining 400 kg
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 250,
        'package_count' => 10,
        'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
        'movement_date' => '2026-12-03',
        'reference_code' => 'PROD-001',
    ])->assertStatus(201);

    // Verify GET /api/stock-lots and GET /api/stock-lots/selectable match ledger sums
    $index = $this->getJson('/api/stock-lots?as_of_date=2026-12-03')->assertStatus(200);
    $lotRow = collect($index->json('lots.data'))->firstWhere('id', $lotId);
    expect($lotRow)->not->toBeNull()
        ->and((float) $lotRow['entered_qty'])->toBe(1000.0)
        ->and((float) $lotRow['exited_qty'])->toBe(600.0)
        ->and((float) $lotRow['remaining_qty'])->toBe(400.0)
        ->and($lotRow['status'])->toBe('partially_out');

    $selectable = $this->getJson("/api/stock-lots/selectable?stockable_type=FishType&stockable_id={$this->sardine->id}&warehouse_id={$this->warehouseA->id}&as_of_date=2026-12-03")
        ->assertStatus(200);
    $selLot = collect($selectable->json('lots'))->firstWhere('id', $lotId);
    expect($selLot)->not->toBeNull()
        ->and((float) $selLot['entered_qty'])->toBe(1000.0)
        ->and((float) $selLot['exited_qty'])->toBe(600.0)
        ->and((float) $selLot['remaining_qty'])->toBe(400.0);

    // Full exit of remaining 400 kg -> transitions to depleted & hides from selectable
    $exit3 = $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 400,
        'package_count' => 16,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-04',
        'reference_code' => 'SALE-002',
    ])->assertStatus(201);

    expect((float) $exit3->json('lot.remaining_weight'))->toBe(0.0)
        ->and((bool) $exit3->json('lot.is_finished'))->toBeTrue();

    $depletedIndex = $this->getJson('/api/stock-lots?as_of_date=2026-12-04&status=depleted')->assertStatus(200);
    $depLot = collect($depletedIndex->json('lots.data'))->firstWhere('id', $lotId);
    expect($depLot)->not->toBeNull()
        ->and($depLot['status'])->toBe('depleted')
        ->and((float) $depLot['exited_qty'])->toBe(1000.0)
        ->and((float) $depLot['remaining_qty'])->toBe(0.0);

    $selectableAfter = $this->getJson("/api/stock-lots/selectable?stockable_type=FishType&stockable_id={$this->sardine->id}&warehouse_id={$this->warehouseA->id}&as_of_date=2026-12-04")
        ->assertStatus(200);
    expect($selectableAfter->json('lots'))->toBeEmpty();
});

test('2b. over-exit is rejected with 422 naming bon and exact remaining quantity, mutating nothing (check 8c)', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-OVER-88',
        'movement_date' => '2026-12-01',
        'weight' => 500,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');

    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 175.5,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-02',
    ])->assertStatus(201);

    $lotBefore = WarehouseBalance::findOrFail($lotId);
    $movCountBefore = StockLotMovement::count();
    $opCountBefore = WarehouseBalanceOperation::count();

    // Remaining is 324.50 kg; attempt to exit 400 kg
    $overExit = $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 400,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-03',
    ]);

    $overExit->assertStatus(422)
        ->assertJsonValidationErrors(['weight']);

    $errMessage = (string) ($overExit->json('errors.weight.0') ?? $overExit->json('message'));
    expect($errMessage)->toContain('BON-OVER-88')
        ->and($errMessage)->toContain('324.50');

    // Database balances, lock_version, ledger rows, and legacy operations are 100% unchanged
    $lotAfter = WarehouseBalance::findOrFail($lotId);
    expect((float) $lotAfter->remaining_weight)->toBe((float) $lotBefore->remaining_weight)
        ->and((int) $lotAfter->lock_version)->toBe((int) $lotBefore->lock_version)
        ->and(StockLotMovement::count())->toBe($movCountBefore)
        ->and(WarehouseBalanceOperation::count())->toBe($opCountBefore);
});

test('2c. fish-type mismatch on exit and missing lot/bon selection are rejected with 422', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-MISMATCH-01',
        'movement_date' => '2026-12-01',
        'weight' => 500,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');

    // Fish type mismatch (mackerel requested on sardine lot)
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->mackerel->id,
        'weight' => 100,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['warehouse_balance_id']);

    // Missing explicit bon / lot (no automatic FIFO)
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'weight' => 100,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['warehouse_balance_id']);

    expect((float) WarehouseBalance::findOrFail($lotId)->remaining_weight)->toBe(500.0)
        ->and(StockLotMovement::count())->toBe(1);
});

// =========================================================================
// 3. CONCURRENCY & OPTIMISTIC LOCKING
// =========================================================================

test('3a. stale expected_lock_version on exit and adjustment returns 409 Conflict with zero mutation', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-LOCK-01',
        'movement_date' => '2026-12-01',
        'weight' => 800,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');
    expect($entry->json('lot.lock_version'))->toBe(1);

    // Advance lock_version to 2 via a legitimate exit
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 200,
        'expected_lock_version' => 1,
    ])->assertStatus(201);

    $lot = WarehouseBalance::findOrFail($lotId);
    expect($lot->lock_version)->toBe(2)
        ->and((float) $lot->remaining_weight)->toBe(600.0);

    $movCountBefore = StockLotMovement::count();

    // Stale version on exit -> 409 Conflict
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 100,
        'expected_lock_version' => 1,
    ])->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict')
        ->assertJsonPath('expected_lock_version', 1)
        ->assertJsonPath('actual_lock_version', 2);

    // Stale version on adjustment -> 409 Conflict
    $this->postJson('/api/stock-lots/adjustment', [
        'warehouse_balance_id' => $lotId,
        'signed_weight' => -50,
        'reason' => 'Stale version adjustment test',
        'expected_lock_version' => 1,
    ])->assertStatus(409)
        ->assertJsonPath('code', 'optimistic_lock_conflict');

    $lot->refresh();
    expect($lot->lock_version)->toBe(2)
        ->and((float) $lot->remaining_weight)->toBe(600.0)
        ->and(StockLotMovement::count())->toBe($movCountBefore);
});

test('3b. simulated concurrent race prevents double over-exit so total exited never exceeds entered', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-RACE-01',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');
    // Both concurrent clients observe the same initial snapshot (remaining=1000, lock_version=1)
    $capturedVersion = (int) $entry->json('lot.lock_version');

    // Client 1 exits 700 kg -> succeeds
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 700,
        'expected_lock_version' => $capturedVersion,
    ])->assertStatus(201);

    // Client 2 submits 700 kg with captured stale lock_version -> 409 Conflict
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 700,
        'expected_lock_version' => $capturedVersion,
    ])->assertStatus(409);

    // Even if Client 2 retries without version check (or with refreshed version 2), over-exit is blocked with 422
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 700,
        'expected_lock_version' => 2,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['weight']);

    $lot = WarehouseBalance::findOrFail($lotId);
    $ledgerRemaining = (float) StockLotMovement::where('warehouse_balance_id', $lotId)->sum('signed_weight');
    expect((float) $lot->remaining_weight)->toBe(300.0)
        ->and($ledgerRemaining)->toBe(300.0);
});

// =========================================================================
// 4. APPEND-ONLY IMMUTABILITY, ADJUSTMENTS & REVERSALS
// =========================================================================

test('4a. StockLotMovement is strictly append-only and throws LogicException on update or delete', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-IMMUT-01',
        'movement_date' => '2026-12-01',
        'weight' => 600,
    ])->assertStatus(201);

    $movement = StockLotMovement::findOrFail($entry->json('movement.id'));

    expect(fn () => $movement->update(['signed_weight' => 9999]))
        ->toThrow(LogicException::class);

    expect(fn () => $movement->delete())
        ->toThrow(LogicException::class);

    $fresh = StockLotMovement::findOrFail($movement->id);
    expect((float) $fresh->signed_weight)->toBe(600.0);
});

test('4b. positive and negative adjustments require reason and reject negative resulting balance', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-ADJ-01',
        'movement_date' => '2026-12-01',
        'weight' => 500,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');

    // Missing reason -> 422
    $this->postJson('/api/stock-lots/adjustment', [
        'warehouse_balance_id' => $lotId,
        'signed_weight' => 50,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['reason']);

    // Positive adjustment (+150 kg -> 650 kg)
    $posAdj = $this->postJson('/api/stock-lots/adjustment', [
        'warehouse_balance_id' => $lotId,
        'signed_weight' => 150,
        'movement_date' => '2026-12-02',
        'reason' => 'Scale recalibration surplus',
    ])->assertStatus(201);

    expect((float) $posAdj->json('lot.remaining_weight'))->toBe(650.0)
        ->and($posAdj->json('movement.movement_type'))->toBe(StockLotMovement::TYPE_ADJUSTMENT)
        ->and((float) $posAdj->json('movement.signed_weight'))->toBe(150.0)
        ->and($posAdj->json('movement.actor_id'))->toBe($this->operator->id)
        ->and($posAdj->json('movement.reversal_reason'))->toBe('Scale recalibration surplus');

    // Negative adjustment (-200 kg -> 450 kg)
    $negAdj = $this->postJson('/api/stock-lots/adjustment', [
        'warehouse_balance_id' => $lotId,
        'signed_weight' => -200,
        'movement_date' => '2026-12-03',
        'reason' => 'Damaged cartons write-off',
    ])->assertStatus(201);

    expect((float) $negAdj->json('lot.remaining_weight'))->toBe(450.0)
        ->and((float) $negAdj->json('movement.signed_weight'))->toBe(-200.0);

    // Negative adjustment exceeding remaining (-500 kg when 450 kg remain) -> 422
    $badAdj = $this->postJson('/api/stock-lots/adjustment', [
        'warehouse_balance_id' => $lotId,
        'signed_weight' => -500,
        'movement_date' => '2026-12-03',
        'reason' => 'Excess shrinkage',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['signed_weight']);

    expect((string) $badAdj->json('errors.signed_weight.0'))->toContain('BON-ADJ-01')
        ->and((float) WarehouseBalance::findOrFail($lotId)->remaining_weight)->toBe(450.0);
});

test('4c. reversing an exit appends reversal movement and restores stock, prevents double reversal and consumed-entry reversal', function () {
    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-REV-01',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');
    $entryMovementId = $entry->json('movement.id');

    $exit = $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lotId,
        'weight' => 400,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-02',
        'reference_code' => 'SALE-REV-1',
    ])->assertStatus(201);

    $exitMovementId = $exit->json('movement.id');

    // Reversing entry while partially consumed MUST fail with 422 naming the bon
    $badEntryRev = $this->postJson("/api/stock-lots/movements/{$entryMovementId}/reverse", [
        'reason' => 'Attempt premature entry reversal',
        'movement_date' => '2026-12-03',
    ])->assertStatus(422);

    expect((string) $badEntryRev->json('errors.movement_id.0'))->toContain('BON-REV-01');

    // Reverse the exit -> appends reversal movement referencing exit, restores remaining to 1000 kg
    $rev = $this->postJson("/api/stock-lots/movements/{$exitMovementId}/reverse", [
        'reason' => 'Customer cancelled order',
        'movement_date' => '2026-12-03',
    ])->assertStatus(201);

    $reversalMovementId = $rev->json('reversal_movement.id');
    expect($rev->json('reversal_movement.movement_type'))->toBe(StockLotMovement::TYPE_REVERSAL)
        ->and($rev->json('reversal_movement.reversed_movement_id'))->toBe($exitMovementId)
        ->and($rev->json('reversal_movement.actor_id'))->toBe($this->operator->id)
        ->and($rev->json('reversal_movement.reversal_reason'))->toBe('Customer cancelled order')
        ->and((float) $rev->json('reversal_movement.signed_weight'))->toBe(400.0)
        ->and((float) $rev->json('lot.remaining_weight'))->toBe(1000.0);

    // Double-reversing the same exit movement MUST return 422
    $movCountBefore = StockLotMovement::count();
    $this->postJson("/api/stock-lots/movements/{$exitMovementId}/reverse", [
        'reason' => 'Duplicate reversal attempt',
    ])->assertStatus(422);

    // Reversing a reversal movement MUST return 422
    $this->postJson("/api/stock-lots/movements/{$reversalMovementId}/reverse", [
        'reason' => 'Reverse a reversal',
    ])->assertStatus(422);

    expect(StockLotMovement::count())->toBe($movCountBefore);
});

// =========================================================================
// 5. "STOCK ON ANY DAY" IMMUTABILITY & DAILY REPORT RECONCILIATION (8d)
// =========================================================================

test('5. stock on past day is immutable after later movements and daily report reconciles exactly (check 8d)', function () {
    // Day 1 (2026-12-01): Entry 1000 kg under BON-DAY-01
    $entry1 = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-DAY-01',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
        'package_count' => 40,
    ])->assertStatus(201);

    $lot1Id = $entry1->json('lot.id');

    // Day 2 (2026-12-02): Partial exit 350 kg
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lot1Id,
        'weight' => 350,
        'package_count' => 14,
        'movement_type' => StockLotMovement::TYPE_SALE_EXIT,
        'movement_date' => '2026-12-02',
        'reference_code' => 'EXP-DAY2',
    ])->assertStatus(201);

    // Snapshot Day 2 BEFORE any Day 5 movements exist
    $day2Before = $this->getJson('/api/stock-lots?as_of_date=2026-12-02')->assertStatus(200)->json();
    expect((float) $day2Before['summary']['total_entered_qty'])->toBe(1000.0)
        ->and((float) $day2Before['summary']['total_exited_qty'])->toBe(350.0)
        ->and((float) $day2Before['summary']['total_remaining_qty'])->toBe(650.0)
        ->and($day2Before['summary']['reconciled'])->toBeTrue();

    // Day 5 (2026-12-05): Additional exit of 250 kg on BON-DAY-01 + new lot BON-DAY-02 of 500 kg
    $this->postJson('/api/stock-lots/exit', [
        'warehouse_balance_id' => $lot1Id,
        'weight' => 250,
        'package_count' => 10,
        'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
        'movement_date' => '2026-12-05',
        'reference_code' => 'PROD-DAY5',
    ])->assertStatus(201);

    $entry2 = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-DAY-02',
        'movement_date' => '2026-12-05',
        'weight' => 500,
        'package_count' => 20,
    ])->assertStatus(201);

    $lot2Id = $entry2->json('lot.id');

    // Re-query Day 2: totals AND per-lot numbers MUST BE IDENTICAL to before Day 5 movements!
    $day2After = $this->getJson('/api/stock-lots?as_of_date=2026-12-02')->assertStatus(200)->json();
    expect($day2After['summary'])->toBe($day2Before['summary'])
        ->and($day2After['lots']['total'])->toBe(1)
        ->and($day2After['lots']['data'][0]['id'])->toBe($lot1Id)
        ->and((float) $day2After['lots']['data'][0]['entered_qty'])->toBe(1000.0)
        ->and((float) $day2After['lots']['data'][0]['exited_qty'])->toBe(350.0)
        ->and((float) $day2After['lots']['data'][0]['remaining_qty'])->toBe(650.0);

    // Query Day 5 (current stock): reflects both Day 5 movements
    $day5 = $this->getJson('/api/stock-lots?as_of_date=2026-12-05')->assertStatus(200)->json();
    expect((float) $day5['summary']['total_entered_qty'])->toBe(1500.0)
        ->and((float) $day5['summary']['total_exited_qty'])->toBe(600.0)
        ->and((float) $day5['summary']['total_remaining_qty'])->toBe(900.0)
        ->and($day5['lots']['total'])->toBe(2);

    $day5Lots = collect($day5['lots']['data'])->keyBy('id');
    expect((float) $day5Lots[$lot1Id]['remaining_qty'])->toBe(400.0)
        ->and((float) $day5Lots[$lot2Id]['remaining_qty'])->toBe(500.0);

    // Daily report Day 2: opening 1000 + entries 0 - exits 350 + adj 0 + rev 0 === closing 650
    $repDay2 = $this->getJson('/api/stock-lots/daily-report?date=2026-12-02')->assertStatus(200)->json();
    $t2 = $repDay2['totals'];
    expect((float) $t2['opening_qty'])->toBe(1000.0)
        ->and((float) $t2['entries_qty'])->toBe(0.0)
        ->and((float) $t2['exits_qty'])->toBe(350.0)
        ->and((float) $t2['adjustments_qty'])->toBe(0.0)
        ->and((float) $t2['reversals_qty'])->toBe(0.0)
        ->and((float) $t2['closing_qty'])->toBe(650.0)
        ->and(round($t2['opening_qty'] + $t2['entries_qty'] - $t2['exits_qty'] + $t2['adjustments_qty'] + $t2['reversals_qty'], 2))
        ->toBe((float) $t2['closing_qty'])
        ->and($t2['reconciled'])->toBeTrue()
        ->and((float) $t2['delta'])->toBe(0.0);

    // Daily report Day 5: opening 650 + entries 500 - exits 250 + adj 0 + rev 0 === closing 900
    $repDay5 = $this->getJson('/api/stock-lots/daily-report?date=2026-12-05')->assertStatus(200)->json();
    $t5 = $repDay5['totals'];
    expect((float) $t5['opening_qty'])->toBe(650.0)
        ->and((float) $t5['entries_qty'])->toBe(500.0)
        ->and((float) $t5['exits_qty'])->toBe(250.0)
        ->and((float) $t5['closing_qty'])->toBe(900.0)
        ->and(round($t5['opening_qty'] + $t5['entries_qty'] - $t5['exits_qty'] + $t5['adjustments_qty'] + $t5['reversals_qty'], 2))
        ->toBe((float) $t5['closing_qty'])
        ->and($t5['reconciled'])->toBeTrue()
        ->and((float) $t5['delta'])->toBe(0.0);

    // Lot movements filtered as_of_date=2026-12-02 returns only the 2 movements up to Day 2 with exact running balance
    $movDay2 = $this->getJson("/api/stock-lots/{$lot1Id}/movements?as_of_date=2026-12-02")->assertStatus(200)->json();
    expect($movDay2['movements'])->toHaveCount(2)
        ->and((float) $movDay2['movements'][0]['running_qty'])->toBe(1000.0)
        ->and((float) $movDay2['movements'][1]['running_qty'])->toBe(650.0)
        ->and((float) $movDay2['lot']['remaining_qty'])->toBe(650.0);

    // Without as_of_date returns all 3 movements ending at 400.0
    $movAll = $this->getJson("/api/stock-lots/{$lot1Id}/movements")->assertStatus(200)->json();
    expect($movAll['movements'])->toHaveCount(3)
        ->and((float) $movAll['movements'][2]['running_qty'])->toBe(400.0);
});

// =========================================================================
// 6. DETERMINISTIC BACKFILL, UNRESOLVED-BON REPORT, IDEMPOTENCY & ROLLBACK
// =========================================================================

test('6. deterministic backfill classifies resolved/duplicate/missing without fabricating bons, reconciles, is idempotent, and rolls back cleanly', function () {
    // Seed legacy warehouse_balances directly (bypassing StockLotLedgerService)
    $uniqueBal = WarehouseBalance::create([
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LEG-UNIQ-1',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-10',
        'total_weight' => 1000,
        'remaining_weight' => 700,
        'package_count' => 40,
        'unit_price' => 10,
        'total_price' => 10000,
        'source_type' => 'DetailCharge',
        'source_id' => 101,
        'is_finished' => false,
    ]);

    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $uniqueBal->id,
        'date' => '2026-11-12',
        'weight' => 300,
        'package_count' => 12,
        'unit_price' => 10,
        'total_price' => 3000,
        'source_type' => 'DetailShipping',
        'source_id' => 201,
        'client_name' => 'Legacy Client',
    ]);

    $dupBal1 = WarehouseBalance::create([
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => 'LEG-DUP-9',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-11',
        'total_weight' => 500,
        'remaining_weight' => 500,
        'package_count' => 20,
        'unit_price' => 10,
        'total_price' => 5000,
        'source_type' => 'DetailCharge',
        'source_id' => 102,
        'is_finished' => false,
    ]);

    $dupBal2 = WarehouseBalance::create([
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->sardine->id,
        'reception_tracking_number' => '  leg-dup-9 ',
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-12',
        'total_weight' => 400,
        'remaining_weight' => 400,
        'package_count' => 16,
        'unit_price' => 10,
        'total_price' => 4000,
        'source_type' => 'DetailCharge',
        'source_id' => 103,
        'is_finished' => false,
    ]);

    $blankBal = WarehouseBalance::create([
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $this->mackerel->id,
        'reception_tracking_number' => null,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-11-13',
        'total_weight' => 200,
        'remaining_weight' => 200,
        'package_count' => 8,
        'unit_price' => 12,
        'total_price' => 2400,
        'source_type' => 'DetailCharge',
        'source_id' => 104,
        'is_finished' => false,
    ]);

    // 1) --dry-run must write 0 ledger rows
    expect(Artisan::call('stock:backfill-lot-ledger', ['--dry-run' => true]))->toBe(0);
    expect(StockLotMovement::count())->toBe(0);

    // 2) Execute deterministic backfill
    expect(Artisan::call('stock:backfill-lot-ledger'))->toBe(0);

    $uniqueBal->refresh();
    $dupBal1->refresh();
    $dupBal2->refresh();
    $blankBal->refresh();

    expect($uniqueBal->bon_resolution_status)->toBe(WarehouseBalance::BON_STATUS_RESOLVED)
        ->and($uniqueBal->entry_bon)->toBe('LEG-UNIQ-1')
        ->and($uniqueBal->bon_uniqueness_key)->not->toBeNull();

    expect($dupBal1->bon_resolution_status)->toBe(WarehouseBalance::BON_STATUS_LEGACY_DUPLICATE)
        ->and($dupBal2->bon_resolution_status)->toBe(WarehouseBalance::BON_STATUS_LEGACY_DUPLICATE)
        ->and($dupBal1->bon_uniqueness_key)->toBeNull()
        ->and($dupBal2->bon_uniqueness_key)->toBeNull();

    // Blank bon MUST remain null (zero fabricated bons!)
    expect($blankBal->bon_resolution_status)->toBe(WarehouseBalance::BON_STATUS_UNRESOLVED_MISSING)
        ->and($blankBal->entry_bon)->toBeNull()
        ->and($blankBal->bon_uniqueness_key)->toBeNull();

    // 4 entry movements + 1 legacy operation exit movement = 5 movements
    $countAfterRun1 = StockLotMovement::count();
    expect($countAfterRun1)->toBe(5);

    // Verify GET /api/stock-lots/reconciliation
    $recon = $this->getJson('/api/stock-lots/reconciliation')->assertStatus(200)->json();
    expect($recon['reconciled'])->toBeTrue()
        ->and((float) $recon['delta']['entered_weight'])->toBe(0.0)
        ->and((float) $recon['delta']['exited_weight'])->toBe(0.0)
        ->and((float) $recon['delta']['remaining_weight'])->toBe(0.0)
        ->and($recon['bon_resolution']['resolved_count'])->toBe(1)
        ->and($recon['bon_resolution']['legacy_duplicate_count'])->toBe(2)
        ->and($recon['bon_resolution']['legacy_duplicate_groups_count'])->toBe(1)
        ->and($recon['bon_resolution']['unresolved_missing_count'])->toBe(1);

    // 3) Run backfill a second time -> strictly idempotent
    expect(Artisan::call('stock:backfill-lot-ledger'))->toBe(0);
    expect(StockLotMovement::count())->toBe($countAfterRun1);

    // 4) Record a live (non-backfilled) lot entry, then run --rollback
    $liveEntry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseB->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'LIVE-PRESERVE-01',
        'movement_date' => '2026-12-01',
        'weight' => 150,
    ])->assertStatus(201);

    $liveMovementId = $liveEntry->json('movement.id');
    $liveLotId = $liveEntry->json('lot.id');

    expect(Artisan::call('stock:backfill-lot-ledger', ['--rollback' => true]))->toBe(0);

    // All backfilled rows deleted; non-backfilled live movement & lot metadata preserved!
    expect(StockLotMovement::where('is_backfilled', true)->count())->toBe(0)
        ->and(StockLotMovement::whereKey($liveMovementId)->exists())->toBeTrue()
        ->and(WarehouseBalance::findOrFail($liveLotId)->entry_bon)->toBe('LIVE-PRESERVE-01')
        ->and(WarehouseBalance::findOrFail($uniqueBal->id)->entry_bon)->toBeNull();
});

// =========================================================================
// 7. STRICT PERMISSION CHECKS (NO ADMIN / SUPER ADMIN BYPASS)
// =========================================================================

test('7. strict permission enforcement blocks Super Admin, Admin without explicit permissions, and inactive users, while allowing explicit permissions', function () {
    // Seed one lot & movement with authorized operator so GET/POST endpoints have valid targets
    $seed = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-PERM-01',
        'movement_date' => '2026-12-01',
        'weight' => 500,
    ])->assertStatus(201);

    $lotId = $seed->json('lot.id');
    $movId = $seed->json('movement.id');

    $assertAllForbidden = function (User $user) use ($lotId, $movId): void {
        Sanctum::actingAs($user);

        $this->getJson('/api/stock-lots')->assertStatus(403);
        $this->getJson("/api/stock-lots/selectable?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(403);
        $this->getJson('/api/stock-lots/daily-report?date=2026-12-01')->assertStatus(403);
        $this->getJson('/api/stock-lots/reconciliation')->assertStatus(403);
        $this->getJson("/api/stock-lots/{$lotId}/movements")->assertStatus(403);

        $this->postJson('/api/stock-lots/entry', [
            'warehouse_id' => $this->warehouseA->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $this->sardine->id,
            'entry_bon' => 'BON-FORBIDDEN-' . uniqid(),
            'weight' => 100,
        ])->assertStatus(403);

        $this->postJson('/api/stock-lots/exit', [
            'warehouse_balance_id' => $lotId,
            'weight' => 50,
        ])->assertStatus(403);

        $this->postJson('/api/stock-lots/adjustment', [
            'warehouse_balance_id' => $lotId,
            'signed_weight' => 10,
            'reason' => 'Unauthorized adjustment',
        ])->assertStatus(403);

        $this->postJson("/api/stock-lots/movements/{$movId}/reverse", [
            'reason' => 'Unauthorized reversal',
        ])->assertStatus(403);
    };

    // Case A: Super Admin flag = true + role name "Super Admin" WITHOUT explicit warehouse permissions -> 403!
    $superAdminRole = Role::create([
        'name' => 'Super Admin',
        'is_super_admin' => true,
        'permissions' => [],
    ]);
    $superAdminNoPerms = User::factory()->create([
        'role_id' => $superAdminRole->id,
        'is_active' => true,
    ]);
    $assertAllForbidden($superAdminNoPerms);

    // Case B: Role named "Admin" + is_super_admin = true + unrelated permissions -> 403!
    $adminRole = Role::create([
        'name' => 'Admin',
        'is_super_admin' => true,
        'permissions' => ['dashboard.view'],
    ]);
    $adminNoPerms = User::factory()->create([
        'role_id' => $adminRole->id,
        'is_active' => true,
    ]);
    $assertAllForbidden($adminNoPerms);

    // Case C: Inactive user WITH explicit verbatim permissions -> 403!
    $inactiveWithPerms = makeUserWithPermissions('Inactive Warehouse User', [
        'warehouses.view',
        'warehouses.create',
        'warehouses.edit',
        'warehouses.delete',
    ], false, false);
    $assertAllForbidden($inactiveWithPerms);

    // Case D: Active user WITH explicit verbatim permissions -> 200 / 201!
    $explicitUser = makeUserWithPermissions('Explicit Warehouse User', [
        'warehouses.view',
        'warehouses.create',
        'warehouses.edit',
        'warehouses.delete',
    ], false, true);
    Sanctum::actingAs($explicitUser);

    $this->getJson('/api/stock-lots')->assertStatus(200);
    $this->getJson("/api/stock-lots/selectable?stockable_type=FishType&stockable_id={$this->sardine->id}")->assertStatus(200);
    $this->getJson('/api/stock-lots/daily-report?date=2026-12-01')->assertStatus(200);
    $this->getJson('/api/stock-lots/reconciliation')->assertStatus(200);
    $this->getJson("/api/stock-lots/{$lotId}/movements")->assertStatus(200);

    $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-EXPLICIT-OK',
        'weight' => 200,
    ])->assertStatus(201);
});

// =========================================================================
// 8. END-TO-END DOCUMENT FLOWS & AI SCOPE GUARDRAIL
// =========================================================================

test('8a. shipping document flow uses explicit selected_balance_id, persists entry_bon, rejects over-exit and missing lot selection (no auto-FIFO)', function () {
    $shipCat = ShippingCategory::create(['name' => 'Export Direct']);
    $detailShipCat = DetailShippingCategory::create([
        'name' => 'Vente Lot',
        'shipping_category_id' => $shipCat->id,
    ]);
    $client = Client::create(['name' => 'Atlantic Buyers']);

    $entry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-SHIP-500',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
        'package_count' => 50,
    ])->assertStatus(201);

    $lotId = $entry->json('lot.id');

    // Missing selected_balance_id on FishType stock_out MUST be rejected (422) — no silent FIFO!
    $this->postJson('/api/shipping', [
        'date' => '2026-12-02',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'export',
        'shipping_tracking_number' => ['EXP-NO-LOT'],
        'details' => [[
            'detail_shipping_category_id' => $detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->sardine->id,
            'weight' => 300,
            'unit_price' => 20,
            'total_price' => 6000,
            'warehouse_id' => $this->warehouseA->id,
            'warehouse_operation' => 'stock_out',
            'nbr_box' => 15,
        ]],
    ])->assertStatus(422);

    // Over-exit via shipping MUST be rejected (422)
    $this->postJson('/api/shipping', [
        'date' => '2026-12-02',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'export',
        'shipping_tracking_number' => ['EXP-OVER'],
        'details' => [[
            'detail_shipping_category_id' => $detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->sardine->id,
            'weight' => 1200,
            'unit_price' => 20,
            'total_price' => 24000,
            'warehouse_id' => $this->warehouseA->id,
            'warehouse_operation' => 'stock_out',
            'selected_balance_id' => $lotId,
            'nbr_box' => 60,
        ]],
    ])->assertStatus(422);

    expect((float) WarehouseBalance::findOrFail($lotId)->remaining_weight)->toBe(1000.0);

    // Valid shipping with explicit selected_balance_id
    $res = $this->postJson('/api/shipping', [
        'date' => '2026-12-02',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'direction' => 'export',
        'shipping_tracking_number' => ['EXP-OK-01'],
        'details' => [[
            'detail_shipping_category_id' => $detailShipCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->sardine->id,
            'weight' => 450,
            'unit_price' => 20,
            'total_price' => 9000,
            'warehouse_id' => $this->warehouseA->id,
            'warehouse_operation' => 'stock_out',
            'selected_balance_id' => $lotId,
            'nbr_box' => 22,
        ]],
    ])->assertStatus(201);

    $shippingId = $res->json('shipping.id');
    $detail = DetailShipping::where('shipping_id', $shippingId)->firstOrFail();
    expect($detail->selected_balance_id)->toBe($lotId)
        ->and($detail->entry_bon)->toBe('BON-SHIP-500');

    $saleMovement = StockLotMovement::where('warehouse_balance_id', $lotId)
        ->where('movement_type', StockLotMovement::TYPE_SALE_EXIT)
        ->firstOrFail();
    expect((float) $saleMovement->signed_weight)->toBe(-450.0)
        ->and($saleMovement->source_type)->toBe('DetailShipping')
        ->and($saleMovement->source_id)->toBe($detail->id)
        ->and((float) WarehouseBalance::findOrFail($lotId)->remaining_weight)->toBe(550.0);
});

test('8b. production flow consumes selected input lot and creates processed output lot under production bon with input_lot_links', function () {
    $prodCat = ProductionCategory::create(['name' => 'Transformation Congélation']);
    $inputCat = DetailProductionCategory::create([
        'name' => 'Matière Première',
        'production_category_id' => $prodCat->id,
    ]);
    $outputCat = DetailProductionCategory::create([
        'name' => 'Produit Fini',
        'production_category_id' => $prodCat->id,
    ]);
    $supplier = Supplier::create(['name' => 'Coopérative Pêche']);

    // Input fresh fish lot
    $inputEntry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-RAW-700',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
        'package_count' => 40,
    ])->assertStatus(201);

    $inputLotId = $inputEntry->json('lot.id');

    $res = $this->postJson('/api/productions', [
        'date' => '2026-12-03',
        'production_category_id' => $prodCat->id,
        'supplier_id' => $supplier->id,
        'production_type' => 'standard',
        'production_tracking_number' => ['PROD-BON-2026'],
        'details' => [
            [
                'detail_production_category_id' => $inputCat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->sardine->id,
                'weight' => 600,
                'unit_price' => 10,
                'total_price' => 6000,
                'warehouse_id' => $this->warehouseA->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $inputLotId,
                'nbr_box' => 24,
            ],
            [
                'detail_production_category_id' => $outputCat->id,
                'stockable_type' => FishType::class,
                'stockable_id' => $this->mackerel->id,
                'weight' => 520,
                'unit_price' => 18,
                'total_price' => 9360,
                'warehouse_id' => $this->warehouseB->id,
                'warehouse_operation' => 'stock_in',
                'entry_bon' => 'PROD-BON-2026',
                'nbr_box' => 26,
            ],
        ],
    ])->assertStatus(201);

    $productionId = $res->json('production.id');

    // Input lot consumed via production_consumption
    $inputLot = WarehouseBalance::findOrFail($inputLotId);
    expect((float) $inputLot->remaining_weight)->toBe(400.0);

    $consumptionMov = StockLotMovement::where('warehouse_balance_id', $inputLotId)
        ->where('movement_type', StockLotMovement::TYPE_PRODUCTION_CONSUMPTION)
        ->firstOrFail();
    expect((float) $consumptionMov->signed_weight)->toBe(-600.0);

    $inputDetail = DetailProduction::where('production_id', $productionId)
        ->where('warehouse_operation', 'stock_out')
        ->firstOrFail();
    expect($inputDetail->selected_balance_id)->toBe($inputLotId)
        ->and($inputDetail->entry_bon)->toBe('BON-RAW-700');

    // Processed output lot entered under production bon with input_lot_links referencing the consumed input lot
    $outputLot = WarehouseBalance::where('warehouse_id', $this->warehouseB->id)
        ->where('entry_bon', 'PROD-BON-2026')
        ->firstOrFail();
    expect((float) $outputLot->total_weight)->toBe(520.0)
        ->and((float) $outputLot->remaining_weight)->toBe(520.0)
        ->and($outputLot->input_lot_links)->toBeArray()
        ->and($outputLot->input_lot_links)->toHaveCount(1)
        ->and($outputLot->input_lot_links[0]['lot_id'])->toBe($inputLotId)
        ->and($outputLot->input_lot_links[0]['entry_bon'])->toBe('BON-RAW-700')
        ->and((float) $outputLot->input_lot_links[0]['weight'])->toBe(600.0);

    $outputEntryMov = StockLotMovement::where('warehouse_balance_id', $outputLot->id)
        ->where('movement_type', StockLotMovement::TYPE_ENTRY)
        ->firstOrFail();
    expect((float) $outputEntryMov->signed_weight)->toBe(520.0);
});

test('8c. warehouse transfer records transfer_out on source lot and transfer_in on destination preserving the same entry_bon', function () {
    $trCat = WarehouseTransferCategory::create(['name' => 'Transfert Chambre']);

    $sourceEntry = $this->postJson('/api/stock-lots/entry', [
        'warehouse_id' => $this->warehouseA->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $this->sardine->id,
        'entry_bon' => 'BON-TR-900',
        'movement_date' => '2026-12-01',
        'weight' => 1000,
        'package_count' => 40,
        'unit_price' => 15,
    ])->assertStatus(201);

    $sourceLotId = $sourceEntry->json('lot.id');

    $res = $this->postJson('/api/warehouse-transfer', [
        'date' => '2026-12-04',
        'transfer_tracking_number' => ['TR-2026-900'],
        'details' => [[
            'warehouse_transfer_category_id' => $trCat->id,
            'stockable_type' => FishType::class,
            'stockable_id' => $this->sardine->id,
            'weight' => 400,
            'source_warehouse_id' => $this->warehouseA->id,
            'selected_balance_id' => $sourceLotId,
            'source_tracking_number' => 'BON-TR-900',
            'destination_warehouse_id' => $this->warehouseB->id,
            'nbr_box' => 16,
        ]],
    ])->assertStatus(201);

    $transferId = $res->json('warehouse_transfer.id');
    $detail = DetailWarehouseTransfer::where('warehouse_transfer_id', $transferId)->firstOrFail();
    expect($detail->selected_balance_id)->toBe($sourceLotId)
        ->and($detail->entry_bon)->toBe('BON-TR-900');

    // Source lot reduced with transfer_out movement
    expect((float) WarehouseBalance::findOrFail($sourceLotId)->remaining_weight)->toBe(600.0);
    $outMov = StockLotMovement::where('warehouse_balance_id', $sourceLotId)
        ->where('movement_type', StockLotMovement::TYPE_TRANSFER_OUT)
        ->firstOrFail();
    expect((float) $outMov->signed_weight)->toBe(-400.0)
        ->and($outMov->entry_bon)->toBe('BON-TR-900');

    // Destination warehouse receives new lot preserving the EXACT same entry_bon with transfer_in movement
    $destLot = WarehouseBalance::where('warehouse_id', $this->warehouseB->id)
        ->where('entry_bon', 'BON-TR-900')
        ->firstOrFail();
    expect((float) $destLot->total_weight)->toBe(400.0)
        ->and((float) $destLot->remaining_weight)->toBe(400.0);

    $inMov = StockLotMovement::where('warehouse_balance_id', $destLot->id)
        ->where('movement_type', StockLotMovement::TYPE_TRANSFER_IN)
        ->firstOrFail();
    expect((float) $inMov->signed_weight)->toBe(400.0)
        ->and($inMov->entry_bon)->toBe('BON-TR-900');
});

test('8d. AiMutationCatalogRegistry scope guardrail remains strictly unchanged (no Stage 7 widening)', function () {
    expect(AiMutationCatalogRegistry::allowedModules())
        ->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'])
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('stock_lots'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('stock_lot_movements'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('warehouses'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('warehouse_transfers'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('inventory'))->toBeFalse();
});
