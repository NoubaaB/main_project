<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\FiscalYearClosing;
use App\Models\Notification;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\RapportANouveau;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $accountantRole = Role::factory()->create([
        'name' => 'Comptable Saisie',
        'is_super_admin' => false,
        'permissions' => [
            'supplier_invoices.view',
            'supplier_invoices.create',
            'supplier_invoices.edit',
            'supplier_invoices.settlement',
            'client_invoices.view',
            'client_invoices.create',
            'client_invoices.edit',
            'client_invoices.settlement',
        ],
    ]);
    $this->accountant = User::factory()->create([
        'name' => 'Accountant User',
        'role_id' => $accountantRole->id,
        'is_active' => true,
    ]);

    $chefPermRole = Role::factory()->create([
        'name' => 'Finance Lead',
        'is_super_admin' => false,
        'permissions' => [
            'accounting.chef',
            'supplier_invoices.view',
            'client_invoices.view',
        ],
    ]);
    $this->chefPerm = User::factory()->create([
        'name' => 'Chef By Perm',
        'role_id' => $chefPermRole->id,
        'is_active' => true,
    ]);

    $chefNameRole = Role::factory()->create([
        'name' => 'Chef Comptable',
        'is_super_admin' => false,
        'permissions' => [
            'supplier_invoices.view',
        ],
    ]);
    $this->chefByName = User::factory()->create([
        'name' => 'Chef By Name',
        'role_id' => $chefNameRole->id,
        'is_active' => true,
    ]);

    $operatorRole = Role::factory()->create([
        'name' => 'Simple Operator',
        'is_super_admin' => false,
        'permissions' => ['charges.view'],
    ]);
    $this->operator = User::factory()->create([
        'name' => 'Operator User',
        'role_id' => $operatorRole->id,
        'is_active' => true,
    ]);

    $this->supplierA = Supplier::create(['name' => 'Pecherie Alpha']);
    $this->supplierB = Supplier::create(['name' => 'Armement Beta']);
    $this->clientA = Client::create(['name' => 'Client Atlantic']);
    $this->clientB = Client::create(['name' => 'Client Pacific']);

    Sanctum::actingAs($this->accountant);
});

test('computes per-partner automatic carry-forward accurately across open years without dropping unconfigured partners and notifies chef accounting on manual/automatic switch', function () {
    // 2024 invoices & payments
    SupplierInvoice::create([
        'date' => '2024-06-15',
        'supplier_id' => $this->supplierA->id,
        'tracking_numbers' => ['SUP-2024-A'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
    ]);
    SupplierInvoice::create([
        'date' => '2024-07-20',
        'supplier_id' => $this->supplierB->id,
        'tracking_numbers' => ['SUP-2024-B'],
        'type_invoice' => 'local',
        'total_weight' => 50,
        'total_price' => 500,
    ]);
    // 2025 additional invoice for Supplier A & B
    SupplierInvoice::create([
        'date' => '2025-03-10',
        'supplier_id' => $this->supplierA->id,
        'tracking_numbers' => ['SUP-2025-A'],
        'type_invoice' => 'local',
        'total_weight' => 20,
        'total_price' => 200,
    ]);
    SupplierPayment::create([
        'date' => '2025-04-01',
        'supplier_id' => $this->supplierB->id,
        'payment_type' => 'cash',
        'amount' => 100,
    ]);

    // Configure manual Rapport à Nouveau ONLY for Supplier A in 2025 (= 1500)
    RapportANouveau::create([
        'partner_type' => RapportANouveau::PARTNER_SUPPLIER,
        'partner_id' => $this->supplierA->id,
        'year' => 2025,
        'mode' => RapportANouveau::MODE_MANUAL,
        'auto_amount' => 1000,
        'manual_amount' => 1500,
        'effective_amount' => 1500,
        'label' => RapportANouveau::MANUAL_LABEL,
        'color' => RapportANouveau::MANUAL_COLOR,
        'configured_by' => $this->accountant->id,
        'configured_at' => now(),
    ]);

    // Check 2026 index:
    // - Supplier A auto = 1500 (2025 manual baseline) + 200 (2025 invoice) = 1700
    // - Supplier B auto MUST still include 2024 invoice 500 - 2025 payment 100 = 400!
    $idxRes = $this->getJson('/api/rapport-a-nouveau?partner_type=supplier&year=2026');
    $idxRes->assertOk();
    $items = collect($idxRes->json('items'))->keyBy('partner_id');

    expect((float) $items[$this->supplierA->id]['auto_amount'])->toBe(1700.0);
    expect((float) $items[$this->supplierB->id]['auto_amount'])->toBe(400.0);

    Notification::query()->delete();
    Event::fake([ModelChanged::class]);

    // Accountant sets Supplier B to MANUAL (950 MAD) in 2026
    $manualRes = $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'supplier',
        'partner_id' => $this->supplierB->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 950.25,
        'notes' => 'Agreed carry-forward after credit note reconciliation',
    ]);

    $manualRes->assertCreated();
    expect($manualRes->json('rapport.mode'))->toBe('manual');
    expect($manualRes->json('rapport.label'))->toBe('Manuel');
    expect($manualRes->json('rapport.color'))->toBe('#7B1FA2');
    expect((float) $manualRes->json('rapport.effective_amount'))->toBe(950.25);
    expect($manualRes->json('notified_chef_count'))->toBe(2); // chefPerm + chefByName (and possibly superadmin if created)

    // Chef Accounting users received DB Notifications; non-chef operator did NOT
    expect(Notification::where('user_id', $this->chefPerm->id)->where('type', 'RapportANouveau')->count())->toBe(1);
    expect(Notification::where('user_id', $this->chefByName->id)->where('type', 'RapportANouveau')->count())->toBe(1);
    expect(Notification::where('user_id', $this->operator->id)->where('type', 'RapportANouveau')->count())->toBe(0);
    expect(Notification::where('user_id', $this->accountant->id)->where('type', 'RapportANouveau')->count())->toBe(0);

    // Check WebSocket broadcast event targets accounting + supplier-invoices + each chef user channel
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) {
        if ($ev->model !== 'RapportANouveau' || $ev->action !== 'created') {
            return false;
        }
        $chNames = array_map(fn ($ch) => $ch->name, $ev->broadcastOn());
        return in_array('private-accounting', $chNames, true)
            && in_array('private-supplier-invoices', $chNames, true)
            && in_array('private-App.Models.User.' . $this->chefPerm->id, $chNames, true)
            && in_array('private-App.Models.User.' . $this->chefByName->id, $chNames, true)
            && ($ev->recordData['label'] ?? null) === 'Manuel'
            && ($ev->recordData['color'] ?? null) === '#7B1FA2';
    });

    // Check Settlement year-summary honors manual override & exposes label/color
    $sumRes = $this->getJson('/api/supplier_payments/year-summary?year=2026');
    $sumRes->assertOk();
    $summaryBySup = collect($sumRes->json('summary'))->keyBy('supplier_id');
    expect((float) $summaryBySup[$this->supplierB->id]['carry_forward'])->toBe(950.25);
    expect($summaryBySup[$this->supplierB->id]['rapport_mode'])->toBe('manual');
    expect($summaryBySup[$this->supplierB->id]['rapport_label'])->toBe('Manuel');
    expect($summaryBySup[$this->supplierB->id]['rapport_color'])->toBe('#7B1FA2');

    // Now Accountant switches Supplier B back to AUTOMATIC (passing stale opposite label/color like a client might)
    $ranId = $manualRes->json('rapport.id');
    $autoRes = $this->patchJson("/api/rapport-a-nouveau/{$ranId}/mode", [
        'mode' => 'automatic',
        'label' => 'Manuel',
        'color' => '#7B1FA2',
    ]);

    $autoRes->assertOk();
    expect($autoRes->json('rapport.mode'))->toBe('automatic');
    expect($autoRes->json('rapport.label'))->toBe('Automatique');
    expect($autoRes->json('rapport.color'))->toBe('#2E7D32');
    expect((float) $autoRes->json('rapport.effective_amount'))->toBe(400.0);
    expect($autoRes->json('mode_changed'))->toBeTrue();
    expect(Notification::where('user_id', $this->chefPerm->id)->where('type', 'RapportANouveau')->count())->toBe(2);
});

test('client rapport a nouveau feeds client settlement summary, fiscal year closing, recalculates automatic, and blocks closed fiscal years', function () {
    ClientInvoice::create([
        'date' => '2025-05-10',
        'client_id' => $this->clientA->id,
        'tracking_numbers' => ['CLI-2025-1'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 2500,
    ]);
    ClientPayment::create([
        'date' => '2025-06-01',
        'client_id' => $this->clientA->id,
        'payment_type' => 'transfer',
        'amount' => 1000,
    ]);

    // 2026 auto for clientA should be 1500
    $setManual = $this->postJson('/api/rapport-a-nouveau/set-mode', [
        'partner_type' => 'client',
        'partner_id' => $this->clientA->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 1800,
    ]);
    $setManual->assertOk();
    expect($setManual->json('rapport.label'))->toBe('Manuel');
    expect($setManual->json('rapport.color'))->toBe('#7B1FA2');
    expect((float) $setManual->json('rapport.auto_amount'))->toBe(1500.0);
    expect((float) $setManual->json('rapport.effective_amount'))->toBe(1800.0);

    // Client B was 0 until 2025 invoice added after initial calculation -> test recalculateAutomatic creates automatic row
    ClientInvoice::create([
        'date' => '2025-11-20',
        'client_id' => $this->clientB->id,
        'tracking_numbers' => ['CLI-2025-2'],
        'type_invoice' => 'local',
        'total_weight' => 40,
        'total_price' => 600,
    ]);

    $recalcRes = $this->postJson('/api/rapport-a-nouveau/recalculate', [
        'partner_type' => 'client',
        'year' => 2026,
    ]);
    $recalcRes->assertOk();
    expect($recalcRes->json('updated_count'))->toBe(1); // Only clientB created/updated, clientA manual preserved!

    $byClient = collect($recalcRes->json('data.items'))->keyBy('partner_id');
    expect($byClient[$this->clientA->id]['mode'])->toBe('manual');
    expect((float) $byClient[$this->clientA->id]['effective_amount'])->toBe(1800.0);
    expect($byClient[$this->clientB->id]['mode'])->toBe('automatic');
    expect($byClient[$this->clientB->id]['label'])->toBe('Automatique');
    expect($byClient[$this->clientB->id]['color'])->toBe('#2E7D32');
    expect((float) $byClient[$this->clientB->id]['effective_amount'])->toBe(600.0);

    // Client year-summary picks up BOTH manual (1800) and auto (600) carry-forwards
    $sumRes = $this->getJson('/api/client_payments/year-summary?year=2026');
    $sumRes->assertOk();
    $cliSum = collect($sumRes->json('summary'))->keyBy('client_id');
    expect((float) $cliSum[$this->clientA->id]['carry_forward'])->toBe(1800.0);
    expect((float) $cliSum[$this->clientB->id]['carry_forward'])->toBe(600.0);

    // Close 2026 client fiscal year -> Closing must carry forward 1800 & 600
    $closeRes = $this->postJson('/api/client_fiscal_year_closings', ['year' => 2026]);
    $closeRes->assertCreated();
    expect((float) $closeRes->json('closing.carried_forward'))->toBe(2400.0);

    // Closed year cannot be modified
    $blocked = $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'client',
        'partner_id' => $this->clientA->id,
        'year' => 2026,
        'mode' => 'automatic',
    ]);
    $blocked->assertStatus(422);

    // Reopen 2026 and test reset (destroy) on clientA reverts carry_forward back to auto 1500
    $closingId = $closeRes->json('closing.id');
    $this->putJson("/api/client_fiscal_year_closings/{$closingId}/reopen")->assertOk();

    $ranAId = $setManual->json('rapport.id');
    $this->deleteJson("/api/rapport-a-nouveau/{$ranAId}")->assertOk();

    $sumAfterDelete = collect($this->getJson('/api/client_payments/year-summary?year=2026')->json('summary'))->keyBy('client_id');
    expect((float) $sumAfterDelete[$this->clientA->id]['carry_forward'])->toBe(1500.0);
});

test('unauthorized operator gets 403 and supplier fiscal year closing honors manual override without self-notifying acting chef', function () {
    $seed = RapportANouveau::create([
        'partner_type' => RapportANouveau::PARTNER_SUPPLIER,
        'partner_id' => $this->supplierA->id,
        'year' => 2025,
        'mode' => RapportANouveau::MODE_AUTOMATIC,
        'auto_amount' => 100,
        'effective_amount' => 100,
        'label' => RapportANouveau::AUTOMATIC_LABEL,
        'color' => RapportANouveau::AUTOMATIC_COLOR,
    ]);

    // Unauthorized operator blocked across all endpoints
    Sanctum::actingAs($this->operator);
    $this->getJson('/api/rapport-a-nouveau?partner_type=supplier&year=2026')->assertStatus(403);
    $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'supplier',
        'partner_id' => $this->supplierA->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 200,
    ])->assertStatus(403);
    $this->postJson('/api/rapport-a-nouveau/set-mode', [
        'partner_type' => 'supplier',
        'partner_id' => $this->supplierA->id,
        'year' => 2026,
        'mode' => 'manual',
    ])->assertStatus(403);
    $this->patchJson("/api/rapport-a-nouveau/{$seed->id}/mode", ['mode' => 'manual'])->assertStatus(403);
    $this->postJson('/api/rapport-a-nouveau/recalculate', ['partner_type' => 'supplier', 'year' => 2026])->assertStatus(403);
    $this->deleteJson("/api/rapport-a-nouveau/{$seed->id}")->assertStatus(403);

    // Chef acting themselves notifies ONLY the other Chef user, preserves custom label/color for matching mode, and feeds supplier fiscal closing
    Sanctum::actingAs($this->chefPerm);
    Notification::query()->delete();

    $customRes = $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'supplier',
        'partner_id' => $this->supplierA->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 2250,
        'label' => 'Manuel Validé',
        'color' => '#D84315',
    ]);
    $customRes->assertCreated();
    expect($customRes->json('rapport.label'))->toBe('Manuel Validé');
    expect($customRes->json('rapport.color'))->toBe('#D84315');
    expect($customRes->json('notified_chef_count'))->toBe(1);
    expect(Notification::where('user_id', $this->chefPerm->id)->where('type', 'RapportANouveau')->count())->toBe(0);
    expect(Notification::where('user_id', $this->chefByName->id)->where('type', 'RapportANouveau')->count())->toBe(1);

    // Supplier FiscalYearClosing in 2026 carries forward 2250 (manual 2250 + 0 activity)
    $closingRes = $this->postJson('/api/fiscal_year_closings', ['year' => 2026]);
    $closingRes->assertCreated();
    expect((float) $closingRes->json('closing.carried_forward'))->toBe(2250.0);
});

test('rapport a nouveau resolves supplier_id null invoices via Charge DetailCharge and Production, honors total_ttc, and restores soft-deleted entries on recalculate', function () {
    $chargeCat = ChargeCategory::create(['name' => 'Cat RAN Test']);
    $detailCat = DetailChargeCategory::create([
        'name_fr' => 'Poisson RAN',
        'name_en' => 'Fish RAN',
        'name_es' => 'Pescado RAN',
        'article_type' => 'text',
        'charge_category_id' => $chargeCat->id,
    ]);
    $prodCat = ProductionCategory::create(['name' => 'Prod RAN Test']);

    // 2025 invoice with supplier_id = null -> Charge -> DetailCharge -> supplierA, with TVA (total_ttc = 1200 > total_price = 1000)
    $invCharge = SupplierInvoice::create([
        'date' => '2025-04-10',
        'supplier_id' => null,
        'tracking_numbers' => ['RAN-CHG-2025'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
        'total_ttc' => 1200,
    ]);
    $charge = Charge::create([
        'date' => '2025-04-09',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => null,
        'total_weight' => 100,
        'total_price' => 1000,
        'allow_invoice' => true,
        'invoice_id' => $invCharge->id,
    ]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $detailCat->id,
        'article_description' => 'Anchois',
        'weight' => 100,
        'unit_price' => 10,
        'total_price' => 1000,
        'supplier_id' => $this->supplierA->id,
    ]);

    // 2026 invoice with supplier_id = null -> Production -> supplierB
    $invProd = SupplierInvoice::create([
        'date' => '2026-02-15',
        'supplier_id' => null,
        'tracking_numbers' => ['RAN-PRD-2026'],
        'type_invoice' => 'local',
        'total_weight' => 80,
        'total_price' => 800,
        'total_ttc' => 880,
    ]);
    Production::create([
        'date' => '2026-02-14',
        'production_category_id' => $prodCat->id,
        'supplier_id' => $this->supplierB->id,
        'total_weight' => 80,
        'total_price' => 800,
        'allow_invoice' => true,
        'supplier_invoice_id' => $invProd->id,
    ]);

    // Create and then soft-delete a 2026 RapportANouveau row for supplierA
    $created = $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'supplier',
        'partner_id' => $this->supplierA->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 999,
    ]);
    $created->assertCreated();
    $this->deleteJson('/api/rapport-a-nouveau/' . $created->json('rapport.id'))->assertOk();

    // Recalculate automatic must restore the soft-deleted row without unique constraint error and compute total_ttc = 1200
    $recalc = $this->postJson('/api/rapport-a-nouveau/recalculate', [
        'partner_type' => 'supplier',
        'year' => 2026,
    ]);
    $recalc->assertOk();
    expect($recalc->json('updated_count'))->toBe(1);

    $items = collect($recalc->json('data.items'))->keyBy('partner_id');
    expect($items[$this->supplierA->id]['mode'])->toBe('automatic');
    expect((float) $items[$this->supplierA->id]['auto_amount'])->toBe(1200.0);
    expect((float) $items[$this->supplierA->id]['effective_amount'])->toBe(1200.0);
    expect((float) $items[$this->supplierB->id]['year_invoices'])->toBe(880.0);
});
