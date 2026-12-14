<?php

use App\Events\ModelChanged;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartInvoiceItem;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Warehouse;
use App\Observers\ModelChangeObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);

    $this->supplier = Supplier::create([
        'name' => 'SKF Industriel Maroc',
        'payment_delay_days' => 30,
    ]);

    $this->client = Client::create([
        'name' => 'Atlantic Fleet Services',
        'payment_delay_days' => 45,
    ]);

    $this->category = SparePartCategory::create([
        'name_fr' => 'Moteur & Filtration',
        'name_en' => 'Engine & Filtration',
        'name_es' => 'Motor y Filtracion',
        'code' => 'ENG-' . uniqid(),
    ]);

    $this->warehouse = Warehouse::create([
        'name' => 'Magasin Pieces Test',
        'stock_type' => 'spare_parts',
    ]);

    $this->partPcs = SparePart::create([
        'name' => 'Filtre a Huile CAT',
        'spare_part_category_id' => $this->category->id,
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouse->id,
        'unit' => 'pcs',
        'current_stock' => 20,
        'min_stock' => 5,
        'unit_price' => 150,
    ]);

    $this->partKg = SparePart::create([
        'name' => 'Graisse Marine Haute Pression',
        'spare_part_category_id' => $this->category->id,
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouse->id,
        'unit' => 'kg',
        'current_stock' => 50,
        'min_stock' => 10,
        'unit_price' => 80,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

test('supplier invoice created from spare part movements links FK, computes totals, prevents double-invoicing, and unlinks on delete', function () {
    $mov1 = SparePartMovement::create([
        'spare_part_id' => $this->partPcs->id,
        'type' => 'stock_in',
        'quantity' => 4,
        'quantity_delta' => 4,
        'stock_before' => 16,
        'stock_after' => 20,
        'unit_cost' => 150,
        'total_cost' => 600,
        'date' => '2026-12-10',
        'supplier_id' => $this->supplier->id,
    ]);

    $mov2 = SparePartMovement::create([
        'spare_part_id' => $this->partKg->id,
        'type' => 'stock_in',
        'quantity' => 12.5,
        'quantity_delta' => 12.5,
        'stock_before' => 37.5,
        'stock_after' => 50,
        'unit_cost' => 0, // falls back to part unit_price = 80
        'total_cost' => 0,
        'date' => '2026-12-11',
        'supplier_id' => $this->supplier->id,
    ]);

    Event::fake([ModelChanged::class]);

    $res = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-SP-SUP-001'],
        'type_invoice' => 'local',
        'spare_part_movement_ids' => [$mov1->id, $mov2->id],
        'spare_part_items' => [
            [
                'spare_part_movement_id' => $mov1->id,
                'quantity' => 5,
                'unit_price' => 160,
                'designation' => 'Filtre CAT Renforce',
                'notes' => 'Remise negociee',
            ],
        ],
    ]);

    $res->assertStatus(200);
    $invoiceId = $res->json('supplier_invoice.id');
    expect($invoiceId)->not->toBeNull();
    // 5 * 160 + 12.5 * 80 = 800 + 1000 = 1800
    expect((float) $res->json('supplier_invoice.total_price'))->toBe(1800.0);
    // Only kg item contributes to total_weight
    expect((float) $res->json('supplier_invoice.total_weight'))->toBe(12.5);
    expect($res->json('supplier_invoice.spare_part_items'))->toHaveCount(2);
    expect($res->json('supplier_invoice.spare_part_movement_ids'))->toEqualCanonicalizing([$mov1->id, $mov2->id]);

    $mov1->refresh();
    $mov2->refresh();
    expect($mov1->supplier_invoice_id)->toBe($invoiceId);
    expect($mov2->supplier_invoice_id)->toBe($invoiceId);

    $item1 = SparePartInvoiceItem::where('supplier_invoice_id', $invoiceId)
        ->where('spare_part_movement_id', $mov1->id)
        ->first();
    expect($item1)->not->toBeNull();
    expect($item1->designation)->toBe('Filtre CAT Renforce');
    expect((float) $item1->quantity)->toBe(5.0);
    expect((float) $item1->unit_price)->toBe(160.0);
    expect((float) $item1->total_price)->toBe(800.0);
    expect($item1->notes)->toBe('Remise negociee');

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event) use ($invoiceId, $mov1, $mov2) {
        return $event->model === 'SupplierInvoice'
            && $event->action === 'created'
            && $event->recordId === $invoiceId
            && in_array($mov1->id, $event->recordData['spare_part_movement_ids'] ?? [], true)
            && in_array($mov2->id, $event->recordData['spare_part_movement_ids'] ?? [], true);
    });

    // Double-invoice guard returns 422
    $dupRes = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-SP-SUP-DUP'],
        'spare_part_movement_ids' => [$mov1->id],
    ]);
    $dupRes->assertStatus(422);

    // SparePartController::movementsIndex includes supplier_invoice relation
    $movListRes = $this->getJson('/api/spare-part-movements');
    $movListRes->assertStatus(200);
    $listedMov = collect($movListRes->json('movements'))->firstWhere('id', $mov1->id);
    expect($listedMov['supplier_invoice']['id'] ?? null)->toBe($invoiceId);

    // supplierInvoicesByIds includes spare_part_items & spare_part_movements
    $byIdsRes = $this->getJson("/api/supplier_invoice/supplier-invoices-by-ids?ids[]={$invoiceId}");
    $byIdsRes->assertStatus(200);
    expect($byIdsRes->json('supplier_invoices.0.spare_part_items'))->toHaveCount(2);

    // Delete unlinks FK and deletes items + broadcasts spare_part_movement_ids
    $delRes = $this->deleteJson("/api/supplier_invoice?ids[]={$invoiceId}");
    $delRes->assertStatus(200);

    $mov1->refresh();
    $mov2->refresh();
    expect($mov1->supplier_invoice_id)->toBeNull();
    expect($mov2->supplier_invoice_id)->toBeNull();
    expect(SparePartInvoiceItem::where('supplier_invoice_id', $invoiceId)->count())->toBe(0);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event) use ($invoiceId, $mov1, $mov2) {
        return $event->model === 'SupplierInvoice'
            && $event->action === 'deleted'
            && $event->recordId === $invoiceId
            && in_array($mov1->id, $event->recordData['spare_part_movement_ids'] ?? [], true)
            && in_array($mov2->id, $event->recordData['spare_part_movement_ids'] ?? [], true);
    });
});

test('supplier invoice from catalog creates stock_in movement when record_stock_movement is true and skips stock when false', function () {
    Event::fake([ModelChanged::class]);

    $resWithStock = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-SP-CAT-001'],
        'record_stock_movement' => true,
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 6,
                'unit_price' => 140,
            ],
        ],
    ]);

    $resWithStock->assertStatus(200);
    $invId = $resWithStock->json('supplier_invoice.id');
    expect((float) $resWithStock->json('supplier_invoice.total_price'))->toBe(840.0);

    $this->partPcs->refresh();
    expect((float) $this->partPcs->current_stock)->toBe(26.0);

    $createdMov = SparePartMovement::where('supplier_invoice_id', $invId)->first();
    expect($createdMov)->not->toBeNull();
    expect($createdMov->type)->toBe('stock_in');
    expect((float) $createdMov->quantity)->toBe(6.0);
    expect((float) $createdMov->stock_before)->toBe(20.0);
    expect((float) $createdMov->stock_after)->toBe(26.0);
    expect((float) $createdMov->unit_cost)->toBe(140.0);
    expect((float) $createdMov->total_cost)->toBe(840.0);

    $item = SparePartInvoiceItem::where('supplier_invoice_id', $invId)->first();
    expect($item->spare_part_id)->toBe($this->partPcs->id);
    expect($item->spare_part_movement_id)->toBe($createdMov->id);

    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'SparePartMovement' && $e->action === 'created');
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'updated');
    Event::assertDispatched(ModelChanged::class, fn (ModelChanged $e) => $e->model === 'SupplierInvoice' && $e->action === 'created');

    // Now without record_stock_movement
    $resNoStock = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-SP-CAT-002'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 3,
                'unit_price' => 150,
            ],
        ],
    ]);

    $resNoStock->assertStatus(200);
    $inv2Id = $resNoStock->json('supplier_invoice.id');
    expect((float) $resNoStock->json('supplier_invoice.total_price'))->toBe(450.0);

    $this->partPcs->refresh();
    expect((float) $this->partPcs->current_stock)->toBe(26.0);
    expect(SparePartMovement::where('supplier_invoice_id', $inv2Id)->count())->toBe(0);

    $item2 = SparePartInvoiceItem::where('supplier_invoice_id', $inv2Id)->first();
    expect($item2)->not->toBeNull();
    expect($item2->spare_part_movement_id)->toBeNull();
});

test('client invoice from spare part movements links FK, guards duplicates, and unlinks on delete', function () {
    $mov = SparePartMovement::create([
        'spare_part_id' => $this->partPcs->id,
        'type' => 'stock_out',
        'quantity' => 3,
        'quantity_delta' => -3,
        'stock_before' => 20,
        'stock_after' => 17,
        'unit_cost' => 180,
        'total_cost' => 540,
        'date' => '2026-12-12',
        'recipient_name' => $this->client->name,
    ]);

    Event::fake([ModelChanged::class]);

    $res = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-SP-CLI-001'],
        'type_invoice' => 'local',
        'spare_part_movement_ids' => [$mov->id],
    ]);

    $res->assertStatus(200);
    $invId = $res->json('client_invoice.id');
    expect((float) $res->json('client_invoice.total_price'))->toBe(540.0);
    expect($res->json('client_invoice.spare_part_items'))->toHaveCount(1);
    expect($res->json('client_invoice.spare_part_movement_ids'))->toEqual([$mov->id]);

    $mov->refresh();
    expect($mov->client_invoice_id)->toBe($invId);

    // Double-invoice 422 guard
    $dupRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-SP-CLI-DUP'],
        'spare_part_movement_ids' => [$mov->id],
    ]);
    $dupRes->assertStatus(422);

    // SparePartController::movementsIndex includes client_invoice relation
    $movListRes = $this->getJson('/api/spare-part-movements');
    $movListRes->assertStatus(200);
    $listedMov = collect($movListRes->json('movements'))->firstWhere('id', $mov->id);
    expect($listedMov['client_invoice']['id'] ?? null)->toBe($invId);

    // Delete unlinks FK and deletes items
    $delRes = $this->deleteJson('/api/client_invoice', ['ids' => [$invId]]);
    $delRes->assertStatus(200);

    $mov->refresh();
    expect($mov->client_invoice_id)->toBeNull();
    expect(SparePartInvoiceItem::where('client_invoice_id', $invId)->count())->toBe(0);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event) use ($invId, $mov) {
        return $event->model === 'ClientInvoice'
            && $event->action === 'deleted'
            && $event->recordId === $invId
            && in_array($mov->id, $event->recordData['spare_part_movement_ids'] ?? [], true);
    });
});

test('client invoice from catalog creates stock_out movement, rejects insufficient stock with 422, and skips stock when disabled', function () {
    // Insufficient stock 422 guard (current_stock is 20, request 25)
    $failRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-SP-CLI-FAIL'],
        'record_stock_movement' => true,
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 25,
                'unit_price' => 200,
            ],
        ],
    ]);

    $failRes->assertStatus(422);
    $this->partPcs->refresh();
    expect((float) $this->partPcs->current_stock)->toBe(20.0);
    expect(ClientInvoice::count())->toBe(0);

    // Valid stock_out with record_stock_movement = true
    $okRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-SP-CLI-OK'],
        'record_stock_movement' => true,
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 7,
                'unit_price' => 200,
            ],
        ],
    ]);

    $okRes->assertStatus(200);
    $invId = $okRes->json('client_invoice.id');
    expect((float) $okRes->json('client_invoice.total_price'))->toBe(1400.0);

    $this->partPcs->refresh();
    expect((float) $this->partPcs->current_stock)->toBe(13.0);

    $mov = SparePartMovement::where('client_invoice_id', $invId)->first();
    expect($mov)->not->toBeNull();
    expect($mov->type)->toBe('stock_out');
    expect((float) $mov->quantity)->toBe(7.0);
    expect((float) $mov->quantity_delta)->toBe(-7.0);
    expect((float) $mov->stock_before)->toBe(20.0);
    expect((float) $mov->stock_after)->toBe(13.0);
    expect($mov->recipient_name)->toBe($this->client->name);

    // Without record_stock_movement
    $noMovRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-SP-CLI-NOMOV'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 5,
                'unit_price' => 200,
            ],
        ],
    ]);

    $noMovRes->assertStatus(200);
    $this->partPcs->refresh();
    expect((float) $this->partPcs->current_stock)->toBe(13.0);
});

test('graphql supplierInvoices and clientInvoices expose spare_part_items with nested spare_part', function () {
    $supRes = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-GQL-SUP-1'],
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partPcs->id,
                'quantity' => 2,
                'unit_price' => 150,
            ],
        ],
    ])->assertStatus(200);

    $supId = $supRes->json('supplier_invoice.id');

    $cliRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-GQL-CLI-1'],
        'spare_part_items' => [
            [
                'spare_part_id' => $this->partKg->id,
                'quantity' => 4,
                'unit_price' => 95,
            ],
        ],
    ])->assertStatus(200);

    $cliId = $cliRes->json('client_invoice.id');

    $gqlSup = $this->postJson('/api/graphql', [
        'query' => 'query($id: ID!) {
            supplierInvoices { id spare_part_items { id designation quantity unit_price total_price spare_part { id reference name unit } } }
            supplierInvoice(id: $id) { id spare_part_items { id spare_part_id designation total_price } }
        }',
        'variables' => ['id' => $supId],
    ]);

    $gqlSup->assertStatus(200);
    expect($gqlSup->json('errors'))->toBeNull();
    expect($gqlSup->json('data.supplierInvoices.0.spare_part_items.0.designation'))->toBe('Filtre a Huile CAT');
    expect($gqlSup->json('data.supplierInvoices.0.spare_part_items.0.spare_part.id'))->toBe((string) $this->partPcs->id);
    expect((float) $gqlSup->json('data.supplierInvoice.spare_part_items.0.total_price'))->toBe(300.0);

    $gqlCli = $this->postJson('/api/graphql', [
        'query' => 'query($id: ID!) {
            clientInvoices { id spare_part_items { id designation quantity unit_price total_price spare_part { id reference name unit } } }
            clientInvoice(id: $id) { id spare_part_items { id spare_part_id designation total_price } }
        }',
        'variables' => ['id' => $cliId],
    ]);

    $gqlCli->assertStatus(200);
    expect($gqlCli->json('errors'))->toBeNull();
    expect($gqlCli->json('data.clientInvoices.0.spare_part_items.0.designation'))->toBe('Graisse Marine Haute Pression');
    expect($gqlCli->json('data.clientInvoices.0.spare_part_items.0.spare_part.unit'))->toBe('kg');
    expect((float) $gqlCli->json('data.clientInvoice.spare_part_items.0.total_price'))->toBe(380.0);
});

test('spare parts catalog exposes exact supplier_invoices_count and client_invoices_count across invoice lifecycle', function () {
    // Baseline: both parts start with zero invoice counts
    $initialRes = $this->getJson('/api/spare-parts');
    $initialRes->assertStatus(200);
    $initialPcs = collect($initialRes->json('spare_parts'))->firstWhere('id', $this->partPcs->id);
    $initialKg = collect($initialRes->json('spare_parts'))->firstWhere('id', $this->partKg->id);
    expect((int) ($initialPcs['supplier_invoices_count'] ?? -1))->toBe(0);
    expect((int) ($initialPcs['client_invoices_count'] ?? -1))->toBe(0);
    expect((int) ($initialKg['supplier_invoices_count'] ?? -1))->toBe(0);
    expect((int) ($initialKg['client_invoices_count'] ?? -1))->toBe(0);
    expect($initialPcs['supplier_invoice_ids'] ?? null)->toBe([]);
    expect($initialPcs['client_invoice_ids'] ?? null)->toBe([]);
    expect($initialKg['supplier_invoice_ids'] ?? null)->toBe([]);
    expect($initialKg['client_invoice_ids'] ?? null)->toBe([]);

    // Create 1st supplier invoice covering both parts
    $sup1Id = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-CNT-SUP-1'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            ['spare_part_id' => $this->partPcs->id, 'quantity' => 2, 'unit_price' => 150],
            ['spare_part_id' => $this->partKg->id, 'quantity' => 5, 'unit_price' => 80],
        ],
    ])->assertStatus(200)->json('supplier_invoice.id');

    // Create 2nd supplier invoice for partPcs and a client invoice for partKg
    $sup2Id = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-CNT-SUP-2'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            ['spare_part_id' => $this->partPcs->id, 'quantity' => 3, 'unit_price' => 155],
        ],
    ])->assertStatus(200)->json('supplier_invoice.id');

    $cliId = $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-CNT-CLI-1'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            ['spare_part_id' => $this->partKg->id, 'quantity' => 4, 'unit_price' => 95],
        ],
    ])->assertStatus(200)->json('client_invoice.id');

    $afterCreateRes = $this->getJson('/api/spare-parts');
    $afterCreateRes->assertStatus(200);
    $pcsRow = collect($afterCreateRes->json('spare_parts'))->firstWhere('id', $this->partPcs->id);
    $kgRow = collect($afterCreateRes->json('spare_parts'))->firstWhere('id', $this->partKg->id);

    expect((int) $pcsRow['supplier_invoices_count'])->toBe(2);
    expect((int) $pcsRow['client_invoices_count'])->toBe(0);
    expect((int) $kgRow['supplier_invoices_count'])->toBe(1);
    expect((int) $kgRow['client_invoices_count'])->toBe(1);
    expect($pcsRow['supplier_invoice_ids'])->toBe([(int) $sup1Id, (int) $sup2Id]);
    expect($pcsRow['client_invoice_ids'])->toBe([]);
    expect($kgRow['supplier_invoice_ids'])->toBe([(int) $sup1Id]);
    expect($kgRow['client_invoice_ids'])->toBe([(int) $cliId]);

    // Single show endpoint also exposes exact counts and IDs
    $showKg = $this->getJson("/api/spare-parts/{$this->partKg->id}")->assertStatus(200)->json('spare_part');
    expect((int) $showKg['supplier_invoices_count'])->toBe(1);
    expect((int) $showKg['client_invoices_count'])->toBe(1);
    expect($showKg['supplier_invoice_ids'])->toBe([(int) $sup1Id]);
    expect($showKg['client_invoice_ids'])->toBe([(int) $cliId]);

    // Delete client invoice -> client_invoices_count drops to 0 while supplier_invoices_count stays 1
    $this->deleteJson('/api/client_invoice', ['ids' => [$cliId]])->assertStatus(200);

    $afterCliDelRes = $this->getJson('/api/spare-parts')->assertStatus(200);
    $kgAfterCliDel = collect($afterCliDelRes->json('spare_parts'))->firstWhere('id', $this->partKg->id);
    expect((int) $kgAfterCliDel['supplier_invoices_count'])->toBe(1);
    expect((int) $kgAfterCliDel['client_invoices_count'])->toBe(0);
    expect($kgAfterCliDel['supplier_invoice_ids'])->toBe([(int) $sup1Id]);
    expect($kgAfterCliDel['client_invoice_ids'])->toBe([]);

    // Delete both supplier invoices -> all counts and IDs return to empty
    $this->deleteJson("/api/supplier_invoice?ids[]={$sup1Id}&ids[]={$sup2Id}")->assertStatus(200);

    $afterSupDelRes = $this->getJson('/api/spare-parts')->assertStatus(200);
    $pcsFinal = collect($afterSupDelRes->json('spare_parts'))->firstWhere('id', $this->partPcs->id);
    $kgFinal = collect($afterSupDelRes->json('spare_parts'))->firstWhere('id', $this->partKg->id);
    expect((int) $pcsFinal['supplier_invoices_count'])->toBe(0);
    expect((int) $pcsFinal['client_invoices_count'])->toBe(0);
    expect((int) $kgFinal['supplier_invoices_count'])->toBe(0);
    expect((int) $kgFinal['client_invoices_count'])->toBe(0);
    expect($pcsFinal['supplier_invoice_ids'])->toBe([]);
    expect($pcsFinal['client_invoice_ids'])->toBe([]);
    expect($kgFinal['supplier_invoice_ids'])->toBe([]);
    expect($kgFinal['client_invoice_ids'])->toBe([]);
});

test('spare parts store, update, show, index, and summary expose deduplicated integer supplier_invoice_ids and client_invoice_ids', function () {
    // Store returns empty arrays when uninvoiced
    $storeRes = $this->postJson('/api/spare-parts', [
        'name' => 'Joint Spy Low Stock',
        'spare_part_category_id' => $this->category->id,
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouse->id,
        'unit' => 'pcs',
        'current_stock' => 2,
        'min_stock' => 5,
        'unit_price' => 45,
    ])->assertStatus(201);

    $lowStockPartId = (int) $storeRes->json('spare_part.id');
    expect($storeRes->json('spare_part.supplier_invoice_ids'))->toBe([]);
    expect($storeRes->json('spare_part.client_invoice_ids'))->toBe([]);

    // Update uninvoiced part preserves []
    $uninvoicedUpdateRes = $this->putJson("/api/spare-parts/{$this->partKg->id}", [
        'name' => 'Graisse Marine Updated',
    ])->assertStatus(200);
    expect($uninvoicedUpdateRes->json('spare_part.supplier_invoice_ids'))->toBe([]);
    expect($uninvoicedUpdateRes->json('spare_part.client_invoice_ids'))->toBe([]);

    // Create a supplier invoice with TWO line items referencing the same part + record_stock_movement=true
    $supInv1 = (int) $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-DEDUP-SUP-1'],
        'record_stock_movement' => true,
        'spare_part_items' => [
            ['spare_part_id' => $lowStockPartId, 'quantity' => 1, 'unit_price' => 45],
            ['spare_part_id' => $lowStockPartId, 'quantity' => 1, 'unit_price' => 50],
        ],
    ])->assertStatus(200)->json('supplier_invoice.id');

    // Create a direct movement-linked supplier invoice and client invoice for partPcs
    $movIn = SparePartMovement::create([
        'spare_part_id' => $this->partPcs->id,
        'type' => 'stock_in',
        'quantity' => 2,
        'quantity_delta' => 2,
        'stock_before' => 20,
        'stock_after' => 22,
        'unit_cost' => 150,
        'total_cost' => 300,
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
    ]);

    $supInv2 = (int) $this->postJson('/api/supplier_invoice', [
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'tracking_numbers' => ['FAC-DEDUP-SUP-2'],
        'spare_part_movement_ids' => [$movIn->id],
    ])->assertStatus(200)->json('supplier_invoice.id');

    $cliInv = (int) $this->postJson('/api/client_invoice', [
        'date' => '2026-12-14',
        'client_id' => $this->client->id,
        'tracking_numbers' => ['FAC-DEDUP-CLI-1'],
        'record_stock_movement' => false,
        'spare_part_items' => [
            ['spare_part_id' => $this->partPcs->id, 'quantity' => 1, 'unit_price' => 200],
            ['spare_part_id' => $this->partPcs->id, 'quantity' => 2, 'unit_price' => 210],
        ],
    ])->assertStatus(200)->json('client_invoice.id');

    // Also verify movement-only invoice link (without SparePartInvoiceItem) is captured
    $supInvDirectMov = SupplierInvoice::create([
        'date' => '2026-12-14',
        'tracking_numbers' => ['FAC-MOV-ONLY'],
        'type_invoice' => 'local',
        'total_price' => 100,
        'total_weight' => 0,
        'supplier_id' => $this->supplier->id,
    ]);
    SparePartMovement::create([
        'spare_part_id' => $lowStockPartId,
        'type' => 'stock_in',
        'quantity' => 1,
        'quantity_delta' => 1,
        'stock_before' => 4,
        'stock_after' => 5,
        'unit_cost' => 45,
        'total_cost' => 45,
        'date' => '2026-12-14',
        'supplier_id' => $this->supplier->id,
        'supplier_invoice_id' => $supInvDirectMov->id,
    ]);

    // Check index: deduplicated integer arrays on invoiced parts, [] on uninvoiced partKg
    $indexRes = $this->getJson('/api/spare-parts')->assertStatus(200);
    $lowRow = collect($indexRes->json('spare_parts'))->firstWhere('id', $lowStockPartId);
    $pcsRow = collect($indexRes->json('spare_parts'))->firstWhere('id', $this->partPcs->id);
    $kgRow = collect($indexRes->json('spare_parts'))->firstWhere('id', $this->partKg->id);

    $expectedLowSupIds = [$supInv1, (int) $supInvDirectMov->id];
    sort($expectedLowSupIds, SORT_NUMERIC);

    expect($lowRow['supplier_invoice_ids'])->toBe($expectedLowSupIds);
    expect($lowRow['client_invoice_ids'])->toBe([]);
    expect($pcsRow['supplier_invoice_ids'])->toBe([$supInv2]);
    expect($pcsRow['client_invoice_ids'])->toBe([$cliInv]);
    expect($kgRow['supplier_invoice_ids'])->toBe([]);
    expect($kgRow['client_invoice_ids'])->toBe([]);

    foreach ($lowRow['supplier_invoice_ids'] as $id) {
        expect($id)->toBeInt();
    }
    foreach ($pcsRow['client_invoice_ids'] as $id) {
        expect($id)->toBeInt();
    }

    // Check show on invoiced and uninvoiced parts
    $showPcs = $this->getJson("/api/spare-parts/{$this->partPcs->id}")->assertStatus(200)->json('spare_part');
    expect($showPcs['supplier_invoice_ids'])->toBe([$supInv2]);
    expect($showPcs['client_invoice_ids'])->toBe([$cliInv]);

    $showKg = $this->getJson("/api/spare-parts/{$this->partKg->id}")->assertStatus(200)->json('spare_part');
    expect($showKg['supplier_invoice_ids'])->toBe([]);
    expect($showKg['client_invoice_ids'])->toBe([]);

    // Check update on invoiced part preserves deduplicated invoice IDs
    $updatePcs = $this->putJson("/api/spare-parts/{$this->partPcs->id}", [
        'notes' => 'Updated notes',
    ])->assertStatus(200)->json('spare_part');
    expect($updatePcs['supplier_invoice_ids'])->toBe([$supInv2]);
    expect($updatePcs['client_invoice_ids'])->toBe([$cliInv]);

    // Check summary low_stock_parts (lowStockPartId has current_stock=5 <= min_stock=5)
    $summaryRes = $this->getJson('/api/spare-parts/summary')->assertStatus(200);
    $summaryLow = collect($summaryRes->json('summary.low_stock_parts'))->firstWhere('id', $lowStockPartId);
    expect($summaryLow)->not->toBeNull();
    expect($summaryLow['supplier_invoice_ids'])->toBe($expectedLowSupIds);
    expect($summaryLow['client_invoice_ids'])->toBe([]);
});
