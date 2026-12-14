<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\RecordIssue;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseTransfer;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

test('unauthenticated request to home overview returns 401', function () {
    $this->getJson('/api/home/overview')->assertStatus(401);
});

test('authenticated request returns expected schema and default non-negative values', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 10:30:00'));

    $user = $this->createAdminUser();
    Sanctum::actingAs($user);

    $response = $this->getJson('/api/home/overview');
    $response->assertStatus(200);

    $response->assertJsonStructure([
        'success',
        'kpis' => [
            'charges' => [
                'today_count', 'today_weight', 'today_price',
                'yesterday_count', 'yesterday_weight',
                'month_count', 'month_weight', 'month_price',
                'prev_month_count', 'prev_month_weight',
                'today_delta_pct', 'month_delta_pct',
                'total_count',
            ],
            'productions' => [
                'today_count', 'today_weight', 'frozen_weight',
                'yesterday_count', 'yesterday_weight',
                'month_count', 'month_weight',
                'prev_month_count', 'prev_month_weight',
                'today_delta_pct', 'month_delta_pct',
                'total_count',
            ],
            'shippings' => [
                'today_count', 'today_weight', 'today_price',
                'yesterday_count', 'yesterday_weight',
                'month_count', 'month_weight',
                'prev_month_count', 'prev_month_weight',
                'today_delta_pct', 'month_delta_pct',
                'total_count',
            ],
            'warehouses' => [
                'total_warehouses', 'active_count', 'company_count', 'third_party_count',
                'total_weight', 'stored_weight', 'stored_packages',
            ],
            'transfers' => [
                'today_count', 'today_weight',
                'yesterday_count', 'yesterday_weight',
                'month_count', 'month_weight',
                'prev_month_count', 'prev_month_weight',
                'today_delta_pct', 'month_delta_pct',
                'total_count',
            ],
            'spare_parts' => [
                'total_parts', 'active_parts', 'low_stock_count',
                'out_of_stock_count', 'today_movements', 'month_movements',
            ],
        ],
        'sparklines' => [
            'dates', 'charges', 'productions', 'shippings',
        ],
        'attention' => [
            'open_issues_count',
            'low_stock_spare_parts_count',
            'out_of_stock_spare_parts_count',
            'due_supplier_invoices_count',
            'due_client_invoices_count',
            'due_invoices_count',
        ],
        'recent_activity',
        'system' => [
            'server_time', 'server_date', 'shift', 'shift_key', 'user_count', 'total_users',
        ],
    ]);

    $data = $response->json();

    expect($data['success'])->toBeTrue();
    expect($data['sparklines']['dates'])->toHaveCount(7);
    expect($data['sparklines']['charges'])->toHaveCount(7);
    expect($data['sparklines']['productions'])->toHaveCount(7);
    expect($data['sparklines']['shippings'])->toHaveCount(7);
    expect($data['sparklines']['dates'][6])->toBe('2026-12-14');
    expect($data['sparklines']['dates'][0])->toBe('2026-12-08');

    expect($data['system']['shift_key'])->toBe('shift_morning');
    expect($data['system']['server_date'])->toBe('2026-12-14');
    expect($data['system']['user_count'])->toBeGreaterThanOrEqual(1);
    expect($data['system']['total_users'])->toBeGreaterThanOrEqual(1);

    // Null delta when baseline is 0
    expect($data['kpis']['charges']['today_delta_pct'])->toBeNull();
    expect($data['kpis']['charges']['month_delta_pct'])->toBeNull();

    // Non-negative numeric checks
    foreach (['charges', 'productions', 'shippings', 'transfers'] as $mod) {
        expect($data['kpis'][$mod]['today_count'])->toBeGreaterThanOrEqual(0);
        expect((float) $data['kpis'][$mod]['today_weight'])->toBeGreaterThanOrEqual(0.0);
        expect($data['kpis'][$mod]['month_count'])->toBeGreaterThanOrEqual(0);
        expect((float) $data['kpis'][$mod]['month_weight'])->toBeGreaterThanOrEqual(0.0);
    }
    foreach ($data['attention'] as $val) {
        expect($val)->toBeGreaterThanOrEqual(0);
    }
});

test('computes period-over-period deltas, 7-day sparklines respecting soft deletes, warehouse split, spare parts, attention counters, and enriched recent activity', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-14 15:20:00'));

    $user = $this->createAdminUser();
    User::factory()->create(['is_active' => false]);
    Sanctum::actingAs($user);

    $supplier = Supplier::create(['name' => 'Atlas Pelagic']);
    $client = Client::create(['name' => 'Iberia Seafood']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception']);
    $prodCat = ProductionCategory::create(['name' => 'Congelation']);
    $shipCat = ShippingCategory::create(['name' => 'Export']);

    // Charges: today=1500, yesterday=1000 => today_delta_pct = +50.0
    // Month total = 2500, prev month (2026-11-10) = 2000 => month_delta_pct = +25.0
    Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00'));
    Charge::create([
        'date' => '2026-11-10',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-090'],
        'total_weight' => 2000,
        'total_price' => 20000,
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-13 14:00:00'));
    $cYesterday = Charge::create([
        'date' => '2026-12-13',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-100'],
        'total_weight' => 1000,
        'total_price' => 10000,
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-14 15:20:00'));
    $cToday = Charge::create([
        'date' => '2026-12-14',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-101'],
        'total_weight' => 1500,
        'total_price' => 15000,
    ]);
    // Soft-deleted charge today must NOT count in KPIs or sparklines
    $cDeleted = Charge::create([
        'date' => '2026-12-14',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 9999,
        'total_price' => 99999,
    ]);
    $cDeleted->delete();

    // Productions & Shippings & Transfers
    Carbon::setTestNow(Carbon::parse('2026-12-10 11:00:00'));
    Production::create([
        'date' => '2026-12-10',
        'production_category_id' => $prodCat->id,
        'total_weight' => 400,
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-14 15:20:00'));
    $pToday = Production::create([
        'date' => '2026-12-14',
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-201'],
        'production_type' => 'intern',
        'total_weight' => 800,
        'frozen_production_weight' => 750,
    ]);

    $sToday = Shipping::create([
        'date' => '2026-12-14',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'shipping_tracking_number' => ['EXP-301'],
        'total_weight' => 600,
        'total_price' => 12000,
    ]);

    Carbon::setTestNow(Carbon::parse('2026-12-13 13:00:00'));
    WarehouseTransfer::create([
        'date' => '2026-12-13',
        'transfer_tracking_number' => ['TRF-400'],
        'total_weight' => 150,
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-14 15:20:00'));
    $trToday = WarehouseTransfer::create([
        'date' => '2026-12-14',
        'transfer_tracking_number' => ['TRF-401'],
        'total_weight' => 300,
    ]);

    // Warehouses: 1 company (5000kg), 1 third_party (2500kg), 1 spare_parts (999kg must be excluded from merchandise total_weight & active_count)
    $whCompany = Warehouse::create([
        'name' => 'Chamber Company A',
        'stock_type' => 'company',
        'total_weight' => 5000,
    ]);
    $whThirdParty = Warehouse::create([
        'name' => 'Chamber Partner B',
        'stock_type' => 'third_party',
        'total_weight' => 2500,
    ]);
    $whSpare = Warehouse::create([
        'name' => 'Magasin Pieces',
        'stock_type' => 'spare_parts',
        'total_weight' => 999,
    ]);
    WarehouseBalance::create([
        'warehouse_id' => $whCompany->id,
        'stockable_type' => 'App\\Models\\FishType',
        'stockable_id' => 1,
        'warehouse_operation' => 'stock_in',
        'date' => '2026-12-14',
        'total_weight' => 5000,
        'remaining_weight' => 5000,
        'package_count' => 250,
        'is_finished' => false,
    ]);

    // Spare parts: 1 healthy, 1 low stock, 1 out of stock, 1 inactive healthy
    $spHealthy = SparePart::create([
        'reference' => 'PR-0001',
        'name' => 'Compressor Valve',
        'warehouse_id' => $whSpare->id,
        'unit' => 'pcs',
        'current_stock' => 20,
        'min_stock' => 5,
        'is_active' => true,
    ]);
    $spLow = SparePart::create([
        'reference' => 'PR-0002',
        'name' => 'Ammonia Seal Kit',
        'warehouse_id' => $whSpare->id,
        'unit' => 'set',
        'current_stock' => 3,
        'min_stock' => 5,
        'is_active' => true,
    ]);
    $spOut = SparePart::create([
        'reference' => 'PR-0003',
        'name' => 'Evaporator Fan Belt',
        'warehouse_id' => $whSpare->id,
        'unit' => 'pcs',
        'current_stock' => 0,
        'min_stock' => 4,
        'is_active' => true,
    ]);
    SparePart::create([
        'reference' => 'PR-0004',
        'name' => 'Legacy Gasket',
        'warehouse_id' => $whSpare->id,
        'unit' => 'pcs',
        'current_stock' => 10,
        'min_stock' => 2,
        'is_active' => false,
    ]);

    $spmToday = SparePartMovement::create([
        'reference' => 'BS-2026-0001',
        'spare_part_id' => $spLow->id,
        'type' => 'stock_out',
        'quantity' => 2,
        'quantity_delta' => -2,
        'stock_before' => 5,
        'stock_after' => 3,
        'date' => '2026-12-14',
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-05 11:00:00'));
    SparePartMovement::create([
        'reference' => 'BE-2026-0001',
        'spare_part_id' => $spHealthy->id,
        'type' => 'stock_in',
        'quantity' => 10,
        'quantity_delta' => 10,
        'stock_before' => 10,
        'stock_after' => 20,
        'date' => '2026-12-05',
    ]);
    Carbon::setTestNow(Carbon::parse('2026-12-14 15:20:00'));

    // Record issues: 1 open, 1 resolved
    RecordIssue::create([
        'record_type' => 'Charge',
        'record_id' => $cToday->id,
        'description' => 'Weight mismatch on weighbridge',
        'status' => 'open',
        'reported_by' => $user->id,
    ]);
    RecordIssue::create([
        'record_type' => 'Charge',
        'record_id' => $cYesterday->id,
        'description' => 'Fixed reference',
        'status' => 'resolved',
        'reported_by' => $user->id,
    ]);

    // Due invoices: 1 overdue supplier invoice, 1 settled supplier invoice, 1 due-today client invoice
    SupplierInvoice::create([
        'date' => '2026-11-01',
        'due_date' => '2026-12-01',
        'supplier_id' => $supplier->id,
        'total_price' => 5000,
        'total_ttc' => 5000,
    ]);
    $settledSupInv = SupplierInvoice::create([
        'date' => '2026-11-01',
        'due_date' => '2026-12-01',
        'supplier_id' => $supplier->id,
        'total_price' => 3000,
        'total_ttc' => 3000,
    ]);
    SupplierPayment::create([
        'date' => '2026-12-02',
        'supplier_id' => $supplier->id,
        'supplier_invoice_id' => $settledSupInv->id,
        'amount' => 3000,
        'payment_type' => 'cash',
    ]);
    ClientInvoice::create([
        'date' => '2026-12-01',
        'due_date' => '2026-12-14',
        'client_id' => $client->id,
        'total_price' => 7000,
        'total_ttc' => 7000,
    ]);

    $response = $this->getJson('/api/home/overview');
    $response->assertStatus(200);
    $data = $response->json();

    // Shift afternoon at 15:20 & user counts
    expect($data['system']['shift_key'])->toBe('shift_afternoon');
    expect($data['system']['user_count'])->toBe(1);
    expect($data['system']['total_users'])->toBe(2);

    // Charges deltas
    expect($data['kpis']['charges']['today_count'])->toBe(1);
    expect((float) $data['kpis']['charges']['today_weight'])->toBe(1500.0);
    expect($data['kpis']['charges']['yesterday_count'])->toBe(1);
    expect((float) $data['kpis']['charges']['yesterday_weight'])->toBe(1000.0);
    expect((float) $data['kpis']['charges']['today_delta_pct'])->toBe(50.0);
    expect($data['kpis']['charges']['month_count'])->toBe(2);
    expect((float) $data['kpis']['charges']['month_weight'])->toBe(2500.0);
    expect($data['kpis']['charges']['prev_month_count'])->toBe(1);
    expect((float) $data['kpis']['charges']['prev_month_weight'])->toBe(2000.0);
    expect((float) $data['kpis']['charges']['month_delta_pct'])->toBe(25.0);

    // Transfers delta
    expect((float) $data['kpis']['transfers']['today_weight'])->toBe(300.0);
    expect((float) $data['kpis']['transfers']['yesterday_weight'])->toBe(150.0);
    expect((float) $data['kpis']['transfers']['today_delta_pct'])->toBe(100.0);

    // Sparklines (last 7 days: Dec 08..14)
    expect(array_map('floatval', $data['sparklines']['charges']))->toBe([0.0, 0.0, 0.0, 0.0, 0.0, 1000.0, 1500.0]);
    expect(array_map('floatval', $data['sparklines']['productions']))->toBe([0.0, 0.0, 400.0, 0.0, 0.0, 0.0, 800.0]);
    expect(array_map('floatval', $data['sparklines']['shippings']))->toBe([0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 600.0]);

    // Warehouses split
    expect($data['kpis']['warehouses']['total_warehouses'])->toBe(3);
    expect($data['kpis']['warehouses']['active_count'])->toBe(2);
    expect($data['kpis']['warehouses']['company_count'])->toBe(1);
    expect($data['kpis']['warehouses']['third_party_count'])->toBe(1);
    expect((float) $data['kpis']['warehouses']['total_weight'])->toBe(7500.0);
    expect((float) $data['kpis']['warehouses']['stored_weight'])->toBe(5000.0);
    expect($data['kpis']['warehouses']['stored_packages'])->toBe(250);

    // Spare parts KPIs
    expect($data['kpis']['spare_parts']['total_parts'])->toBe(4);
    expect($data['kpis']['spare_parts']['active_parts'])->toBe(3);
    expect($data['kpis']['spare_parts']['low_stock_count'])->toBe(1);
    expect($data['kpis']['spare_parts']['out_of_stock_count'])->toBe(1);
    expect($data['kpis']['spare_parts']['today_movements'])->toBe(1);
    expect($data['kpis']['spare_parts']['month_movements'])->toBe(2);

    // Attention counters
    expect($data['attention']['open_issues_count'])->toBe(1);
    expect($data['attention']['low_stock_spare_parts_count'])->toBe(2);
    expect($data['attention']['out_of_stock_spare_parts_count'])->toBe(1);
    expect($data['attention']['due_supplier_invoices_count'])->toBe(1);
    expect($data['attention']['due_client_invoices_count'])->toBe(1);
    expect($data['attention']['due_invoices_count'])->toBe(2);

    // Enriched recent activity
    $activity = $data['recent_activity'];
    expect(count($activity))->toBeLessThanOrEqual(12);
    expect(count($activity))->toBeGreaterThanOrEqual(5);

    $spareItem = collect($activity)->firstWhere('type', 'spare_part');
    expect($spareItem)->not->toBeNull();
    expect($spareItem['movement_type'])->toBe('stock_out');
    expect((float) $spareItem['quantity'])->toBe(2.0);
    expect($spareItem['unit'])->toBe('set');
    expect($spareItem['part_name'])->toBe('Ammonia Seal Kit');
    expect($spareItem['reference'])->toBe('BS-2026-0001');
    expect($spareItem['route_name'])->toBe('spare_parts_management');
    expect($spareItem['record_id'])->toBe($spmToday->id);

    $chargeItem = collect($activity)->firstWhere('type', 'charge');
    expect($chargeItem['route_name'])->toBe('view_charge');
    expect($chargeItem['record_id'])->toBe($cToday->id);

    $prodItem = collect($activity)->firstWhere('type', 'production');
    expect($prodItem['route_name'])->toBe('view_production');
    expect($prodItem['record_id'])->toBe($pToday->id);

    $shipItem = collect($activity)->firstWhere('type', 'shipping');
    expect($shipItem['route_name'])->toBe('view_shipping');
    expect($shipItem['record_id'])->toBe($sToday->id);

    $transferItem = collect($activity)->firstWhere('type', 'transfer');
    expect($transferItem['route_name'])->toBe('list_warehouse_transfer');
    expect($transferItem['record_id'])->toBe($trToday->id);
});

test('caps recent_activity at 12 items sorted descending by created_at and resolves night shift_key', function () {
    $user = $this->createAdminUser();
    Sanctum::actingAs($user);

    $supplier = Supplier::create(['name' => 'North Atlantic']);
    $client = Client::create(['name' => 'EuroFish']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception']);
    $prodCat = ProductionCategory::create(['name' => 'Freezing']);
    $shipCat = ShippingCategory::create(['name' => 'Export']);
    $sparePart = SparePart::create([
        'reference' => 'PR-0099',
        'name' => 'Valve Kit',
        'unit' => 'pcs',
        'current_stock' => 10,
        'min_stock' => 2,
    ]);

    for ($i = 1; $i <= 5; $i++) {
        Carbon::setTestNow(Carbon::parse("2026-12-14 01:0{$i}:00"));
        Charge::create([
            'date' => '2026-12-14',
            'charge_category_id' => $chargeCat->id,
            'supplier_id' => $supplier->id,
            'total_weight' => 100 * $i,
        ]);
        Production::create([
            'date' => '2026-12-14',
            'production_category_id' => $prodCat->id,
            'total_weight' => 50 * $i,
        ]);
        Shipping::create([
            'date' => '2026-12-14',
            'shipping_category_id' => $shipCat->id,
            'client_id' => $client->id,
            'total_weight' => 40 * $i,
        ]);
        WarehouseTransfer::create([
            'date' => '2026-12-14',
            'total_weight' => 20 * $i,
        ]);
        SparePartMovement::create([
            'reference' => "BE-2026-00{$i}0",
            'spare_part_id' => $sparePart->id,
            'type' => 'stock_in',
            'quantity' => $i,
            'quantity_delta' => $i,
            'stock_before' => 10,
            'stock_after' => 10 + $i,
            'date' => '2026-12-14',
        ]);
    }

    Carbon::setTestNow(Carbon::parse('2026-12-14 23:15:00'));

    $response = $this->getJson('/api/home/overview');
    $response->assertStatus(200);

    $data = $response->json();
    expect($data['system']['shift_key'])->toBe('shift_night');
    expect($data['recent_activity'])->toHaveCount(12);

    $timestamps = array_map(
        fn ($item) => strtotime($item['created_at']),
        $data['recent_activity']
    );
    $sorted = $timestamps;
    rsort($sorted);
    expect($timestamps)->toBe($sorted);
});
