<?php

use App\Events\ModelChanged;
use App\Models\AiTrigger;
use App\Models\AiTriggerLog;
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
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\AiTriggerEvaluatorService;
use App\Services\Ai\AppRouteCatalogService;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\ErpSchemaInspector;
use App\Services\Ai\LmStudioClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function spareAiRoleUser(array $permissions): User
{
    $role = Role::create([
        'name' => 'SpareAiRole-' . uniqid(),
        'is_super_admin' => false,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

/**
 * @param array<int, Response> $responses
 */
function spareAiMockLm(array $responses): LmStudioClient
{
    $mock = new MockHandler($responses);
    $stack = HandlerStack::create($mock);
    $guzzle = new Client(['handler' => $stack, 'http_errors' => false]);

    return new LmStudioClient(
        $guzzle,
        'http://192.168.1.160:1234',
        'http://192.168.1.160:1234/v1',
        'qwen/qwen4-35b-a3b',
        60
    );
}

/**
 * @return array{
 *   category: SparePartCategory,
 *   supplier: Supplier,
 *   warehouse: Warehouse,
 *   section: Section,
 *   workforce: Workforce
 * }
 */
function spareAiSeedDependencies(): array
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
        'name' => 'Magasin Technique ' . uniqid(),
        'stock_type' => 'spare_parts',
    ]);

    $section = Section::create([
        'name' => 'Tunnel Congélation',
        'daily_price' => 250,
    ]);

    $workforce = Workforce::create([
        'full_name' => 'Youssef Mechanic',
        'matricule' => 'MEC-' . rand(100, 999),
        'status' => 'active',
    ]);

    return compact('category', 'supplier', 'warehouse', 'section', 'workforce');
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. SCHEMA INSPECTOR & RBAC SQL QUERIES
// ─────────────────────────────────────────────────────────────────────────────

test('ErpSchemaInspector enforces spare_parts.view RBAC on schema prompt and read-only SQL queries', function () {
    $deps = spareAiSeedDependencies();

    $bearing = SparePart::create([
        'name' => 'Roulement SKF 6205',
        'spare_part_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'warehouse_id' => $deps['warehouse']->id,
        'bin_location' => 'A01-R2-B03',
        'machine_compatibility' => 'Compresseur Mycom N°1',
        'unit' => 'pcs',
        'current_stock' => 3,
        'min_stock' => 5,
        'unit_price' => 150.00,
    ]);

    $belt = SparePart::create([
        'name' => 'Courroie Trapézoïdale B52',
        'spare_part_category_id' => $deps['category']->id,
        'unit' => 'pcs',
        'current_stock' => 20,
        'min_stock' => 4,
        'unit_price' => 80.00,
    ]);

    SparePartMovement::create([
        'spare_part_id' => $bearing->id,
        'type' => 'stock_out',
        'quantity' => 2,
        'quantity_delta' => -2,
        'stock_before' => 5,
        'stock_after' => 3,
        'unit_cost' => 150.00,
        'total_cost' => 300.00,
        'date' => date('Y-m-d'),
        'section_id' => $deps['section']->id,
        'workforce_id' => $deps['workforce']->id,
        'machine_name' => 'Compresseur Mycom N°1',
        'work_order_ref' => 'OT-2026-11',
    ]);

    $inspector = app(ErpSchemaInspector::class);

    // User WITHOUT spare_parts.view cannot see or query spare parts tables
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'charges.view']);
    expect($inspector->canUserViewTable($noSpareUser, 'spare_parts'))->toBeFalse()
        ->and($inspector->canUserViewTable($noSpareUser, 'spare_part_categories'))->toBeFalse()
        ->and($inspector->canUserViewTable($noSpareUser, 'spare_part_movements'))->toBeFalse();

    $unauthorizedSchema = $inspector->getAuthorizedSchema($noSpareUser, true);
    expect($unauthorizedSchema)->not->toHaveKey('spare_parts')
        ->and($unauthorizedSchema)->not->toHaveKey('spare_part_categories')
        ->and($unauthorizedSchema)->not->toHaveKey('spare_part_movements');

    $unauthorizedPrompt = $inspector->buildSchemaPrompt($noSpareUser, ['spare_parts', 'spare_part_movements']);
    expect($unauthorizedPrompt)->not->toContain('spare_parts')
        ->and($unauthorizedPrompt)->not->toContain('spare_part_movements');

    foreach (['spare_parts', 'spare_part_categories', 'spare_part_movements'] as $tbl) {
        $denied = $inspector->executeSafeReadQuery($noSpareUser, "SELECT * FROM {$tbl}");
        expect($denied['ok'])->toBeFalse()
            ->and($denied['permission_denied'])->toBeTrue()
            ->and($denied['denied_tables'])->toContain($tbl);
    }

    // Storekeeper WITH spare_parts.view can inspect schema and query live stock, low-stock alerts, technician/machine usage & cost
    $storekeeper = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    expect($inspector->canUserViewTable($storekeeper, 'spare_parts'))->toBeTrue()
        ->and($inspector->canUserViewTable($storekeeper, 'spare_part_categories'))->toBeTrue()
        ->and($inspector->canUserViewTable($storekeeper, 'spare_part_movements'))->toBeTrue();

    $authorizedSchema = $inspector->getAuthorizedSchema($storekeeper);
    expect($authorizedSchema)->toHaveKey('spare_parts')
        ->and($authorizedSchema)->toHaveKey('spare_part_categories')
        ->and($authorizedSchema)->toHaveKey('spare_part_movements')
        ->and($authorizedSchema['spare_parts']['model'])->toBe('SparePart')
        ->and($authorizedSchema['spare_part_movements']['model'])->toBe('SparePartMovement');

    $authorizedPrompt = $inspector->buildSchemaPrompt($storekeeper, [], 11000, ['spare_parts', 'spare_part_movements']);
    expect($authorizedPrompt)->toContain('spare_parts')
        ->and($authorizedPrompt)->toContain('spare_part_movements')
        ->and($authorizedPrompt)->toContain('current_stock');

    // Low-stock alert SQL
    $lowStockSql = $inspector->executeSafeReadQuery(
        $storekeeper,
        'SELECT reference, name, current_stock, min_stock, (current_stock * unit_price) AS stock_value FROM spare_parts WHERE deleted_at IS NULL AND min_stock > 0 AND current_stock <= min_stock'
    );
    expect($lowStockSql['ok'])->toBeTrue()
        ->and($lowStockSql['row_count'])->toBe(1)
        ->and($lowStockSql['rows'][0]['name'])->toBe('Roulement SKF 6205')
        ->and((float) $lowStockSql['rows'][0]['stock_value'])->toBe(450.0);

    // Stock-out machine/technician usage & cost SQL
    $usageSql = $inspector->executeSafeReadQuery(
        $storekeeper,
        "SELECT machine_name, recipient_name, SUM(quantity) AS issued_qty, SUM(total_cost) AS issued_cost FROM spare_part_movements WHERE deleted_at IS NULL AND type = 'stock_out' GROUP BY machine_name, recipient_name"
    );
    expect($usageSql['ok'])->toBeTrue()
        ->and($usageSql['row_count'])->toBe(1)
        ->and($usageSql['rows'][0]['machine_name'])->toBe('Compresseur Mycom N°1')
        ->and($usageSql['rows'][0]['recipient_name'])->toBe('Youssef Mechanic')
        ->and((float) $usageSql['rows'][0]['issued_cost'])->toBe(300.0);

    // Storekeeper still cannot query unauthorized tables
    $deniedCharges = $inspector->executeSafeReadQuery($storekeeper, 'SELECT * FROM charges');
    expect($deniedCharges['ok'])->toBeFalse()
        ->and($deniedCharges['permission_denied'])->toBeTrue();

    expect($belt->stock_status)->toBe('in_stock');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. AI CRUD: RBAC, AUTO-REFERENCE PIECE CREATE, ATOMIC MOVEMENTS & NEGATIVE STOCK GUARD
// ─────────────────────────────────────────────────────────────────────────────

test('AiCrudExecutorService enforces granular spare_parts permissions and blocks direct current_stock edits', function () {
    $deps = spareAiSeedDependencies();
    $part = SparePart::create([
        'name' => 'Joint Mécanique',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 95,
    ]);

    $crud = app(AiCrudExecutorService::class);

    // View-only user denied on create/edit/delete/stock_in/stock_out
    $viewer = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    expect($crud->checkPermission($viewer, 'spare_parts', 'insert')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_categories', 'insert')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_movements', 'stock_in')['allowed'])->toBeFalse()
        ->and($crud->checkPermission($viewer, 'spare_part_movements', 'stock_out')['allowed'])->toBeFalse();

    Sanctum::actingAs($viewer);
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'data' => ['name' => 'Unauthorized Part'],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'spare_parts.create');

    // User with ONLY spare_parts.stock_in CANNOT perform stock_out via insert or direct stock_out op
    $stockInOnlyUser = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.stock_in']);
    Sanctum::actingAs($stockInOnlyUser);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'type' => 'stock_out',
            'quantity' => 2,
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'spare_parts.stock_out');

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'stock_out',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'quantity' => 2,
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'spare_parts.stock_out');

    // User with ONLY spare_parts.stock_out CANNOT perform stock_in
    $stockOutOnlyUser = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.stock_out']);
    Sanctum::actingAs($stockOutOnlyUser);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'type' => 'stock_in',
            'quantity' => 5,
        ],
    ])->assertStatus(403)
        ->assertJsonPath('permission_denied', true)
        ->assertJsonPath('required_permission', 'spare_parts.stock_in');

    // User with spare_parts.edit cannot directly overwrite current_stock on spare_parts, but can update metadata
    $editor = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view', 'spare_parts.edit']);
    Sanctum::actingAs($editor);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'spare_parts',
        'where' => ['id' => $part->id],
        'set' => ['current_stock' => 999],
    ])->assertStatus(422)
        ->assertJsonPath('ok', false);

    expect((float) $part->fresh()->current_stock)->toBe(10.0);

    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'update',
        'table' => 'spare_parts',
        'where' => ['id' => $part->id],
        'set' => ['bin_location' => 'B04-R1-S2', 'min_stock' => 4],
    ])->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('affected_count', 1);

    expect($part->fresh()->bin_location)->toBe('B04-R1-S2')
        ->and((float) $part->fresh()->min_stock)->toBe(4.0);
});

test('AiCrudExecutorService creates category & spare parts with PR auto-reference and executes atomic stock_in, stock_out, return, adjustment & insufficient stock denial', function () {
    $deps = spareAiSeedDependencies();
    $storekeeper = spareAiRoleUser([
        'ai_prompt.view',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.delete',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
    ]);
    $peerViewer = spareAiRoleUser(['spare_parts.view']);
    $nonViewer = spareAiRoleUser(['charges.view']);

    Sanctum::actingAs($storekeeper);
    Event::fake([ModelChanged::class]);

    // 1. Create spare part category via AI CRUD (single name auto-syncs trilingual fields)
    $catRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_categories',
        'data' => [
            'name' => 'Électrovannes & Capteurs',
            'code' => 'ELEC-CAP',
        ],
    ])->assertOk();

    expect($catRes->json('ok'))->toBeTrue()
        ->and($catRes->json('model'))->toBe('SparePartCategory')
        ->and($catRes->json('snackbar.color'))->toBe('#2563EB')
        ->and($catRes->json('snackbar.route_path'))->toBe('/spare-parts');

    $catId = $catRes->json('affected_ids.0');
    $createdCategory = SparePartCategory::findOrFail($catId);
    expect($createdCategory->name_fr)->toBe('Électrovannes & Capteurs')
        ->and($createdCategory->name_en)->toBe('Électrovannes & Capteurs');

    // 2. Create spare parts via AI CRUD omitting reference -> auto-generates PR-0001, PR-0002
    $partsRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_parts',
        'records' => [
            [
                'name' => 'Électrovanne Danfoss EVR10',
                'spare_part_category_id' => $catId,
                'supplier_id' => $deps['supplier']->id,
                'warehouse_id' => $deps['warehouse']->id,
                'bin_location' => 'C02-R1-B01',
                'unit' => 'pcs',
                'current_stock' => 0,
                'min_stock' => 5,
                'unit_price' => 300.00,
                'condition' => 'new',
            ],
            [
                'name' => 'Capteur Pression AKS32R',
                'spare_part_category_id' => $catId,
                'unit' => 'pcs',
                'current_stock' => 4,
                'min_stock' => 2,
                'unit_price' => 450.00,
            ],
        ],
    ])->assertOk();

    expect($partsRes->json('ok'))->toBeTrue()
        ->and($partsRes->json('affected_count'))->toBe(2)
        ->and($partsRes->json('snackbar.show'))->toBeTrue()
        ->and($partsRes->json('snackbar.color'))->toBe('#2563EB')
        ->and($partsRes->json('snackbar.route_path'))->toBe('/spare-parts');

    $part1 = SparePart::findOrFail($partsRes->json('affected_ids.0'));
    $part2 = SparePart::findOrFail($partsRes->json('affected_ids.1'));
    expect($part1->reference)->toBe('PR-0001')
        ->and($part2->reference)->toBe('PR-0002')
        ->and((float) $part1->current_stock)->toBe(0.0)
        ->and((float) $part2->current_stock)->toBe(4.0);

    // Opening movement created automatically for part2 (initial current_stock = 4 > 0)
    expect(SparePartMovement::where('spare_part_id', $part2->id)->where('type', 'stock_in')->count())->toBe(1);

    // 3. Atomic stock_in (+12) on part1 via AI CRUD -> updates current_stock 0 -> 12, creates BE-YYYY-XXXX
    $stockInRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part1->id,
            'type' => 'stock_in',
            'quantity' => 12,
            'unit_cost' => 320.00,
            'update_unit_price' => true,
            'supplier_id' => $deps['supplier']->id,
            'reason' => 'Réception commande fournisseur',
        ],
    ])->assertOk();

    expect($stockInRes->json('ok'))->toBeTrue()
        ->and($stockInRes->json('model'))->toBe('SparePartMovement')
        ->and((float) $stockInRes->json('total_price'))->toBe(3840.0)
        ->and($stockInRes->json('snackbar.color'))->toBe('#2563EB')
        ->and($stockInRes->json('snackbar.route_path'))->toBe('/spare-parts');

    $part1->refresh();
    expect((float) $part1->current_stock)->toBe(12.0)
        ->and((float) $part1->unit_price)->toBe(320.0);

    $inMov = SparePartMovement::findOrFail($stockInRes->json('affected_ids.0'));
    expect($inMov->reference)->toStartWith('BE-' . date('Y') . '-')
        ->and((float) $inMov->stock_before)->toBe(0.0)
        ->and((float) $inMov->stock_after)->toBe(12.0)
        ->and((float) $inMov->quantity_delta)->toBe(12.0)
        ->and((float) $inMov->total_cost)->toBe(3840.0);

    // Both SparePartMovement created AND SparePart updated ModelChanged events were dispatched
    $events = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    expect($events->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'created'))->not->toBeNull();
    expect($events->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'updated' && $e->recordId === $part1->id))->not->toBeNull();

    // Peer with spare_parts.view receives Notification; actor & nonViewer do NOT
    expect(Notification::where('user_id', $peerViewer->id)->where('type', 'SparePartMovement')->where('action', 'created')->count())->toBe(1);
    expect(Notification::where('user_id', $storekeeper->id)->where('type', 'SparePartMovement')->count())->toBe(0);
    expect(Notification::where('user_id', $nonViewer->id)->where('type', 'SparePartMovement')->count())->toBe(0);

    // 4. Atomic stock_out (-8) on part1 -> 12 -> 4 (triggers low_stock_alert because 4 <= min_stock 5)
    $stockOutRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'stock_out',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part1->id,
            'quantity' => 8,
            'section_id' => $deps['section']->id,
            'workforce_id' => $deps['workforce']->id,
            'machine_name' => 'Évaporateur Tunnel 2',
            'work_order_ref' => 'OT-2026-44',
            'reason' => 'Remplacement électrovanne défectueuse',
        ],
    ])->assertOk();

    expect($stockOutRes->json('ok'))->toBeTrue()
        ->and($stockOutRes->json('low_stock_alert'))->toBeTrue()
        ->and((float) $stockOutRes->json('total_price'))->toBe(2560.0);

    $part1->refresh();
    expect((float) $part1->current_stock)->toBe(4.0)
        ->and($part1->stock_status)->toBe('low_stock');

    $outMov = SparePartMovement::findOrFail($stockOutRes->json('affected_ids.0'));
    expect($outMov->reference)->toStartWith('BS-' . date('Y') . '-')
        ->and((float) $outMov->stock_before)->toBe(12.0)
        ->and((float) $outMov->stock_after)->toBe(4.0)
        ->and((float) $outMov->quantity_delta)->toBe(-8.0)
        ->and($outMov->recipient_name)->toBe('Youssef Mechanic');

    // 5. Insufficient stock denial: stock_out of 10 when current_stock is 4 -> 422 and DB unchanged
    $deniedOutRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part1->id,
            'type' => 'stock_out',
            'quantity' => 10,
        ],
    ])->assertStatus(422);

    expect($deniedOutRes->json('ok'))->toBeFalse()
        ->and((float) $deniedOutRes->json('available_stock'))->toBe(4.0)
        ->and((float) $deniedOutRes->json('requested_quantity'))->toBe(10.0)
        ->and((float) $part1->fresh()->current_stock)->toBe(4.0);

    // Multi-row batch rollback check: if 2nd row fails insufficient stock, 1st row is rolled back cleanly
    $movCountBefore = SparePartMovement::where('spare_part_id', $part1->id)->count();
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [
            ['spare_part_id' => $part1->id, 'type' => 'stock_in', 'quantity' => 2],
            ['spare_part_id' => $part1->id, 'type' => 'stock_out', 'quantity' => 50],
        ],
    ])->assertStatus(422);

    expect((float) $part1->fresh()->current_stock)->toBe(4.0)
        ->and(SparePartMovement::where('spare_part_id', $part1->id)->count())->toBe($movCountBefore);

    // 6. Return (+2) -> stock 4 -> 6, and Adjustment (new_stock: 5) -> stock 6 -> 5
    $returnRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'return',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part1->id,
            'quantity' => 2,
            'workforce_id' => $deps['workforce']->id,
            'reason' => 'Pièce non utilisée retournée au magasin',
        ],
    ])->assertOk();

    $retMov = SparePartMovement::findOrFail($returnRes->json('affected_ids.0'));
    expect($retMov->reference)->toStartWith('BR-' . date('Y') . '-')
        ->and((float) $retMov->stock_before)->toBe(4.0)
        ->and((float) $retMov->stock_after)->toBe(6.0)
        ->and((float) $part1->fresh()->current_stock)->toBe(6.0);

    $adjRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'adjustment',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part1->id,
            'new_stock' => 5,
            'reason' => 'Inventaire physique magasin',
        ],
    ])->assertOk();

    $adjMov = SparePartMovement::findOrFail($adjRes->json('affected_ids.0'));
    expect($adjMov->reference)->toStartWith('BA-' . date('Y') . '-')
        ->and((float) $adjMov->stock_before)->toBe(6.0)
        ->and((float) $adjMov->stock_after)->toBe(5.0)
        ->and((float) $adjMov->quantity)->toBe(1.0)
        ->and((float) $adjMov->quantity_delta)->toBe(-1.0)
        ->and((float) $part1->fresh()->current_stock)->toBe(5.0)
        ->and(AuditLog::where('auditable_type', 'SparePartMovement')->where('action', 'created')->count())->toBeGreaterThanOrEqual(4);

    // 7. End-to-end POST /api/ai/chat with auto_execute=true executing action-json on spare_part_movements
    $actionJson = json_encode([
        'operation' => 'insert',
        'table' => 'spare_part_movements',
        'records' => [[
            'spare_part_id' => $part1->id,
            'type' => 'stock_out',
            'quantity' => 2,
            'machine_name' => 'Compresseur N°3',
            'reason' => 'AI Chat Bon de Sortie',
        ]],
        'summary' => 'Issue 2 units of PR-0001 to Compresseur N°3',
    ]);

    $lm = spareAiMockLm([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'models' => [['type' => 'llm', 'key' => 'qwen/qwen4-35b-a3b', 'loaded_instances' => [['id' => 'qwen35b']]]],
        ])),
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'model' => 'qwen/qwen4-35b-a3b',
            'choices' => [[
                'message' => [
                    'content' => "Issued 2 units.\n```action-json\n{$actionJson}\n```",
                ],
            ]],
        ])),
    ]);
    $this->app->instance(LmStudioClient::class, $lm);

    $chatRes = $this->postJson('/api/ai/chat', [
        'message' => 'Sortie de 2 pièces PR-0001 pour Compresseur N°3',
        'auto_execute' => true,
    ])->assertOk();

    expect($chatRes->json('action_payload.status'))->toBe('executed')
        ->and($chatRes->json('action_payload.executed'))->toBeTrue()
        ->and($chatRes->json('action_payload.model'))->toBe('SparePartMovement')
        ->and((float) $part1->fresh()->current_stock)->toBe(3.0);

    // 8. Deleting a spare part via AI CRUD also soft-deletes its linked active movements (no orphans) while keeping trashed audit rows
    $totalMovementsBeforeDelete = SparePartMovement::withTrashed()->where('spare_part_id', $part1->id)->count();
    expect($totalMovementsBeforeDelete)->toBeGreaterThanOrEqual(5);

    $delPartRes = $this->postJson('/api/ai/actions/execute', [
        'operation' => 'delete',
        'table' => 'spare_parts',
        'where' => ['id' => $part1->id],
    ])->assertOk();

    expect($delPartRes->json('ok'))->toBeTrue()
        ->and($delPartRes->json('affected_count'))->toBe(1)
        ->and(SparePart::find($part1->id))->toBeNull()
        ->and(SparePart::withTrashed()->find($part1->id))->not->toBeNull()
        ->and(SparePartMovement::where('spare_part_id', $part1->id)->count())->toBe(0)
        ->and(SparePartMovement::withTrashed()->where('spare_part_id', $part1->id)->count())->toBe($totalMovementsBeforeDelete)
        ->and(SparePartMovement::where('spare_part_id', $part2->id)->count())->toBe(1);

    $allEvents = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    expect($allEvents->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'deleted'))->not->toBeNull();
    expect($allEvents->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'deleted'))->not->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. AI TRIGGER EVALUATOR: /spare-parts ROUTE & REAL-TIME LOW-STOCK / STOCK-OUT ALERTS
// ─────────────────────────────────────────────────────────────────────────────

test('AiTriggerEvaluatorService routes spare_parts and spare_part_movements alerts to /spare-parts and fires in real time on stock_out', function () {
    $deps = spareAiSeedDependencies();
    $part = SparePart::create([
        'name' => 'Filtre Déshydrateur',
        'spare_part_category_id' => $deps['category']->id,
        'current_stock' => 10,
        'min_stock' => 5,
        'unit_price' => 250.00,
    ]);

    // Unauthorized user without spare_parts.view cannot create triggers on spare_parts or spare_part_movements
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($noSpareUser);

    $this->postJson('/api/ai/triggers', [
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
    ])->assertStatus(403)->assertJsonPath('permission_denied', true);

    // Authorized storekeeper creates triggers on both spare_parts and spare_part_movements
    $storekeeper = spareAiRoleUser([
        'ai_prompt.view',
        'spare_parts.view',
        'spare_parts.stock_out',
    ]);
    Sanctum::actingAs($storekeeper);
    Event::fake([ModelChanged::class]);

    $lowStockTriggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Alerte Stock Bas Filtre',
        'target_table' => 'spare_parts',
        'metric_type' => 'min',
        'metric_column' => 'current_stock',
        'scope' => 'all_time',
        'operator' => '<=',
        'threshold' => 5,
        'filters' => ['id' => $part->id],
    ])->assertStatus(201);

    expect($lowStockTriggerRes->json('trigger.route_path'))->toBe('/spare-parts')
        ->and($lowStockTriggerRes->json('trigger.permission_key'))->toBe('spare_parts.view')
        ->and((float) $lowStockTriggerRes->json('trigger.last_value'))->toBe(10.0)
        ->and($lowStockTriggerRes->json('evaluation.matched'))->toBeFalse();

    $stockOutCostTriggerRes = $this->postJson('/api/ai/triggers', [
        'title' => 'Coût Sorties Magasin >= 1000 MAD',
        'target_table' => 'spare_part_movements',
        'metric_type' => 'sum',
        'metric_column' => 'total_cost',
        'scope' => 'daily',
        'date_column' => 'date',
        'operator' => '>=',
        'threshold' => 1000,
        'filters' => ['type' => 'stock_out'],
    ])->assertStatus(201);

    expect($stockOutCostTriggerRes->json('trigger.route_path'))->toBe('/spare-parts')
        ->and($stockOutCostTriggerRes->json('trigger.unit'))->toBe('MAD')
        ->and($stockOutCostTriggerRes->json('evaluation.matched'))->toBeFalse();

    // Perform stock_out of 6 units (10 -> 4, cost = 1500 MAD) via AI CRUD -> fires BOTH triggers automatically
    $this->postJson('/api/ai/actions/execute', [
        'operation' => 'stock_out',
        'table' => 'spare_part_movements',
        'data' => [
            'spare_part_id' => $part->id,
            'quantity' => 6,
            'machine_name' => 'Tunnel 1',
        ],
    ])->assertOk();

    $lowTrigger = AiTrigger::findOrFail($lowStockTriggerRes->json('trigger.id'));
    $costTrigger = AiTrigger::findOrFail($stockOutCostTriggerRes->json('trigger.id'));

    expect((float) $lowTrigger->last_value)->toBe(4.0)
        ->and($lowTrigger->trigger_count)->toBe(1)
        ->and((float) $costTrigger->last_value)->toBe(1500.0)
        ->and($costTrigger->trigger_count)->toBe(1);

    $alerts = Notification::where('type', 'AiTriggerAlert')
        ->where('user_id', $storekeeper->id)
        ->get();

    expect($alerts)->toHaveCount(2);
    foreach ($alerts as $alert) {
        expect($alert->data['route_path'] ?? null)->toBe('/spare-parts');
    }

    expect(AiTriggerLog::whereIn('ai_trigger_id', [$lowTrigger->id, $costTrigger->id])->where('matched', true)->count())->toBe(2);

    $dispatchedAlerts = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->filter(fn (ModelChanged $e) => $e->model === 'AiTriggerAlert' && $e->action === 'triggered');
    expect($dispatchedAlerts->count())->toBeGreaterThanOrEqual(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. PROMPT BUILDER KEYWORDS & ROUTE CATALOG SUGGESTIONS
// ─────────────────────────────────────────────────────────────────────────────

test('DakhlaFiscalPromptBuilder and AppRouteCatalogService ground MRO spare parts terms and suggest /spare-parts with RBAC', function () {
    $promptBuilder = app(DakhlaFiscalPromptBuilder::class);
    $routeCatalog = app(AppRouteCatalogService::class);

    $storekeeper = spareAiRoleUser(['ai_prompt.view', 'spare_parts.view']);
    $noSpareUser = spareAiRoleUser(['ai_prompt.view', 'charges.view']);

    // System context header documents MRO spare parts domain ONLY when authorized
    $header = $promptBuilder->buildSystemContextHeader($storekeeper);
    expect($header)->toContain('spare_parts')
        ->and($header)->toContain('spare_part_categories')
        ->and($header)->toContain('spare_part_movements')
        ->and($header)->toContain('stock_out');

    $deniedHeader = $promptBuilder->buildSystemContextHeader($noSpareUser);
    expect($deniedHeader)->not->toContain('spare_parts')
        ->and($deniedHeader)->not->toContain('spare_part_movements');

    // Keyword extraction across EN/FR/ES domain terms
    $promptsToKeywords = [
        'Combien de pièces de rechange sont en rupture au magasin ?' => 'spare_parts',
        'Show bon de sortie roulement for maintenance machine today' => 'spare_part_movements',
        'Liste des repuestos et recambios du magasinier storekeeper' => 'spare_parts',
        'Total stock out cost for compresseur this month' => 'spare_part_movements',
    ];

    foreach ($promptsToKeywords as $q => $expectedKw) {
        $extracted = $promptBuilder->extractPromptKeywords($q);
        expect($extracted)->toContain($expectedKw);
    }

    // SQL prompt includes spare_parts for storekeeper, excludes for user lacking spare_parts.view
    $sqlPromptAuthorized = $promptBuilder->buildSqlGenerationPrompt(
        $storekeeper,
        'Quel est le stock actuel des roulements en rupture au magasin ?'
    );
    expect($sqlPromptAuthorized['system'])->toContain('spare_parts')
        ->and($sqlPromptAuthorized['system'])->toContain('spare_part_movements');

    $sqlPromptDenied = $promptBuilder->buildSqlGenerationPrompt(
        $noSpareUser,
        'Quel est le stock actuel des roulements en rupture au magasin ?'
    );
    expect($sqlPromptDenied['system'])->not->toContain('spare_parts')
        ->and($sqlPromptDenied['system'])->not->toContain('spare_part_movements');

    // AppRouteCatalogService discovers /spare-parts, enforces RBAC, and suggests it for EN/FR/ES intents
    $routeCatalog->getAllRoutes(true);
    $spareRoute = $routeCatalog->findRouteByPath('/spare-parts');
    expect($spareRoute)->not->toBeNull()
        ->and($spareRoute['name'])->toBe('spare_parts_management')
        ->and($spareRoute['permission'])->toBe('spare_parts.view')
        ->and($spareRoute['module'])->toBe('spare_parts')
        ->and($spareRoute['color'])->toBe('#2563EB');

    expect($routeCatalog->isRoutePermittedForUser($storekeeper, '/spare-parts'))->toBeTrue()
        ->and($routeCatalog->isRoutePermittedForUser($noSpareUser, '/spare-parts'))->toBeFalse();

    foreach ([
        'Où faire un bon de sortie de roulement au magasin ?',
        'Open storekeeper spare parts stock out page',
        'Quiero ver el almacén de repuestos y recambios de mantenimiento',
    ] as $intentPrompt) {
        $suggestions = $routeCatalog->suggestRoutesForIntent($storekeeper, $intentPrompt);
        expect($suggestions)->not->toBeEmpty();
        expect($suggestions[0]['path'])->toBe('/spare-parts');

        $deniedSuggestions = $routeCatalog->suggestRoutesForIntent($noSpareUser, $intentPrompt);
        expect(array_column($deniedSuggestions, 'path'))->not->toContain('/spare-parts');
    }
});
