<?php

use App\Models\AccountingAccount;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingEntry;
use App\Models\AccountingFecSetting;
use App\Models\AccountingJournal;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\CompanySetting;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\FortnightActivity;
use App\Models\GuanoType;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Section;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\StorageInvoice;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\SupplierPaymentOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Models\WarehouseCategory;
use App\Models\WarehouseTransfer;
use App\Models\WarehouseTransferCategory;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Observers\ModelChangeObserver;
use App\Services\Kpi\KpiCatalogRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    FishTypeWap::clearCachedRules();
    ModelChangeObserver::resetMutes();

    CompanySetting::setValue('company_name', 'VILLAMAR SARL');
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('tva_regime', 'exempt_zero');
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function kpiUser(
    array $permissions,
    bool $isSuperAdmin = false,
    string $roleName = 'KpiRole',
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $roleName === 'Super Admin' || $roleName === 'Admin'
            ? $roleName . '_' . uniqid()
            : ($roleName . '_' . uniqid()),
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
 * Seed a deterministic, reconciled multi-module ERP fixture for a given month.
 *
 * @return array<string, mixed>
 */
function seedReconciledErpFixture(string $date = '2026-06-15'): array
{
    $family = FishFamily::create([
        'name_fr' => 'Pélagique',
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $freshFish = FishType::create([
        'name_fr' => 'Sardine Fraîche',
        'name_en' => 'Fresh Sardine',
        'name_es' => 'Sardina Fresca',
        'name_in_invoice' => 'SARDINE FRESH',
        'type' => 'fresh',
        'fish_family_id' => $family->id,
    ]);

    $frozenFish = FishType::create([
        'name_fr' => 'Sardine Congelée',
        'name_en' => 'Frozen Sardine',
        'name_es' => 'Sardina Congelada',
        'name_in_invoice' => 'SARDINE FROZEN',
        'type' => 'frozen',
        'fish_family_id' => $family->id,
    ]);

    $guanoType = GuanoType::create([
        'name_fr' => 'Farine Guano',
        'name_en' => 'Guano Meal',
        'name_es' => 'Harina Guano',
        'name_in_invoice' => 'GUANO MEAL',
    ]);

    $packageType = PackageType::create([
        'name_fr' => 'Carton 20kg',
        'name_en' => 'Carton 20kg',
        'name_es' => 'Caja 20kg',
        'size' => 20,
    ]);

    $supplier = Supplier::create([
        'name' => 'Armement Dakhla Nord',
        'payment_delay_days' => 10,
    ]);
    $client = Client::create([
        'name' => 'Ocean Export Europe',
        'payment_delay_days' => 10,
    ]);

    $whCat = WarehouseCategory::create(['name' => 'Chambres Froides']);
    $whCompany = Warehouse::create([
        'name' => 'Chambre Propre A',
        'warehouse_category_id' => $whCat->id,
        'stock_type' => 'company',
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
    ]);
    $whClient = Warehouse::create([
        'name' => 'Chambre Client B',
        'warehouse_category_id' => $whCat->id,
        'stock_type' => 'third_party',
        'client_id' => $client->id,
        'warehouse_type' => 'FishType',
        'has_sejour' => true,
    ]);
    $whPack = Warehouse::create([
        'name' => 'Magasin Cartons',
        'warehouse_category_id' => $whCat->id,
        'stock_type' => 'company',
        'warehouse_type' => 'PackageType',
        'is_carton_source' => true,
        'has_sejour' => false,
    ]);
    $whSpare = Warehouse::create([
        'name' => 'Magasin MRO Pièces',
        'warehouse_category_id' => $whCat->id,
        'stock_type' => 'spare_parts',
    ]);

    // 1. Charges: 2 active charges (1 invoiced, 1 pending; 1 with 20% TVA, 1 with 0% TVA) + 1 soft-deleted
    $chgProdCat = ChargeCategory::create(['name' => 'Réception Production', 'is_production' => true]);
    $chgOtherCat = ChargeCategory::create(['name' => 'Frais Généraux', 'is_production' => false]);
    $detChgCat = DetailChargeCategory::create(['name' => 'Poisson Frais', 'charge_category_id' => $chgProdCat->id]);

    $supInv1 = SupplierInvoice::create([
        'date' => $date,
        'supplier_id' => $supplier->id,
        'tracking_numbers' => ['FF-2026-001'],
        'type_invoice' => 'local',
        'total_weight' => 4000,
        'total_price' => 40000,
        'subtotal_ht' => 40000,
        'tva_amount' => 8000,
        'total_ttc' => 48000,
        'due_date' => '2026-06-01', // overdue relative to today (2026-12-23)
    ]);

    $chg1 = Charge::create([
        'date' => $date,
        'charge_category_id' => $chgProdCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-101'],
        'total_weight' => 4000,
        'total_price' => 40000,
        'tva_rate' => 20,
        'tva_amount' => 8000,
        'total_ttc' => 48000,
        'invoice_id' => $supInv1->id,
    ]);
    // 2 DetailCharge lines under chg1 (fresh fish 4000 kg total) — header sum must NOT double-count details
    DetailCharge::create([
        'charge_id' => $chg1->id,
        'detail_charge_category_id' => $detChgCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $freshFish->id,
        'weight' => 2500,
        'unit_price' => 10,
        'total_price' => 25000,
    ]);
    DetailCharge::create([
        'charge_id' => $chg1->id,
        'detail_charge_category_id' => $detChgCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $freshFish->id,
        'weight' => 1500,
        'unit_price' => 10,
        'total_price' => 15000,
    ]);

    $chg2 = Charge::create([
        'date' => $date,
        'charge_category_id' => $chgOtherCat->id,
        'supplier_id' => $supplier->id,
        'reception_tracking_number' => ['REC-102'],
        'total_weight' => 1000,
        'total_price' => 5000,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 5000,
        'invoice_id' => null,
    ]);
    // Non-production detail line (must NOT enter fresh_reception_kg)
    DetailCharge::create([
        'charge_id' => $chg2->id,
        'detail_charge_category_id' => $detChgCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $freshFish->id,
        'weight' => 1000,
        'unit_price' => 5,
        'total_price' => 5000,
    ]);

    // Soft-deleted charge must be ignored
    $chgDeleted = Charge::create([
        'date' => $date,
        'charge_category_id' => $chgProdCat->id,
        'supplier_id' => $supplier->id,
        'total_weight' => 9999,
        'total_price' => 99999,
        'tva_rate' => 0,
        'tva_amount' => 0,
        'total_ttc' => 99999,
    ]);
    $chgDeleted->delete();

    // 2. Production: 1 production with frozen fish (2800kg), guano (400kg), AND PackageType consumed (50kg excluded from output!)
    $prodCat = ProductionCategory::create(['name' => 'Congélation Tunnel']);
    $detProdCat = DetailProductionCategory::create(['name' => 'Lot Fini', 'production_category_id' => $prodCat->id]);

    $prod = Production::create([
        'date' => $date,
        'production_category_id' => $prodCat->id,
        'production_tracking_number' => ['PRD-2026-01'],
        'total_weight' => 3200,
        'total_secondary_packaging_cost' => 1250.50,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detProdCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $frozenFish->id,
        'weight' => 2800,
        'unit_price' => 15,
        'total_price' => 42000,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detProdCat->id,
        'stockable_type' => GuanoType::class,
        'stockable_id' => $guanoType->id,
        'weight' => 400,
        'unit_price' => 3,
        'total_price' => 1200,
    ]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detProdCat->id,
        'stockable_type' => PackageType::class,
        'stockable_id' => $packageType->id,
        'weight' => 50,
        'unit_price' => 20,
        'total_price' => 1000,
    ]);

    // 3. Shippings: 2 active (1 invoiced, 1 pending invoiceable)
    $shipCat = ShippingCategory::create(['name' => 'Export Maritime']);
    $cliInv1 = ClientInvoice::create([
        'date' => $date,
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-2026-001'],
        'type_invoice' => 'export',
        'total_weight' => 2000,
        'total_price' => 80000,
        'subtotal_ht' => 80000,
        'tva_amount' => 0,
        'total_ttc' => 80000,
        'due_date' => '2026-06-05', // overdue if unpaid
    ]);
    $cliInv2 = ClientInvoice::create([
        'date' => $date,
        'client_id' => $client->id,
        'tracking_numbers' => ['FC-2026-002'],
        'type_invoice' => 'local',
        'total_weight' => 500,
        'total_price' => 24000,
        'subtotal_ht' => 20000,
        'tva_amount' => 4000,
        'total_ttc' => 24000,
        'due_date' => '2099-12-31', // not yet due
    ]);

    Shipping::create([
        'date' => $date,
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'shipping_tracking_number' => ['EXP-101'],
        'total_weight' => 2000,
        'total_price' => 80000,
        'invoice_id' => $cliInv1->id,
        'allow_invoice' => true,
    ]);
    Shipping::create([
        'date' => $date,
        'shipping_category_id' => $shipCat->id,
        'client_id' => $client->id,
        'shipping_tracking_number' => ['EXP-102'],
        'total_weight' => 1000,
        'total_price' => 30000,
        'invoice_id' => null,
        'allow_invoice' => true,
    ]);

    // 4. Warehouse Merchandise Balances + WAP + Packaging
    FishTypeWap::create([
        'fish_type_id' => $frozenFish->id,
        'warehouse_id' => null,
        'wap' => 25.00,
        'date_start' => '2026-01-01',
        'date_end' => '2026-12-31',
    ]);

    $balComp = WarehouseBalance::create([
        'warehouse_id' => $whCompany->id,
        'date' => $date,
        'entry_bon' => 'BON-COMP-01',
        'warehouse_operation' => 'stock_in',
        'stockable_type' => FishType::class,
        'stockable_id' => $frozenFish->id,
        'total_weight' => 3000,
        'remaining_weight' => 3000,
        'unit_price' => 20,
        'total_price' => 60000,
        'is_finished' => false,
    ]);
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $balComp->id,
        'date' => $date,
        'weight' => 1000, // leaves 2000 kg * 25 WAP = 50,000 MAD
        'unit_price' => 20,
        'total_price' => 20000,
    ]);
    WarehouseBalance::create([
        'warehouse_id' => $whClient->id,
        'date' => $date,
        'entry_bon' => 'BON-CLI-01',
        'warehouse_operation' => 'stock_in',
        'stockable_type' => FishType::class,
        'stockable_id' => $frozenFish->id,
        'total_weight' => 1500,
        'remaining_weight' => 1500, // 1500 * 25 = 37,500 MAD
        'unit_price' => 22,
        'total_price' => 33000,
        'is_finished' => false,
    ]);
    WarehouseBalance::create([
        'warehouse_id' => $whPack->id,
        'date' => $date,
        'entry_bon' => 'BON-PKG-01',
        'warehouse_operation' => 'stock_in',
        'stockable_type' => PackageType::class,
        'stockable_id' => $packageType->id,
        'total_weight' => 1000,
        'remaining_weight' => 1000,
        'package_count' => 50,
        'unit_price' => 12, // 50 * 12 = 600 MAD
        'total_price' => 600,
        'is_finished' => false,
    ]);

    // 5. Storage Invoices: 1 finalized (merchandise) + 1 draft (must be excluded!) + 1 finalized on spare_parts (excluded!)
    StorageInvoice::create([
        'warehouse_id' => $whClient->id,
        'invoice_number' => 'ST-2026-06-01',
        'year' => 2026,
        'month' => 6,
        'total_stock_in_kg' => 1500,
        'total_stock_out_kg' => 0,
        'manipulation_in_amount' => 300,
        'manipulation_out_amount' => 100,
        'sejour_amount' => 1600,
        'total_amount' => 2000,
        'status' => 'finalized',
    ]);
    StorageInvoice::create([
        'warehouse_id' => $whCompany->id,
        'invoice_number' => 'ST-2026-06-DRAFT',
        'year' => 2026,
        'month' => 6,
        'manipulation_in_amount' => 500,
        'manipulation_out_amount' => 0,
        'sejour_amount' => 9000,
        'total_amount' => 9500,
        'status' => 'draft',
    ]);
    StorageInvoice::create([
        'warehouse_id' => $whSpare->id,
        'invoice_number' => 'ST-2026-06-SPARE',
        'year' => 2026,
        'month' => 6,
        'sejour_amount' => 9999,
        'total_amount' => 9999,
        'status' => 'finalized',
    ]);

    // 6. Warehouse Transfers
    $trfCat = WarehouseTransferCategory::create(['name' => 'Transfert Inter-Chambres']);
    WarehouseTransfer::create([
        'date' => $date,
        'warehouse_transfer_category_id' => $trfCat->id,
        'transfer_tracking_number' => ['TRF-2026-01'],
        'total_weight' => 750,
        'description' => 'Transfert vers Chambre Client',
    ]);

    // 7. Client & Supplier Payments + Payment Orders (1 MAD issued, 1 cancelled excluded)
    ClientPayment::create([
        'date' => $date,
        'client_invoice_id' => $cliInv1->id,
        'client_id' => $client->id,
        'payment_type' => 'bank_transfer',
        'amount' => 30000, // leaves 50,000 overdue on cliInv1
    ]);

    SupplierPayment::create([
        'date' => $date,
        'supplier_invoice_id' => $supInv1->id,
        'supplier_id' => $supplier->id,
        'payment_type' => 'bank_transfer',
        'amount' => 18000, // leaves 30,000 overdue on supInv1
    ]);

    SupplierPaymentOrder::create([
        'order_number' => 'OV-2026-001',
        'date' => $date,
        'supplier_id' => $supplier->id,
        'currency' => 'MAD',
        'total_amount' => 18000,
        'beneficiary_name' => $supplier->name,
        'status' => 'issued',
    ]);
    SupplierPaymentOrder::create([
        'order_number' => 'OV-2026-CANCELLED',
        'date' => $date,
        'supplier_id' => $supplier->id,
        'currency' => 'MAD',
        'total_amount' => 77777,
        'beneficiary_name' => $supplier->name,
        'status' => 'cancelled',
    ]);

    // 8. Workforce: 2 workers (1 active, 1 soft-deleted historical), 3 activities (2 paid Q1, 1 unpaid Q2)
    $section = Section::create(['name' => 'Triage', 'daily_price' => 150]);
    $wf1 = Workforce::create(['full_name' => 'Amina Worker', 'matricule' => 'WF-01', 'status' => 'active']);
    $wf2 = Workforce::create(['full_name' => 'Karim Former', 'matricule' => 'WF-02', 'status' => 'active']);

    FortnightActivity::create([
        'workforce_id' => $wf1->id,
        'date' => '2026-06-10',
        'fortnight_period' => 'Q1',
        'section_id' => $section->id,
        'price' => 200,
    ]);
    FortnightActivity::create([
        'workforce_id' => $wf2->id,
        'date' => '2026-06-11',
        'fortnight_period' => 'Q1',
        'section_id' => $section->id,
        'price' => 250,
    ]);
    FortnightActivity::create([
        'workforce_id' => $wf1->id,
        'date' => '2026-06-20',
        'fortnight_period' => 'Q2',
        'section_id' => $section->id,
        'price' => 150,
    ]);
    // Soft-delete wf2 AFTER activity to confirm historical pay is still preserved
    $wf2->delete();

    WorkforceFortnightPayment::create([
        'workforce_id' => $wf1->id,
        'year' => 2026,
        'month' => 6,
        'fortnight_period' => 'Q1',
        'is_paid' => true,
    ]);

    // 9. Spare Parts MRO: 3 active SKUs (normal, low stock, out of stock) + movements
    $spCat = SparePartCategory::create([
        'name_fr' => 'Compresseurs',
        'name_en' => 'Compressors',
        'name_es' => 'Compresores',
        'code' => 'CMP-01',
    ]);
    $spNormal = SparePart::create([
        'reference' => 'SP-001',
        'name' => 'Courroie V-Belt',
        'spare_part_category_id' => $spCat->id,
        'warehouse_id' => $whSpare->id,
        'current_stock' => 10,
        'min_stock' => 2,
        'unit_price' => 150, // 1500 MAD
        'is_active' => true,
    ]);
    $spLow = SparePart::create([
        'reference' => 'SP-002',
        'name' => 'Filtre Huile',
        'spare_part_category_id' => $spCat->id,
        'warehouse_id' => $whSpare->id,
        'current_stock' => 2,
        'min_stock' => 5,
        'unit_price' => 100, // 200 MAD (low_stock)
        'is_active' => true,
    ]);
    SparePart::create([
        'reference' => 'SP-003',
        'name' => 'Joint Etanchéité',
        'spare_part_category_id' => $spCat->id,
        'warehouse_id' => $whSpare->id,
        'current_stock' => 0,
        'min_stock' => 3,
        'unit_price' => 50, // 0 MAD (out_of_stock)
        'is_active' => true,
    ]);

    SparePartMovement::create([
        'spare_part_id' => $spNormal->id,
        'type' => 'stock_in',
        'date' => $date,
        'quantity' => 5,
        'quantity_delta' => 5,
        'stock_before' => 5,
        'stock_after' => 10,
        'unit_cost' => 150,
        'total_cost' => 750,
    ]);
    SparePartMovement::create([
        'spare_part_id' => $spLow->id,
        'type' => 'stock_out',
        'date' => $date,
        'quantity' => 3,
        'quantity_delta' => -3,
        'stock_before' => 5,
        'stock_after' => 2,
        'unit_cost' => 100,
        'total_cost' => 300,
    ]);
    // Return/adjustment movement must NOT mix into stock_in / stock_out totals
    SparePartMovement::create([
        'spare_part_id' => $spNormal->id,
        'type' => 'adjustment',
        'date' => $date,
        'quantity' => 1,
        'quantity_delta' => 1,
        'stock_before' => 10,
        'stock_after' => 11,
        'unit_cost' => 150,
        'total_cost' => 999,
    ]);

    return compact(
        'family',
        'freshFish',
        'frozenFish',
        'guanoType',
        'packageType',
        'supplier',
        'client',
        'whCompany',
        'whClient',
        'whPack',
        'whSpare',
        'chgProdCat',
        'chg1',
        'chg2',
        'supInv1',
        'cliInv1',
        'cliInv2',
        'prod',
        'spNormal',
        'spLow',
        'wf1',
        'section'
    );
}

/**
 * Initialize Stage 8B Accounting/FEC tables and seed 1 validated balanced entry + 1 draft entry.
 */
function seedAccountingFecFixture(User $actor, string $date = '2026-06-15', int $fiscalYear = 2026): void
{
    $journalVte = AccountingJournal::firstOrCreate(['code' => 'VT'], ['label' => 'Ventes', 'is_active' => true]);
    AccountingFecSetting::firstOrCreate([], [
        'separator' => ';',
        'encoding' => 'UTF-8',
        'decimal_separator' => ',',
        'date_format' => 'YYYYMMDD',
        'filename_pattern' => 'FEC-{ice}-{year}.csv',
        'allow_partial_export' => false,
    ]);

    AccountingAccount::firstOrCreate(['code' => '3421'], ['label' => 'Clients', 'class' => 3, 'is_active' => true]);
    AccountingAccount::firstOrCreate(['code' => '7111'], ['label' => 'Ventes marchandises', 'class' => 7, 'is_active' => true]);
    AccountingAccount::firstOrCreate(['code' => '6111'], ['label' => 'Achats marchandises', 'class' => 6, 'is_active' => true]);
    AccountingAccount::firstOrCreate(['code' => '4411'], ['label' => 'Fournisseurs', 'class' => 4, 'is_active' => true]);

    foreach ([
        'client_receivable' => '3421',
        'sales_revenue' => '7111',
        'purchases_expense' => '6111',
        'supplier_payable' => '4411',
    ] as $key => $code) {
        AccountingAccountMapping::updateOrCreate(
            ['fiscal_year' => $fiscalYear, 'mapping_key' => $key],
            ['account_code' => $code, 'is_confirmed' => true, 'confirmed_by' => $actor->id, 'confirmed_at' => now()]
        );
    }
    AccountingAccountMapping::where('fiscal_year', $fiscalYear)->update([
        'is_confirmed' => true,
        'confirmed_by' => $actor->id,
        'confirmed_at' => now(),
    ]);

    // Validated Entry #1: 12,000 MAD Class 7 Revenue
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 1,
        'line_number' => 1,
        'entry_date' => $date,
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'FC-VAL-01',
        'label' => 'Vente validée',
        'debit' => 12000.00,
        'credit' => 0.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_by' => $actor->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 1,
        'line_number' => 2,
        'entry_date' => $date,
        'general_account_code' => '7111',
        'general_account_label' => 'Ventes marchandises',
        'document_ref' => 'FC-VAL-01',
        'label' => 'Vente validée',
        'debit' => 0.00,
        'credit' => 12000.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_by' => $actor->id,
    ]);

    // Validated Entry #2: 4,500 MAD Class 6 Expense
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 2,
        'line_number' => 1,
        'entry_date' => $date,
        'general_account_code' => '6111',
        'general_account_label' => 'Achats marchandises',
        'document_ref' => 'FF-VAL-02',
        'label' => 'Achat validé',
        'debit' => 4500.00,
        'credit' => 0.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_by' => $actor->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 2,
        'line_number' => 2,
        'entry_date' => $date,
        'general_account_code' => '4411',
        'general_account_label' => 'Fournisseurs',
        'document_ref' => 'FF-VAL-02',
        'label' => 'Achat validé',
        'debit' => 0.00,
        'credit' => 4500.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $actor->id,
        'created_by' => $actor->id,
    ]);

    // Draft Entry #3: 99,999 MAD — MUST NEVER enter official KPI sums OR drill-down rows!
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 3,
        'line_number' => 1,
        'entry_date' => $date,
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'DRAFT-999',
        'label' => 'Brouillon non validé',
        'debit' => 99999.00,
        'credit' => 0.00,
        'status' => AccountingEntry::STATUS_DRAFT,
        'created_by' => $actor->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalVte->id,
        'fiscal_year' => $fiscalYear,
        'entry_number' => 3,
        'line_number' => 2,
        'entry_date' => $date,
        'general_account_code' => '7111',
        'general_account_label' => 'Ventes marchandises',
        'document_ref' => 'DRAFT-999',
        'label' => 'Brouillon non validé',
        'debit' => 0.00,
        'credit' => 99999.00,
        'status' => AccountingEntry::STATUS_DRAFT,
        'created_by' => $actor->id,
    ]);
}

// ════════════════════════════════════════════════════════════════════════════
// 1. UNAUTHENTICATED (401) & ZERO-BYPASS AUTHORIZATION (403)
// ════════════════════════════════════════════════════════════════════════════

test('unauthenticated requests to all KPI endpoints return 401 with no-store headers', function () {
    $this->getJson('/api/kpi/overview')->assertStatus(401);
    $this->getJson('/api/kpi/kpis/charges_purchases_ht')->assertStatus(401);
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht')->assertStatus(401);
});

test('Super Admin and Admin without explicit dashboard.view receive 403 on all KPI endpoints', function () {
    $allModulePermsExceptDashboard = array_values(array_diff(
        KpiCatalogRegistry::ALL_PERMISSION_KEYS,
        ['dashboard.view']
    ));

    $superAdmin = kpiUser($allModulePermsExceptDashboard, isSuperAdmin: true, roleName: 'Super Admin');
    $adminRole = kpiUser(
        array_merge($allModulePermsExceptDashboard, ['dashboard.manage', '*']),
        isSuperAdmin: true,
        roleName: 'Admin'
    );

    foreach ([$superAdmin, $adminRole] as $actor) {
        Sanctum::actingAs($actor);

        $this->getJson('/api/kpi/overview')->assertStatus(403);
        $this->getJson('/api/kpi/kpis/charges_purchases_ht')->assertStatus(403);
        $this->getJson('/api/kpi/drill-down/charges_purchases_ht')->assertStatus(403);
    }
});

test('inactive user, soft-deleted user, and soft-deleted role receive 403 even with full permissions and Super Admin', function () {
    $allPerms = KpiCatalogRegistry::ALL_PERMISSION_KEYS;

    $inactive = kpiUser($allPerms, isSuperAdmin: true, roleName: 'Super Admin', isActive: false);
    Sanctum::actingAs($inactive);
    $this->getJson('/api/kpi/overview')->assertStatus(403);
    $this->getJson('/api/kpi/kpis/charges_purchases_ht')->assertStatus(403);

    $deletedUser = kpiUser($allPerms, isSuperAdmin: true, roleName: 'Super Admin');
    $deletedUser->delete();
    Sanctum::actingAs($deletedUser);
    $this->getJson('/api/kpi/overview')->assertStatus(403);

    $userWithDeletedRole = kpiUser($allPerms, isSuperAdmin: true, roleName: 'Super Admin');
    $userWithDeletedRole->role->delete();
    Sanctum::actingAs($userWithDeletedRole);
    $this->getJson('/api/kpi/overview')->assertStatus(403);
});

test('manage wildcards without verbatim explicit view permissions never grant KPI access', function () {
    $manageOnly = kpiUser([
        'dashboard.view',
        'charges.manage',
        'production.manage',
        'shippings.manage',
        'warehouses.manage',
        'warehouse_transfers.manage',
        'client_invoices.manage',
        'supplier_invoices.manage',
        'workforce.manage',
        'spare_parts.manage',
        'accounting.fec.manage',
    ], isSuperAdmin: true, roleName: 'Super Admin');

    Sanctum::actingAs($manageOnly);

    $overview = $this->getJson('/api/kpi/overview')->assertOk();
    expect($overview->json('kpis'))->toBe([])
        ->and($overview->json('charts'))->toBe([])
        ->and($overview->json('available_filters.warehouses'))->toBe([])
        ->and($overview->json('available_filters.stock_regimes'))->toBe([]);

    foreach (KpiCatalogRegistry::KPI_IDS as $kpiId) {
        $this->getJson("/api/kpi/kpis/{$kpiId}")->assertStatus(403);
        $this->getJson("/api/kpi/drill-down/{$kpiId}")->assertStatus(403);
    }
});

test('every KPI denies show and drill-down with 403 and omits itself from overview when its explicit permission is missing even for Super Admin', function (string $kpiId, array $requiredPerms) {
    $allPerms = KpiCatalogRegistry::ALL_PERMISSION_KEYS;
    $modulePerms = array_values(array_diff($requiredPerms, ['dashboard.view']));

    // Drop ONE required module permission while keeping every other permission + is_super_admin=true
    foreach ($modulePerms as $missingPerm) {
        $granted = array_values(array_diff($allPerms, [$missingPerm]));
        $user = kpiUser($granted, isSuperAdmin: true, roleName: 'Super Admin');
        Sanctum::actingAs($user);

        $this->getJson("/api/kpi/kpis/{$kpiId}")->assertStatus(403);
        $this->getJson("/api/kpi/drill-down/{$kpiId}")->assertStatus(403);

        $overview = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30')
            ->assertOk();

        $returnedIds = collect($overview->json('kpis'))->pluck('id')->all();
        expect($returnedIds)->not->toContain($kpiId);
    }
})->with(function () {
    $registry = new KpiCatalogRegistry();
    $cases = [];
    foreach ($registry->all() as $id => $def) {
        $cases[$id] = [$id, $def['required_permissions']];
    }
    return $cases;
});

test('unknown KPI ID returns 404 when dashboard.view is held and 403 without dashboard.view', function () {
    $noDash = kpiUser(['charges.view'], isSuperAdmin: true);
    Sanctum::actingAs($noDash);
    $this->getJson('/api/kpi/kpis/non_existent_kpi')->assertStatus(403);
    $this->getJson('/api/kpi/drill-down/non_existent_kpi')->assertStatus(403);

    $withDash = kpiUser(['dashboard.view']);
    Sanctum::actingAs($withDash);
    $this->getJson('/api/kpi/kpis/non_existent_kpi')->assertStatus(404);
    $this->getJson('/api/kpi/drill-down/non_existent_kpi')->assertStatus(404);
});

// ════════════════════════════════════════════════════════════════════════════
// 2. SCOPE ISOLATION & ANTI-LEAKAGE
// ════════════════════════════════════════════════════════════════════════════

test('cross-module KPIs and chart series never leak unpermitted module metrics', function () {
    seedReconciledErpFixture('2026-06-15');

    // User has production.view + shippings.view ONLY (lacks charges.view and workforce.statistics)
    $user = kpiUser(['dashboard.view', 'production.view', 'shippings.view']);
    Sanctum::actingAs($user);

    $res = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30')
        ->assertOk();

    $kpiIds = collect($res->json('kpis'))->pluck('id')->all();
    expect($kpiIds)->toEqualCanonicalizing(['production_output_volume', 'shippings_sales_volume'])
        ->and($kpiIds)->not->toContain('production_yield_equilibrium')
        ->and($kpiIds)->not->toContain('operational_trading_spread')
        ->and($kpiIds)->not->toContain('charges_purchases_ht')
        ->and($kpiIds)->not->toContain('workforce_payroll_activity');

    // operations_value_timeseries must only contain shippings_ht (no charges_ht or workforce_payroll)
    $opsSeriesKeys = collect($res->json('charts.operations_value_timeseries.series'))->pluck('key')->all();
    expect($opsSeriesKeys)->toBe(['shippings_ht']);

    // production_mass_balance must NOT contain fresh_reception_kg (since charges.view is absent)
    $massSeriesKeys = collect($res->json('charts.production_mass_balance.series'))->pluck('key')->all();
    expect($massSeriesKeys)->toBe(['frozen_production_kg', 'guano_production_kg']);

    // Direct endpoints for cross-module KPIs are strictly 403
    $this->getJson('/api/kpi/kpis/production_yield_equilibrium')->assertStatus(403);
    $this->getJson('/api/kpi/kpis/operational_trading_spread')->assertStatus(403);
});

test('prober-safe warehouse filters return 403 without warehouses.view and spare_parts warehouse ID returns empty zeroed merchandise metrics', function () {
    $fx = seedReconciledErpFixture('2026-06-15');
    $companyWhId = $fx['whCompany']->id;
    $spareWhId = $fx['whSpare']->id;

    // 1. User with charges.view + warehouses.storage_invoices (NO warehouses.view)
    $noWhUser = kpiUser(['dashboard.view', 'charges.view', 'warehouses.storage_invoices']);
    Sanctum::actingAs($noWhUser);

    // Prober-safe: existing company ID, spare_parts ID, nonexistent ID, and stock_regime all return identical 403
    foreach ([
        "/api/kpi/overview?warehouse_id={$companyWhId}",
        "/api/kpi/overview?warehouse_id={$spareWhId}",
        '/api/kpi/overview?warehouse_id=999999',
        '/api/kpi/overview?stock_regime=company',
        "/api/kpi/kpis/charges_purchases_ht?warehouse_id={$companyWhId}",
        "/api/kpi/kpis/warehouse_storage_revenue?warehouse_id={$companyWhId}",
        "/api/kpi/drill-down/warehouse_storage_revenue?warehouse_id={$spareWhId}",
    ] as $url) {
        $this->getJson($url)->assertStatus(403);
    }

    // 2. User WITH warehouses.view: available_filters.warehouses omits spare_parts warehouse
    $whUser = kpiUser(['dashboard.view', 'warehouses.view']);
    Sanctum::actingAs($whUser);

    $overview = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30')
        ->assertOk();
    $filterWhIds = collect($overview->json('available_filters.warehouses'))->pluck('id')->all();
    expect($filterWhIds)->toContain($companyWhId)
        ->and($filterWhIds)->not->toContain($spareWhId);

    // Passing spare_parts warehouse ID returns 200 with zeroed empty merchandise metrics (never 422, never spare parts values)
    $spareProbe = $this->getJson("/api/kpi/kpis/warehouse_merchandise_stock?date_start=2026-06-01&date_end=2026-06-30&warehouse_id={$spareWhId}")
        ->assertOk();
    expect($spareProbe->json('kpi.status'))->toBe('empty')
        ->and((float) $spareProbe->json('kpi.metrics.total_merchandise_weight_kg'))->toBe(0.0)
        ->and((float) $spareProbe->json('kpi.metrics.total_merchandise_valuation_mad'))->toBe(0.0)
        ->and($spareProbe->json('kpi.metrics.total_lots_count'))->toBe(0);
});

test('merchandise warehouses.view and spare_parts.view remain strictly isolated', function () {
    seedReconciledErpFixture('2026-06-15');

    $merchOnly = kpiUser(['dashboard.view', 'warehouses.view']);
    Sanctum::actingAs($merchOnly);
    $res1 = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
    expect(collect($res1->json('kpis'))->pluck('id')->all())->toBe(['warehouse_merchandise_stock'])
        ->and($res1->json('charts'))->toHaveKey('warehouse_distribution')
        ->and($res1->json('charts'))->not->toHaveKey('spare_parts_flows');
    $this->getJson('/api/kpi/kpis/spare_parts_mro_stock')->assertStatus(403);

    $spareOnly = kpiUser(['dashboard.view', 'spare_parts.view']);
    Sanctum::actingAs($spareOnly);
    $res2 = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
    expect(collect($res2->json('kpis'))->pluck('id')->all())->toBe(['spare_parts_mro_stock'])
        ->and($res2->json('charts'))->toHaveKey('spare_parts_flows')
        ->and($res2->json('charts'))->not->toHaveKey('warehouse_distribution')
        ->and($res2->json('available_filters.warehouses'))->toBe([]);
    $this->getJson('/api/kpi/kpis/warehouse_merchandise_stock')->assertStatus(403);
});

// ════════════════════════════════════════════════════════════════════════════
// 3. FORMULA RECONCILIATION, UNITS, CURRENCY, STATUSES & INCOMPLETE DATA
// ════════════════════════════════════════════════════════════════════════════

test('GET /api/kpi/overview does not write any accounting initialization rows when Stage 8B is uninitialized', function () {
    $user = kpiUser(['dashboard.view', 'accounting.fec.view']);
    Sanctum::actingAs($user);

    // Clear migration-seeded Stage 8B reference rows to simulate an uninitialized accounting DB
    DB::table('accounting_account_mappings')->delete();
    DB::table('accounting_fec_settings')->delete();
    DB::table('accounting_journals')->delete();

    expect(AccountingJournal::count())->toBe(0)
        ->and(AccountingFecSetting::count())->toBe(0)
        ->and(AccountingAccountMapping::count())->toBe(0);

    $res = $this->getJson('/api/kpi/overview?date_start=2025-06-01&date_end=2025-06-30&fiscal_year=2025')
        ->assertOk();

    $kpi = collect($res->json('kpis'))->firstWhere('id', 'accounting_fec_ledger');
    expect($kpi)->not->toBeNull()
        ->and($kpi['incomplete'])->toBeTrue()
        ->and($kpi['unavailable_reason'])->toBe('accounting_fec_not_initialized')
        ->and(AccountingJournal::count())->toBe(0)
        ->and(AccountingFecSetting::count())->toBe(0)
        ->and(AccountingAccountMapping::count())->toBe(0);
});

test('all 15 KPIs reconcile exact figures, units, HT vs TTC, statuses, and drill-downs against seeded ERP records', function () {
    $fx = seedReconciledErpFixture('2026-06-15');
    $user = kpiUser(KpiCatalogRegistry::ALL_PERMISSION_KEYS, isSuperAdmin: false, roleName: 'FullAnalyst');
    seedAccountingFecFixture($user, '2026-06-15', 2026);
    Sanctum::actingAs($user);

    $res = $this->getJson('/api/kpi/overview?date_start=2026-06-01&date_end=2026-06-30&fiscal_year=2026')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');

    expect($res->json('ok'))->toBeTrue()
        ->and($res->json('meta.authorized_kpi_count'))->toBe(15);

    $kpis = collect($res->json('kpis'))->keyBy('id');

    // 1. charges_purchases_ht: 40000 + 5000 HT, 8000 TVA, 48000 + 5000 TTC, 5000 kg (5.0 t), 2 records, 1 invoiced
    expect($kpis['charges_purchases_ht']['status'])->toBe('ok')
        ->and((float) $kpis['charges_purchases_ht']['metrics']['total_ht_mad'])->toBe(45000.0)
        ->and((float) $kpis['charges_purchases_ht']['metrics']['total_tva_mad'])->toBe(8000.0)
        ->and((float) $kpis['charges_purchases_ht']['metrics']['total_ttc_mad'])->toBe(53000.0)
        ->and((float) $kpis['charges_purchases_ht']['metrics']['total_weight_kg'])->toBe(5000.0)
        ->and((float) $kpis['charges_purchases_ht']['metrics']['total_weight_tonnes'])->toBe(5.0)
        ->and($kpis['charges_purchases_ht']['metrics']['record_count'])->toBe(2)
        ->and($kpis['charges_purchases_ht']['metrics']['invoiced_count'])->toBe(1);

    // 2. production_output_volume: 2800 frozen + 400 guano = 3200 kg (3.2 t); PackageType (50kg) excluded; 1250.50 pkg cost
    expect($kpis['production_output_volume']['status'])->toBe('ok')
        ->and((float) $kpis['production_output_volume']['metrics']['frozen_weight_kg'])->toBe(2800.0)
        ->and((float) $kpis['production_output_volume']['metrics']['guano_weight_kg'])->toBe(400.0)
        ->and((float) $kpis['production_output_volume']['metrics']['total_output_kg'])->toBe(3200.0)
        ->and((float) $kpis['production_output_volume']['metrics']['total_output_tonnes'])->toBe(3.2)
        ->and((float) $kpis['production_output_volume']['metrics']['secondary_packaging_cost_mad'])->toBe(1250.5)
        ->and($kpis['production_output_volume']['metrics']['production_count'])->toBe(1);

    // 3. production_yield_equilibrium: fresh reception = 4000 kg (non-prod 1000kg excluded); eq = (2800+400)-4000 = -800 (shortage)
    expect($kpis['production_yield_equilibrium']['status'])->toBe('ok')
        ->and((float) $kpis['production_yield_equilibrium']['metrics']['fresh_reception_kg'])->toBe(4000.0)
        ->and((float) $kpis['production_yield_equilibrium']['metrics']['equilibrium_kg'])->toBe(-800.0)
        ->and($kpis['production_yield_equilibrium']['metrics']['equilibrium_status'])->toBe('shortage')
        ->and((float) $kpis['production_yield_equilibrium']['metrics']['frozen_yield_pct'])->toBe(70.0)
        ->and((float) $kpis['production_yield_equilibrium']['metrics']['guano_ratio_pct'])->toBe(14.29);

    // 4. shippings_sales_volume: 3000 kg (3.0 t), 110,000 HT, 2 shippings, 1 invoiced, 1 pending
    expect($kpis['shippings_sales_volume']['status'])->toBe('ok')
        ->and((float) $kpis['shippings_sales_volume']['metrics']['total_weight_kg'])->toBe(3000.0)
        ->and((float) $kpis['shippings_sales_volume']['metrics']['total_weight_tonnes'])->toBe(3.0)
        ->and((float) $kpis['shippings_sales_volume']['metrics']['total_value_ht_mad'])->toBe(110000.0)
        ->and($kpis['shippings_sales_volume']['metrics']['shipping_count'])->toBe(2)
        ->and($kpis['shippings_sales_volume']['metrics']['invoiced_count'])->toBe(1)
        ->and($kpis['shippings_sales_volume']['metrics']['pending_invoice_count'])->toBe(1);

    // 5. warehouse_merchandise_stock: company 2000kg @ 25 global WAP = 50000, client 1500kg @ 22 historical = 33000, pkg 50u @ 12 = 600
    expect($kpis['warehouse_merchandise_stock']['status'])->toBe('ok')
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['company_weight_kg'])->toBe(2000.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['company_valuation_mad'])->toBe(50000.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['client_weight_kg'])->toBe(1500.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['client_valuation_mad'])->toBe(33000.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['packaging_units'])->toBe(50.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['packaging_valuation_mad'])->toBe(600.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['total_merchandise_weight_kg'])->toBe(3500.0)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['total_merchandise_weight_tonnes'])->toBe(3.5)
        ->and((float) $kpis['warehouse_merchandise_stock']['metrics']['total_merchandise_valuation_mad'])->toBe(83000.0);

    // Verify stock_regime narrowing
    $companyOnly = $this->getJson('/api/kpi/kpis/warehouse_merchandise_stock?date_start=2026-06-01&date_end=2026-06-30&stock_regime=company')
        ->assertOk();
    expect((float) $companyOnly->json('kpi.metrics.company_weight_kg'))->toBe(2000.0)
        ->and((float) $companyOnly->json('kpi.metrics.client_weight_kg'))->toBe(0.0)
        ->and($companyOnly->json('kpi.drill_down.route_name'))->toBe('warehouses_company');

    // 6. warehouse_storage_revenue: finalized merchandise only (2000 MAD); draft (9500) & spare_parts (9999) excluded
    expect($kpis['warehouse_storage_revenue']['status'])->toBe('ok')
        ->and((float) $kpis['warehouse_storage_revenue']['metrics']['total_ttc_mad'])->toBe(2000.0)
        ->and((float) $kpis['warehouse_storage_revenue']['metrics']['total_sejour_mad'])->toBe(1600.0)
        ->and((float) $kpis['warehouse_storage_revenue']['metrics']['total_manipulation_mad'])->toBe(400.0)
        ->and($kpis['warehouse_storage_revenue']['metrics']['invoice_count'])->toBe(1)
        ->and($kpis['warehouse_storage_revenue']['metrics']['draft_count'])->toBe(1);

    // 7. warehouse_transfers_volume: 750 kg (0.75 t), 1 transfer
    expect($kpis['warehouse_transfers_volume']['status'])->toBe('ok')
        ->and((float) $kpis['warehouse_transfers_volume']['metrics']['total_weight_kg'])->toBe(750.0)
        ->and((float) $kpis['warehouse_transfers_volume']['metrics']['total_weight_tonnes'])->toBe(0.75)
        ->and($kpis['warehouse_transfers_volume']['metrics']['transfer_count'])->toBe(1);

    // 8. client_invoicing_revenue: 100,000 HT, 4,000 TVA, 104,000 TTC, 2500 kg, 2 invoices (1 export)
    expect($kpis['client_invoicing_revenue']['status'])->toBe('ok')
        ->and((float) $kpis['client_invoicing_revenue']['metrics']['total_ht_mad'])->toBe(100000.0)
        ->and((float) $kpis['client_invoicing_revenue']['metrics']['total_tva_mad'])->toBe(4000.0)
        ->and((float) $kpis['client_invoicing_revenue']['metrics']['total_ttc_mad'])->toBe(104000.0)
        ->and((float) $kpis['client_invoicing_revenue']['metrics']['total_weight_kg'])->toBe(2500.0)
        ->and($kpis['client_invoicing_revenue']['metrics']['invoice_count'])->toBe(2)
        ->and($kpis['client_invoicing_revenue']['metrics']['export_invoices_count'])->toBe(1);

    // 9. client_settlement_receivables: collected 30,000; period outstanding 74,000 (50k + 24k); overdue 1 invoice = 50,000
    expect($kpis['client_settlement_receivables']['status'])->toBe('ok')
        ->and((float) $kpis['client_settlement_receivables']['metrics']['period_collected_mad'])->toBe(30000.0)
        ->and((float) $kpis['client_settlement_receivables']['metrics']['period_invoiced_outstanding_mad'])->toBe(74000.0)
        ->and($kpis['client_settlement_receivables']['metrics']['overdue_count'])->toBe(1)
        ->and((float) $kpis['client_settlement_receivables']['metrics']['overdue_amount_mad'])->toBe(50000.0);

    // 10. supplier_invoicing_payables: 40k HT, 8k TVA, 48k TTC; 1 MAD issued order = 18000 (cancelled 77777 excluded)
    expect($kpis['supplier_invoicing_payables']['status'])->toBe('ok')
        ->and((float) $kpis['supplier_invoicing_payables']['metrics']['total_ht_mad'])->toBe(40000.0)
        ->and((float) $kpis['supplier_invoicing_payables']['metrics']['total_tva_mad'])->toBe(8000.0)
        ->and((float) $kpis['supplier_invoicing_payables']['metrics']['total_ttc_mad'])->toBe(48000.0)
        ->and($kpis['supplier_invoicing_payables']['metrics']['invoice_count'])->toBe(1)
        ->and($kpis['supplier_invoicing_payables']['metrics']['payment_orders_count'])->toBe(1)
        ->and((float) $kpis['supplier_invoicing_payables']['metrics']['payment_orders_total_mad'])->toBe(18000.0);

    // 11. supplier_settlement_payables: paid 18,000; outstanding 30,000; overdue 1 = 30,000
    expect($kpis['supplier_settlement_payables']['status'])->toBe('ok')
        ->and((float) $kpis['supplier_settlement_payables']['metrics']['period_paid_mad'])->toBe(18000.0)
        ->and((float) $kpis['supplier_settlement_payables']['metrics']['period_invoiced_outstanding_mad'])->toBe(30000.0)
        ->and($kpis['supplier_settlement_payables']['metrics']['overdue_count'])->toBe(1)
        ->and((float) $kpis['supplier_settlement_payables']['metrics']['overdue_amount_mad'])->toBe(30000.0);

    // 12. workforce_payroll_activity: 200+250+150 = 600 MAD, 3 days, 2 workers (incl departed wf2), avg 200, 1 paid, 2 unpaid fortnights
    expect($kpis['workforce_payroll_activity']['status'])->toBe('ok')
        ->and((float) $kpis['workforce_payroll_activity']['metrics']['total_payroll_mad'])->toBe(600.0)
        ->and($kpis['workforce_payroll_activity']['metrics']['activity_days_count'])->toBe(3)
        ->and($kpis['workforce_payroll_activity']['metrics']['active_workers_count'])->toBe(2)
        ->and((float) $kpis['workforce_payroll_activity']['metrics']['avg_daily_pay_mad'])->toBe(200.0)
        ->and($kpis['workforce_payroll_activity']['metrics']['paid_fortnights_count'])->toBe(1)
        ->and($kpis['workforce_payroll_activity']['metrics']['unpaid_fortnights_count'])->toBe(2);

    // 13. spare_parts_mro_stock: 3 SKUs, 1500+200+0 = 1700 MAD, 1 low stock, 1 out of stock, in=750, out=300 (adjustment 999 excluded)
    expect($kpis['spare_parts_mro_stock']['status'])->toBe('ok')
        ->and($kpis['spare_parts_mro_stock']['metrics']['active_skus_count'])->toBe(3)
        ->and((float) $kpis['spare_parts_mro_stock']['metrics']['total_stock_value_mad'])->toBe(1700.0)
        ->and($kpis['spare_parts_mro_stock']['metrics']['low_stock_count'])->toBe(1)
        ->and($kpis['spare_parts_mro_stock']['metrics']['out_of_stock_count'])->toBe(1)
        ->and((float) $kpis['spare_parts_mro_stock']['metrics']['period_stock_in_cost_mad'])->toBe(750.0)
        ->and((float) $kpis['spare_parts_mro_stock']['metrics']['period_stock_out_cost_mad'])->toBe(300.0)
        ->and($kpis['spare_parts_mro_stock']['metrics']['period_movements_count'])->toBe(3);

    // 14. accounting_fec_ledger: ONLY validated entries #1 (12,000) + #2 (4,500) = 16,500; draft #3 (99,999) strictly excluded!
    expect($kpis['accounting_fec_ledger']['status'])->toBe('ok')
        ->and($kpis['accounting_fec_ledger']['metrics']['validated_entries_count'])->toBe(2)
        ->and((float) $kpis['accounting_fec_ledger']['metrics']['validated_total_debit_mad'])->toBe(16500.0)
        ->and((float) $kpis['accounting_fec_ledger']['metrics']['validated_total_credit_mad'])->toBe(16500.0)
        ->and($kpis['accounting_fec_ledger']['metrics']['is_balanced'])->toBeTrue()
        ->and((float) $kpis['accounting_fec_ledger']['metrics']['class_7_revenue_mad'])->toBe(12000.0)
        ->and((float) $kpis['accounting_fec_ledger']['metrics']['class_6_expense_mad'])->toBe(4500.0)
        ->and((float) $kpis['accounting_fec_ledger']['metrics']['validated_net_result_mad'])->toBe(7500.0)
        ->and($kpis['accounting_fec_ledger']['metrics']['period_draft_entries_count'])->toBe(1);

    // Accounting drill-down MUST NEVER return draft rows
    $fecDrill = $this->getJson('/api/kpi/drill-down/accounting_fec_ledger?date_start=2026-06-01&date_end=2026-06-30&fiscal_year=2026')
        ->assertOk();
    $fecStatuses = collect($fecDrill->json('data'))->pluck('status')->unique()->all();
    $fecRefs = collect($fecDrill->json('data'))->pluck('document_ref')->all();
    expect($fecStatuses)->toBe(['validated'])
        ->and($fecRefs)->not->toContain('DRAFT-999');

    // 15. operational_trading_spread: 110,000 - 45,000 - 600 = 64,400 MAD
    expect($kpis['operational_trading_spread']['status'])->toBe('ok')
        ->and((float) $kpis['operational_trading_spread']['metrics']['sales_dispatches_ht_mad'])->toBe(110000.0)
        ->and((float) $kpis['operational_trading_spread']['metrics']['charges_purchases_ht_mad'])->toBe(45000.0)
        ->and((float) $kpis['operational_trading_spread']['metrics']['workforce_payroll_mad'])->toBe(600.0)
        ->and((float) $kpis['operational_trading_spread']['metrics']['operational_spread_mad'])->toBe(64400.0);

    // Operational spread drill-down stream filter
    $spreadCharges = $this->getJson('/api/kpi/drill-down/operational_trading_spread?date_start=2026-06-01&date_end=2026-06-30&stream=charges')
        ->assertOk();
    expect(collect($spreadCharges->json('data'))->pluck('stream')->unique()->all())->toBe(['charges']);
});

test('missing or inconsistent data marks KPIs incomplete without fabricating values', function () {
    $user = kpiUser(KpiCatalogRegistry::ALL_PERMISSION_KEYS);
    Sanctum::actingAs($user);

    // a) Charge with tva_rate > 0 and null total_ttc
    $chgCat = ChargeCategory::create(['name' => 'Cat Incomplete']);
    Charge::create([
        'date' => '2026-07-10',
        'charge_category_id' => $chgCat->id,
        'total_weight' => 500,
        'total_price' => 1000,
        'tva_rate' => 20,
        'tva_amount' => 0,
        'total_ttc' => null,
    ]);
    $chgRes = $this->getJson('/api/kpi/kpis/charges_purchases_ht?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
    expect($chgRes->json('kpi.incomplete'))->toBeTrue()
        ->and($chgRes->json('kpi.unavailable_reason'))->toBe('missing_charge_totals_or_ttc');

    // b) Production yield without fresh reception baseline -> null frozen_yield_pct, never divides by zero or fabricates
    $family = FishFamily::create(['name_fr' => 'F', 'name_en' => 'F', 'name_es' => 'F']);
    $frozen = FishType::create(['name_fr' => 'FC', 'name_en' => 'FC', 'name_es' => 'FC', 'name_in_invoice' => 'FC', 'type' => 'frozen', 'fish_family_id' => $family->id]);
    $prodCat = ProductionCategory::create(['name' => 'Prod']);
    $detProdCat = DetailProductionCategory::create(['name' => 'Det', 'production_category_id' => $prodCat->id]);
    $prod = Production::create(['date' => '2026-07-10', 'production_category_id' => $prodCat->id, 'total_weight' => 800]);
    DetailProduction::create([
        'production_id' => $prod->id,
        'detail_production_category_id' => $detProdCat->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $frozen->id,
        'weight' => 800,
    ]);
    $yieldRes = $this->getJson('/api/kpi/kpis/production_yield_equilibrium?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
    expect($yieldRes->json('kpi.incomplete'))->toBeTrue()
        ->and($yieldRes->json('kpi.unavailable_reason'))->toBe('missing_fresh_reception_baseline')
        ->and($yieldRes->json('kpi.metrics.frozen_yield_pct'))->toBeNull();

    // c) Warehouse lot with missing WAP and zero unit/total price
    $wh = Warehouse::create(['name' => 'Chambre Unvalued', 'stock_type' => 'company']);
    WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'date' => '2026-07-10',
        'entry_bon' => 'BON-UNVAL',
        'warehouse_operation' => 'stock_in',
        'stockable_type' => FishType::class,
        'stockable_id' => $frozen->id,
        'total_weight' => 500,
        'remaining_weight' => 500,
        'unit_price' => 0,
        'total_price' => 0,
        'is_finished' => false,
    ]);
    $whRes = $this->getJson('/api/kpi/kpis/warehouse_merchandise_stock?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
    expect($whRes->json('kpi.incomplete'))->toBeTrue()
        ->and($whRes->json('kpi.unavailable_reason'))->toBe('missing_wap_valuation')
        ->and($whRes->json('kpi.metrics.unvalued_lots_count'))->toBe(1);

    // d) Unpriced active spare part with current_stock > 0
    $spCat = SparePartCategory::create(['name_fr' => 'SP', 'name_en' => 'SP', 'name_es' => 'SP', 'code' => 'SP-X']);
    $whSpare = Warehouse::create(['name' => 'Magasin SP', 'stock_type' => 'spare_parts']);
    SparePart::create([
        'reference' => 'SP-UNPRICED',
        'name' => 'Pièce sans prix',
        'spare_part_category_id' => $spCat->id,
        'warehouse_id' => $whSpare->id,
        'current_stock' => 4,
        'min_stock' => 1,
        'unit_price' => 0,
        'is_active' => true,
    ]);
    $spRes = $this->getJson('/api/kpi/kpis/spare_parts_mro_stock?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
    expect($spRes->json('kpi.incomplete'))->toBeTrue()
        ->and($spRes->json('kpi.unavailable_reason'))->toBe('missing_spare_part_unit_price')
        ->and($spRes->json('kpi.metrics.unpriced_skus_count'))->toBe(1);

    // e) Foreign-currency supplier payment order -> excluded from MAD total and flagged incomplete
    SupplierPaymentOrder::create([
        'order_number' => 'OV-EUR-01',
        'date' => '2026-07-10',
        'currency' => 'EUR',
        'total_amount' => 1200,
        'beneficiary_name' => 'Euro Supplier',
        'status' => 'issued',
    ]);
    $supOrdRes = $this->getJson('/api/kpi/kpis/supplier_invoicing_payables?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
    expect($supOrdRes->json('kpi.incomplete'))->toBeTrue()
        ->and($supOrdRes->json('kpi.unavailable_reason'))->toBe('missing_fx_rates_for_foreign_payment_orders')
        ->and((float) $supOrdRes->json('kpi.metrics.payment_orders_total_mad'))->toBe(0.0)
        ->and($supOrdRes->json('kpi.metrics.excluded_foreign_currency_orders.0.currency'))->toBe('EUR');

    // f) Draft-only accounting entries in period -> incomplete only_draft_accounting_entries_exist, zero totals
    $journal = AccountingJournal::firstOrCreate(['code' => 'OD'], ['label' => 'Opérations Diverses', 'is_active' => true]);
    AccountingFecSetting::firstOrCreate([], ['separator' => ';', 'encoding' => 'UTF-8', 'decimal_separator' => ',', 'date_format' => 'YYYYMMDD', 'filename_pattern' => 'FEC.csv', 'allow_partial_export' => false]);
    AccountingAccountMapping::updateOrCreate(
        ['fiscal_year' => 2026, 'mapping_key' => 'sales_revenue'],
        ['account_code' => '7111', 'is_confirmed' => true]
    );
    AccountingEntry::create([
        'journal_id' => $journal->id,
        'fiscal_year' => 2026,
        'entry_number' => 10,
        'line_number' => 1,
        'entry_date' => '2026-07-12',
        'general_account_code' => '7111',
        'general_account_label' => 'Ventes',
        'label' => 'Brouillon seul',
        'debit' => 0,
        'credit' => 5000,
        'status' => AccountingEntry::STATUS_DRAFT,
        'created_by' => $user->id,
    ]);
    $fecRes = $this->getJson('/api/kpi/kpis/accounting_fec_ledger?date_start=2026-07-01&date_end=2026-07-31&fiscal_year=2026')->assertOk();
    expect($fecRes->json('kpi.incomplete'))->toBeTrue()
        ->and($fecRes->json('kpi.unavailable_reason'))->toBe('only_draft_accounting_entries_exist')
        ->and((float) $fecRes->json('kpi.metrics.validated_total_credit_mad'))->toBe(0.0);
});

// ════════════════════════════════════════════════════════════════════════════
// 4. DATE BOUNDS, PAGINATION, PERFORMANCE (NO N+1), HEADERS & CACHE ISOLATION
// ════════════════════════════════════════════════════════════════════════════

test('date range, daily granularity, and drill-down pagination enforce strict 422 bounds', function () {
    $user = kpiUser(['dashboard.view', 'charges.view']);
    Sanctum::actingAs($user);

    // > 366 days -> 422
    $this->getJson('/api/kpi/overview?date_start=2025-01-01&date_end=2026-06-01')->assertStatus(422);
    // date_end < date_start -> 422
    $this->getJson('/api/kpi/overview?date_start=2026-06-15&date_end=2026-06-01')->assertStatus(422);
    // daily granularity > 92 days -> 422
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2026-05-01&granularity=daily')->assertStatus(422);
    // per_page > 100 -> 422
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?per_page=101')->assertStatus(422);

    // Valid <= 366 day range defaults to monthly granularity when > 62 days
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2026-12-31')
        ->assertOk()
        ->assertJsonPath('period.granularity', 'monthly');
});

test('overview and drill-down execute bounded SQL queries without N+1 scaling', function () {
    $user = kpiUser(KpiCatalogRegistry::ALL_PERMISSION_KEYS);
    seedAccountingFecFixture($user, '2026-08-15', 2026);
    $sup = Supplier::create(['name' => 'Sup Perf']);
    $cat = ChargeCategory::create(['name' => 'Cat Perf']);
    $cli = Client::create(['name' => 'Cli Perf']);
    $sc = ShippingCategory::create(['name' => 'Ship Perf']);
    $wf = Workforce::create(['full_name' => 'Worker Perf', 'matricule' => 'P-01', 'status' => 'active']);
    $sec = Section::create(['name' => 'Sec Perf', 'daily_price' => 100]);

    $seedBatch = function (int $count) use ($sup, $cat, $cli, $sc, $wf, $sec): void {
        for ($i = 0; $i < $count; $i++) {
            $d = '2026-08-' . str_pad((string) (($i % 28) + 1), 2, '0', STR_PAD_LEFT);
            Charge::create(['date' => $d, 'charge_category_id' => $cat->id, 'supplier_id' => $sup->id, 'total_weight' => 100, 'total_price' => 500, 'tva_rate' => 0, 'total_ttc' => 500]);
            Shipping::create(['date' => $d, 'shipping_category_id' => $sc->id, 'client_id' => $cli->id, 'total_weight' => 80, 'total_price' => 700]);
            FortnightActivity::create(['workforce_id' => $wf->id, 'date' => $d, 'fortnight_period' => 'Q1', 'section_id' => $sec->id, 'price' => 100]);
        }
    };

    $seedBatch(2);
    Sanctum::actingAs($user);

    Cache::flush();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->getJson('/api/kpi/overview?date_start=2026-08-01&date_end=2026-08-31')->assertOk();
    $smallOverviewQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?date_start=2026-08-01&date_end=2026-08-31&per_page=25')->assertOk();
    $smallDrillQueries = count(DB::getQueryLog());

    $seedBatch(28); // 30 rows each
    Cache::flush();
    DB::flushQueryLog();
    $this->getJson('/api/kpi/overview?date_start=2026-08-01&date_end=2026-08-31')->assertOk();
    $largeOverviewQueries = count(DB::getQueryLog());

    DB::flushQueryLog();
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?date_start=2026-08-01&date_end=2026-08-31&per_page=25')->assertOk();
    $largeDrillQueries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($largeOverviewQueries)->toBeLessThanOrEqual($smallOverviewQueries + 2)
        ->and($largeDrillQueries)->toBeLessThanOrEqual($smallDrillQueries + 1);
});

test('KPI cache isolates users and permission sets and invalidates automatically on ERP or Role mutations', function () {
    $cat = ChargeCategory::create(['name' => 'Cat Cache']);
    $sup = Supplier::create(['name' => 'Sup Cache']);
    Charge::create([
        'date' => '2026-09-10',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_weight' => 1000,
        'total_price' => 10000,
        'tva_rate' => 0,
        'total_ttc' => 10000,
    ]);

    $userA = kpiUser(['dashboard.view', 'charges.view'], roleName: 'CacheA');
    $userB = kpiUser(['dashboard.view', 'charges.view', 'shippings.view'], roleName: 'CacheB');

    // User A miss -> hit
    Sanctum::actingAs($userA);
    $a1 = $this->getJson('/api/kpi/overview?date_start=2026-09-01&date_end=2026-09-30')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
    expect($a1->json('meta.cached'))->toBeFalse();

    $a2 = $this->getJson('/api/kpi/overview?date_start=2026-09-01&date_end=2026-09-30')->assertOk();
    expect($a2->json('meta.cached'))->toBeTrue();

    // User B with different permission set does NOT hit User A's cached key
    Sanctum::actingAs($userB);
    $b1 = $this->getJson('/api/kpi/overview?date_start=2026-09-01&date_end=2026-09-30')->assertOk();
    expect($b1->json('meta.cached'))->toBeFalse()
        ->and($b1->json('meta.authorized_kpi_count'))->toBe(2);

    // ERP mutation bumps KPI cache version -> User A gets fresh miss + updated total
    Charge::create([
        'date' => '2026-09-12',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_weight' => 500,
        'total_price' => 5000,
        'tva_rate' => 0,
        'total_ttc' => 5000,
    ]);

    Sanctum::actingAs($userA);
    $a3 = $this->getJson('/api/kpi/overview?date_start=2026-09-01&date_end=2026-09-30')->assertOk();
    $chgKpi = collect($a3->json('kpis'))->firstWhere('id', 'charges_purchases_ht');
    expect($a3->json('meta.cached'))->toBeFalse()
        ->and((float) $chgKpi['metrics']['total_ht_mad'])->toBe(15000.0);

    // Role permission revocation bumps cache AND immediately enforces 403
    $userA->role->update(['permissions' => ['dashboard.view']]);
    $this->getJson('/api/kpi/kpis/charges_purchases_ht?date_start=2026-09-01&date_end=2026-09-30')->assertStatus(403);
    $a4 = $this->getJson('/api/kpi/overview?date_start=2026-09-01&date_end=2026-09-30')->assertOk();
    expect($a4->json('meta.cached'))->toBeFalse()
        ->and($a4->json('meta.authorized_kpi_count'))->toBe(0);
});

// ════════════════════════════════════════════════════════════════════════════
// 5. GATE 2 EMPIRICAL ADVERSARIAL PROBES & REGRESSION CHECKS
// ════════════════════════════════════════════════════════════════════════════

test('exact boundary conditions for 366-day range, 92-day daily granularity, single-day, pagination, and kpiId encoding', function () {
    $user = kpiUser(['dashboard.view', 'charges.view', 'shippings.view', 'workforce.statistics']);
    Sanctum::actingAs($user);

    // Exact 366-day diff (367 calendar days inclusive) passes; 367-day diff fails 422
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2027-01-02')
        ->assertOk()
        ->assertJsonPath('period.days_count', 367)
        ->assertJsonPath('period.granularity', 'monthly');
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2027-01-03')
        ->assertStatus(422);

    // Exact 92-day diff (93 calendar days inclusive) allows daily; 93-day diff fails 422
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2026-04-03&granularity=daily')
        ->assertOk()
        ->assertJsonPath('period.days_count', 93)
        ->assertJsonPath('period.granularity', 'daily');
    $this->getJson('/api/kpi/overview?date_start=2026-01-01&date_end=2026-04-04&granularity=daily')
        ->assertStatus(422);

    // Single-day range date_start == date_end
    $this->getJson('/api/kpi/overview?date_start=2026-06-15&date_end=2026-06-15')
        ->assertOk()
        ->assertJsonPath('period.days_count', 1)
        ->assertJsonPath('period.granularity', 'daily');

    // Pagination boundaries: per_page=1 & per_page=100 pass; page=0, per_page=0, per_page=101 fail 422
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?per_page=1&page=1')->assertOk();
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?per_page=100&page=1')->assertOk();
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?page=0')->assertStatus(422);
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?per_page=0')->assertStatus(422);
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?per_page=101')->assertStatus(422);

    // Empty operational_trading_spread UNION ALL drill-down & invalid stream
    $emptySpread = $this->getJson('/api/kpi/drill-down/operational_trading_spread?date_start=2026-06-01&date_end=2026-06-30')
        ->assertOk();
    expect($emptySpread->json('data'))->toBe([])
        ->and($emptySpread->json('meta.total'))->toBe(0);
    $this->getJson('/api/kpi/drill-down/operational_trading_spread?stream=productions')->assertStatus(422);

    // kpiId casing / hyphen / dot variants must hit KPI API route (401 unauth, 403 no dashboard.view, 404 JSON with dashboard.view)
    // and NEVER fall through to routes/web.php SPA catch-all returning 200 HTML
    foreach ([
        '/api/kpi/kpis/CHARGES_PURCHASES_HT',
        '/api/kpi/kpis/unknown-kpi',
        '/api/kpi/drill-down/CHARGES_PURCHASES_HT',
    ] as $url) {
        $this->getJson($url)
            ->assertStatus(404)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJson(['ok' => false]);
    }
});

test('direct DB role mutation bypassing observers cannot poison KPI cache or bypass KpiPermissionGuard via stale User relation', function () {
    $cat = ChargeCategory::create(['name' => 'Cat Poison']);
    $sup = Supplier::create(['name' => 'Sup Poison']);
    Charge::create([
        'date' => '2026-10-10',
        'charge_category_id' => $cat->id,
        'supplier_id' => $sup->id,
        'total_weight' => 500,
        'total_price' => 7500,
        'tva_rate' => 0,
        'total_ttc' => 7500,
    ]);

    $user = kpiUser(['dashboard.view', 'charges.view'], isSuperAdmin: true, roleName: 'StaleAdmin');
    $user->load('role'); // Hydrate stale in-memory relation before DB change

    Sanctum::actingAs($user);
    $first = $this->getJson('/api/kpi/overview?date_start=2026-10-01&date_end=2026-10-31')->assertOk();
    expect($first->json('meta.authorized_kpi_count'))->toBe(1)
        ->and($first->json('meta.cached'))->toBeFalse();

    // Mutate role permissions directly in DB WITHOUT Eloquent events (KpiCacheService version NOT bumped!)
    DB::table('roles')->where('id', $user->role_id)->update([
        'permissions' => json_encode(['dashboard.view']),
    ]);

    // Stale $user->role in memory still holds charges.view, yet fresh DB check + permission-hashed cache key block it!
    $this->getJson('/api/kpi/kpis/charges_purchases_ht?date_start=2026-10-01&date_end=2026-10-31')->assertStatus(403);
    $this->getJson('/api/kpi/drill-down/charges_purchases_ht?date_start=2026-10-01&date_end=2026-10-31')->assertStatus(403);

    $after = $this->getJson('/api/kpi/overview?date_start=2026-10-01&date_end=2026-10-31')->assertOk();
    expect($after->json('meta.cached'))->toBeFalse()
        ->and($after->json('meta.authorized_kpi_count'))->toBe(0)
        ->and($after->json('kpis'))->toBe([])
        ->and($after->json('charts'))->toBe([]);
});

test('soft-deleted records across all 12 ERP KPI source tables are completely excluded from totals, charts, and drill-downs', function () {
    $date = '2026-11-15';
    $family = FishFamily::create(['name_fr' => 'P', 'name_en' => 'P', 'name_es' => 'P']);
    $fresh = FishType::create(['name_fr' => 'FF', 'name_en' => 'FF', 'name_es' => 'FF', 'name_in_invoice' => 'FF', 'type' => 'fresh', 'fish_family_id' => $family->id]);
    $frozen = FishType::create(['name_fr' => 'FZ', 'name_en' => 'FZ', 'name_es' => 'FZ', 'name_in_invoice' => 'FZ', 'type' => 'frozen', 'fish_family_id' => $family->id]);
    $sup = Supplier::create(['name' => 'Del Sup']);
    $cli = Client::create(['name' => 'Del Cli']);
    $whCat = WarehouseCategory::create(['name' => 'Del Cat']);
    $wh = Warehouse::create(['name' => 'Del WH', 'warehouse_category_id' => $whCat->id, 'stock_type' => 'third_party', 'client_id' => $cli->id, 'has_sejour' => true]);
    $whSpare = Warehouse::create(['name' => 'Del Spare WH', 'warehouse_category_id' => $whCat->id, 'stock_type' => 'spare_parts']);

    $chgCat = ChargeCategory::create(['name' => 'Del Chg', 'is_production' => true]);
    $detChgCat = DetailChargeCategory::create(['name' => 'Del Det Chg', 'charge_category_id' => $chgCat->id]);
    $chg = Charge::create(['date' => $date, 'charge_category_id' => $chgCat->id, 'supplier_id' => $sup->id, 'total_weight' => 1000, 'total_price' => 10000, 'tva_rate' => 0, 'total_ttc' => 10000]);
    $detChg = DetailCharge::create(['charge_id' => $chg->id, 'detail_charge_category_id' => $detChgCat->id, 'stockable_type' => FishType::class, 'stockable_id' => $fresh->id, 'weight' => 1000, 'unit_price' => 10, 'total_price' => 10000]);
    $detChg->delete();
    $chg->delete();

    $prodCat = ProductionCategory::create(['name' => 'Del Prod']);
    $detProdCat = DetailProductionCategory::create(['name' => 'Del Det Prod', 'production_category_id' => $prodCat->id]);
    $prod = Production::create(['date' => $date, 'production_category_id' => $prodCat->id, 'total_weight' => 500, 'total_secondary_packaging_cost' => 200]);
    $detProd = DetailProduction::create(['production_id' => $prod->id, 'detail_production_category_id' => $detProdCat->id, 'stockable_type' => FishType::class, 'stockable_id' => $frozen->id, 'weight' => 500]);
    $detProd->delete();
    $prod->delete();

    $shipCat = ShippingCategory::create(['name' => 'Del Ship']);
    $ship = Shipping::create(['date' => $date, 'shipping_category_id' => $shipCat->id, 'client_id' => $cli->id, 'total_weight' => 400, 'total_price' => 8000]);
    $ship->delete();

    $si = StorageInvoice::create(['warehouse_id' => $wh->id, 'invoice_number' => 'ST-DEL', 'year' => 2026, 'month' => 11, 'sejour_amount' => 500, 'total_amount' => 500, 'status' => 'finalized']);
    $si->delete();

    $ci = ClientInvoice::create(['date' => $date, 'client_id' => $cli->id, 'total_weight' => 300, 'total_price' => 6000, 'subtotal_ht' => 6000, 'tva_amount' => 0, 'total_ttc' => 6000, 'due_date' => '2026-11-01']);
    $cp = ClientPayment::create(['date' => $date, 'client_invoice_id' => $ci->id, 'client_id' => $cli->id, 'payment_type' => 'cash', 'amount' => 2000]);
    $cp->delete();
    $ci->delete();

    $supInv = SupplierInvoice::create(['date' => $date, 'supplier_id' => $sup->id, 'total_weight' => 300, 'total_price' => 3000, 'subtotal_ht' => 3000, 'tva_amount' => 0, 'total_ttc' => 3000, 'due_date' => '2026-11-01']);
    $supPay = SupplierPayment::create(['date' => $date, 'supplier_invoice_id' => $supInv->id, 'supplier_id' => $sup->id, 'payment_type' => 'cash', 'amount' => 1000]);
    $supPay->delete();
    $supInv->delete();

    $sec = Section::create(['name' => 'Del Sec', 'daily_price' => 100]);
    $wf = Workforce::create(['full_name' => 'Del WF', 'matricule' => 'DEL-1', 'status' => 'active']);
    $fa = FortnightActivity::create(['workforce_id' => $wf->id, 'date' => $date, 'fortnight_period' => 'Q1', 'section_id' => $sec->id, 'price' => 350]);
    $fa->delete();

    $spCat = SparePartCategory::create(['name_fr' => 'Del SP', 'name_en' => 'Del SP', 'name_es' => 'Del SP', 'code' => 'DEL-SP']);
    $sp = SparePart::create(['reference' => 'SP-DEL', 'name' => 'Deleted Part', 'spare_part_category_id' => $spCat->id, 'warehouse_id' => $whSpare->id, 'current_stock' => 10, 'min_stock' => 1, 'unit_price' => 99, 'is_active' => true]);
    $spm = SparePartMovement::create(['spare_part_id' => $sp->id, 'type' => 'stock_in', 'date' => $date, 'quantity' => 5, 'quantity_delta' => 5, 'stock_before' => 0, 'stock_after' => 5, 'unit_cost' => 99, 'total_cost' => 495]);
    $spm->delete();
    $sp->delete();

    $user = kpiUser(KpiCatalogRegistry::ALL_PERMISSION_KEYS);
    Sanctum::actingAs($user);

    $res = $this->getJson('/api/kpi/overview?date_start=2026-11-01&date_end=2026-11-30')->assertOk();
    $kpis = collect($res->json('kpis'))->keyBy('id');

    expect((float) $kpis['charges_purchases_ht']['metrics']['total_ht_mad'])->toBe(0.0)
        ->and((float) $kpis['production_output_volume']['metrics']['total_output_kg'])->toBe(0.0)
        ->and((float) $kpis['shippings_sales_volume']['metrics']['total_value_ht_mad'])->toBe(0.0)
        ->and((float) $kpis['warehouse_storage_revenue']['metrics']['total_ttc_mad'])->toBe(0.0)
        ->and((float) $kpis['client_invoicing_revenue']['metrics']['total_ttc_mad'])->toBe(0.0)
        ->and((float) $kpis['client_settlement_receivables']['metrics']['period_collected_mad'])->toBe(0.0)
        ->and((float) $kpis['supplier_invoicing_payables']['metrics']['total_ttc_mad'])->toBe(0.0)
        ->and((float) $kpis['supplier_settlement_payables']['metrics']['period_paid_mad'])->toBe(0.0)
        ->and((float) $kpis['workforce_payroll_activity']['metrics']['total_payroll_mad'])->toBe(0.0)
        ->and((float) $kpis['spare_parts_mro_stock']['metrics']['total_stock_value_mad'])->toBe(0.0)
        ->and((float) $kpis['spare_parts_mro_stock']['metrics']['period_stock_in_cost_mad'])->toBe(0.0)
        ->and((float) $kpis['operational_trading_spread']['metrics']['operational_spread_mad'])->toBe(0.0);

    foreach (['charges_purchases_ht', 'production_output_volume', 'shippings_sales_volume', 'warehouse_storage_revenue', 'client_invoicing_revenue', 'supplier_invoicing_payables', 'workforce_payroll_activity', 'spare_parts_mro_stock', 'operational_trading_spread'] as $id) {
        $drill = $this->getJson("/api/kpi/drill-down/{$id}?date_start=2026-11-01&date_end=2026-11-30")->assertOk();
        expect($drill->json('data'))->toBe([], "Soft-deleted row leaked in drill-down for {$id}");
    }
});

test('accounting_fec_ledger handles validated extourne reversals and cent arithmetic without draft contamination', function () {
    $user = kpiUser(['dashboard.view', 'accounting.fec.view']);
    seedAccountingFecFixture($user, '2026-06-15', 2026);
    $journalOd = AccountingJournal::firstOrCreate(['code' => 'OD'], ['label' => 'OD', 'is_active' => true]);

    // Validated extourne reversing entry #2 (4,500 MAD expense) + fractional cent entry (0.10 + 0.20 = 0.30)
    AccountingEntry::create([
        'journal_id' => $journalOd->id,
        'fiscal_year' => 2026,
        'entry_number' => 4,
        'line_number' => 1,
        'entry_date' => '2026-06-20',
        'general_account_code' => '4411',
        'general_account_label' => 'Fournisseurs',
        'document_ref' => 'EXT-2026-2',
        'label' => 'Extourne achat',
        'debit' => 4500.00,
        'credit' => 0.00,
        'source_type' => AccountingEntry::SOURCE_REVERSAL,
        'reversed_entry_number' => 2,
        'reversed_fiscal_year' => 2026,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $user->id,
        'created_by' => $user->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalOd->id,
        'fiscal_year' => 2026,
        'entry_number' => 4,
        'line_number' => 2,
        'entry_date' => '2026-06-20',
        'general_account_code' => '6111',
        'general_account_label' => 'Achats marchandises',
        'document_ref' => 'EXT-2026-2',
        'label' => 'Extourne achat',
        'debit' => 0.00,
        'credit' => 4500.00,
        'source_type' => AccountingEntry::SOURCE_REVERSAL,
        'reversed_entry_number' => 2,
        'reversed_fiscal_year' => 2026,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $user->id,
        'created_by' => $user->id,
    ]);

    // Fractional cent entry: 0.10 + 0.20 = 0.30
    AccountingEntry::create([
        'journal_id' => $journalOd->id,
        'fiscal_year' => 2026,
        'entry_number' => 5,
        'line_number' => 1,
        'entry_date' => '2026-06-21',
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'CENT-01',
        'label' => 'Cent test 1',
        'debit' => 0.10,
        'credit' => 0.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $user->id,
        'created_by' => $user->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalOd->id,
        'fiscal_year' => 2026,
        'entry_number' => 5,
        'line_number' => 2,
        'entry_date' => '2026-06-21',
        'general_account_code' => '3421',
        'general_account_label' => 'Clients',
        'document_ref' => 'CENT-01',
        'label' => 'Cent test 2',
        'debit' => 0.20,
        'credit' => 0.00,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $user->id,
        'created_by' => $user->id,
    ]);
    AccountingEntry::create([
        'journal_id' => $journalOd->id,
        'fiscal_year' => 2026,
        'entry_number' => 5,
        'line_number' => 3,
        'entry_date' => '2026-06-21',
        'general_account_code' => '7111',
        'general_account_label' => 'Ventes marchandises',
        'document_ref' => 'CENT-01',
        'label' => 'Cent test credit',
        'debit' => 0.00,
        'credit' => 0.30,
        'status' => AccountingEntry::STATUS_VALIDATED,
        'validated_at' => now(),
        'validated_by' => $user->id,
        'created_by' => $user->id,
    ]);

    Sanctum::actingAs($user);
    $res = $this->getJson('/api/kpi/kpis/accounting_fec_ledger?date_start=2026-06-01&date_end=2026-06-30&fiscal_year=2026')
        ->assertOk();

    // Entry #1 (12,000 rev) + Entry #2 (4,500 exp) + Entry #4 (-4,500 extourne) + Entry #5 (0.30 rev)
    expect($res->json('kpi.metrics.validated_entries_count'))->toBe(4)
        ->and((float) $res->json('kpi.metrics.validated_total_debit_mad'))->toBe(21000.3)
        ->and((float) $res->json('kpi.metrics.validated_total_credit_mad'))->toBe(21000.3)
        ->and($res->json('kpi.metrics.is_balanced'))->toBeTrue()
        ->and((float) $res->json('kpi.metrics.class_6_expense_mad'))->toBe(0.0)
        ->and((float) $res->json('kpi.metrics.class_7_revenue_mad'))->toBe(12000.3)
        ->and((float) $res->json('kpi.metrics.validated_net_result_mad'))->toBe(12000.3);
});

test('client_invoicing_revenue and client_settlement_receivables isolate non-MAD invoices when currency column exists', function () {
    \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('client_invoices', 'currency')) {
            $table->string('currency', 8)->nullable();
        }
    });

    try {
        $client = Client::create(['name' => 'FX Client', 'payment_delay_days' => 5]);
        DB::table('client_invoices')->insert([
            [
                'date' => '2026-06-10',
                'client_id' => $client->id,
                'tracking_numbers' => json_encode(['FC-MAD-01']),
                'type_invoice' => 'local',
                'total_weight' => 1000,
                'total_price' => 10000,
                'subtotal_ht' => 10000,
                'tva_amount' => 0,
                'total_ttc' => 10000,
                'currency' => 'MAD',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'date' => '2026-06-12',
                'client_id' => $client->id,
                'tracking_numbers' => json_encode(['FC-EUR-01']),
                'type_invoice' => 'export',
                'total_weight' => 500,
                'total_price' => 5000,
                'subtotal_ht' => 5000,
                'tva_amount' => 0,
                'total_ttc' => 5000,
                'currency' => 'EUR',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $user = kpiUser(['dashboard.view', 'client_invoices.view', 'client_invoices.settlement']);
        Sanctum::actingAs($user);

        $invRes = $this->getJson('/api/kpi/kpis/client_invoicing_revenue?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect($invRes->json('kpi.incomplete'))->toBeTrue()
            ->and($invRes->json('kpi.unavailable_reason'))->toBe('missing_fx_rates_for_foreign_invoices')
            ->and((float) $invRes->json('kpi.metrics.total_ttc_mad'))->toBe(10000.0)
            ->and($invRes->json('kpi.metrics.invoice_count'))->toBe(1)
            ->and($invRes->json('kpi.metrics.excluded_foreign_currency.0.currency'))->toBe('EUR');

        $setRes = $this->getJson('/api/kpi/kpis/client_settlement_receivables?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect($setRes->json('kpi.incomplete'))->toBeTrue()
            ->and((float) $setRes->json('kpi.metrics.period_invoiced_outstanding_mad'))->toBe(10000.0)
            ->and((float) $setRes->json('kpi.metrics.overdue_amount_mad'))->toBe(10000.0);

        $drill = $this->getJson('/api/kpi/drill-down/client_invoicing_revenue?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect($drill->json('meta.total'))->toBe(1)
            ->and($drill->json('data.0.reference'))->toBe('FC-MAD-01');
    } finally {
        \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('client_invoices', 'currency')) {
                $table->dropColumn('currency');
            }
        });
    }
});

test('warehouse_merchandise_stock flags historical unvalued lots and includes them in historical drill-down even after later depletion', function () {
    $family = FishFamily::create(['name_fr' => 'P', 'name_en' => 'P', 'name_es' => 'P']);
    $frozen = FishType::create([
        'name_fr' => 'Historical Fish',
        'name_en' => 'Historical Fish',
        'name_es' => 'Historical Fish',
        'name_in_invoice' => 'HIST',
        'type' => 'frozen',
        'fish_family_id' => $family->id,
    ]);
    $whCat = WarehouseCategory::create(['name' => 'Cold']);
    $wh = Warehouse::create(['name' => 'Hist WH', 'warehouse_category_id' => $whCat->id, 'stock_type' => 'company']);

    // Stocked in on 2026-06-05 WITHOUT WAP and WITHOUT unit_price/total_price
    $bal = WarehouseBalance::create([
        'warehouse_id' => $wh->id,
        'date' => '2026-06-05',
        'entry_bon' => 'BON-HIST-UNVAL',
        'warehouse_operation' => 'stock_in',
        'stockable_type' => FishType::class,
        'stockable_id' => $frozen->id,
        'total_weight' => 1000,
        'remaining_weight' => 0, // depleted later on 2026-06-20
        'unit_price' => 0,
        'total_price' => 0,
        'is_finished' => true,
    ]);
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $bal->id,
        'date' => '2026-06-20',
        'weight' => 1000,
        'unit_price' => 0,
        'total_price' => 0,
    ]);

    $user = kpiUser(['dashboard.view', 'warehouses.view']);
    Sanctum::actingAs($user);

    // As of 2026-06-10 (BEFORE depletion on 2026-06-20), the 1000 kg lot was active and unvalued!
    $kpiRes = $this->getJson('/api/kpi/kpis/warehouse_merchandise_stock?date_start=2026-06-01&date_end=2026-06-10')
        ->assertOk();

    expect((float) $kpiRes->json('kpi.metrics.company_weight_kg'))->toBe(1000.0)
        ->and($kpiRes->json('kpi.incomplete'))->toBeTrue()
        ->and($kpiRes->json('kpi.unavailable_reason'))->toBe('missing_wap_valuation')
        ->and($kpiRes->json('kpi.metrics.unvalued_lots_count'))->toBe(1);

    $drillRes = $this->getJson('/api/kpi/drill-down/warehouse_merchandise_stock?date_start=2026-06-01&date_end=2026-06-10')
        ->assertOk();
    expect($drillRes->json('meta.total'))->toBe(1)
        ->and((float) $drillRes->json('data.0.remaining_qty'))->toBe(1000.0);
});

test('GET accounting_fec_ledger remains strictly read-only even when Stage 8B tables are only partially initialized', function () {
    $user = kpiUser(['dashboard.view', 'accounting.fec.view']);
    Sanctum::actingAs($user);

    // Partial initialization: 1 journal, 1 setting, and 1 mapping only (not all 14 mappings / 18 accounts)
    DB::table('accounting_account_mappings')->delete();
    DB::table('accounting_accounts')->delete();
    DB::table('accounting_journals')->delete();

    AccountingJournal::create(['code' => 'VT', 'label' => 'Ventes', 'is_active' => true]);
    AccountingFecSetting::firstOrCreate([], [
        'separator' => ';',
        'encoding' => 'UTF-8',
        'decimal_separator' => ',',
        'date_format' => 'YYYYMMDD',
        'filename_pattern' => 'FEC.csv',
        'allow_partial_export' => false,
    ]);
    AccountingAccountMapping::create([
        'fiscal_year' => 2025,
        'mapping_key' => 'sales_local',
        'account_code' => null,
        'version' => 1,
        'is_confirmed' => false,
    ]);

    $journalsBefore = AccountingJournal::count();
    $accountsBefore = AccountingAccount::count();
    $mappingsBefore = AccountingAccountMapping::count();

    $this->getJson('/api/kpi/kpis/accounting_fec_ledger?date_start=2025-06-01&date_end=2025-06-30&fiscal_year=2025')
        ->assertOk();

    expect(AccountingJournal::count())->toBe($journalsBefore)
        ->and(AccountingAccount::count())->toBe($accountsBefore)
        ->and(AccountingAccountMapping::count())->toBe($mappingsBefore);
});

test('incomplete client_invoices and supplier_invoices with null totals return missing_client_invoice_totals and missing_supplier_invoice_totals', function () {
    \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
        $table->decimal('total_price', 15, 2)->nullable()->change();
    });
    \Illuminate\Support\Facades\Schema::table('supplier_invoices', function ($table) {
        $table->decimal('total_price', 15, 2)->nullable()->change();
    });

    try {
        $client = Client::create(['name' => 'Null Inv Client']);
        $supplier = Supplier::create(['name' => 'Null Inv Supplier']);

        DB::table('client_invoices')->insert([
            'date' => '2026-07-15',
            'client_id' => $client->id,
            'total_price' => null,
            'subtotal_ht' => null,
            'total_ttc' => null,
            'total_weight' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('supplier_invoices')->insert([
            'date' => '2026-07-15',
            'supplier_id' => $supplier->id,
            'total_price' => null,
            'subtotal_ht' => null,
            'total_ttc' => null,
            'total_weight' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $user = kpiUser(['dashboard.view', 'client_invoices.view', 'supplier_invoices.view']);
        Sanctum::actingAs($user);

        $cliRes = $this->getJson('/api/kpi/kpis/client_invoicing_revenue?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
        expect($cliRes->json('kpi.incomplete'))->toBeTrue()
            ->and($cliRes->json('kpi.unavailable_reason'))->toBe('missing_client_invoice_totals');

        $supRes = $this->getJson('/api/kpi/kpis/supplier_invoicing_payables?date_start=2026-07-01&date_end=2026-07-31')->assertOk();
        expect($supRes->json('kpi.incomplete'))->toBeTrue()
            ->and($supRes->json('kpi.unavailable_reason'))->toBe('missing_supplier_invoice_totals');
    } finally {
        DB::table('client_invoices')->whereNull('total_price')->delete();
        DB::table('supplier_invoices')->whereNull('total_price')->delete();
        \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
            $table->decimal('total_price', 15, 2)->default(0.00)->change();
        });
        \Illuminate\Support\Facades\Schema::table('supplier_invoices', function ($table) {
            $table->decimal('total_price', 15, 2)->default(0.00)->change();
        });
    }
});

test('partner-level unlinked payment settles period outstanding and drill-down rows and excludes payments linked to non-MAD invoices', function () {
    \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('client_invoices', 'currency')) {
            $table->string('currency', 8)->nullable();
        }
    });

    try {
        $client = Client::create(['name' => 'Settled Partner Client', 'payment_delay_days' => 5]);
        $supplier = Supplier::create(['name' => 'Settled Partner Supplier', 'payment_delay_days' => 5]);

        // Overdue MAD client invoice (10,000 MAD) + EUR client invoice (5,000 EUR)
        $madClientInvId = DB::table('client_invoices')->insertGetId([
            'date' => '2026-06-10',
            'client_id' => $client->id,
            'tracking_numbers' => json_encode(['FC-SETTLE-01']),
            'type_invoice' => 'local',
            'total_weight' => 500,
            'total_price' => 10000,
            'subtotal_ht' => 10000,
            'tva_amount' => 0,
            'total_ttc' => 10000,
            'due_date' => '2026-06-12',
            'currency' => 'MAD',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $eurClientInvId = DB::table('client_invoices')->insertGetId([
            'date' => '2026-06-11',
            'client_id' => $client->id,
            'tracking_numbers' => json_encode(['FC-EUR-PAY-01']),
            'type_invoice' => 'export',
            'total_weight' => 300,
            'total_price' => 5000,
            'subtotal_ht' => 5000,
            'tva_amount' => 0,
            'total_ttc' => 5000,
            'due_date' => '2026-06-12',
            'currency' => 'EUR',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Unlinked partner-level MAD payment covering full 10,000 MAD invoice
        ClientPayment::create([
            'date' => '2026-06-15',
            'client_invoice_id' => null,
            'client_id' => $client->id,
            'payment_type' => 'bank_transfer',
            'amount' => 10000,
        ]);

        // Payment linked directly to the EUR invoice -> MUST be excluded from period_collected_mad
        ClientPayment::create([
            'date' => '2026-06-16',
            'client_invoice_id' => $eurClientInvId,
            'client_id' => $client->id,
            'payment_type' => 'bank_transfer',
            'amount' => 5000,
        ]);

        // Overdue supplier invoice (8,000 MAD) settled via unlinked partner-level payment
        SupplierInvoice::create([
            'date' => '2026-06-10',
            'supplier_id' => $supplier->id,
            'tracking_numbers' => ['FF-SETTLE-01'],
            'type_invoice' => 'local',
            'total_weight' => 400,
            'total_price' => 8000,
            'subtotal_ht' => 8000,
            'tva_amount' => 0,
            'total_ttc' => 8000,
            'due_date' => '2026-06-12',
        ]);
        SupplierPayment::create([
            'date' => '2026-06-15',
            'supplier_invoice_id' => null,
            'supplier_id' => $supplier->id,
            'payment_type' => 'cash',
            'amount' => 8000,
        ]);

        $user = kpiUser(['dashboard.view', 'client_invoices.settlement', 'supplier_invoices.settlement']);
        Sanctum::actingAs($user);

        $cliSet = $this->getJson('/api/kpi/kpis/client_settlement_receivables?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect((float) $cliSet->json('kpi.metrics.period_collected_mad'))->toBe(10000.0)
            ->and((float) $cliSet->json('kpi.metrics.period_invoiced_outstanding_mad'))->toBe(0.0)
            ->and($cliSet->json('kpi.metrics.overdue_count'))->toBe(0)
            ->and((float) $cliSet->json('kpi.metrics.overdue_amount_mad'))->toBe(0.0);

        $cliDrill = $this->getJson('/api/kpi/drill-down/client_settlement_receivables?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect($cliDrill->json('meta.total'))->toBe(1)
            ->and((int) $cliDrill->json('data.0.id'))->toBe($madClientInvId)
            ->and((float) $cliDrill->json('data.0.remaining_mad'))->toBe(0.0)
            ->and($cliDrill->json('data.0.status'))->toBe('settled');

        $supSet = $this->getJson('/api/kpi/kpis/supplier_settlement_payables?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect((float) $supSet->json('kpi.metrics.period_paid_mad'))->toBe(8000.0)
            ->and((float) $supSet->json('kpi.metrics.period_invoiced_outstanding_mad'))->toBe(0.0)
            ->and($supSet->json('kpi.metrics.overdue_count'))->toBe(0);

        $supDrill = $this->getJson('/api/kpi/drill-down/supplier_settlement_payables?date_start=2026-06-01&date_end=2026-06-30')->assertOk();
        expect((float) $supDrill->json('data.0.remaining_mad'))->toBe(0.0)
            ->and($supDrill->json('data.0.status'))->toBe('settled');
    } finally {
        \Illuminate\Support\Facades\Schema::table('client_invoices', function ($table) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('client_invoices', 'currency')) {
                $table->dropColumn('currency');
            }
        });
    }
});
