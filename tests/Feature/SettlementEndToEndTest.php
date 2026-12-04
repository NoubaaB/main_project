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
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\RapportANouveau;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = $this->createAdminUser();
    Sanctum::actingAs($this->admin);
});

test('reproduces and prevents undefined suppliers relationship error across balance, year-summary, rapport-a-nouveau, and fiscal closing for direct and charge/detailCharge/production-linked invoices', function () {
    $supplierDirect = Supplier::create(['name' => 'Fournisseur Direct Alpha']);
    $supplierViaChargeDetail = Supplier::create(['name' => 'Fournisseur DetailCharge Beta']);
    $supplierViaProduction = Supplier::create(['name' => 'Fournisseur Production Gamma']);

    $chargeCategory = ChargeCategory::create(['name' => 'Achats Poisson Frais']);
    $detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'Poisson Frais',
        'name_en' => 'Fresh Fish',
        'name_es' => 'Pescado Fresco',
        'article_type' => 'text',
        'charge_category_id' => $chargeCategory->id,
    ]);
    $productionCategory = ProductionCategory::create(['name' => 'Production Congelation']);

    // 2025 invoices (triggers RapportANouveauService::computeSupplierAutoAmountMap for < 2026)
    // 1) Direct supplier_id invoice in 2025
    SupplierInvoice::create([
        'date' => '2025-05-10',
        'supplier_id' => $supplierDirect->id,
        'tracking_numbers' => ['SUP-2025-DIR'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
    ]);

    // 2) supplier_id = null linked via Charge (supplier_id = null) -> DetailCharge (supplier_id = Beta) in 2025
    $inv2025Charge = SupplierInvoice::create([
        'date' => '2025-06-15',
        'supplier_id' => null,
        'tracking_numbers' => ['SUP-2025-CHG'],
        'type_invoice' => 'local',
        'total_weight' => 200,
        'total_price' => 2400,
    ]);
    $charge2025 = Charge::create([
        'date' => '2025-06-10',
        'charge_category_id' => $chargeCategory->id,
        'supplier_id' => null,
        'total_weight' => 200,
        'total_price' => 2400,
        'allow_invoice' => true,
        'invoice_id' => $inv2025Charge->id,
    ]);
    DetailCharge::create([
        'charge_id' => $charge2025->id,
        'detail_charge_category_id' => $detailChargeCategory->id,
        'article_description' => 'Sardine Fraiche',
        'weight' => 200,
        'unit_price' => 12,
        'total_price' => 2400,
        'supplier_id' => $supplierViaChargeDetail->id,
    ]);

    // 3) supplier_id = null linked via Production (supplier_id = Gamma) in 2025
    $inv2025Prod = SupplierInvoice::create([
        'date' => '2025-08-20',
        'supplier_id' => null,
        'tracking_numbers' => ['SUP-2025-PRD'],
        'type_invoice' => 'local',
        'total_weight' => 150,
        'total_price' => 1500,
    ]);
    Production::create([
        'date' => '2025-08-18',
        'production_category_id' => $productionCategory->id,
        'supplier_id' => $supplierViaProduction->id,
        'total_weight' => 150,
        'total_price' => 1500,
        'allow_invoice' => true,
        'supplier_invoice_id' => $inv2025Prod->id,
    ]);

    // 2026 invoices (triggers year 2026 balance, year-summary, rapport-a-nouveau, and closing)
    // 1) Direct supplier_id invoice in 2026
    SupplierInvoice::create([
        'date' => '2026-02-05',
        'supplier_id' => $supplierDirect->id,
        'tracking_numbers' => ['SUP-2026-DIR'],
        'type_invoice' => 'local',
        'total_weight' => 50,
        'total_price' => 500,
    ]);

    // 2) supplier_id = null linked via Charge -> DetailCharge -> Supplier Beta in 2026
    $inv2026Charge = SupplierInvoice::create([
        'date' => '2026-03-12',
        'supplier_id' => null,
        'tracking_numbers' => ['SUP-2026-CHG'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1200,
    ]);
    $charge2026 = Charge::create([
        'date' => '2026-03-10',
        'charge_category_id' => $chargeCategory->id,
        'supplier_id' => null,
        'total_weight' => 100,
        'total_price' => 1200,
        'allow_invoice' => true,
        'invoice_id' => $inv2026Charge->id,
    ]);
    DetailCharge::create([
        'charge_id' => $charge2026->id,
        'detail_charge_category_id' => $detailChargeCategory->id,
        'article_description' => 'Maquereau',
        'weight' => 100,
        'unit_price' => 12,
        'total_price' => 1200,
        'supplier_id' => $supplierViaChargeDetail->id,
    ]);

    // 3) supplier_id = null linked via Production -> Supplier Gamma in 2026
    $inv2026Prod = SupplierInvoice::create([
        'date' => '2026-04-18',
        'supplier_id' => null,
        'tracking_numbers' => ['SUP-2026-PRD'],
        'type_invoice' => 'local',
        'total_weight' => 90,
        'total_price' => 900,
    ]);
    Production::create([
        'date' => '2026-04-15',
        'production_category_id' => $productionCategory->id,
        'supplier_id' => $supplierViaProduction->id,
        'total_weight' => 90,
        'total_price' => 900,
        'allow_invoice' => true,
        'supplier_invoice_id' => $inv2026Prod->id,
    ]);

    // Partial payments in 2026
    SupplierPayment::create([
        'date' => '2026-02-20',
        'supplier_id' => $supplierDirect->id,
        'payment_type' => 'cash',
        'amount' => 300,
    ]);
    SupplierPayment::create([
        'date' => '2026-03-25',
        'supplier_id' => $supplierViaChargeDetail->id,
        'payment_type' => 'bank_transfer',
        'amount' => 600,
    ]);
    SupplierPayment::create([
        'date' => '2026-04-25',
        'supplier_id' => $supplierViaProduction->id,
        'payment_type' => 'check',
        'amount' => 400,
    ]);

    // 1. GET /api/supplier_payments/balance?year=2026
    $balanceRes = $this->getJson('/api/supplier_payments/balance?year=2026');
    $balanceRes->assertOk();
    $balanceRows = collect($balanceRes->json('balance'))->keyBy('supplier_id');

    expect($balanceRows->has($supplierDirect->id))->toBeTrue();
    expect($balanceRows->has($supplierViaChargeDetail->id))->toBeTrue();
    expect($balanceRows->has($supplierViaProduction->id))->toBeTrue();

    expect((float) $balanceRows[$supplierDirect->id]['carry_forward'])->toBe(1000.0);
    expect((float) $balanceRows[$supplierDirect->id]['months'][2]['invoices'])->toBe(500.0);
    expect((float) $balanceRows[$supplierDirect->id]['months'][2]['payments'])->toBe(300.0);
    expect((float) $balanceRows[$supplierDirect->id]['months'][12]['balance'])->toBe(1200.0);

    expect((float) $balanceRows[$supplierViaChargeDetail->id]['carry_forward'])->toBe(2400.0);
    expect((float) $balanceRows[$supplierViaChargeDetail->id]['months'][3]['invoices'])->toBe(1200.0);
    expect((float) $balanceRows[$supplierViaChargeDetail->id]['months'][3]['payments'])->toBe(600.0);
    expect((float) $balanceRows[$supplierViaChargeDetail->id]['months'][12]['balance'])->toBe(3000.0);

    expect((float) $balanceRows[$supplierViaProduction->id]['carry_forward'])->toBe(1500.0);
    expect((float) $balanceRows[$supplierViaProduction->id]['months'][4]['invoices'])->toBe(900.0);
    expect((float) $balanceRows[$supplierViaProduction->id]['months'][4]['payments'])->toBe(400.0);
    expect((float) $balanceRows[$supplierViaProduction->id]['months'][12]['balance'])->toBe(2000.0);

    // 2. GET /api/supplier_payments/year-summary?year=2026
    $summaryRes = $this->getJson('/api/supplier_payments/year-summary?year=2026');
    $summaryRes->assertOk();
    $summaryBySup = collect($summaryRes->json('summary'))->keyBy('supplier_id');

    expect((float) $summaryBySup[$supplierDirect->id]['carry_forward'])->toBe(1000.0);
    expect((float) $summaryBySup[$supplierDirect->id]['total_invoices'])->toBe(500.0);
    expect((float) $summaryBySup[$supplierDirect->id]['total_payments'])->toBe(300.0);
    expect((float) $summaryBySup[$supplierDirect->id]['balance'])->toBe(1200.0);

    expect((float) $summaryBySup[$supplierViaChargeDetail->id]['carry_forward'])->toBe(2400.0);
    expect((float) $summaryBySup[$supplierViaChargeDetail->id]['total_invoices'])->toBe(1200.0);
    expect((float) $summaryBySup[$supplierViaChargeDetail->id]['total_payments'])->toBe(600.0);
    expect((float) $summaryBySup[$supplierViaChargeDetail->id]['balance'])->toBe(3000.0);

    expect((float) $summaryBySup[$supplierViaProduction->id]['carry_forward'])->toBe(1500.0);
    expect((float) $summaryBySup[$supplierViaProduction->id]['total_invoices'])->toBe(900.0);
    expect((float) $summaryBySup[$supplierViaProduction->id]['total_payments'])->toBe(400.0);
    expect((float) $summaryBySup[$supplierViaProduction->id]['balance'])->toBe(2000.0);

    // 3. GET /api/rapport-a-nouveau?partner_type=supplier&year=2026
    $ranRes = $this->getJson('/api/rapport-a-nouveau?partner_type=supplier&year=2026');
    $ranRes->assertOk();
    $ranItems = collect($ranRes->json('items'))->keyBy('partner_id');

    expect((float) $ranItems[$supplierDirect->id]['auto_amount'])->toBe(1000.0);
    expect((float) $ranItems[$supplierDirect->id]['year_invoices'])->toBe(500.0);
    expect((float) $ranItems[$supplierViaChargeDetail->id]['auto_amount'])->toBe(2400.0);
    expect((float) $ranItems[$supplierViaChargeDetail->id]['year_invoices'])->toBe(1200.0);
    expect((float) $ranItems[$supplierViaProduction->id]['auto_amount'])->toBe(1500.0);
    expect((float) $ranItems[$supplierViaProduction->id]['year_invoices'])->toBe(900.0);

    // 4. POST /api/fiscal_year_closings (year => 2026)
    $closeRes = $this->postJson('/api/fiscal_year_closings', ['year' => 2026]);
    $closeRes->assertCreated();
    expect($closeRes->json('closing.year'))->toBe(2026);
    expect((bool) $closeRes->json('closing.is_closed'))->toBeTrue();
    expect((float) $closeRes->json('closing.total_invoices'))->toBe(2600.0);
    expect((float) $closeRes->json('closing.total_payments'))->toBe(1300.0);
    expect((float) $closeRes->json('closing.carried_forward'))->toBe(6200.0);

    $lines = collect($closeRes->json('closing.lines'))->keyBy('supplier_id');
    expect((float) $lines[$supplierDirect->id]['balance'])->toBe(1200.0);
    expect((float) $lines[$supplierViaChargeDetail->id]['balance'])->toBe(3000.0);
    expect((float) $lines[$supplierViaProduction->id]['balance'])->toBe(2000.0);
});

test('supplier settlement full lifecycle: CRUD payments, running monthly balance with auto/manual Rapport a Nouveau, year summary, close/reopen blocks, and GraphQL queries', function () {
    $supplierA = Supplier::create([
        'name' => 'Supplier Lifecycle A',
        'enable_plafond' => true,
        'plafond_amount' => 10000,
        'block_on_plafond' => true,
        'plafond_mode' => 'monthly',
    ]);
    $supplierB = Supplier::create(['name' => 'Supplier Lifecycle B']);

    // 2025 baseline for automatic Rapport a Nouveau
    SupplierInvoice::create([
        'date' => '2025-11-05',
        'supplier_id' => $supplierA->id,
        'tracking_numbers' => ['SUP-25-001'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 2000,
    ]);
    SupplierPayment::create([
        'date' => '2025-11-20',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 500,
    ]);
    // Supplier A auto carry-forward for 2026 = 2000 - 500 = 1500

    $invJan = SupplierInvoice::create([
        'date' => '2026-01-10',
        'supplier_id' => $supplierA->id,
        'tracking_numbers' => ['SUP-26-001'],
        'type_invoice' => 'local',
        'total_weight' => 150,
        'total_price' => 3000,
    ]);
    SupplierInvoice::create([
        'date' => '2026-03-15',
        'supplier_id' => $supplierB->id,
        'tracking_numbers' => ['SUP-26-002'],
        'type_invoice' => 'local',
        'total_weight' => 80,
        'total_price' => 1600,
    ]);

    Event::fake([ModelChanged::class]);

    // Create payments on open year 2026
    $pay1Res = $this->postJson('/api/supplier_payments', [
        'date' => '2026-01-25',
        'supplier_id' => $supplierA->id,
        'supplier_invoice_id' => $invJan->id,
        'payment_type' => 'bank_transfer',
        'amount' => 1000,
        'reference' => 'VIR-2026-01',
        'bank_name' => 'Attijariwafa Bank',
        'notes' => 'First installment',
    ]);
    $pay1Res->assertCreated();
    $pay1Id = $pay1Res->json('payment.id');
    expect((float) $pay1Res->json('payment.amount'))->toBe(1000.0);
    expect($pay1Res->json('payment.payment_type'))->toBe('bank_transfer');

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($pay1Id) {
        return $ev->model === 'SupplierPayment'
            && $ev->action === 'created'
            && (int) $ev->recordId === (int) $pay1Id;
    });

    $pay2Res = $this->postJson('/api/supplier_payments', [
        'date' => '2026-03-20',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'check',
        'amount' => 750,
        'reference' => 'CHK-8899',
        'bank_name' => 'Banque Populaire',
        'due_date' => '2026-04-20',
    ]);
    $pay2Res->assertCreated();
    $pay2Id = $pay2Res->json('payment.id');

    $payBRes = $this->postJson('/api/supplier_payments', [
        'date' => '2026-03-28',
        'supplier_id' => $supplierB->id,
        'payment_type' => 'offset',
        'amount' => 400,
    ]);
    $payBRes->assertCreated();
    $payBId = $payBRes->json('payment.id');

    // Validation failure on invalid payment type / negative amount
    $this->postJson('/api/supplier_payments', [
        'date' => '2026-03-28',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'crypto',
        'amount' => 0,
    ])->assertStatus(422);

    // List payments for 2026
    $listRes = $this->getJson('/api/supplier_payments?year=2026');
    $listRes->assertOk();
    expect($listRes->json('payments'))->toHaveCount(3);

    // Update payment 2 amount from 750 -> 500
    $updRes = $this->putJson("/api/supplier_payments/{$pay2Id}", [
        'date' => '2026-03-21',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'bill_of_exchange',
        'amount' => 500,
        'reference' => 'LCN-100',
        'due_date' => '2026-05-01',
        'notes' => 'Updated to bill of exchange',
    ]);
    $updRes->assertOk();
    expect((float) $updRes->json('payment.amount'))->toBe(500.0);
    expect($updRes->json('payment.payment_type'))->toBe('bill_of_exchange');

    // Delete payB, verify soft delete and empty IDs 400
    $this->deleteJson('/api/supplier_payments', ['ids' => []])->assertStatus(400);
    $delRes = $this->deleteJson('/api/supplier_payments', ['ids' => [$payBId]]);
    $delRes->assertOk();
    expect(SupplierPayment::find($payBId))->toBeNull();

    // Verify monthly balance in AUTOMATIC Rapport a Nouveau mode
    // Supplier A: carry_forward = 1500
    // Month 1: inv 3000, pay 1000 => running = 1500 + 3000 - 1000 = 3500
    // Month 2: inv 0, pay 0 => running = 3500
    // Month 3: inv 0, pay 500 => running = 3000
    $balAutoRes = $this->getJson('/api/supplier_payments/balance?year=2026');
    $balAutoRes->assertOk();
    $balAutoMap = collect($balAutoRes->json('balance'))->keyBy('supplier_id');

    expect((float) $balAutoMap[$supplierA->id]['carry_forward'])->toBe(1500.0);
    expect($balAutoMap[$supplierA->id]['rapport_mode'])->toBe('automatic');
    expect((float) $balAutoMap[$supplierA->id]['months'][1]['balance'])->toBe(3500.0);
    expect((float) $balAutoMap[$supplierA->id]['months'][2]['balance'])->toBe(3500.0);
    expect((float) $balAutoMap[$supplierA->id]['months'][3]['balance'])->toBe(3000.0);
    expect((float) $balAutoMap[$supplierA->id]['months'][12]['balance'])->toBe(3000.0);

    // Override Supplier B with MANUAL Rapport a Nouveau = 900.50 in 2026
    $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'supplier',
        'partner_id' => $supplierB->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 900.50,
    ])->assertCreated();

    // Verify monthly balance and year-summary reflect BOTH auto (1500) and manual (900.50)
    $balManualRes = $this->getJson('/api/supplier_payments/balance?year=2026');
    $balManualRes->assertOk();
    expect((float) $balManualRes->json('carry_forward_total'))->toBe(2400.5);
    $balManualMap = collect($balManualRes->json('balance'))->keyBy('supplier_id');
    expect($balManualMap[$supplierB->id]['rapport_mode'])->toBe('manual');
    expect($balManualMap[$supplierB->id]['rapport_label'])->toBe('Manuel');
    expect($balManualMap[$supplierB->id]['rapport_color'])->toBe('#7B1FA2');
    expect((float) $balManualMap[$supplierB->id]['months'][3]['balance'])->toBe(2500.5); // 900.50 + 1600 - 0

    $sumRes = $this->getJson('/api/supplier_payments/year-summary?year=2026');
    $sumRes->assertOk();
    $sumMap = collect($sumRes->json('summary'))->keyBy('supplier_id');
    expect((float) $sumMap[$supplierA->id]['carry_forward'])->toBe(1500.0);
    expect((float) $sumMap[$supplierA->id]['total_invoices'])->toBe(3000.0);
    expect((float) $sumMap[$supplierA->id]['total_payments'])->toBe(1500.0);
    expect((float) $sumMap[$supplierA->id]['balance'])->toBe(3000.0);
    expect($sumMap[$supplierA->id]['invoice_count'])->toBe(1);
    expect($sumMap[$supplierA->id]['payment_count'])->toBe(2);
    expect($sumMap[$supplierA->id]['enable_plafond'])->toBeTrue();
    expect((float) $sumMap[$supplierA->id]['plafond_amount'])->toBe(10000.0);

    expect((float) $sumMap[$supplierB->id]['carry_forward'])->toBe(900.5);
    expect((float) $sumMap[$supplierB->id]['total_invoices'])->toBe(1600.0);
    expect((float) $sumMap[$supplierB->id]['total_payments'])->toBe(0.0);
    expect((float) $sumMap[$supplierB->id]['balance'])->toBe(2500.5);

    // GraphQL queries: supplierPayments, supplierBalance, supplierYearSummary
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => '
            query($year: Int) {
                supplierPayments(year: $year) {
                    id
                    date
                    supplier_id
                    payment_type
                    amount
                    reference
                    supplier { id name }
                }
                supplierBalance(year: $year) {
                    carry_forward_total
                    balance {
                        supplier_id
                        name
                        carry_forward
                        rapport_mode
                        rapport_label
                        rapport_color
                        rapport_configured
                        months { month invoices payments balance }
                    }
                }
                supplierYearSummary(year: $year) {
                    summary {
                        supplier_id
                        supplier_name
                        carry_forward
                        rapport_mode
                        total_invoices
                        total_payments
                        balance
                        invoice_count
                        payment_count
                    }
                    closing { id year is_closed }
                }
            }
        ',
        'variables' => ['year' => 2026],
    ]);
    $gqlRes->assertOk();
    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.supplierPayments'))->toHaveCount(2);
    expect((float) $gqlRes->json('data.supplierBalance.carry_forward_total'))->toBe(2400.5);
    $gqlBalMap = collect($gqlRes->json('data.supplierBalance.balance'))->keyBy('supplier_id');
    $gqlSupAMonths = collect($gqlBalMap[$supplierA->id]['months'])->keyBy('month');
    expect((float) $gqlSupAMonths[12]['balance'])->toBe(3000.0);
    $gqlSumMap = collect($gqlRes->json('data.supplierYearSummary.summary'))->keyBy('supplier_id');
    expect((float) $gqlSumMap[$supplierB->id]['balance'])->toBe(2500.5);
    expect($gqlRes->json('data.supplierYearSummary.closing'))->toBeNull();

    // Close 2026 fiscal year
    $closeRes = $this->postJson('/api/fiscal_year_closings', ['year' => 2026]);
    $closeRes->assertCreated();
    $closingId = $closeRes->json('closing.id');
    expect((float) $closeRes->json('closing.carried_forward'))->toBe(5500.5); // 3000 + 2500.5

    // Duplicate close is blocked with 422
    $this->postJson('/api/fiscal_year_closings', ['year' => 2026])->assertStatus(422);

    // Closed-year blocks (403) on create, edit, delete
    $this->postJson('/api/supplier_payments', [
        'date' => '2026-06-01',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 100,
    ])->assertStatus(403);

    $this->putJson("/api/supplier_payments/{$pay1Id}", [
        'date' => '2026-01-25',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 999,
    ])->assertStatus(403);

    // Also block moving a payment out of a closed year into an open year
    $this->putJson("/api/supplier_payments/{$pay1Id}", [
        'date' => '2027-01-05',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 999,
    ])->assertStatus(403);

    $this->deleteJson('/api/supplier_payments', ['ids' => [$pay1Id]])->assertStatus(403);

    // Inspect closings index & show
    $this->getJson('/api/fiscal_year_closings')->assertOk()->assertJsonCount(1, 'closings');
    $this->getJson("/api/fiscal_year_closings/{$closingId}")->assertOk()->assertJsonCount(2, 'closing.lines');

    // Reopen 2026
    $reopenRes = $this->putJson("/api/fiscal_year_closings/{$closingId}/reopen");
    $reopenRes->assertOk();
    expect((bool) $reopenRes->json('closing.is_closed'))->toBeFalse();

    // Reopening an already open closing returns 422
    $this->putJson("/api/fiscal_year_closings/{$closingId}/reopen")->assertStatus(422);

    // Once reopened, creating, updating, deleting in 2026 works again
    $afterReopenCreate = $this->postJson('/api/supplier_payments', [
        'date' => '2026-06-01',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 200,
    ]);
    $afterReopenCreate->assertCreated();
    $newPayId = $afterReopenCreate->json('payment.id');

    $this->putJson("/api/supplier_payments/{$newPayId}", [
        'date' => '2026-06-02',
        'supplier_id' => $supplierA->id,
        'payment_type' => 'cash',
        'amount' => 250,
    ])->assertOk();

    $this->deleteJson('/api/supplier_payments', ['ids' => [$newPayId]])->assertOk();
});

test('client settlement full lifecycle: CRUD payments, running monthly balance with auto/manual Rapport a Nouveau, year summary, close/reopen blocks, and GraphQL queries', function () {
    $clientA = Client::create([
        'name' => 'Client Lifecycle A',
        'enable_plafond' => true,
        'plafond_amount' => 25000,
        'block_on_plafond' => true,
        'plafond_mode' => 'yearly',
    ]);
    $clientB = Client::create(['name' => 'Client Lifecycle B']);

    // 2025 baseline for automatic Rapport a Nouveau: Client A = 4000 - 1200 = 2800
    ClientInvoice::create([
        'date' => '2025-09-10',
        'client_id' => $clientA->id,
        'tracking_numbers' => ['CLI-25-001'],
        'type_invoice' => 'local',
        'total_weight' => 200,
        'total_price' => 4000,
    ]);
    ClientPayment::create([
        'date' => '2025-10-05',
        'client_id' => $clientA->id,
        'payment_type' => 'bank_transfer',
        'amount' => 1200,
    ]);

    // 2026 invoices
    $cliInvJan = ClientInvoice::create([
        'date' => '2026-02-10',
        'client_id' => $clientA->id,
        'tracking_numbers' => ['CLI-26-001'],
        'type_invoice' => 'export',
        'total_weight' => 300,
        'total_price' => 5000,
    ]);
    ClientInvoice::create([
        'date' => '2026-04-08',
        'client_id' => $clientB->id,
        'tracking_numbers' => ['CLI-26-002'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1800,
    ]);

    Event::fake([ModelChanged::class]);

    // Create client payments
    $cp1Res = $this->postJson('/api/client_payments', [
        'date' => '2026-02-18',
        'client_id' => $clientA->id,
        'client_invoice_id' => $cliInvJan->id,
        'payment_type' => 'bank_transfer',
        'amount' => 2000,
        'reference' => 'SWFT-2026-01',
        'bank_name' => 'BMCE',
        'notes' => 'Client export transfer',
    ]);
    $cp1Res->assertCreated();
    $cp1Id = $cp1Res->json('payment.id');

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($cp1Id) {
        return $ev->model === 'ClientPayment'
            && $ev->action === 'created'
            && (int) $ev->recordId === (int) $cp1Id;
    });

    $cp2Res = $this->postJson('/api/client_payments', [
        'date' => '2026-05-12',
        'client_id' => $clientA->id,
        'payment_type' => 'check',
        'amount' => 600,
        'reference' => 'CHQ-505',
        'due_date' => '2026-06-12',
    ]);
    $cp2Res->assertCreated();
    $cp2Id = $cp2Res->json('payment.id');

    $cpBRes = $this->postJson('/api/client_payments', [
        'date' => '2026-04-20',
        'client_id' => $clientB->id,
        'payment_type' => 'cash',
        'amount' => 300,
    ]);
    $cpBRes->assertCreated();
    $cpBId = $cpBRes->json('payment.id');

    // Validation check
    $this->postJson('/api/client_payments', [
        'date' => '2026-04-20',
        'client_id' => $clientA->id,
        'payment_type' => 'invalid_type',
        'amount' => -5,
    ])->assertStatus(422);

    // List payments
    $this->getJson('/api/client_payments?year=2026')->assertOk()->assertJsonCount(3, 'payments');

    // Update payment 2: 600 -> 800
    $updRes = $this->putJson("/api/client_payments/{$cp2Id}", [
        'date' => '2026-05-14',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 800,
        'notes' => 'Adjusted cash payment',
    ]);
    $updRes->assertOk();
    expect((float) $updRes->json('payment.amount'))->toBe(800.0);

    // Delete cpB
    $this->deleteJson('/api/client_payments', ['ids' => []])->assertStatus(400);
    $this->deleteJson('/api/client_payments', ['ids' => [$cpBId]])->assertOk();
    expect(ClientPayment::find($cpBId))->toBeNull();

    // Configure manual Rapport a Nouveau for Client B = 1200 in 2026
    $this->postJson('/api/rapport-a-nouveau', [
        'partner_type' => 'client',
        'partner_id' => $clientB->id,
        'year' => 2026,
        'mode' => 'manual',
        'manual_amount' => 1200,
    ])->assertCreated();

    // Verify client monthly balance:
    // Client A: carry_forward 2800 (automatic), Month 2 (+5000 -2000 => 5800), Month 5 (-800 => 5000)
    // Client B: carry_forward 1200 (manual), Month 4 (+1800 => 3000)
    $balRes = $this->getJson('/api/client_payments/balance?year=2026');
    $balRes->assertOk();
    expect((float) $balRes->json('carry_forward_total'))->toBe(4000.0);
    $balMap = collect($balRes->json('balance'))->keyBy('client_id');

    expect((float) $balMap[$clientA->id]['carry_forward'])->toBe(2800.0);
    expect($balMap[$clientA->id]['rapport_mode'])->toBe('automatic');
    expect((float) $balMap[$clientA->id]['months'][2]['balance'])->toBe(5800.0);
    expect((float) $balMap[$clientA->id]['months'][5]['balance'])->toBe(5000.0);
    expect((float) $balMap[$clientA->id]['months'][12]['balance'])->toBe(5000.0);

    expect((float) $balMap[$clientB->id]['carry_forward'])->toBe(1200.0);
    expect($balMap[$clientB->id]['rapport_mode'])->toBe('manual');
    expect((float) $balMap[$clientB->id]['months'][4]['balance'])->toBe(3000.0);

    // Verify client year summary
    $sumRes = $this->getJson('/api/client_payments/year-summary?year=2026');
    $sumRes->assertOk();
    $sumMap = collect($sumRes->json('summary'))->keyBy('client_id');

    expect((float) $sumMap[$clientA->id]['carry_forward'])->toBe(2800.0);
    expect((float) $sumMap[$clientA->id]['total_invoices'])->toBe(5000.0);
    expect((float) $sumMap[$clientA->id]['total_payments'])->toBe(2800.0);
    expect((float) $sumMap[$clientA->id]['balance'])->toBe(5000.0);
    expect($sumMap[$clientA->id]['invoice_count'])->toBe(1);
    expect($sumMap[$clientA->id]['payment_count'])->toBe(2);
    expect($sumMap[$clientA->id]['enable_plafond'])->toBeTrue();
    expect((float) $sumMap[$clientA->id]['plafond_amount'])->toBe(25000.0);

    expect((float) $sumMap[$clientB->id]['carry_forward'])->toBe(1200.0);
    expect((float) $sumMap[$clientB->id]['total_invoices'])->toBe(1800.0);
    expect((float) $sumMap[$clientB->id]['total_payments'])->toBe(0.0);
    expect((float) $sumMap[$clientB->id]['balance'])->toBe(3000.0);

    // GraphQL queries: clientPayments, clientBalance, clientYearSummary
    $gqlRes = $this->postJson('/api/graphql', [
        'query' => '
            query($year: Int) {
                clientPayments(year: $year) {
                    id
                    date
                    client_id
                    payment_type
                    amount
                    reference
                    client { id name }
                }
                clientBalance(year: $year) {
                    carry_forward_total
                    balance {
                        client_id
                        name
                        carry_forward
                        rapport_mode
                        rapport_label
                        rapport_color
                        rapport_configured
                        months { month invoices payments balance }
                    }
                }
                clientYearSummary(year: $year) {
                    summary {
                        client_id
                        client_name
                        carry_forward
                        rapport_mode
                        total_invoices
                        total_payments
                        balance
                        invoice_count
                        payment_count
                    }
                    closing { id year is_closed }
                }
            }
        ',
        'variables' => ['year' => 2026],
    ]);
    $gqlRes->assertOk();
    expect($gqlRes->json('errors'))->toBeNull();
    expect($gqlRes->json('data.clientPayments'))->toHaveCount(2);
    expect((float) $gqlRes->json('data.clientBalance.carry_forward_total'))->toBe(4000.0);
    $gqlCliBal = collect($gqlRes->json('data.clientBalance.balance'))->keyBy('client_id');
    $gqlCliAMonths = collect($gqlCliBal[$clientA->id]['months'])->keyBy('month');
    expect((float) $gqlCliAMonths[12]['balance'])->toBe(5000.0);
    $gqlCliSum = collect($gqlRes->json('data.clientYearSummary.summary'))->keyBy('client_id');
    expect((float) $gqlCliSum[$clientB->id]['balance'])->toBe(3000.0);

    // Close 2026 client fiscal year
    $closeRes = $this->postJson('/api/client_fiscal_year_closings', ['year' => 2026]);
    $closeRes->assertCreated();
    $closingId = $closeRes->json('closing.id');
    expect((bool) $closeRes->json('closing.is_closed'))->toBeTrue();
    expect((float) $closeRes->json('closing.total_invoices'))->toBe(6800.0);
    expect((float) $closeRes->json('closing.total_payments'))->toBe(2800.0);
    expect((float) $closeRes->json('closing.carried_forward'))->toBe(4000.0);

    // Duplicate close returns 422
    $this->postJson('/api/client_fiscal_year_closings', ['year' => 2026])->assertStatus(422);

    // Closed-year blocks (403) on create, edit (same year & cross-year), and delete
    $this->postJson('/api/client_payments', [
        'date' => '2026-07-01',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 150,
    ])->assertStatus(403);

    $this->putJson("/api/client_payments/{$cp1Id}", [
        'date' => '2026-02-18',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 1999,
    ])->assertStatus(403);

    $this->putJson("/api/client_payments/{$cp1Id}", [
        'date' => '2027-01-10',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 1999,
    ])->assertStatus(403);

    $this->deleteJson('/api/client_payments', ['ids' => [$cp1Id]])->assertStatus(403);

    // List closings
    $this->getJson('/api/client_fiscal_year_closings')->assertOk()->assertJsonCount(1, 'closings');

    // Reopen client fiscal year
    $reopenRes = $this->putJson("/api/client_fiscal_year_closings/{$closingId}/reopen");
    $reopenRes->assertOk();
    expect((bool) $reopenRes->json('closing.is_closed'))->toBeFalse();
    $this->putJson("/api/client_fiscal_year_closings/{$closingId}/reopen")->assertStatus(422);

    // Operations succeed again after reopen
    $newPayRes = $this->postJson('/api/client_payments', [
        'date' => '2026-07-01',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 150,
    ]);
    $newPayRes->assertCreated();
    $newId = $newPayRes->json('payment.id');

    $this->putJson("/api/client_payments/{$newId}", [
        'date' => '2026-07-02',
        'client_id' => $clientA->id,
        'payment_type' => 'cash',
        'amount' => 175,
    ])->assertOk();

    $this->deleteJson('/api/client_payments', ['ids' => [$newId]])->assertOk();
});

test('settlements honor total_ttc precedence, multi-supplier splits, invoice-partner validation, move-to-closed-year blocks, 404 on missing delete, and GraphQL null-year & closing metadata', function () {
    $supplier1 = Supplier::create([
        'name' => 'Multi Sup 1',
        'enable_plafond' => true,
        'plafond_amount' => 15000,
        'block_on_plafond' => false,
        'plafond_mode' => 'monthly',
    ]);
    $supplier2 = Supplier::create(['name' => 'Multi Sup 2']);
    $client1 = Client::create([
        'name' => 'TTC Client 1',
        'enable_plafond' => true,
        'plafond_amount' => 20000,
        'block_on_plafond' => true,
        'plafond_mode' => 'yearly',
    ]);
    $client2 = Client::create(['name' => 'Other Client 2']);

    $chargeCat = ChargeCategory::create(['name' => 'Cat Multi Split']);
    $detailCat = DetailChargeCategory::create([
        'name_fr' => 'Detail Split',
        'name_en' => 'Detail Split',
        'name_es' => 'Detail Split',
        'article_type' => 'text',
        'charge_category_id' => $chargeCat->id,
    ]);
    $prodCat = ProductionCategory::create(['name' => 'Prod Multi Split']);

    // Multi-supplier invoice (supplier_id = null) with TVA: total_price = 1000, total_ttc = 1200 -> 600 each
    $multiInv = SupplierInvoice::create([
        'date' => '2026-06-10',
        'supplier_id' => null,
        'tracking_numbers' => ['SUP-MULTI-26'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 1000,
        'total_ttc' => 1200,
    ]);
    $chg = Charge::create([
        'date' => '2026-06-08',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => null,
        'total_weight' => 50,
        'total_price' => 500,
        'allow_invoice' => true,
        'invoice_id' => $multiInv->id,
    ]);
    DetailCharge::create([
        'charge_id' => $chg->id,
        'detail_charge_category_id' => $detailCat->id,
        'article_description' => 'Part 1',
        'weight' => 50,
        'unit_price' => 10,
        'total_price' => 500,
        'supplier_id' => $supplier1->id,
    ]);
    Production::create([
        'date' => '2026-06-09',
        'production_category_id' => $prodCat->id,
        'supplier_id' => $supplier2->id,
        'total_weight' => 50,
        'total_price' => 500,
        'allow_invoice' => true,
        'supplier_invoice_id' => $multiInv->id,
    ]);

    // Direct invoice for supplier1 with total_ttc = 2400 (total_price = 2000)
    $directInv1 = SupplierInvoice::create([
        'date' => '2026-06-15',
        'supplier_id' => $supplier1->id,
        'tracking_numbers' => ['SUP-TTC-26'],
        'type_invoice' => 'local',
        'total_weight' => 200,
        'total_price' => 2000,
        'total_ttc' => 2400,
    ]);

    // Client invoice with total_ttc = 3600 (total_price = 3000)
    $cliInv = ClientInvoice::create([
        'date' => '2026-06-15',
        'client_id' => $client1->id,
        'tracking_numbers' => ['CLI-TTC-26'],
        'type_invoice' => 'local',
        'total_weight' => 300,
        'total_price' => 3000,
        'total_ttc' => 3600,
    ]);

    // Partner-invoice mismatch validation -> 422
    $this->postJson('/api/supplier_payments', [
        'date' => '2026-06-20',
        'supplier_id' => $supplier2->id,
        'supplier_invoice_id' => $directInv1->id,
        'payment_type' => 'cash',
        'amount' => 100,
    ])->assertStatus(422);

    $this->postJson('/api/client_payments', [
        'date' => '2026-06-20',
        'client_id' => $client2->id,
        'client_invoice_id' => $cliInv->id,
        'payment_type' => 'cash',
        'amount' => 100,
    ])->assertStatus(422);

    // Deleting non-existent IDs -> 404
    $this->deleteJson('/api/supplier_payments', ['ids' => [999999]])->assertStatus(404);
    $this->deleteJson('/api/client_payments', ['ids' => [999999]])->assertStatus(404);

    // Check total_ttc + multi-supplier split in year summary:
    // supplier1 = 600 + 2400 = 3000; supplier2 = 600
    $supSum = collect($this->getJson('/api/supplier_payments/year-summary?year=2026')->json('summary'))->keyBy('supplier_id');
    expect((float) $supSum[$supplier1->id]['total_invoices'])->toBe(3000.0);
    expect((float) $supSum[$supplier2->id]['total_invoices'])->toBe(600.0);

    $cliSum = collect($this->getJson('/api/client_payments/year-summary?year=2026')->json('summary'))->keyBy('client_id');
    expect((float) $cliSum[$client1->id]['total_invoices'])->toBe(3600.0);

    // Close 2025, create open-year 2027 payments, verify moving 2027 -> closed 2025 is blocked (403)
    $this->postJson('/api/fiscal_year_closings', ['year' => 2025])->assertCreated();
    $this->postJson('/api/client_fiscal_year_closings', ['year' => 2025])->assertCreated();

    $openSupPayId = $this->postJson('/api/supplier_payments', [
        'date' => '2027-02-10',
        'supplier_id' => $supplier1->id,
        'payment_type' => 'cash',
        'amount' => 200,
    ])->assertCreated()->json('payment.id');

    $this->putJson("/api/supplier_payments/{$openSupPayId}", [
        'date' => '2025-12-01',
        'supplier_id' => $supplier1->id,
        'payment_type' => 'cash',
        'amount' => 200,
    ])->assertStatus(403);

    $openCliPayId = $this->postJson('/api/client_payments', [
        'date' => '2027-02-10',
        'client_id' => $client1->id,
        'payment_type' => 'cash',
        'amount' => 200,
    ])->assertCreated()->json('payment.id');

    $this->putJson("/api/client_payments/{$openCliPayId}", [
        'date' => '2025-12-01',
        'client_id' => $client1->id,
        'payment_type' => 'cash',
        'amount' => 200,
    ])->assertStatus(403);

    // Close 2026 and test GraphQL closing summary + plafond fields + null year fallback
    $this->postJson('/api/fiscal_year_closings', ['year' => 2026])->assertCreated();
    $this->postJson('/api/client_fiscal_year_closings', ['year' => 2026])->assertCreated();

    $gql = $this->postJson('/api/graphql', [
        'query' => '
            query($year: Int, $nullYear: Int) {
                supplierYearSummary(year: $year) {
                    summary {
                        supplier_id
                        enable_plafond
                        plafond_amount
                        block_on_plafond
                        plafond_mode
                        total_invoices
                    }
                    closing {
                        id
                        year
                        is_closed
                        closing_date
                        total_invoices
                        total_payments
                        carried_forward
                    }
                }
                clientYearSummary(year: $year) {
                    summary {
                        client_id
                        enable_plafond
                        plafond_amount
                        block_on_plafond
                        plafond_mode
                        total_invoices
                    }
                    closing {
                        id
                        year
                        is_closed
                        closing_date
                        total_invoices
                        total_payments
                        carried_forward
                    }
                }
                defaultSupPayments: supplierPayments(year: $nullYear) { id }
                defaultCliBalance: clientBalance(year: $nullYear) { carry_forward_total }
            }
        ',
        'variables' => ['year' => 2026, 'nullYear' => null],
    ]);
    $gql->assertOk();
    expect($gql->json('errors'))->toBeNull();

    $gqlSup = collect($gql->json('data.supplierYearSummary.summary'))->keyBy('supplier_id');
    expect($gqlSup[$supplier1->id]['enable_plafond'])->toBeTrue();
    expect((float) $gqlSup[$supplier1->id]['plafond_amount'])->toBe(15000.0);
    expect((float) $gqlSup[$supplier1->id]['total_invoices'])->toBe(3000.0);

    $supClosing = $gql->json('data.supplierYearSummary.closing');
    expect($supClosing['year'])->toBe(2026);
    expect($supClosing['is_closed'])->toBeTrue();
    expect((float) $supClosing['total_invoices'])->toBe(3600.0);
    expect((float) $supClosing['carried_forward'])->toBe(3600.0);
    expect($supClosing['closing_date'])->not->toBeNull();

    $gqlCli = collect($gql->json('data.clientYearSummary.summary'))->keyBy('client_id');
    expect($gqlCli[$client1->id]['enable_plafond'])->toBeTrue();
    expect((float) $gqlCli[$client1->id]['plafond_amount'])->toBe(20000.0);
    expect((float) $gqlCli[$client1->id]['total_invoices'])->toBe(3600.0);

    $cliClosing = $gql->json('data.clientYearSummary.closing');
    expect($cliClosing['year'])->toBe(2026);
    expect($cliClosing['is_closed'])->toBeTrue();
    expect((float) $cliClosing['total_invoices'])->toBe(3600.0);
});
