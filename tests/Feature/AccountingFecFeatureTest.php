<?php

use App\Events\ModelChanged;
use App\Exceptions\AccountingImmutabilityException;
use App\Exceptions\AccountingValidationException;
use App\Models\AccountingAccount;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingEntry;
use App\Models\AccountingEntrySequence;
use App\Models\AccountingFecExport;
use App\Models\AccountingFecSetting;
use App\Models\AccountingJournal;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientFiscalYearClosingLine;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\CompanySetting;
use App\Models\DetailChargeCategory;
use App\Models\FiscalYearClosing;
use App\Models\FiscalYearClosingLine;
use App\Models\Role;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Accounting\AccountingAutoPostingService;
use App\Services\Accounting\AccountingEntryService;
use App\Services\Accounting\AccountingFecPermissionGuard;
use App\Services\Accounting\AccountingReferenceDataService;
use App\Services\Accounting\FecExportService;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();

    CompanySetting::setValue('company_name', 'VILLAMAR SARL');
    CompanySetting::setValue('ice', '001921101000053');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('tva_number', '40123456');
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Create a user with an isolated role and exact explicit permissions.
 *
 * @param array<int, string> $permissions
 */
function fecUser(
    array $permissions,
    bool $isSuperAdmin = false,
    string $roleName = 'FecRole',
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $roleName === 'Super Admin' ? 'Super Admin' : ($roleName . '_' . uniqid()),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'name' => $roleName . ' User',
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Create a full-access Stage 8B accountant + operational CRUD user for end-to-end flows.
 */
function fecAccountantUser(): User
{
    return fecUser([
        ...AccountingFecPermissionGuard::ALL_PERMISSIONS,
        'charges.view',
        'charges.create',
        'client_invoices.view',
        'client_invoices.create',
        'supplier_invoices.view',
        'supplier_invoices.create',
    ], false, 'ComptableFEC');
}

/**
 * Assert that an AuditLog row never leaks sensitive financial amounts or account numbers (Safeguard #10).
 *
 * @param array<int, string> $forbiddenSubstrings
 */
function fecAssertAuditLogSanitized(AuditLog $log, array $forbiddenSubstrings = []): void
{
    $forbiddenKeys = [
        'debit',
        'credit',
        'amount',
        'total_debit',
        'total_credit',
        'subtotal_ht',
        'tva_amount',
        'total_ttc',
        'general_account_code',
        'auxiliary_account_code',
        'account_code',
    ];

    foreach ([$log->old_values, $log->new_values] as $bucket) {
        if (!is_array($bucket)) {
            continue;
        }
        foreach ($forbiddenKeys as $key) {
            expect(array_key_exists($key, $bucket))->toBeFalse("AuditLog leaked forbidden financial key: {$key}");
        }
    }

    // Strip non-financial identifiers (filename with company ICE, random SHA-256 hex digest) before substring check
    $sanitizedBuckets = array_map(static function ($bucket) {
        if (!is_array($bucket)) {
            return $bucket;
        }
        unset($bucket['filename'], $bucket['file_sha256']);
        return $bucket;
    }, [$log->old_values, $log->new_values]);

    $serialized = json_encode($sanitizedBuckets, JSON_UNESCAPED_UNICODE) ?: '';
    foreach ($forbiddenSubstrings as $needle) {
        expect($serialized)->not->toContain($needle);
    }
}

/**
 * Parse the trailing JSON summary line emitted by `accounting:backfill-entries`.
 *
 * @return array<string, mixed>
 */
function fecParseBackfillCliJson(string $output): array
{
    $lines = array_values(array_filter(
        preg_split('/\r\n|\n|\r/', trim($output)) ?: [],
        fn (string $line) => trim($line) !== ''
    ));

    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $decoded = json_decode($lines[$i], true);
        if (is_array($decoded) && isset($decoded['fiscal_year'])) {
            return $decoded;
        }
    }

    throw new RuntimeException("Could not parse JSON summary from backfill CLI output:\n{$output}");
}

// ============================================================================
// VALIDATION CHECK #1 — Client Invoice Auto-Posting (VT), 0% TVA Dakhla, & Safeguard #15
// ============================================================================

test('validation check 1: confirming FY mappings and creating ClientInvoice (HT 10000, TVA 2000, TTC 12000) auto-posts balanced draft VT entry', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    // 1. Confirm FY 2026 CGNC mappings via API
    $confirmRes = $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ]);
    $confirmRes->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('fiscal_year', 2026)
        ->assertJsonPath('all_required_confirmed', true);

    // payment_offset intentionally defaults to NULL and must remain skipped/unmapped
    expect($confirmRes->json('skipped_unmapped'))->toContain('payment_offset');

    // 2. Create Shipping (10 000 HT) & ClientInvoice with 20% TVA via ClientInvoiceController::store
    $client = Client::create(['name' => 'Atlantic Seafood SA']);
    $shipCat = ShippingCategory::create(['name' => 'Export & Local Fish']);
    $shipping = Shipping::create([
        'date' => '2026-03-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'total_weight' => 1000,
        'total_price' => 10000.00,
        'allow_invoice' => true,
    ]);

    Event::fake([ModelChanged::class]);

    $invRes = $this->postJson('/api/client_invoice', [
        'date' => '2026-03-10',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-2026-001'],
        'shipping_ids' => [$shipping->id],
        'type_invoice' => 'local',
        'tva_rate' => 20,
    ]);

    $invRes->assertOk();
    $invoiceId = (int) $invRes->json('client_invoice.id');
    expect($invoiceId)->toBeGreaterThan(0);

    $invoice = ClientInvoice::findOrFail($invoiceId);
    expect((string) $invoice->subtotal_ht)->toBe('10000.00');
    expect((string) $invoice->tva_amount)->toBe('2000.00');
    expect((string) $invoice->total_ttc)->toBe('12000.00');

    // 3. Assert balanced draft VT accounting entry linked to (ClientInvoice, $invoiceId)
    $lines = AccountingEntry::with('journal')
        ->where('source_type', AccountingEntry::SOURCE_CLIENT_INVOICE)
        ->where('source_id', $invoiceId)
        ->orderBy('line_number')
        ->get();

    expect($lines)->toHaveCount(3);
    expect($lines->pluck('entry_number')->unique()->values()->all())->toBe([1]);
    expect($lines->pluck('fiscal_year')->unique()->values()->all())->toBe([2026]);
    expect($lines->pluck('status')->unique()->values()->all())->toBe([AccountingEntry::STATUS_DRAFT]);
    expect($lines->first()->journal->code)->toBe(AccountingJournal::CODE_VT);
    expect($lines->first()->document_ref)->toBe('FC-2026-001');
    expect($lines->first()->document_date->toDateString())->toBe('2026-03-10');

    $expectedAuxCode = '3421' . str_pad((string) $client->id, 4, '0', STR_PAD_LEFT);
    $byAccount = $lines->keyBy('general_account_code');

    // D 3421 / 3421000x = 12 000.00
    expect($byAccount->has('3421'))->toBeTrue();
    expect((string) $byAccount['3421']->debit)->toBe('12000.00');
    expect((string) $byAccount['3421']->credit)->toBe('0.00');
    expect($byAccount['3421']->auxiliary_account_code)->toBe($expectedAuxCode);
    expect($byAccount['3421']->auxiliary_account_label)->toBe('Atlantic Seafood SA');

    // C 7111 = 10 000.00
    expect($byAccount->has('7111'))->toBeTrue();
    expect((string) $byAccount['7111']->debit)->toBe('0.00');
    expect((string) $byAccount['7111']->credit)->toBe('10000.00');

    // C 4455 = 2 000.00
    expect($byAccount->has('4455'))->toBeTrue();
    expect((string) $byAccount['4455']->debit)->toBe('0.00');
    expect((string) $byAccount['4455']->credit)->toBe('2000.00');

    // Exact sum(debit) === sum(credit) === 12 000.00 in integer cents
    $sumDebitCents = $lines->sum(fn (AccountingEntry $l) => AccountingEntryService::toCents($l->debit));
    $sumCreditCents = $lines->sum(fn (AccountingEntry $l) => AccountingEntryService::toCents($l->credit));
    expect($sumDebitCents)->toBe(1200000);
    expect($sumCreditCents)->toBe(1200000);

    // Auxiliary account persisted in chart of accounts
    $aux = AccountingAccount::where('code', $expectedAuxCode)->first();
    expect($aux)->not->toBeNull();
    expect($aux->is_auxiliary)->toBeTrue();
    expect($aux->parent_code)->toBe('3421');

    // Verify private-accounting-fec broadcast event fired without sensitive financial amounts
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev): bool {
        if ($ev->model !== 'AccountingEntry' || $ev->action !== 'created') {
            return false;
        }
        $channels = array_map(fn ($ch) => $ch->name, $ev->broadcastOn());
        $payloadJson = json_encode($ev->recordData) ?: '';
        return in_array('private-accounting-fec', $channels, true)
            && !str_contains($payloadJson, '12000')
            && !str_contains($payloadJson, '10000')
            && $ev->permissionKey === AccountingFecPermissionGuard::PERM_VIEW;
    });
});

test('validation check 1b: 0% TVA Dakhla ClientInvoice creates 2 balanced lines omitting 0.00 TVA and never substitutes HT/TTC', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ])->assertOk();

    CompanySetting::setValue('company_city', 'Dakhla');

    $client = Client::create(['name' => 'Dakhla Maree SARL']);
    $shipCat = ShippingCategory::create(['name' => 'Dakhla Local']);
    $shipping = Shipping::create([
        'date' => '2026-04-05',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'total_weight' => 500,
        'total_price' => 10000.00,
        'allow_invoice' => true,
    ]);

    $res = $this->postJson('/api/client_invoice', [
        'date' => '2026-04-05',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-DKH-2026-001'],
        'shipping_ids' => [$shipping->id],
        'type_invoice' => 'local',
    ]);
    $res->assertOk();

    $invoice = ClientInvoice::findOrFail((int) $res->json('client_invoice.id'));
    expect((string) $invoice->subtotal_ht)->toBe('10000.00');
    expect((string) $invoice->tva_amount)->toBe('0.00');
    expect((string) $invoice->total_ttc)->toBe('10000.00');

    $lines = AccountingEntry::where('source_type', AccountingEntry::SOURCE_CLIENT_INVOICE)
        ->where('source_id', $invoice->id)
        ->orderBy('line_number')
        ->get();

    // Exactly 2 balanced lines; 0.00 TVA line omitted
    expect($lines)->toHaveCount(2);
    expect($lines->pluck('general_account_code')->all())->toBe(['3421', '7111']);
    expect((string) $lines[0]->debit)->toBe('10000.00');
    expect((string) $lines[0]->credit)->toBe('0.00');
    expect((string) $lines[1]->debit)->toBe('0.00');
    expect((string) $lines[1]->credit)->toBe('10000.00');

    // Safeguard #8: Never silently substitute HT <-> TTC when tax breakdown is missing
    $autoPosting = app(AccountingAutoPostingService::class);
    $missingHtInvoice = ClientInvoice::create([
        'date' => '2026-04-06',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-BROKEN-HT'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 10000.00,
        'subtotal_ht' => null,
        'tva_amount' => 0.00,
        'total_ttc' => 10000.00,
    ]);
    $blockedMissingHt = $autoPosting->postClientInvoice($missingHtInvoice, $actor);
    expect($blockedMissingHt['status'])->toBe('blocked');
    expect($blockedMissingHt['code'])->toBe('missing_tax_breakdown');

    $missingTtcInvoice = ClientInvoice::create([
        'date' => '2026-04-06',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-BROKEN-TTC'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 10000.00,
        'subtotal_ht' => 10000.00,
        'tva_amount' => 0.00,
        'total_ttc' => null,
    ]);
    $blockedMissingTtc = $autoPosting->postClientInvoice($missingTtcInvoice, $actor);
    expect($blockedMissingTtc['status'])->toBe('blocked');
    expect($blockedMissingTtc['code'])->toBe('missing_tax_breakdown');

    // Safeguard #8: Non-MAD currency attribute without exchange rate is blocked, never guessed
    $eurInvoice = ClientInvoice::create([
        'date' => '2026-04-07',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-EUR-001'],
        'type_invoice' => 'export',
        'total_weight' => 100,
        'total_price' => 5000.00,
        'subtotal_ht' => 5000.00,
        'tva_amount' => 0.00,
        'total_ttc' => 5000.00,
    ]);
    $eurInvoice->setRawAttributes(array_merge($eurInvoice->getAttributes(), ['currency' => 'EUR']));
    $blockedCurrency = $autoPosting->postClientInvoice($eurInvoice, $actor);
    expect($blockedCurrency['status'])->toBe('blocked');
    expect($blockedCurrency['code'])->toBe('unsupported_currency');

    // Safeguard #8: Negative / credit note is blocked and reported for manual handling
    $creditNoteInvoice = ClientInvoice::create([
        'date' => '2026-04-08',
        'client_id' => $client->id,
        'tracking_numbers' => ['AV-2026-001'],
        'type_invoice' => 'local',
        'total_weight' => 10,
        'total_price' => -500.00,
        'subtotal_ht' => -500.00,
        'tva_amount' => 0.00,
        'total_ttc' => -500.00,
    ]);
    $blockedNegative = $autoPosting->postClientInvoice($creditNoteInvoice, $actor);
    expect($blockedNegative['status'])->toBe('blocked');
    expect($blockedNegative['code'])->toBe('negative_or_credit_note');

    // Still only the 2 lines from the single valid invoice exist
    expect(AccountingEntry::count())->toBe(2);
});

test('safeguard 15: Charge creation via POST /api/charge creates ZERO accounting entries (no double counting)', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $currentYear = (int) now()->format('Y');
    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => $currentYear,
        'confirm_all' => true,
    ])->assertOk();

    $supplier = Supplier::create(['name' => 'Armement Nord SARL']);
    $chargeCat = ChargeCategory::create(['name' => 'Achat Poisson Frais']);
    $detailCat = DetailChargeCategory::create([
        'name_fr' => 'Sardine',
        'name_en' => 'Sardine',
        'name_es' => 'Sardina',
        'article_type' => 'text',
        'charge_category_id' => $chargeCat->id,
    ]);

    $chargeRes = $this->postJson('/api/charge', [
        'date' => now()->toDateString(),
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['CHG-2026-001'],
        'details' => [
            [
                'detail_charge_category_id' => $detailCat->id,
                'article_description' => 'Sardine fraîche lot A',
                'weight' => 1500,
                'unit_price' => 10,
                'total_price' => 15000,
            ],
        ],
    ]);

    $chargeRes->assertCreated();
    expect(Charge::count())->toBe(1);
    expect(AccountingEntry::count())->toBe(0);
});

// ============================================================================
// VALIDATION CHECK #2 — Supplier Invoice (AC) + Payments (BQ & CA) + Offset Block
// ============================================================================

test('validation check 2: SupplierInvoice (AC), bank_transfer SupplierPayment (BQ), and cash ClientPayment (CA) auto-post exact balanced entries while unmapped offset is blocked', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ])->assertOk();

    $supplier = Supplier::create(['name' => 'Pecherie du Sud SARL']);
    $client = Client::create(['name' => 'Ocean Export SARL']);
    $chargeCat = ChargeCategory::create(['name' => 'Reception Poisson']);
    $charge = Charge::create([
        'date' => '2026-05-01',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 800,
        'total_price' => 8000.00,
        'allow_invoice' => true,
    ]);

    // 1. Create SupplierInvoice (HT 8 000, TVA 1 600, TTC 9 600) via Controller
    $supInvRes = $this->postJson('/api/supplier_invoice', [
        'date' => '2026-05-02',
        'supplier_id' => $supplier->id,
        'tracking_numbers' => ['FF-2026-001'],
        'charge_ids' => [$charge->id],
        'type_invoice' => 'local',
        'tva_rate' => 20,
    ]);
    $supInvRes->assertOk();
    $supInvoiceId = (int) $supInvRes->json('supplier_invoice.id');
    $supInvoice = SupplierInvoice::findOrFail($supInvoiceId);
    expect((string) $supInvoice->subtotal_ht)->toBe('8000.00');
    expect((string) $supInvoice->tva_amount)->toBe('1600.00');
    expect((string) $supInvoice->total_ttc)->toBe('9600.00');

    // Assert AC entry: D 6111 8000, D 34552 1600, C 4411/4411xxxx 9600
    $acLines = AccountingEntry::with('journal')
        ->where('source_type', AccountingEntry::SOURCE_SUPPLIER_INVOICE)
        ->where('source_id', $supInvoiceId)
        ->orderBy('line_number')
        ->get();

    expect($acLines)->toHaveCount(3);
    expect($acLines->first()->journal->code)->toBe(AccountingJournal::CODE_AC);
    expect($acLines->first()->document_ref)->toBe('FF-2026-001');
    $acByAcc = $acLines->keyBy('general_account_code');
    $expectedSupAux = '4411' . str_pad((string) $supplier->id, 4, '0', STR_PAD_LEFT);

    expect((string) $acByAcc['6111']->debit)->toBe('8000.00');
    expect((string) $acByAcc['6111']->credit)->toBe('0.00');
    expect((string) $acByAcc['34552']->debit)->toBe('1600.00');
    expect((string) $acByAcc['34552']->credit)->toBe('0.00');
    expect((string) $acByAcc['4411']->debit)->toBe('0.00');
    expect((string) $acByAcc['4411']->credit)->toBe('9600.00');
    expect($acByAcc['4411']->auxiliary_account_code)->toBe($expectedSupAux);
    expect($acByAcc['4411']->auxiliary_account_label)->toBe('Pecherie du Sud SARL');

    // 2. Create SupplierPayment (bank_transfer 9 600.00) via Controller
    $supPayRes = $this->postJson('/api/supplier_payments', [
        'date' => '2026-05-10',
        'supplier_id' => $supplier->id,
        'supplier_invoice_id' => $supInvoiceId,
        'payment_type' => 'bank_transfer',
        'amount' => 9600.00,
        'reference' => 'VIR-SUP-2026-01',
    ]);
    $supPayRes->assertCreated();
    $supPaymentId = (int) $supPayRes->json('payment.id');

    // Assert BQ entry: D 4411/4411xxxx 9600, C 5141 9600
    $bqLines = AccountingEntry::with('journal')
        ->where('source_type', AccountingEntry::SOURCE_SUPPLIER_PAYMENT)
        ->where('source_id', $supPaymentId)
        ->orderBy('line_number')
        ->get();

    expect($bqLines)->toHaveCount(2);
    expect($bqLines->first()->journal->code)->toBe(AccountingJournal::CODE_BQ);
    expect($bqLines->first()->document_ref)->toBe('VIR-SUP-2026-01');
    $bqByAcc = $bqLines->keyBy('general_account_code');
    expect((string) $bqByAcc['4411']->debit)->toBe('9600.00');
    expect((string) $bqByAcc['4411']->credit)->toBe('0.00');
    expect($bqByAcc['4411']->auxiliary_account_code)->toBe($expectedSupAux);
    expect((string) $bqByAcc['5141']->debit)->toBe('0.00');
    expect((string) $bqByAcc['5141']->credit)->toBe('9600.00');

    // 3. Create ClientPayment (cash 5 000.00) via Controller
    $cliPayRes = $this->postJson('/api/client_payments', [
        'date' => '2026-05-12',
        'client_id' => $client->id,
        'payment_type' => 'cash',
        'amount' => 5000.00,
        'reference' => 'ESP-CLI-2026-01',
    ]);
    $cliPayRes->assertCreated();
    $cliPaymentId = (int) $cliPayRes->json('payment.id');

    // Assert CA entry: D 5161 5000, C 3421/3421xxxx 5000
    $caLines = AccountingEntry::with('journal')
        ->where('source_type', AccountingEntry::SOURCE_CLIENT_PAYMENT)
        ->where('source_id', $cliPaymentId)
        ->orderBy('line_number')
        ->get();

    $expectedCliAux = '3421' . str_pad((string) $client->id, 4, '0', STR_PAD_LEFT);
    expect($caLines)->toHaveCount(2);
    expect($caLines->first()->journal->code)->toBe(AccountingJournal::CODE_CA);
    expect($caLines->first()->document_ref)->toBe('ESP-CLI-2026-01');
    $caByAcc = $caLines->keyBy('general_account_code');
    expect((string) $caByAcc['5161']->debit)->toBe('5000.00');
    expect((string) $caByAcc['5161']->credit)->toBe('0.00');
    expect((string) $caByAcc['3421']->debit)->toBe('0.00');
    expect((string) $caByAcc['3421']->credit)->toBe('5000.00');
    expect($caByAcc['3421']->auxiliary_account_code)->toBe($expectedCliAux);

    // 4. Unmapped `offset` payment is BLOCKED and reported — NEVER guessed
    $offsetPayRes = $this->postJson('/api/client_payments', [
        'date' => '2026-05-15',
        'client_id' => $client->id,
        'payment_type' => 'offset',
        'amount' => 1250.00,
        'reference' => 'COMP-2026-01',
    ]);
    // Business CRUD remains non-fatal
    $offsetPayRes->assertCreated();
    $offsetPayment = ClientPayment::findOrFail((int) $offsetPayRes->json('payment.id'));

    // Zero accounting entries created for unmapped offset payment
    expect(
        AccountingEntry::where('source_type', AccountingEntry::SOURCE_CLIENT_PAYMENT)
            ->where('source_id', $offsetPayment->id)
            ->count()
    )->toBe(0);

    // Direct posting call reports explicit unmapped_account blocker
    $blockedOffset = app(AccountingAutoPostingService::class)->postClientPayment($offsetPayment, $actor);
    expect($blockedOffset['status'])->toBe('blocked');
    expect($blockedOffset['code'])->toBe('unmapped_account');

    // Preview completeness gate flags payment_offset mapping as unconfirmed/unmapped
    $preview = app(FecExportService::class)->preview(2026);
    expect($preview['ready_for_complete_export'])->toBeFalse();
    $mappingBlocker = collect($preview['blockers'])->firstWhere('code', 'unconfirmed_mappings');
    expect($mappingBlocker)->not->toBeNull();
    expect(collect($mappingBlocker['details'])->pluck('mapping_key')->all())->toContain('payment_offset');
});

// ============================================================================
// VALIDATION CHECK #3 — Sequential Continuous Numbering (20 Entries) & FY Isolation
// ============================================================================

test('validation check 3: 20 rapid-succession entries allocate strictly continuous 1..20 with zero gaps/duplicates, shared across lines, and isolated per fiscal year', function () {
    $actor = fecAccountantUser();
    app(AccountingReferenceDataService::class)->ensureSeeded(2026);
    app(AccountingReferenceDataService::class)->ensureSeeded(2027);
    $entryService = app(AccountingEntryService::class);

    // Create 20 entries in rapid succession for FY 2026 (alternating 2-line and 3-line entries)
    for ($i = 1; $i <= 20; $i++) {
        $isThreeLine = ($i % 2 === 0);
        $lines = $isThreeLine
            ? [
                ['general_account_code' => '3421', 'debit' => '1200.00', 'credit' => '0.00', 'label' => "Client #{$i}"],
                ['general_account_code' => '7111', 'debit' => '0.00', 'credit' => '1000.00', 'label' => "Vente HT #{$i}"],
                ['general_account_code' => '4455', 'debit' => '0.00', 'credit' => '200.00', 'label' => "TVA #{$i}"],
            ]
            : [
                ['general_account_code' => '5141', 'debit' => '1000.00', 'credit' => '0.00', 'label' => "Banque #{$i}"],
                ['general_account_code' => '3421', 'debit' => '0.00', 'credit' => '1000.00', 'label' => "Client #{$i}"],
            ];

        $created = $entryService->createEntry([
            'journal_code' => $isThreeLine ? AccountingJournal::CODE_VT : AccountingJournal::CODE_BQ,
            'fiscal_year' => 2026,
            'entry_date' => sprintf('2026-06-%02d', $i),
            'document_ref' => sprintf('DOC-2026-%03d', $i),
            'document_date' => sprintf('2026-06-%02d', $i),
            'label' => "Écriture séquentielle #{$i}",
            'source_type' => $isThreeLine ? AccountingEntry::SOURCE_CLIENT_INVOICE : AccountingEntry::SOURCE_CLIENT_PAYMENT,
            'source_id' => 1000 + $i,
        ], $lines, $actor);

        expect($created['entry_number'])->toBe($i);
        expect($created['is_balanced'])->toBeTrue();
    }

    // Verify strictly [1..20] with zero gaps and zero duplicates
    $numbers2026 = AccountingEntry::where('fiscal_year', 2026)
        ->select('entry_number')
        ->distinct()
        ->orderBy('entry_number')
        ->pluck('entry_number')
        ->map(fn ($n) => (int) $n)
        ->all();

    expect($numbers2026)->toBe(range(1, 20));
    expect((int) AccountingEntrySequence::findOrFail(2026)->last_entry_number)->toBe(20);

    // Verify every entry's lines share the same entry_number and contiguous line_numbers
    $grouped2026 = AccountingEntry::where('fiscal_year', 2026)
        ->orderBy('entry_number')
        ->orderBy('line_number')
        ->get()
        ->groupBy('entry_number');

    expect($grouped2026)->toHaveCount(20);
    foreach ($grouped2026 as $num => $entryLines) {
        $expectedLines = (((int) $num) % 2 === 0) ? 3 : 2;
        expect($entryLines)->toHaveCount($expectedLines);
        expect($entryLines->pluck('line_number')->map(fn ($v) => (int) $v)->all())->toBe(range(1, $expectedLines));
        $d = $entryLines->sum(fn ($l) => AccountingEntryService::toCents($l->debit));
        $c = $entryLines->sum(fn ($l) => AccountingEntryService::toCents($l->credit));
        expect($d)->toBe($c);
    }

    // Verify Fiscal Year isolation: FY 2027 independently starts sequentially from 1
    for ($j = 1; $j <= 3; $j++) {
        $created2027 = $entryService->createEntry([
            'journal_code' => AccountingJournal::CODE_BQ,
            'fiscal_year' => 2027,
            'entry_date' => sprintf('2027-01-%02d', $j),
            'document_ref' => sprintf('DOC-2027-%03d', $j),
            'document_date' => sprintf('2027-01-%02d', $j),
            'label' => "Écriture 2027 #{$j}",
            'source_type' => AccountingEntry::SOURCE_CLIENT_PAYMENT,
            'source_id' => 2000 + $j,
        ], [
            ['general_account_code' => '5141', 'debit' => '500.00', 'credit' => '0.00'],
            ['general_account_code' => '3421', 'debit' => '0.00', 'credit' => '500.00'],
        ], $actor);

        expect($created2027['entry_number'])->toBe($j);
    }

    $numbers2027 = AccountingEntry::where('fiscal_year', 2027)
        ->select('entry_number')
        ->distinct()
        ->orderBy('entry_number')
        ->pluck('entry_number')
        ->map(fn ($n) => (int) $n)
        ->all();

    expect($numbers2027)->toBe([1, 2, 3]);
    expect((int) AccountingEntrySequence::findOrFail(2027)->last_entry_number)->toBe(3);
    expect((int) AccountingEntrySequence::findOrFail(2026)->last_entry_number)->toBe(20);
});

// ============================================================================
// VALIDATION CHECK #4 — Validated Immutability + OD Reversal + Manual OD Rules
// ============================================================================

test('validation check 4: validated entries are immutable via API and Eloquent, OD reversal balances the year, and manual OD & source-link rules are enforced', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ])->assertOk();

    // Seed a draft VT entry via ClientInvoice
    $client = Client::create(['name' => 'Immutability Client SARL']);
    $invoice = ClientInvoice::create([
        'date' => '2026-07-01',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-IMM-2026-001'],
        'type_invoice' => 'local',
        'total_weight' => 400,
        'total_price' => 10000.00,
        'subtotal_ht' => 10000.00,
        'tva_amount' => 2000.00,
        'total_ttc' => 12000.00,
    ]);
    $posted = app(AccountingAutoPostingService::class)->postClientInvoice($invoice, $actor);
    expect($posted['status'])->toBe('created');
    $entryNumber = (int) $posted['entry']['entry_number'];

    // Attempting to reverse a DRAFT entry is rejected (422)
    $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/reverse", [
        'justification' => 'Tentative extourne sur brouillon',
    ])->assertStatus(422);

    // Direct Eloquent mutation/deletion on DRAFT lines (other than draft->validated) is ALSO rejected
    $draftLine = AccountingEntry::where('fiscal_year', 2026)
        ->where('entry_number', $entryNumber)
        ->firstOrFail();
    expect(fn () => $draftLine->update(['label' => 'Mutated Draft']))
        ->toThrow(AccountingImmutabilityException::class);
    expect(fn () => $draftLine->delete())
        ->toThrow(AccountingImmutabilityException::class);

    // 1. Validate entry via API
    AuditLog::query()->delete();
    $valRes = $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/validate");
    $valRes->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('entry.status', AccountingEntry::STATUS_VALIDATED)
        ->assertJsonPath('entry.is_immutable', true);
    expect($valRes->json('entry.validated_at'))->not->toBeNull();

    // Verify AuditLog recorded WITHOUT leaking sensitive financial amounts or account codes
    $valAudit = AuditLog::where('auditable_type', 'AccountingEntry')
        ->where('action', 'validated')
        ->where('auditable_id', $entryNumber)
        ->first();
    expect($valAudit)->not->toBeNull();
    expect((int) $valAudit->user_id)->toBe($actor->id);
    fecAssertAuditLogSanitized($valAudit, ['12000', '10000', '2000', '3421', '7111', '4455']);

    // Re-validating an already validated entry fails with 422
    $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/validate")
        ->assertStatus(422);

    // 2. API immutability enforcement (PUT / PATCH / DELETE -> 422 accounting_entry_immutable)
    $this->putJson("/api/accounting/fec/entries/2026/{$entryNumber}", ['label' => 'Hack'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'accounting_entry_immutable');
    $this->patchJson("/api/accounting/fec/entries/2026/{$entryNumber}", ['label' => 'Hack'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'accounting_entry_immutable');
    $this->deleteJson("/api/accounting/fec/entries/2026/{$entryNumber}")
        ->assertStatus(422)
        ->assertJsonPath('error', 'accounting_entry_immutable');

    // 3. Direct Eloquent update() and delete() on validated entry throw AccountingImmutabilityException
    $validatedLine = AccountingEntry::where('fiscal_year', 2026)
        ->where('entry_number', $entryNumber)
        ->firstOrFail();
    expect($validatedLine->status)->toBe(AccountingEntry::STATUS_VALIDATED);
    expect(fn () => $validatedLine->update(['label' => 'Tampered Validated']))
        ->toThrow(AccountingImmutabilityException::class);
    expect(fn () => $validatedLine->update(['debit' => 99999.00]))
        ->toThrow(AccountingImmutabilityException::class);
    expect(fn () => $validatedLine->delete())
        ->toThrow(AccountingImmutabilityException::class);

    // 4. Reversal without justification -> 422
    $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/reverse", [
        'justification' => '',
    ])->assertStatus(422);
    $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/reverse", [
        'justification' => 'abc',
    ])->assertStatus(422);

    // 5. Valid reversal (extourne) with justification -> 201 balanced OD entry swapping debit/credit
    $revRes = $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/reverse", [
        'justification' => 'Annulation facture émise en double suite à erreur de saisie',
    ]);
    $revRes->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('reversal_entry.journal_code', AccountingJournal::CODE_OD)
        ->assertJsonPath('reversal_entry.reversed_fiscal_year', 2026)
        ->assertJsonPath('reversal_entry.reversed_entry_number', $entryNumber)
        ->assertJsonPath('reversal_entry.source_type', AccountingEntry::SOURCE_REVERSAL)
        ->assertJsonPath('reversal_entry.is_balanced', true);

    $revNumber = (int) $revRes->json('reversal_entry.entry_number');
    expect($revNumber)->toBe($entryNumber + 1);

    // Validate reversal and assert annual debit === credit and net per account === 0.00
    $this->postJson("/api/accounting/fec/entries/2026/{$revNumber}/validate")->assertOk();

    $origLines = AccountingEntry::where('fiscal_year', 2026)->where('entry_number', $entryNumber)->orderBy('line_number')->get();
    $revLines = AccountingEntry::where('fiscal_year', 2026)->where('entry_number', $revNumber)->orderBy('line_number')->get();
    expect($revLines)->toHaveCount($origLines->count());

    foreach ($origLines as $idx => $orig) {
        expect($revLines[$idx]->general_account_code)->toBe($orig->general_account_code);
        expect((string) $revLines[$idx]->debit)->toBe((string) $orig->credit);
        expect((string) $revLines[$idx]->credit)->toBe((string) $orig->debit);
    }

    // Net balance per account across original + reversal is exactly 0 cents
    foreach (['3421', '7111', '4455'] as $accCode) {
        $accRows = AccountingEntry::where('fiscal_year', 2026)->where('general_account_code', $accCode)->get();
        $net = $accRows->sum(fn ($l) => AccountingEntryService::toCents($l->debit) - AccountingEntryService::toCents($l->credit));
        expect($net)->toBe(0);
    }

    // 6. Double-reversal is rejected (422)
    $this->postJson("/api/accounting/fec/entries/2026/{$entryNumber}/reverse", [
        'justification' => 'Seconde tentative d extourne interdite',
    ])->assertStatus(422);

    // 7. Manual OD validation rules: missing justification -> 422; unbalanced -> 422 (no plug line!); valid balanced -> 201
    $this->postJson('/api/accounting/fec/entries/manual-od', [
        'fiscal_year' => 2026,
        'entry_date' => '2026-07-15',
        'label' => 'OD sans justification',
        'justification' => '',
        'lines' => [
            ['general_account_code' => '6111', 'debit' => 1000, 'credit' => 0],
            ['general_account_code' => '5141', 'debit' => 0, 'credit' => 1000],
        ],
    ])->assertStatus(422);

    $countBeforeUnbalanced = AccountingEntry::count();
    $unbalancedRes = $this->postJson('/api/accounting/fec/entries/manual-od', [
        'fiscal_year' => 2026,
        'entry_date' => '2026-07-15',
        'label' => 'OD déséquilibrée',
        'justification' => 'Test refus écriture déséquilibrée sans ligne d ajustement',
        'lines' => [
            ['general_account_code' => '6111', 'debit' => 1000, 'credit' => 0],
            ['general_account_code' => '5141', 'debit' => 0, 'credit' => 950],
        ],
    ]);
    $unbalancedRes->assertStatus(422);
    expect(AccountingEntry::count())->toBe($countBeforeUnbalanced);

    $validOdRes = $this->postJson('/api/accounting/fec/entries/manual-od', [
        'fiscal_year' => 2026,
        'entry_date' => '2026-07-16',
        'label' => 'Reclassement charges emballage',
        'justification' => 'Reclassement comptable validé par expert-comptable',
        'document_ref' => 'OD-REC-2026-01',
        'document_date' => '2026-07-16',
        'lines' => [
            ['general_account_code' => '6122', 'debit' => 2500.50, 'credit' => 0],
            ['general_account_code' => '6111', 'debit' => 0, 'credit' => 2500.50],
        ],
    ]);
    $validOdRes->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('entry.journal_code', AccountingJournal::CODE_OD)
        ->assertJsonPath('entry.source_type', AccountingEntry::SOURCE_MANUAL_OD)
        ->assertJsonPath('entry.total_debit', '2500.50')
        ->assertJsonPath('entry.total_credit', '2500.50')
        ->assertJsonPath('entry.is_balanced', true);

    // 8. Non-OD entry without source_type/source_id is strictly refused
    $entryService = app(AccountingEntryService::class);
    $threwMissingSource = false;
    try {
        $entryService->createEntry([
            'journal_code' => AccountingJournal::CODE_VT,
            'fiscal_year' => 2026,
            'entry_date' => '2026-07-20',
            'document_ref' => 'NO-SOURCE-001',
            'document_date' => '2026-07-20',
            'label' => 'Vente sans pièce source',
            'source_type' => null,
            'source_id' => null,
        ], [
            ['general_account_code' => '3421', 'debit' => '500.00', 'credit' => '0.00'],
            ['general_account_code' => '7111', 'debit' => '0.00', 'credit' => '500.00'],
        ], $actor);
    } catch (AccountingValidationException $e) {
        $threwMissingSource = collect($e->blockers())->contains(fn ($b) => ($b['code'] ?? '') === 'missing_source_link');
    }
    expect($threwMissingSource)->toBeTrue();
});

// ============================================================================
// VALIDATION CHECK #5 — Complete 18-Field FEC Export + Round-Trip + AuditLog + Configurable Settings
// ============================================================================

test('validation check 5: complete 18-field FEC export passes round-trip re-import, isolates fiscal year, logs sanitized AuditLog, and honors dynamic format settings', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    CompanySetting::setValue('ice', '001921101000053');
    CompanySetting::setValue('company_name', 'VILLAMAR SARL');

    // Confirm mappings for both 2026 and 2027
    $this->postJson('/api/accounting/fec/mappings/confirm', ['fiscal_year' => 2026, 'confirm_all' => true])->assertOk();
    $this->postJson('/api/accounting/fec/mappings/confirm', ['fiscal_year' => 2027, 'confirm_all' => true])->assertOk();

    $client = Client::create(['name' => 'Iberia Fish Import']);
    $supplier = Supplier::create(['name' => 'Flotte Dakhla SARL']);
    $autoPosting = app(AccountingAutoPostingService::class);
    $entryService = app(AccountingEntryService::class);

    // Seed FY 2026 documents: ClientInvoice (3 lines), ClientPayment (2 lines), SupplierInvoice (3 lines) => 3 entries, 8 lines
    $inv2026 = ClientInvoice::create([
        'date' => '2026-03-10',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-2026-100'],
        'type_invoice' => 'local',
        'total_weight' => 1000,
        'total_price' => 10000.00,
        'subtotal_ht' => 10000.00,
        'tva_amount' => 2000.00,
        'total_ttc' => 12000.00,
    ]);
    $pay2026 = ClientPayment::create([
        'date' => '2026-03-20',
        'client_id' => $client->id,
        'client_invoice_id' => $inv2026->id,
        'payment_type' => 'bank_transfer',
        'amount' => 12000.00,
        'reference' => 'VIR-CLI-100',
    ]);
    $supInv2026 = SupplierInvoice::create([
        'date' => '2026-03-25',
        'supplier_id' => $supplier->id,
        'tracking_numbers' => ['FF-2026-200'],
        'type_invoice' => 'local',
        'total_weight' => 800,
        'total_price' => 8000.00,
        'subtotal_ht' => 8000.00,
        'tva_amount' => 1600.00,
        'total_ttc' => 9600.00,
    ]);

    expect($autoPosting->postClientInvoice($inv2026, $actor)['status'])->toBe('created');
    expect($autoPosting->postClientPayment($pay2026, $actor)['status'])->toBe('created');
    expect($autoPosting->postSupplierInvoice($supInv2026, $actor)['status'])->toBe('created');
    $entryService->validateBatch(2026, [1, 2, 3], $actor);

    // Seed FY 2027 validated entry to prove strict cross-year isolation in 2026 export
    $inv2027 = ClientInvoice::create([
        'date' => '2027-01-15',
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-2027-999'],
        'type_invoice' => 'local',
        'total_weight' => 200,
        'total_price' => 5000.00,
        'subtotal_ht' => 5000.00,
        'tva_amount' => 0.00,
        'total_ttc' => 5000.00,
    ]);
    expect($autoPosting->postClientInvoice($inv2027, $actor)['status'])->toBe('created');
    $entryService->validateEntry(2027, 1, $actor);

    // Verify overview exposes honest legal disclaimer (Safeguard #12) and ready_complete = true
    $overviewRes = $this->getJson('/api/accounting/fec/overview?year=2026');
    $overviewRes->assertOk()
        ->assertJsonPath('preview.can_export_complete', true)
        ->assertJsonPath('preview.summary.validated_entries_count', 3)
        ->assertJsonPath('preview.summary.validated_lines_count', 8)
        ->assertJsonPath('preview.summary.is_balanced', true)
        ->assertJsonPath('preview.summary.sequence_ok', true);
    expect((string) $overviewRes->json('preview.legal_notice_fr'))->toContain('737');

    // 1. Default format complete export (CSV, ';', UTF-8, ',', YYYYMMDD, FEC-{ice}-{year}.csv)
    AuditLog::query()->delete();
    $exportRes = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $exportRes->assertOk();

    $content = (string) $exportRes->getContent();
    $expectedSha = hash('sha256', $content);

    expect($exportRes->headers->get('Content-Disposition'))->toContain('FEC-001921101000053-2026.csv');
    expect($exportRes->headers->get('X-FEC-Export-Mode'))->toBe('complete');
    expect($exportRes->headers->get('X-FEC-File-Sha256'))->toBe($expectedSha);
    expect($exportRes->headers->get('X-FEC-Entry-Count'))->toBe('3');
    expect($exportRes->headers->get('X-FEC-Line-Count'))->toBe('8');

    // Round-trip re-parse using FecExportService::parseExportCsv()
    $settings = app(AccountingReferenceDataService::class)->getOrCreateSettings();
    $parsed = app(FecExportService::class)->parseExportCsv($content, $settings);

    expect($parsed['headers'])->toBe(FecExportService::FEC_HEADERS);
    expect($parsed['headers'])->toHaveCount(18);
    expect($parsed['rows'])->toHaveCount(8);

    // Verify exact ordering by EcritureNum and zero leakage from 2027
    expect(array_column($parsed['rows'], 'EcritureNum'))->toBe(['1', '1', '1', '2', '2', '3', '3', '3']);
    expect($content)->not->toContain('FC-2027-999');

    // Exact round-trip field-by-field fidelity against DB rows
    $dbLines = AccountingEntry::with('journal')
        ->where('fiscal_year', 2026)
        ->where('status', AccountingEntry::STATUS_VALIDATED)
        ->orderBy('entry_number')
        ->orderBy('line_number')
        ->get();

    $parsedDebitCents = 0;
    $parsedCreditCents = 0;

    foreach ($dbLines as $idx => $dbLine) {
        $row = $parsed['rows'][$idx];
        expect($row['JournalCode'])->toBe($dbLine->journal->code);
        expect($row['JournalLib'])->toBe($dbLine->journal->label);
        expect($row['EcritureNum'])->toBe((string) $dbLine->entry_number);
        expect($row['EcritureDate'])->toBe($dbLine->entry_date->format('Ymd'));
        expect($row['CompteNum'])->toBe($dbLine->general_account_code);
        expect($row['CompteLib'])->toBe($dbLine->general_account_label);
        expect($row['CompAuxNum'])->toBe((string) ($dbLine->auxiliary_account_code ?? ''));
        expect($row['CompAuxLib'])->toBe((string) ($dbLine->auxiliary_account_label ?? ''));
        expect($row['PieceRef'])->toBe((string) $dbLine->document_ref);
        expect($row['PieceDate'])->toBe($dbLine->document_date->format('Ymd'));
        expect($row['EcritureLib'])->toBe($dbLine->label);
        expect($row['ValidDate'])->toBe($dbLine->validated_at->format('Ymd'));

        $rowDebitCents = AccountingEntryService::toCents($row['Debit']);
        $rowCreditCents = AccountingEntryService::toCents($row['Credit']);
        expect($rowDebitCents)->toBe(AccountingEntryService::toCents($dbLine->debit));
        expect($rowCreditCents)->toBe(AccountingEntryService::toCents($dbLine->credit));
        $parsedDebitCents += $rowDebitCents;
        $parsedCreditCents += $rowCreditCents;
    }

    // Total Debit === Total Credit === (12 000 + 12 000 + 9 600) = 33 600.00 MAD
    expect($parsedDebitCents)->toBe(3360000);
    expect($parsedCreditCents)->toBe(3360000);

    // Verify AccountingFecExport record persisted
    $exportRecord = AccountingFecExport::where('fiscal_year', 2026)->latest('id')->first();
    expect($exportRecord)->not->toBeNull();
    expect($exportRecord->export_mode)->toBe('complete');
    expect($exportRecord->filename)->toBe('FEC-001921101000053-2026.csv');
    expect((int) $exportRecord->entry_count)->toBe(3);
    expect((int) $exportRecord->line_count)->toBe(8);
    expect($exportRecord->file_sha256)->toBe($expectedSha);
    expect((int) $exportRecord->exported_by)->toBe($actor->id);

    // Verify AuditLog persisted with hash & counts, and ZERO sensitive financial amounts/accounts
    $exportAudit = AuditLog::where('auditable_type', 'FecExport')
        ->where('action', 'exported')
        ->where('auditable_id', $exportRecord->id)
        ->first();
    expect($exportAudit)->not->toBeNull();
    expect((int) $exportAudit->user_id)->toBe($actor->id);
    expect($exportAudit->new_values['file_sha256'])->toBe($expectedSha);
    expect((int) $exportAudit->new_values['fiscal_year'])->toBe(2026);
    expect((int) $exportAudit->new_values['entry_count'])->toBe(3);
    expect((int) $exportAudit->new_values['line_count'])->toBe(8);
    fecAssertAuditLogSanitized($exportAudit, ['33600', '12000', '10000', '9600', '3421', '7111', '4411']);

    // 2. Dynamically update format settings via PUT /api/accounting/fec/settings and re-export
    $settingsUpdate = $this->putJson('/api/accounting/fec/settings', [
        'separator' => '|',
        'encoding' => 'UTF-8-BOM',
        'decimal_separator' => '.',
        'date_format' => 'YYYY-MM-DD',
        'filename_pattern' => 'CUSTOM_FEC_{ice}_{exercice}.txt',
    ]);
    $settingsUpdate->assertOk()
        ->assertJsonPath('settings.separator', '|')
        ->assertJsonPath('settings.encoding', 'UTF-8-BOM')
        ->assertJsonPath('settings.decimal_separator', '.')
        ->assertJsonPath('settings.date_format', 'YYYY-MM-DD')
        ->assertJsonPath('settings.filename_pattern', 'CUSTOM_FEC_{ice}_{exercice}.txt');

    $customExportRes = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $customExportRes->assertOk();
    $customBytes = (string) $customExportRes->getContent();

    // Must start with UTF-8 BOM
    expect(str_starts_with($customBytes, "\xEF\xBB\xBF"))->toBeTrue();
    expect($customExportRes->headers->get('Content-Disposition'))->toContain('CUSTOM_FEC_001921101000053_2026.txt');

    // First line after BOM uses '|' separator
    $withoutBom = substr($customBytes, 3);
    $firstLine = strtok($withoutBom, "\r\n");
    expect($firstLine)->toBe(implode('|', FecExportService::FEC_HEADERS));

    // Re-parse using updated settings -> exact 18 headers, YYYY-MM-DD dates, '.' decimals, balanced totals
    $updatedSettings = AccountingFecSetting::firstOrFail();
    $customParsed = app(FecExportService::class)->parseExportCsv($customBytes, $updatedSettings);
    expect($customParsed['headers'])->toBe(FecExportService::FEC_HEADERS);
    expect($customParsed['rows'])->toHaveCount(8);
    expect($customParsed['rows'][0]['EcritureDate'])->toBe('2026-03-10');
    expect($customParsed['rows'][0]['Debit'])->toBe('12000.00');

    // 3. Verify TAB separator handling via BOTH canonical 'tab' AND literal "\t" (surviving TrimStrings middleware)
    $this->putJson('/api/accounting/fec/settings', [
        'separator' => 'tab',
        'encoding' => 'UTF-8',
        'decimal_separator' => ',',
        'date_format' => 'YYYYMMDD',
        'filename_pattern' => 'FEC-{ice}-{year}.tsv',
    ])->assertOk()
        ->assertJsonPath('settings.separator', 'tab');

    $this->putJson('/api/accounting/fec/settings', [
        'separator' => "\t",
    ])->assertOk()
        ->assertJsonPath('settings.separator', 'tab');

    $tabSettings = AccountingFecSetting::firstOrFail();
    expect($tabSettings->separator)->toBe('tab');
    expect($tabSettings->resolvedSeparator())->toBe("\t");

    $tabExportRes = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $tabExportRes->assertOk();
    $tabBytes = (string) $tabExportRes->getContent();
    expect($tabExportRes->headers->get('Content-Disposition'))->toContain('FEC-001921101000053-2026.tsv');

    $tabHeaderLine = strtok($tabBytes, "\r\n");
    expect($tabHeaderLine)->toBe(implode("\t", FecExportService::FEC_HEADERS));

    $tabParsed = app(FecExportService::class)->parseExportCsv($tabBytes, $tabSettings);
    expect($tabParsed['headers'])->toBe(FecExportService::FEC_HEADERS);
    expect($tabParsed['rows'])->toHaveCount(8);
    $tabDebitCents = array_sum(array_map(fn ($r) => AccountingEntryService::toCents($r['Debit']), $tabParsed['rows']));
    $tabCreditCents = array_sum(array_map(fn ($r) => AccountingEntryService::toCents($r['Credit']), $tabParsed['rows']));
    expect($tabDebitCents)->toBe(3360000);
    expect($tabCreditCents)->toBe(3360000);
});

// ============================================================================
// VALIDATION CHECK #6 — Idempotent Backfill CLI + Closed Year Block + Opening Balances (AN)
// ============================================================================

test('validation check 6: unconfirmed mappings block safely, Artisan backfill is idempotent, closed fiscal years block CLI and API, and opening balances use partner closing lines', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $client = Client::create(['name' => 'Backfill Client SA']);
    $supplier = Supplier::create(['name' => 'Backfill Supplier SARL']);
    $shipCat = ShippingCategory::create(['name' => 'Backfill Ship']);
    $chargeCat = ChargeCategory::create(['name' => 'Backfill Charge']);

    $shipping = Shipping::create([
        'date' => '2026-02-10',
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'total_weight' => 500,
        'total_price' => 6000.00,
        'allow_invoice' => true,
    ]);
    $charge = Charge::create([
        'date' => '2026-02-11',
        'charge_category_id' => $chargeCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 400,
        'total_price' => 4000.00,
        'allow_invoice' => true,
    ]);

    // 1. Create invoices & payments BEFORE confirming mappings -> CRUD succeeds (non-fatal) & 0 entries posted
    $this->postJson('/api/client_invoice', [
        'date' => '2026-02-10',
        'client_id' => $client->id,
        'tracking_numbers' => ['BF-FC-01'],
        'shipping_ids' => [$shipping->id],
        'tva_rate' => 20,
    ])->assertOk();

    $this->postJson('/api/supplier_invoice', [
        'date' => '2026-02-11',
        'supplier_id' => $supplier->id,
        'tracking_numbers' => ['BF-FF-01'],
        'charge_ids' => [$charge->id],
        'tva_rate' => 20,
    ])->assertOk();

    $this->postJson('/api/client_payments', [
        'date' => '2026-02-15',
        'client_id' => $client->id,
        'payment_type' => 'cash',
        'amount' => 3000.00,
        'reference' => 'BF-CA-01',
    ])->assertCreated();

    $this->postJson('/api/supplier_payments', [
        'date' => '2026-02-16',
        'supplier_id' => $supplier->id,
        'payment_type' => 'bank_transfer',
        'amount' => 4800.00,
        'reference' => 'BF-BQ-01',
    ])->assertCreated();

    expect(AccountingEntry::count())->toBe(0);

    // Backfill while mappings are UNCONFIRMED -> creates 0 entries and reports 4 unconfirmed_mapping anomalies
    $unconfirmedExit = Artisan::call('accounting:backfill-entries', ['--year' => 2026]);
    $unconfirmedSummary = fecParseBackfillCliJson(Artisan::output());
    expect($unconfirmedExit)->toBe(0);
    expect($unconfirmedSummary['created_entries'])->toBe(0);
    expect($unconfirmedSummary['blocked_anomalies'])->toBe(4);
    expect(AccountingEntry::count())->toBe(0);

    // 2. Confirm FY 2026 mappings -> First backfill creates 4 balanced draft entries
    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ])->assertOk();

    $firstRunExit = Artisan::call('accounting:backfill-entries', ['--year' => 2026]);
    $firstRunSummary = fecParseBackfillCliJson(Artisan::output());
    expect($firstRunExit)->toBe(0);
    expect($firstRunSummary['created_entries'])->toBe(4);
    expect($firstRunSummary['skipped_existing'])->toBe(0);
    expect($firstRunSummary['blocked_anomalies'])->toBe(0);

    $distinctEntriesAfterFirst = AccountingEntry::where('fiscal_year', 2026)
        ->distinct()
        ->count('entry_number');
    expect($distinctEntriesAfterFirst)->toBe(4);
    expect(AccountingEntry::where('fiscal_year', 2026)->count())->toBe(10); // 3 + 3 + 2 + 2 lines

    // 3. Second backfill run -> strictly IDEMPOTENT (0 created, 4 skipped_existing)
    $secondRunExit = Artisan::call('accounting:backfill-entries', ['--year' => 2026]);
    $secondRunSummary = fecParseBackfillCliJson(Artisan::output());
    expect($secondRunExit)->toBe(0);
    expect($secondRunSummary['created_entries'])->toBe(0);
    expect($secondRunSummary['skipped_existing'])->toBe(4);
    expect($secondRunSummary['blocked_anomalies'])->toBe(0);

    $distinctEntriesAfterSecond = AccountingEntry::where('fiscal_year', 2026)
        ->distinct()
        ->count('entry_number');
    expect($distinctEntriesAfterSecond)->toBe(4);
    expect(AccountingEntry::where('fiscal_year', 2026)->count())->toBe(10);

    // 4. Seed closed prior year 2025 with partner closing lines (and intentionally mismatched header carried_forward)
    $supClosing2025 = FiscalYearClosing::create([
        'year' => 2025,
        'closing_date' => '2025-12-31',
        'total_invoices' => 10000.00,
        'total_payments' => 2500.00,
        'carried_forward' => 999999.00, // Bogus header total — MUST NOT be used
        'is_closed' => true,
    ]);
    FiscalYearClosingLine::create([
        'fiscal_year_closing_id' => $supClosing2025->id,
        'supplier_id' => $supplier->id,
        'invoice_total' => 10000.00,
        'payment_total' => 2500.00,
        'balance' => 7500.00,
    ]);

    $cliClosing2025 = ClientFiscalYearClosing::create([
        'year' => 2025,
        'closing_date' => '2025-12-31',
        'total_invoices' => 8200.00,
        'total_payments' => 4000.00,
        'carried_forward' => 888888.00, // Bogus legacy client header — MUST NOT be used
        'is_closed' => true,
    ]);
    ClientFiscalYearClosingLine::create([
        'client_fiscal_year_closing_id' => $cliClosing2025->id,
        'client_id' => $client->id,
        'total_invoices' => 8200.00,
        'total_payments' => 4000.00,
        'carry_forward' => 0.00,
        'balance' => 4200.00,
    ]);

    // 5. Generate Opening Balances (AN) for 2026 via API
    $openRes = $this->postJson('/api/accounting/fec/opening-balances', [
        'fiscal_year' => 2026,
    ]);
    $openRes->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('report.created_entries', 2)
        ->assertJsonPath('report.skipped_existing', 0)
        ->assertJsonPath('report.blocked_anomalies', 0);

    // Supplier AN entry on 2026-01-01: D 1169 7500.00 / C 4411/4411xxxx 7500.00
    $supAnLines = AccountingEntry::with('journal')
        ->where('fiscal_year', 2026)
        ->where('source_type', AccountingEntry::SOURCE_OPENING_SUPPLIER)
        ->where('source_id', $supplier->id)
        ->get();
    expect($supAnLines)->toHaveCount(2);
    expect($supAnLines->first()->journal->code)->toBe(AccountingJournal::CODE_AN);
    expect($supAnLines->first()->entry_date->toDateString())->toBe('2026-01-01');
    $supAnByAcc = $supAnLines->keyBy('general_account_code');
    expect((string) $supAnByAcc['1169']->debit)->toBe('7500.00');
    expect((string) $supAnByAcc['4411']->credit)->toBe('7500.00');

    // Client AN entry on 2026-01-01: D 3421/3421xxxx 4200.00 / C 1161 4200.00
    $cliAnLines = AccountingEntry::with('journal')
        ->where('fiscal_year', 2026)
        ->where('source_type', AccountingEntry::SOURCE_OPENING_CLIENT)
        ->where('source_id', $client->id)
        ->get();
    expect($cliAnLines)->toHaveCount(2);
    expect($cliAnLines->first()->journal->code)->toBe(AccountingJournal::CODE_AN);
    expect($cliAnLines->first()->entry_date->toDateString())->toBe('2026-01-01');
    $cliAnByAcc = $cliAnLines->keyBy('general_account_code');
    expect((string) $cliAnByAcc['3421']->debit)->toBe('4200.00');
    expect((string) $cliAnByAcc['1161']->credit)->toBe('4200.00');

    // Re-running opening balances is strictly idempotent (0 created, 2 skipped)
    $openSecondRes = $this->postJson('/api/accounting/fec/opening-balances', [
        'fiscal_year' => 2026,
    ]);
    $openSecondRes->assertOk()
        ->assertJsonPath('report.created_entries', 0)
        ->assertJsonPath('report.skipped_existing', 2);

    // 6. Closed Fiscal Year (2025) MUST block both Artisan command (non-zero exit) and API (422)
    $closedCliExit = Artisan::call('accounting:backfill-entries', ['--year' => 2025]);
    expect($closedCliExit)->not->toBe(0);
    expect(Artisan::output())->toContain('clôturé');

    $this->postJson('/api/accounting/fec/backfill', [
        'fiscal_year' => 2025,
    ])->assertStatus(422)
        ->assertJsonPath('blockers.0.code', 'fiscal_year_closed');

    $this->postJson('/api/accounting/fec/opening-balances', [
        'fiscal_year' => 2025,
    ])->assertStatus(422)
        ->assertJsonPath('blockers.0.code', 'fiscal_year_closed');
});

// ============================================================================
// VALIDATION CHECK #7 — Pre-Export Completeness Gate (Complete vs Partial)
// ============================================================================

test('validation check 7: pre-export completeness gate blocks unconfirmed mappings, unvalidated drafts, unbalanced entries, sequence gaps, missing doc refs, source anomalies, and enforces PARTIAL rules', function () {
    $actor = fecAccountantUser();
    Sanctum::actingAs($actor);

    $client = Client::create(['name' => 'Gatekeeper Client SA']);
    $autoPosting = app(AccountingAutoPostingService::class);
    $entryService = app(AccountingEntryService::class);

    // A. Unconfirmed CGNC mapping -> complete export blocked (422) with French blocker
    $unconfExport = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $unconfExport->assertStatus(422);
    expect(collect($unconfExport->json('blockers'))->pluck('code')->all())->toContain('unconfirmed_mappings');
    expect((string) $unconfExport->json('message'))->toContain('bloqué');

    // Confirm mappings and create 2 entries (#1 validated, #2 left as unvalidated draft)
    $this->postJson('/api/accounting/fec/mappings/confirm', [
        'fiscal_year' => 2026,
        'confirm_all' => true,
    ])->assertOk();

    $inv1 = ClientInvoice::create([
        'date' => '2026-08-01',
        'client_id' => $client->id,
        'tracking_numbers' => ['GATE-001'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 2000.00,
        'subtotal_ht' => 2000.00,
        'tva_amount' => 400.00,
        'total_ttc' => 2400.00,
    ]);
    $inv2 = ClientInvoice::create([
        'date' => '2026-08-02',
        'client_id' => $client->id,
        'tracking_numbers' => ['GATE-002'],
        'type_invoice' => 'local',
        'total_weight' => 100,
        'total_price' => 3000.00,
        'subtotal_ht' => 3000.00,
        'tva_amount' => 600.00,
        'total_ttc' => 3600.00,
    ]);

    expect($autoPosting->postClientInvoice($inv1, $actor)['status'])->toBe('created');
    expect($autoPosting->postClientInvoice($inv2, $actor)['status'])->toBe('created');
    $entryService->validateEntry(2026, 1, $actor);

    // B. Unvalidated draft (#2) left in scope -> complete export blocked (422)
    $draftBlocked = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $draftBlocked->assertStatus(422);
    expect(collect($draftBlocked->json('blockers'))->pluck('code')->all())->toContain('unvalidated_drafts');

    // Partial export while allow_partial_export = false -> blocked (422)
    $partialDisabled = $this->getJson('/api/accounting/fec/export?year=2026&mode=partial');
    $partialDisabled->assertStatus(422);
    expect(collect($partialDisabled->json('blockers'))->pluck('code')->all())->toContain('partial_export_disabled');

    // Enable allow_partial_export = true -> mode=partial succeeds with PARTIAL- filename prefix & header, while complete stays blocked
    $this->putJson('/api/accounting/fec/settings', [
        'allow_partial_export' => true,
    ])->assertOk();

    $partialOk = $this->getJson('/api/accounting/fec/export?year=2026&mode=partial');
    $partialOk->assertOk();
    expect($partialOk->headers->get('X-FEC-Export-Mode'))->toBe('partial');
    expect($partialOk->headers->get('Content-Disposition'))->toContain('PARTIAL-FEC-001921101000053-2026.csv');
    expect($partialOk->headers->get('X-FEC-Entry-Count'))->toBe('1');
    expect($partialOk->getContent())->toContain('GATE-001');
    expect($partialOk->getContent())->not->toContain('GATE-002');

    // Complete export MUST still be blocked because draft #2 exists
    $this->getJson('/api/accounting/fec/export?year=2026&mode=complete')->assertStatus(422);

    // C. Deliberately unbalanced entry injected directly via DB::table -> blocks BOTH complete AND partial!
    $vtJournalId = (int) AccountingJournal::where('code', AccountingJournal::CODE_VT)->value('id');
    $corruptUnbalancedId = DB::table('accounting_entries')->insertGetId([
        'journal_id' => $vtJournalId,
        'fiscal_year' => 2026,
        'entry_number' => 3,
        'line_number' => 1,
        'entry_date' => '2026-08-03',
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'CORRUPT-UNBAL-3',
        'document_date' => '2026-08-03',
        'label' => 'Ligne déséquilibrée corrompue',
        'debit' => 500.00,
        'credit' => 0.00,
        'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
        'source_id' => 99991,
        'status' => AccountingEntry::STATUS_DRAFT,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $unbalComplete = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $unbalComplete->assertStatus(422);
    expect(collect($unbalComplete->json('blockers'))->pluck('code')->all())->toContain('unbalanced_entry');

    $unbalPartial = $this->getJson('/api/accounting/fec/export?year=2026&mode=partial');
    $unbalPartial->assertStatus(422);
    expect(collect($unbalPartial->json('blockers'))->pluck('code')->all())->toContain('unbalanced_entry');

    DB::table('accounting_entries')->where('id', $corruptUnbalancedId)->delete();

    // D. Sequence gap (entries #1, #2 validated + #4 inserted skipping #3) -> blocks BOTH complete AND partial!
    $entryService->validateEntry(2026, 2, $actor);
    $gapIds = [];
    $gapIds[] = DB::table('accounting_entries')->insertGetId([
        'journal_id' => $vtJournalId,
        'fiscal_year' => 2026,
        'entry_number' => 4,
        'line_number' => 1,
        'entry_date' => '2026-08-04',
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'GAP-DOC-4',
        'document_date' => '2026-08-04',
        'label' => 'Écriture après rupture',
        'debit' => 100.00,
        'credit' => 0.00,
        'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
        'source_id' => 99992,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $gapIds[] = DB::table('accounting_entries')->insertGetId([
        'journal_id' => $vtJournalId,
        'fiscal_year' => 2026,
        'entry_number' => 4,
        'line_number' => 2,
        'entry_date' => '2026-08-04',
        'general_account_code' => '7111',
        'general_account_label' => 'Ventes de marchandises au Maroc',
        'document_ref' => 'GAP-DOC-4',
        'document_date' => '2026-08-04',
        'label' => 'Écriture après rupture',
        'debit' => 0.00,
        'credit' => 100.00,
        'source_type' => AccountingEntry::SOURCE_CLIENT_INVOICE,
        'source_id' => 99992,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $gapComplete = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $gapComplete->assertStatus(422);
    expect(collect($gapComplete->json('blockers'))->pluck('code')->all())->toContain('sequence_gap');

    $gapPartial = $this->getJson('/api/accounting/fec/export?year=2026&mode=partial');
    $gapPartial->assertStatus(422);
    expect(collect($gapPartial->json('blockers'))->pluck('code')->all())->toContain('sequence_gap');

    DB::table('accounting_entries')->whereIn('id', $gapIds)->delete();

    // E. Missing document reference on a validated entry -> blocks BOTH complete AND partial!
    DB::table('accounting_entries')
        ->where('fiscal_year', 2026)
        ->where('entry_number', 2)
        ->update(['document_ref' => null]);

    $missingDocRes = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $missingDocRes->assertStatus(422);
    expect(collect($missingDocRes->json('blockers'))->pluck('code')->all())->toContain('missing_document');

    DB::table('accounting_entries')
        ->where('fiscal_year', 2026)
        ->where('entry_number', 2)
        ->update(['document_ref' => 'GATE-002']);

    // Sanity check: right now (clean 2 validated entries, no source anomalies), complete export passes!
    $this->getJson('/api/accounting/fec/export?year=2026&mode=complete')->assertOk();

    // F. Source anomalies: ClientInvoice with client_id = null AND HT + TVA != TTC -> blocked & reported (422)
    ClientInvoice::create([
        'date' => '2026-08-10',
        'client_id' => null,
        'tracking_numbers' => ['ANOM-NO-CLIENT'],
        'type_invoice' => 'local',
        'total_weight' => 50,
        'total_price' => 1000.00,
        'subtotal_ht' => 1000.00,
        'tva_amount' => 0.00,
        'total_ttc' => 1000.00,
    ]);
    ClientInvoice::create([
        'date' => '2026-08-11',
        'client_id' => $client->id,
        'tracking_numbers' => ['ANOM-BAD-TOTAL'],
        'type_invoice' => 'local',
        'total_weight' => 50,
        'total_price' => 1000.00,
        'subtotal_ht' => 1000.00,
        'tva_amount' => 200.00,
        'total_ttc' => 1500.00, // Deliberate HT + TVA != TTC discrepancy
    ]);

    $anomOverview = $this->getJson('/api/accounting/fec/overview?year=2026');
    $anomOverview->assertOk()
        ->assertJsonPath('preview.can_export_complete', false)
        ->assertJsonPath('preview.summary.source_anomalies_count', 2);

    $anomCodes = collect($anomOverview->json('preview.source_anomalies'))->pluck('code')->all();
    expect($anomCodes)->toContain('missing_client');
    expect($anomCodes)->toContain('source_discrepancy');

    $anomExport = $this->getJson('/api/accounting/fec/export?year=2026&mode=complete');
    $anomExport->assertStatus(422);
    expect(collect($anomExport->json('blockers'))->pluck('code')->all())->toContain('source_anomalies');
});

// ============================================================================
// SAFEGUARD #9 — Zero Admin/Super Admin Bypass + Inactive Check + Granular RBAC
// ============================================================================

test('safeguard 9: Super Admin without explicit accounting.fec.* permissions gets 403 on ALL FEC routes, inactive user gets 403, fresh DB revocation works, and view-only user gets granular 200/403', function () {
    app(AccountingReferenceDataService::class)->ensureSeeded(2026);
    $accountId = (int) AccountingAccount::where('code', '7111')->value('id');

    // 1. Super Admin role (`is_super_admin = true`, named 'Super Admin', with wildcard `accounting.manage`, `accounting.chef`, `settings.manage`)
    //    WITHOUT verbatim `accounting.fec.*` keys -> MUST receive 403 on EVERY FEC route!
    $superAdmin = fecUser(
        ['accounting.chef', 'accounting.manage', 'settings.manage', 'users.manage'],
        true,
        'Super Admin',
        true
    );

    // Direct model & guard checks confirm zero Super Admin / wildcard bypass
    expect($superAdmin->role->hasPermission(AccountingFecPermissionGuard::PERM_VIEW))->toBeFalse();
    expect($superAdmin->role->hasPermission(AccountingFecPermissionGuard::PERM_EXPORT))->toBeFalse();
    expect(app(AccountingFecPermissionGuard::class)->hasExplicitPermission($superAdmin, AccountingFecPermissionGuard::PERM_VIEW))->toBeFalse();

    Sanctum::actingAs($superAdmin);

    $this->getJson('/api/accounting/fec/overview?year=2026')->assertForbidden();
    $this->getJson('/api/accounting/fec/entries?year=2026')->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/2026/1/validate')->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/2026/1/reverse', ['justification' => 'Blocked super admin'])->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/manual-od', [
        'fiscal_year' => 2026,
        'entry_date' => '2026-09-01',
        'label' => 'Blocked',
        'justification' => 'Blocked super admin',
        'lines' => [
            ['general_account_code' => '6111', 'debit' => 100, 'credit' => 0],
            ['general_account_code' => '5141', 'debit' => 0, 'credit' => 100],
        ],
    ])->assertForbidden();
    $this->putJson('/api/accounting/fec/entries/2026/1')->assertForbidden();
    $this->patchJson('/api/accounting/fec/entries/2026/1')->assertForbidden();
    $this->deleteJson('/api/accounting/fec/entries/2026/1')->assertForbidden();
    $this->getJson('/api/accounting/fec/accounts')->assertForbidden();
    $this->postJson('/api/accounting/fec/accounts', [
        'code' => '6199',
        'label' => 'Blocked account',
        'class' => 6,
    ])->assertForbidden();
    $this->putJson("/api/accounting/fec/accounts/{$accountId}", ['label' => 'Blocked update'])->assertForbidden();
    $this->getJson('/api/accounting/fec/mappings?year=2026')->assertForbidden();
    $this->putJson('/api/accounting/fec/mappings', [
        'fiscal_year' => 2026,
        'mappings' => [['mapping_key' => 'sales_local', 'account_code' => '7111']],
    ])->assertForbidden();
    $this->postJson('/api/accounting/fec/mappings/confirm', ['fiscal_year' => 2026, 'confirm_all' => true])->assertForbidden();
    $this->getJson('/api/accounting/fec/settings')->assertForbidden();
    $this->putJson('/api/accounting/fec/settings', ['separator' => '|'])->assertForbidden();
    $this->postJson('/api/accounting/fec/backfill', ['fiscal_year' => 2026])->assertForbidden();
    $this->postJson('/api/accounting/fec/opening-balances', ['fiscal_year' => 2026])->assertForbidden();
    $this->getJson('/api/accounting/fec/export?year=2026&mode=complete')->assertForbidden();

    // Private WS channel `accounting-fec` also denies Super Admin without explicit permission
    $this->postJson('/api/broadcasting/auth', [
        'channel_name' => 'private-accounting-fec',
        'socket_id' => '1234.5678',
    ])->assertForbidden();

    // 2. Inactive user (`is_active = false`) WITH ALL 5 explicit `accounting.fec.*` permissions -> 403 everywhere!
    $inactiveUser = fecUser(AccountingFecPermissionGuard::ALL_PERMISSIONS, false, 'InactiveAccountant', false);
    Sanctum::actingAs($inactiveUser);

    $this->getJson('/api/accounting/fec/overview?year=2026')->assertForbidden();
    $this->getJson('/api/accounting/fec/entries?year=2026')->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/2026/1/validate')->assertForbidden();
    $this->postJson('/api/accounting/fec/mappings/confirm', ['fiscal_year' => 2026])->assertForbidden();
    $this->putJson('/api/accounting/fec/settings', ['separator' => '|'])->assertForbidden();
    $this->postJson('/api/accounting/fec/backfill', ['fiscal_year' => 2026])->assertForbidden();
    $this->getJson('/api/accounting/fec/export?year=2026')->assertForbidden();

    // 3. View-only user (ONLY `accounting.fec.view`) -> 200 on read endpoints, 403 on all mutating/export endpoints
    $viewer = fecUser([AccountingFecPermissionGuard::PERM_VIEW], false, 'AuditeurLecture', true);
    Sanctum::actingAs($viewer);

    $this->getJson('/api/accounting/fec/overview?year=2026')
        ->assertOk()
        ->assertJsonPath('permissions.view', true)
        ->assertJsonPath('permissions.validate', false)
        ->assertJsonPath('permissions.backfill', false)
        ->assertJsonPath('permissions.manage_mappings', false)
        ->assertJsonPath('permissions.export', false);
    $this->getJson('/api/accounting/fec/entries?year=2026')->assertOk();
    $this->getJson('/api/accounting/fec/accounts')->assertOk();
    $this->getJson('/api/accounting/fec/mappings?year=2026')->assertOk();
    $this->getJson('/api/accounting/fec/settings')->assertOk();

    // Denied on validate, reverse, manual-od, accounts write, mappings write/confirm, settings write, backfill, opening-balances, export
    $this->postJson('/api/accounting/fec/entries/2026/1/validate')->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/2026/1/reverse', ['justification' => 'Denied viewer'])->assertForbidden();
    $this->postJson('/api/accounting/fec/entries/manual-od', [
        'fiscal_year' => 2026,
        'entry_date' => '2026-09-01',
        'label' => 'Denied',
        'justification' => 'Denied viewer',
        'lines' => [
            ['general_account_code' => '6111', 'debit' => 100, 'credit' => 0],
            ['general_account_code' => '5141', 'debit' => 0, 'credit' => 100],
        ],
    ])->assertForbidden();
    $this->postJson('/api/accounting/fec/accounts', ['code' => '6198', 'label' => 'Denied', 'class' => 6])->assertForbidden();
    $this->putJson("/api/accounting/fec/accounts/{$accountId}", ['label' => 'Denied'])->assertForbidden();
    $this->putJson('/api/accounting/fec/mappings', [
        'fiscal_year' => 2026,
        'mappings' => [['mapping_key' => 'sales_local', 'account_code' => '7111']],
    ])->assertForbidden();
    $this->postJson('/api/accounting/fec/mappings/confirm', ['fiscal_year' => 2026])->assertForbidden();
    $this->putJson('/api/accounting/fec/settings', ['separator' => '|'])->assertForbidden();
    $this->postJson('/api/accounting/fec/backfill', ['fiscal_year' => 2026])->assertForbidden();
    $this->postJson('/api/accounting/fec/opening-balances', ['fiscal_year' => 2026])->assertForbidden();
    $this->getJson('/api/accounting/fec/export?year=2026')->assertForbidden();

    // 4. Fresh DB re-read on immediate permission revocation (no stale in-memory role cache)
    $viewer->role->update(['permissions' => []]);
    $this->getJson('/api/accounting/fec/overview?year=2026')->assertForbidden();
});

// ============================================================================
// SAFEGUARD #1 & #2 — AI Scope Guardrail + CGNC Chart CRUD & Versioned Mappings
// ============================================================================

test('safeguard 1 & 2: AI mutation catalog and config have zero accounting/fec write scope, AI change triggers exclude accounting tables, and CGNC accounts + versioned per-FY mappings work deterministically', function () {
    // 1. Safeguard #1: Zero AI write-scope widening
    $registryModules = AiMutationCatalogRegistry::allowedModules();
    $configModules = (array) config('ai_mutations.allowed_modules', []);

    foreach (['accounting', 'fec', 'accounting_fec', 'accounting_entries', 'accounting_mappings'] as $forbiddenModule) {
        expect($registryModules)->not->toContain($forbiddenModule);
        expect($configModules)->not->toContain($forbiddenModule);
        expect(AiMutationCatalogRegistry::isAllowlistedModule($forbiddenModule))->toBeFalse();
    }

    // All 7 accounting_* tables are excluded from AI Change Intelligence & ModelChangeObserver triggers
    $accountingTables = [
        'accounting_accounts',
        'accounting_journals',
        'accounting_account_mappings',
        'accounting_entry_sequences',
        'accounting_entries',
        'accounting_fec_settings',
        'accounting_fec_exports',
    ];
    foreach ($accountingTables as $tbl) {
        expect(AiChangeModuleRegistry::EXCLUDED_TABLES)->toContain($tbl);
    }

    $observerRef = new ReflectionClass(ModelChangeObserver::class);
    $triggerExcluded = $observerRef->getConstant('TRIGGER_EXCLUDED_TABLES');
    expect($triggerExcluded)->toBeArray();
    foreach ($accountingTables as $tbl) {
        expect($triggerExcluded)->toContain($tbl);
    }

    // 2. Safeguard #2: Editable CGNC accounts & versioned per-FY mappings
    $manager = fecUser([
        AccountingFecPermissionGuard::PERM_VIEW,
        AccountingFecPermissionGuard::PERM_MANAGE_MAPPINGS,
    ], false, 'ChefComptableCGNC');
    Sanctum::actingAs($manager);

    // Create a custom CGNC account (7127 - Ventes de produits accessoires)
    $accCreateRes = $this->postJson('/api/accounting/fec/accounts', [
        'code' => '7127',
        'label' => 'Ventes de produits accessoires',
        'class' => 7,
        'is_auxiliary' => false,
        'is_active' => true,
    ]);
    $accCreateRes->assertCreated()
        ->assertJsonPath('account.code', '7127')
        ->assertJsonPath('account.class', 7);
    $newAccountId = (int) $accCreateRes->json('account.id');

    // Update its label & valid parent_code via PUT /api/accounting/fec/accounts/{account}
    $this->putJson("/api/accounting/fec/accounts/{$newAccountId}", [
        'label' => 'Ventes de produits accessoires et sous-produits',
        'parent_code' => '7111',
    ])->assertOk()
        ->assertJsonPath('account.label', 'Ventes de produits accessoires et sous-produits')
        ->assertJsonPath('account.parent_code', '7111');
    expect(AccountingAccount::findOrFail($newAccountId)->parent_code)->toBe('7111');

    // Reject self-reference parent_code and non-existent parent_code with HTTP 422
    $this->putJson("/api/accounting/fec/accounts/{$newAccountId}", [
        'parent_code' => '7127',
    ])->assertStatus(422)
        ->assertJsonPath('blockers.0.code', 'self_parent_account');

    $this->putJson("/api/accounting/fec/accounts/{$newAccountId}", [
        'parent_code' => '999999',
    ])->assertStatus(422)
        ->assertJsonPath('blockers.0.code', 'missing_parent_account');

    // Clearing parent_code persists null cleanly
    $this->putJson("/api/accounting/fec/accounts/{$newAccountId}", [
        'parent_code' => '',
    ])->assertOk()
        ->assertJsonPath('account.parent_code', null);
    expect(AccountingAccount::findOrFail($newAccountId)->parent_code)->toBeNull();

    // Update sales_local mapping for FY 2026 from 7111 -> 7127 without confirm -> version increments 1 -> 2 and remains unconfirmed
    $this->getJson('/api/accounting/fec/mappings?year=2026')->assertOk();
    $this->getJson('/api/accounting/fec/mappings?year=2027')->assertOk();

    $mapUpdateRes = $this->putJson('/api/accounting/fec/mappings', [
        'fiscal_year' => 2026,
        'confirm' => false,
        'mappings' => [
            [
                'mapping_key' => 'sales_local',
                'account_code' => '7127',
                'notes' => 'Changement validé exercice 2026 uniquement',
            ],
        ],
    ]);
    $mapUpdateRes->assertOk()
        ->assertJsonPath('all_required_confirmed', false);

    $map2026 = AccountingAccountMapping::where('fiscal_year', 2026)->where('mapping_key', 'sales_local')->firstOrFail();
    $map2027 = AccountingAccountMapping::where('fiscal_year', 2027)->where('mapping_key', 'sales_local')->firstOrFail();

    expect($map2026->account_code)->toBe('7127');
    expect((int) $map2026->version)->toBe(2);
    expect($map2026->is_confirmed)->toBeFalse();

    // FY 2027 remains untouched at version 1 -> 7111 (strict fiscal year versioning isolation)
    expect($map2027->account_code)->toBe('7111');
    expect((int) $map2027->version)->toBe(1);
    expect($map2027->is_confirmed)->toBeFalse();
});
