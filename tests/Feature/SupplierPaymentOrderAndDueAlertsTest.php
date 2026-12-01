<?php

use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\CompanySetting;
use App\Models\FiscalYearClosing;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentOrder;
use App\Models\User;
use App\Services\InvoiceSettlementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = $this->createAdminUser();
    Sanctum::actingAs($this->user);
});

test('supplier and client store/update persist RIB banking & payment delay and sync unsettled invoice due dates', function () {
    $supRes = $this->postJson('/api/suppliers', [
        'name' => 'Atlantic Pêche SARL',
        'ice' => '001122334455667',
        'bank_name' => 'Attijariwafa Bank',
        'bank_agency' => 'Dakhla Centre',
        'bank_account_holder' => 'Atlantic Peche SARL',
        'rib' => '007780000123456789012345',
        'iban' => 'MA64007780000123456789012345',
        'swift_code' => 'BCMAMAMC',
        'payment_delay_days' => 30,
    ]);
    $supRes->assertStatus(201);
    $supplier = Supplier::findOrFail($supRes->json('supplier.id'));
    expect($supplier->rib)->toBe('007780000123456789012345');
    expect($supplier->payment_delay_days)->toBe(30);

    // Unsettled invoice created with 30d delay
    $unsettledInv = SupplierInvoice::create([
        'date' => '2026-10-01',
        'due_date' => '2026-10-31',
        'payment_delay_days' => 30,
        'tracking_numbers' => ['26-0001'],
        'supplier_id' => $supplier->id,
        'total_price' => 10000,
        'total_ttc' => 10000,
    ]);

    // Settled invoice (should NOT change when partner delay changes)
    $settledInv = SupplierInvoice::create([
        'date' => '2026-09-01',
        'due_date' => '2026-10-01',
        'payment_delay_days' => 30,
        'tracking_numbers' => ['26-0000'],
        'supplier_id' => $supplier->id,
        'total_price' => 5000,
        'total_ttc' => 5000,
    ]);
    SupplierPayment::create([
        'date' => '2026-09-10',
        'supplier_id' => $supplier->id,
        'supplier_invoice_id' => $settledInv->id,
        'payment_type' => 'bank_transfer',
        'amount' => 5000,
    ]);

    // Update supplier delay to 45 days
    $updRes = $this->putJson("/api/suppliers/{$supplier->id}", [
        'name' => 'Atlantic Pêche SARL',
        'rib' => '007780000123456789012345',
        'payment_delay_days' => 45,
    ]);
    $updRes->assertStatus(200);

    $unsettledInv->refresh();
    $settledInv->refresh();
    expect($unsettledInv->payment_delay_days)->toBe(45);
    expect($unsettledInv->due_date->toDateString())->toBe('2026-11-15');
    expect($settledInv->payment_delay_days)->toBe(30);
    expect($settledInv->due_date->toDateString())->toBe('2026-10-01');

    // Client create + update with 0 days (Immediate)
    $cliRes = $this->postJson('/api/clients', [
        'name' => 'Iberia Seafood SL',
        'bank_name' => 'Bank of Africa',
        'bank_agency' => 'Casablanca Port',
        'bank_account_holder' => 'Iberia Seafood SL',
        'rib' => '011780000099887766554433',
        'iban' => 'MA64011780000099887766554433',
        'swift_code' => 'BMCEMAMC',
        'payment_delay_days' => 0,
    ]);
    $cliRes->assertStatus(201);
    expect($cliRes->json('client.payment_delay_days'))->toBe(0);
    expect($cliRes->json('client.bank_agency'))->toBe('Casablanca Port');
});

test('company settings updates and enriches bank_agency and iban', function () {
    $res = $this->putJson('/api/company-settings', [
        'company_name' => 'Jupiter Seafood SARL',
        'bank_name' => 'Banque Populaire',
        'bank_agency' => 'Agence Dakhla Centre',
        'bank_account_number' => '190780211114567890123456',
        'iban' => 'MA64190780211114567890123456',
        'swift_code' => 'BCPOMAMC',
    ]);
    $res->assertStatus(200);
    expect($res->json('settings.bank_agency'))->toBe('Agence Dakhla Centre');
    expect($res->json('settings.iban'))->toBe('MA64190780211114567890123456');

    $getRes = $this->getJson('/api/company-settings');
    $getRes->assertStatus(200);
    expect($getRes->json('settings.bank_agency'))->toBe('Agence Dakhla Centre');
    expect($getRes->json('settings.iban'))->toBe('MA64190780211114567890123456');
});

test('invoice settlement service computes all statuses, zero-delay, partial, lifetime balance, and GraphQL fields', function () {
    $today = Carbon::today();

    // Supplier A: 30-day delay, partial/overdue/due_today/upcoming checks
    $supA = Supplier::create([
        'name' => 'Supplier Status A',
        'bank_name' => 'CIH Bank',
        'rib' => '230780000111222333444555',
        'payment_delay_days' => 30,
    ]);

    // 1. Overdue invoice (issued 40 days ago, delay 30 => due 10 days ago)
    $invOverdue = SupplierInvoice::create([
        'date' => $today->copy()->subDays(40)->toDateString(),
        'tracking_numbers' => ['INV-OVERDUE'],
        'supplier_id' => $supA->id,
        'total_price' => 10000,
        'total_ttc' => 12000,
    ]);

    // 2. Due today invoice (issued 30 days ago, delay 30 => due today)
    $invDueToday = SupplierInvoice::create([
        'date' => $today->copy()->subDays(30)->toDateString(),
        'tracking_numbers' => ['INV-TODAY'],
        'supplier_id' => $supA->id,
        'total_price' => 8000,
        'total_ttc' => 8000,
    ]);

    // 3. Partial + upcoming invoice (due in 10 days, 3000 paid of 10000)
    $invPartial = SupplierInvoice::create([
        'date' => $today->copy()->subDays(20)->toDateString(),
        'tracking_numbers' => ['INV-PARTIAL'],
        'supplier_id' => $supA->id,
        'total_price' => 10000,
        'total_ttc' => 10000,
    ]);
    SupplierPayment::create([
        'date' => $today->toDateString(),
        'supplier_id' => $supA->id,
        'supplier_invoice_id' => $invPartial->id,
        'payment_type' => 'cash',
        'amount' => 3000,
    ]);

    // 4. Upcoming unpaid invoice (due in 25 days)
    $invUpcoming = SupplierInvoice::create([
        'date' => $today->copy()->subDays(5)->toDateString(),
        'tracking_numbers' => ['INV-UPCOMING'],
        'supplier_id' => $supA->id,
        'total_price' => 5000,
        'total_ttc' => 5000,
    ]);

    // 5. Supplier B with NO delay
    $supNoDelay = Supplier::create(['name' => 'Supplier No Delay']);
    $invNoDelay = SupplierInvoice::create([
        'date' => $today->toDateString(),
        'tracking_numbers' => ['INV-NODELAY'],
        'supplier_id' => $supNoDelay->id,
        'total_price' => 4000,
        'total_ttc' => 4000,
    ]);

    // 6. Supplier C with 0-day immediate delay, settled via unlinked lump-sum payment (net lifetime balance <= 0)
    $supLifetime = Supplier::create(['name' => 'Supplier Lifetime Settled', 'payment_delay_days' => 0]);
    $invLifetime = SupplierInvoice::create([
        'date' => $today->copy()->subDays(5)->toDateString(),
        'tracking_numbers' => ['INV-LIFETIME'],
        'supplier_id' => $supLifetime->id,
        'total_price' => 6000,
        'total_ttc' => 6000,
    ]);
    SupplierPayment::create([
        'date' => $today->toDateString(),
        'supplier_id' => $supLifetime->id,
        'supplier_invoice_id' => null,
        'payment_type' => 'bank_transfer',
        'amount' => 6000,
    ]);

    $service = app(InvoiceSettlementService::class);
    $all = SupplierInvoice::with('supplier')->get();
    $service->enrichSupplierInvoices($all);
    $byId = $all->keyBy('id');

    expect($byId[$invOverdue->id]->settlement_status)->toBe('overdue');
    expect($byId[$invOverdue->id]->days_overdue)->toBe(10);
    expect((float) $byId[$invOverdue->id]->effective_total_amount)->toBe(12000.0);
    expect((float) $byId[$invOverdue->id]->remaining_amount)->toBe(12000.0);

    expect($byId[$invDueToday->id]->settlement_status)->toBe('due_today');
    expect($byId[$invDueToday->id]->days_overdue)->toBe(0);
    expect($byId[$invDueToday->id]->days_until_due)->toBe(0);

    expect($byId[$invPartial->id]->settlement_status)->toBe('partial');
    expect((float) $byId[$invPartial->id]->paid_amount)->toBe(3000.0);
    expect((float) $byId[$invPartial->id]->remaining_amount)->toBe(7000.0);

    expect($byId[$invUpcoming->id]->settlement_status)->toBe('upcoming');
    expect($byId[$invUpcoming->id]->days_until_due)->toBe(25);

    expect($byId[$invNoDelay->id]->settlement_status)->toBe('no_delay');
    expect($byId[$invNoDelay->id]->effective_due_date)->toBeNull();

    expect($byId[$invLifetime->id]->settlement_status)->toBe('settled');
    expect($byId[$invLifetime->id]->effective_payment_delay_days)->toBe(0);
    expect((float) $byId[$invLifetime->id]->remaining_amount)->toBe(0.0);

    // GraphQL returns all partner RIB & settlement fields cleanly
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => 'query {
            supplierInvoices {
                id
                effective_due_date
                effective_payment_delay_days
                effective_total_amount
                paid_amount
                remaining_amount
                settlement_status
                days_overdue
                days_until_due
                payment_orders_count
                supplier { id name rib bank_name payment_delay_days }
            }
            clientInvoices {
                id
                settlement_status
                payment_orders_count
                client { id name rib payment_delay_days }
            }
        }',
    ]);
    $gqlRes->assertStatus(200);
    expect($gqlRes->json('errors'))->toBeNull();
    expect(count($gqlRes->json('data.supplierInvoices')))->toBe(6);
});

test('supplier payment order CRUD, batch grouping, print counter, status execution + supplier payment creation & permission guards', function () {
    $today = Carbon::today()->toDateString();

    CompanySetting::setValue('company_name', 'Villamar Seafood SA');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('bank_name', 'Banque Populaire');
    CompanySetting::setValue('bank_agency', 'Dakhla Port');
    CompanySetting::setValue('bank_account_number', '190780000000000000000001');
    CompanySetting::setValue('iban', 'MA64190780000000000000000001');
    CompanySetting::setValue('swift_code', 'BCPOMAMC');

    $sup1 = Supplier::create([
        'name' => 'Fournisseur Un',
        'ice' => '001001001',
        'bank_name' => 'Attijariwafa Bank',
        'bank_agency' => 'Dakhla',
        'rib' => '007780000111111111111111',
        'payment_delay_days' => 30,
    ]);
    $sup2 = Supplier::create([
        'name' => 'Fournisseur Deux',
        'ice' => '002002002',
        'bank_name' => 'BMCE',
        'rib' => '011780000222222222222222',
        'payment_delay_days' => 15,
    ]);

    $inv1 = SupplierInvoice::create([
        'date' => $today,
        'tracking_numbers' => ['26-0101'],
        'supplier_id' => $sup1->id,
        'total_price' => 15000,
        'total_ttc' => 15000,
    ]);
    $inv2 = SupplierInvoice::create([
        'date' => $today,
        'tracking_numbers' => ['26-0102'],
        'supplier_id' => $sup1->id,
        'total_price' => 5000,
        'total_ttc' => 5000,
    ]);
    $inv3 = SupplierInvoice::create([
        'date' => $today,
        'tracking_numbers' => ['26-0103'],
        'supplier_id' => $sup2->id,
        'total_price' => 9000,
        'total_ttc' => 9000,
    ]);

    // 1. Next number
    $nextRes = $this->getJson('/api/supplier-payment-orders/next-number?date=' . $today);
    $nextRes->assertStatus(200);
    $year = substr($today, 0, 4);
    expect($nextRes->json('next_order_number'))->toBe("OP-{$year}-0001");

    // 2. Store single order with 2 invoices of sup1
    $storeRes = $this->postJson('/api/supplier-payment-orders', [
        'date' => $today,
        'supplier_id' => $sup1->id,
        'payment_method' => 'virement_bancaire',
        'currency' => 'MAD',
        'charge_bearer' => 'SHA',
        'invoices' => [
            ['supplier_invoice_id' => $inv1->id, 'allocated_amount' => 15000],
            ['supplier_invoice_id' => $inv2->id, 'allocated_amount' => 5000],
        ],
    ]);
    $storeRes->assertStatus(201);
    $order = $storeRes->json('payment_order');
    expect($order['order_number'])->toBe("OP-{$year}-0001");
    expect((float) $order['total_amount'])->toBe(20000.0);
    expect($order['payer_bank_agency'])->toBe('Dakhla Port');
    expect($order['payer_iban'])->toBe('MA64190780000000000000000001');
    expect($order['beneficiary_rib'])->toBe('007780000111111111111111');
    expect(count($order['invoice_items']))->toBe(2);

    // 3. Batch store spanning sup1 + sup2 creates 2 separate orders
    $batchRes = $this->postJson('/api/supplier-payment-orders/batch', [
        'date' => $today,
        'invoice_ids' => [$inv1->id, $inv3->id],
    ]);
    $batchRes->assertStatus(201);
    expect($batchRes->json('count'))->toBe(2);

    // 4. byIds & print counter & update
    $byIdsRes = $this->getJson('/api/supplier-payment-orders/by-ids?ids=' . $order['id']);
    $byIdsRes->assertStatus(200);
    expect(count($byIdsRes->json('payment_orders')))->toBe(1);

    $updOrderRes = $this->putJson("/api/supplier-payment-orders/{$order['id']}", [
        'date' => $today,
        'notes' => 'Urgent bank wire updated',
    ]);
    $updOrderRes->assertStatus(200);
    expect($updOrderRes->json('payment_order.notes'))->toBe('Urgent bank wire updated');

    $printRes = $this->postJson("/api/supplier-payment-orders/{$order['id']}/increment-print-counter");
    $printRes->assertStatus(200);
    expect($printRes->json('print_counter'))->toBe(1);

    // 5. Update status to executed WITH record_supplier_payment=true creates SupplierPayment per invoice
    $statusRes = $this->patchJson("/api/supplier-payment-orders/{$order['id']}/status", [
        'status' => 'executed',
        'execution_date' => $today,
        'record_supplier_payment' => true,
    ]);
    $statusRes->assertStatus(200);
    expect($statusRes->json('payment_order.status'))->toBe('executed');
    expect(count($statusRes->json('created_payments')))->toBe(2);
    expect(SupplierPayment::where('reference', $order['order_number'])->count())->toBe(2);

    // Enriching inv1 & inv2 now shows settled + payment_orders_count >= 1
    $inv1Fresh = SupplierInvoice::with('supplier')->find($inv1->id);
    app(InvoiceSettlementService::class)->enrichSupplierInvoice($inv1Fresh);
    expect($inv1Fresh->settlement_status)->toBe('settled');
    expect($inv1Fresh->payment_orders_count)->toBe(2);

    // 6. Permission enforcement:
    // 6a. User without supplier_invoices.* gets 403 on all payment order endpoints
    $limitedRole = Role::create([
        'name' => 'Warehouse Viewer Only',
        'is_super_admin' => false,
        'permissions' => ['warehouses.view'],
    ]);
    $limitedUser = User::factory()->create([
        'role_id' => $limitedRole->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($limitedUser);

    $this->getJson('/api/supplier-payment-orders')->assertStatus(403);
    $this->postJson('/api/supplier-payment-orders', ['date' => $today, 'invoice_ids' => [$inv1->id]])->assertStatus(403);

    // 6b. .view-only user can read/print but gets 403 on create, batch, update, status, and delete
    $viewOnlyRole = Role::create([
        'name' => 'Supplier Invoice View Only',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view'],
    ]);
    $viewOnlyUser = User::factory()->create([
        'role_id' => $viewOnlyRole->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($viewOnlyUser);

    $this->getJson('/api/supplier-payment-orders')->assertStatus(200);
    $this->getJson('/api/supplier-payment-orders/next-number')->assertStatus(200);
    $this->postJson('/api/supplier-payment-orders', ['date' => $today, 'invoice_ids' => [$inv1->id]])->assertStatus(403);
    $this->postJson('/api/supplier-payment-orders/batch', ['date' => $today, 'invoice_ids' => [$inv1->id]])->assertStatus(403);
    $this->putJson("/api/supplier-payment-orders/{$order['id']}", ['date' => $today, 'notes' => 'Denied'])->assertStatus(403);
    $this->patchJson("/api/supplier-payment-orders/{$order['id']}/status", ['status' => 'sent_to_bank'])->assertStatus(403);
    $this->deleteJson('/api/supplier-payment-orders', ['ids' => [$order['id']]])->assertStatus(403);

    // 6c. .settlement user can create, batch, update, and transition status (but not delete without .delete)
    $settlementRole = Role::create([
        'name' => 'Supplier Settlement Clerk',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view', 'supplier_invoices.settlement'],
    ]);
    $settlementUser = User::factory()->create([
        'role_id' => $settlementRole->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($settlementUser);

    $settlementCreate = $this->postJson('/api/supplier-payment-orders', [
        'date' => $today,
        'supplier_id' => $sup1->id,
        'invoices' => [['supplier_invoice_id' => $inv2->id, 'allocated_amount' => 1000]],
    ]);
    $settlementCreate->assertStatus(201);
    $settlementOrderId = $settlementCreate->json('payment_order.id');
    $this->putJson("/api/supplier-payment-orders/{$settlementOrderId}", ['date' => $today, 'notes' => 'Settlement updated'])->assertStatus(200);
    $this->postJson("/api/supplier-payment-orders/{$settlementOrderId}/status", ['status' => 'sent_to_bank'])->assertStatus(200);
    $this->deleteJson('/api/supplier-payment-orders', ['ids' => [$settlementOrderId]])->assertStatus(403);

    // 6d. .create user can create & edit/status payment orders; .edit-only user can edit/status but gets 403 on create
    $createRole = Role::create([
        'name' => 'Supplier Invoice Creator',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view', 'supplier_invoices.create'],
    ]);
    $createUser = User::factory()->create([
        'role_id' => $createRole->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($createUser);
    $this->postJson('/api/supplier-payment-orders/batch', ['date' => $today, 'invoice_ids' => [$inv3->id]])->assertStatus(201);
    $this->putJson("/api/supplier-payment-orders/{$settlementOrderId}", ['date' => $today, 'notes' => 'Creator updated'])->assertStatus(200);
    $this->patchJson("/api/supplier-payment-orders/{$settlementOrderId}/status", ['status' => 'issued'])->assertStatus(200);

    $editRole = Role::create([
        'name' => 'Supplier Invoice Editor',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view', 'supplier_invoices.edit'],
    ]);
    $editUser = User::factory()->create([
        'role_id' => $editRole->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($editUser);
    $this->postJson('/api/supplier-payment-orders', ['date' => $today, 'invoice_ids' => [$inv1->id]])->assertStatus(403);
    $this->putJson("/api/supplier-payment-orders/{$settlementOrderId}", ['date' => $today, 'notes' => 'Editor updated'])->assertStatus(200);
    $this->patchJson("/api/supplier-payment-orders/{$settlementOrderId}/status", ['status' => 'sent_to_bank'])->assertStatus(200);

    // Restore admin & test delete
    Sanctum::actingAs($this->user);
    $delRes = $this->deleteJson('/api/supplier-payment-orders', ['ids' => [$order['id']]]);
    $delRes->assertStatus(200);
    expect(SupplierPaymentOrder::find($order['id']))->toBeNull();
});

test('due invoice alerts respect role permissions, deduplicate notifications same day, and auto-resolve when settled', function () {
    $today = Carbon::today();

    $sup = Supplier::create(['name' => 'Due Supplier', 'rib' => '007780000000000000000999', 'payment_delay_days' => 10]);
    $cli = Client::create(['name' => 'Due Client', 'rib' => '011780000000000000000888', 'payment_delay_days' => 10]);

    $supInv = SupplierInvoice::create([
        'date' => $today->copy()->subDays(15)->toDateString(),
        'tracking_numbers' => ['SUP-DUE-1'],
        'supplier_id' => $sup->id,
        'total_price' => 4500,
        'total_ttc' => 4500,
    ]);
    $cliInv = ClientInvoice::create([
        'date' => $today->copy()->subDays(10)->toDateString(),
        'tracking_numbers' => ['CLI-DUE-1'],
        'client_id' => $cli->id,
        'total_price' => 7200,
        'total_ttc' => 7200,
    ]);

    // Admin sees both
    $alertsRes = $this->getJson('/api/invoices/due-alerts');
    $alertsRes->assertStatus(200);
    expect($alertsRes->json('summary.total_count'))->toBe(2);
    expect($alertsRes->json('summary.supplier_overdue_count'))->toBe(1);
    expect($alertsRes->json('summary.client_due_today_count'))->toBe(1);
    expect((float) $alertsRes->json('summary.supplier_total_remaining'))->toBe(4500.0);
    expect((float) $alertsRes->json('summary.client_total_remaining'))->toBe(7200.0);

    // User with only supplier_invoices.view sees only supplier invoice
    $supOnlyRole = Role::create([
        'name' => 'Supplier Clerk',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view'],
    ]);
    $supClerk = User::factory()->create(['role_id' => $supOnlyRole->id, 'is_active' => true]);
    Sanctum::actingAs($supClerk);

    $clerkAlerts = $this->getJson('/api/invoices/due-alerts');
    $clerkAlerts->assertStatus(200);
    expect($clerkAlerts->json('summary.total_count'))->toBe(1);
    expect($clerkAlerts->json('summary.supplier_count'))->toBe(1);
    expect($clerkAlerts->json('summary.client_count'))->toBe(0);

    // Sync due notifications twice on the same day -> never duplicates unread rows
    Sanctum::actingAs($this->user);
    $checkRes = $this->postJson('/api/invoices/check-due-alerts');
    $checkRes->assertStatus(200);
    expect($checkRes->json('created_count'))->toBeGreaterThanOrEqual(2);
    expect($checkRes->json('notifications_created'))->toBe($checkRes->json('created_count'));
    $this->artisan('invoices:check-due-settlements --no-broadcast')->assertExitCode(0);

    $adminSupNotifs = Notification::where('user_id', $this->user->id)
        ->where('type', 'SupplierInvoiceDue')
        ->where('record_id', $supInv->id)
        ->whereNull('read_at')
        ->count();
    $clerkCliNotifs = Notification::where('user_id', $supClerk->id)
        ->where('type', 'ClientInvoiceDue')
        ->count();

    expect($adminSupNotifs)->toBe(1);
    expect($clerkCliNotifs)->toBe(0);

    // Paying supplier invoice via API marks SupplierInvoiceDue notifications as read
    $this->postJson('/api/supplier_payments', [
        'date' => $today->toDateString(),
        'supplier_id' => $sup->id,
        'supplier_invoice_id' => $supInv->id,
        'payment_type' => 'bank_transfer',
        'amount' => 4500,
    ])->assertStatus(201);

    $unreadAfterPay = Notification::where('type', 'SupplierInvoiceDue')
        ->where('record_id', $supInv->id)
        ->whereNull('read_at')
        ->count();
    expect($unreadAfterPay)->toBe(0);
});

test('BroadcastsModelChanges clears both default and file auth_bootstrap_data caches', function () {
    $tmpCacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'jupiter_test_file_cache_' . uniqid();
    @mkdir($tmpCacheDir, 0777, true);
    config()->set('cache.stores.file.path', $tmpCacheDir);
    Cache::forgetDriver('file');

    Cache::put('auth_bootstrap_data', ['suppliers' => []], 300);
    Cache::store('file')->put('auth_bootstrap_data', ['suppliers' => []], 300);

    expect(Cache::get('auth_bootstrap_data'))->not->toBeNull();
    expect(Cache::store('file')->get('auth_bootstrap_data'))->not->toBeNull();

    $this->postJson('/api/suppliers', ['name' => 'Cache Buster Supplier'])->assertStatus(201);

    expect(Cache::get('auth_bootstrap_data'))->toBeNull();
    expect(Cache::store('file')->get('auth_bootstrap_data'))->toBeNull();

    \Illuminate\Support\Facades\File::deleteDirectory($tmpCacheDir);
});

test('bulk payment order status update transitions multiple orders atomically with settlements, fiscal-year guard, and RBAC', function () {
    $today = Carbon::today()->toDateString();
    $closedYear = Carbon::today()->subYear()->year;
    $closedDate = Carbon::createFromDate($closedYear, 6, 15)->toDateString();

    $supA = Supplier::create(['name' => 'Bulk Sup A', 'rib' => '007780000000000000000101', 'payment_delay_days' => 30]);
    $supB = Supplier::create(['name' => 'Bulk Sup B', 'rib' => '007780000000000000000202', 'payment_delay_days' => 30]);

    $invA = SupplierInvoice::create([
        'date' => $today,
        'supplier_id' => $supA->id,
        'tracking_numbers' => ['FINV-BULK-A'],
        'total_price' => 4200,
    ]);
    $invB = SupplierInvoice::create([
        'date' => $closedDate,
        'supplier_id' => $supB->id,
        'tracking_numbers' => ['FINV-BULK-B'],
        'total_price' => 3100,
    ]);

    $ordA = $this->postJson('/api/supplier-payment-orders', [
        'date' => $today,
        'supplier_id' => $supA->id,
        'status' => 'draft',
        'invoices' => [['supplier_invoice_id' => $invA->id, 'allocated_amount' => 4200]],
    ])->assertStatus(201)->json('payment_order');

    $ordB = $this->postJson('/api/supplier-payment-orders', [
        'date' => $closedDate,
        'supplier_id' => $supB->id,
        'status' => 'issued',
        'invoices' => [['supplier_invoice_id' => $invB->id, 'allocated_amount' => 3100]],
    ])->assertStatus(201)->json('payment_order');

    // Validation checks
    $this->postJson('/api/supplier-payment-orders/bulk-status', ['ids' => [], 'status' => 'issued'])->assertStatus(422);
    $this->postJson('/api/supplier-payment-orders/bulk-status', ['ids' => [$ordA['id']], 'status' => 'invalid_state'])->assertStatus(422);

    // 1. Bulk transition both orders to sent_to_bank
    $resBank = $this->postJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id'], $ordB['id']],
        'status' => 'sent_to_bank',
    ])->assertStatus(200);

    expect($resBank->json('count'))->toBe(2);
    expect($resBank->json('status'))->toBe('sent_to_bank');
    expect(collect($resBank->json('payment_orders'))->pluck('status')->all())->toBe(['sent_to_bank', 'sent_to_bank']);
    expect(SupplierPaymentOrder::find($ordA['id'])->status)->toBe('sent_to_bank');
    expect(SupplierPaymentOrder::find($ordB['id'])->status)->toBe('sent_to_bank');

    // 2. Closed fiscal year blocks bulk executed + record_supplier_payment atomically (0 orders updated, 0 payments created)
    $closing = FiscalYearClosing::create([
        'year' => $closedYear,
        'closing_date' => "{$closedYear}-12-31",
        'is_closed' => true,
    ]);

    $this->postJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id'], $ordB['id']],
        'status' => 'executed',
        'record_supplier_payment' => true,
    ])->assertStatus(403);

    expect(SupplierPaymentOrder::find($ordA['id'])->status)->toBe('sent_to_bank');
    expect(SupplierPaymentOrder::find($ordB['id'])->status)->toBe('sent_to_bank');
    expect(SupplierPayment::whereIn('reference', [$ordA['order_number'], $ordB['order_number']])->count())->toBe(0);

    // Reopen closed year and execute bulk status with settlement recording
    $closing->update(['is_closed' => false]);

    $resExec = $this->patchJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id'], $ordB['id']],
        'status' => 'executed',
        'record_supplier_payment' => true,
    ])->assertStatus(200);

    expect($resExec->json('count'))->toBe(2);
    expect(count($resExec->json('created_payments')))->toBe(2);
    expect(SupplierPaymentOrder::find($ordA['id'])->status)->toBe('executed');
    expect(SupplierPaymentOrder::find($ordB['id'])->status)->toBe('executed');
    expect(SupplierPaymentOrder::find($ordA['id'])->execution_date)->not->toBeNull();
    expect(SupplierPayment::whereIn('reference', [$ordA['order_number'], $ordB['order_number']])->count())->toBe(2);

    // Idempotent if executed again -> does not duplicate SupplierPayment rows
    $resExecAgain = $this->postJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id'], $ordB['id']],
        'status' => 'executed',
        'record_supplier_payment' => true,
    ])->assertStatus(200);
    expect(count($resExecAgain->json('created_payments')))->toBe(0);
    expect(SupplierPayment::whereIn('reference', [$ordA['order_number'], $ordB['order_number']])->count())->toBe(2);

    // 3. RBAC check: view-only gets 403, edit role gets 200
    $viewRole = Role::create([
        'name' => 'Bulk Status Viewer Only',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view'],
    ]);
    $viewUser = User::factory()->create(['role_id' => $viewRole->id, 'is_active' => true]);
    Sanctum::actingAs($viewUser);

    $this->postJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id']],
        'status' => 'issued',
    ])->assertStatus(403);

    $editRole = Role::create([
        'name' => 'Bulk Status Editor',
        'is_super_admin' => false,
        'permissions' => ['supplier_invoices.view', 'supplier_invoices.edit'],
    ]);
    $editUser = User::factory()->create(['role_id' => $editRole->id, 'is_active' => true]);
    Sanctum::actingAs($editUser);

    $this->patchJson('/api/supplier-payment-orders/bulk-status', [
        'ids' => [$ordA['id'], $ordB['id']],
        'status' => 'issued',
    ])->assertStatus(200);
    expect(SupplierPaymentOrder::find($ordA['id'])->status)->toBe('issued');
    expect(SupplierPaymentOrder::find($ordB['id'])->status)->toBe('issued');
});
