<?php

namespace App\Services\Ai\ImageExtraction;

use App\Models\BankName;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\Corporal;
use App\Models\DetailChargeCategory;
use App\Models\DetailProductionCategory;
use App\Models\DetailShippingCategory;
use App\Models\Fishery;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Section;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Services\MoroccanTaxService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Authoritative metadata, CLAUDE.md design tokens, LLM extraction JSON specs,
 * and strictly permission-gated reference dropdown catalogs for all 8 ERP modules.
 */
class ImageExtractionSchemaRegistry
{
    public const PAYMENT_TYPES = ['cash', 'check', 'bank_transfer', 'bill_of_exchange', 'offset'];
    public const PRODUCTION_TYPES = ['intern', 'extern', 'standard', 'sous_traitance', 'guano'];
    public const FORTNIGHT_PERIODS = ['Q1', 'Q2'];

    /**
     * Exact CLAUDE.md module colors, routes, models, permissions, and required field metadata.
     *
     * @var array<string, array<string, mixed>>
     */
    private const MODULES = [
        ImageExtractionPermissionGuard::MODULE_CHARGES => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_CHARGES,
            'model' => 'Charge',
            'label' => 'Charges',
            'accent_color' => '#42A5F5',
            'hero_gradient' => 'linear-gradient(135deg, #0D47A1 0%, #1565C0 40%, #42A5F5 100%)',
            'icon' => 'mdi-receipt-text-outline',
            'route_name' => 'list_charge',
            'create_permissions' => ['charges.create'],
            'view_permissions' => ['charges.view'],
            'notify_permission' => 'charges.view',
            'required_fields' => ['date', 'charge_category_id', 'details', 'details.*.detail_charge_category_id'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), category_name, supplier_name, supplier_ice, fishery_name, ship_name, origin_name, truck_plates[], reception_tracking_number[], tracking_onp_numbers[], description, tva_rate}, details[]: {detail_category_name, article_description, article_name, article_kind (fish|guano|package|other), package_type_name, nbr_box, weight, weight_invoice, unit_price, total_price, warehouse_name, warehouse_operation (stock_in|stock_out|null), entry_bon}',
        ],
        ImageExtractionPermissionGuard::MODULE_SHIPPINGS => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_SHIPPINGS,
            'model' => 'Shipping',
            'label' => 'Shippings',
            'accent_color' => '#4643a0',
            'hero_gradient' => 'linear-gradient(135deg, #372e7d 0%, #4643a0 40%, #6c66bb 100%)',
            'icon' => 'mdi-truck-delivery-outline',
            'route_name' => 'list_shipping',
            'create_permissions' => ['shippings.create'],
            'view_permissions' => ['shippings.view'],
            'notify_permission' => 'shippings.view',
            'required_fields' => ['date', 'shipping_category_id', 'details', 'details.*.detail_shipping_category_id'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), category_name, client_name, client_ice, direction (local|export), fishery_name, ship_name, origin_name, truck_plates[], shipping_tracking_number[], tracking_onp_numbers[], description, tva_rate}, details[]: {detail_category_name, article_description, article_name, article_kind (fish|guano|package|other), package_type_name, nbr_box, weight, unit_price, total_price, warehouse_name, warehouse_operation (stock_in|stock_out|null), entry_bon}',
        ],
        ImageExtractionPermissionGuard::MODULE_PRODUCTION => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_PRODUCTION,
            'model' => 'Production',
            'label' => 'Production',
            'accent_color' => '#00897B',
            'hero_gradient' => 'linear-gradient(135deg, rgb(0, 105, 92) 0%, rgb(0, 137, 123) 40%, rgb(38, 166, 154) 100%)',
            'icon' => 'mdi-factory',
            'route_name' => 'production_list',
            'create_permissions' => ['production.create'],
            'view_permissions' => ['production.view'],
            'notify_permission' => 'production.view',
            'required_fields' => ['date', 'production_category_id', 'details', 'details.*.detail_production_category_id'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), category_name, production_type (intern|extern|standard|sous_traitance|guano), supplier_name, client_name, fishery_name, ship_name, origin_name, truck_plates[], reception_tracking_number[], production_tracking_number[], tracking_onp_numbers[], description}, details[]: {detail_category_name, article_description, article_name, article_kind (fish|guano|package|other), package_type_name, nbr_box, weight, weight_invoice, unit_price, total_price, warehouse_name, warehouse_operation (stock_in|stock_out|null), entry_bon}',
        ],
        ImageExtractionPermissionGuard::MODULE_FORTNIGHT => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_FORTNIGHT,
            'model' => 'FortnightActivity',
            'label' => 'Fortnight Management',
            'accent_color' => '#42A5F5',
            'hero_gradient' => 'linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%)',
            'icon' => 'mdi-calendar-account-outline',
            'route_name' => 'fortnight_management',
            'create_permissions' => ['workforce.create', 'workforce.fortnight'],
            'view_permissions' => ['workforce.view', 'workforce.fortnight'],
            'notify_permission' => 'workforce.view',
            'required_fields' => ['rows', 'rows.*.workforce_id', 'rows.*.date', 'rows.*.price', 'rows.*.section_or_corporal'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), fortnight_period (Q1|Q2)}, rows[]: {worker_name, worker_matricule, worker_cni, date (YYYY-MM-DD), price, assignment_type (section|corporal), section_name, corporal_name, is_fixed_price (bool), fortnight_period (Q1|Q2)}',
        ],
        ImageExtractionPermissionGuard::MODULE_SUPPLIER_INVOICES => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_SUPPLIER_INVOICES,
            'model' => 'SupplierInvoice',
            'label' => 'Supplier Invoices',
            'accent_color' => '#E65100',
            'hero_gradient' => 'linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%)',
            'icon' => 'mdi-file-document-outline',
            'route_name' => 'list_supplier_invoice',
            'create_permissions' => ['supplier_invoices.create'],
            'view_permissions' => ['supplier_invoices.view'],
            'notify_permission' => 'supplier_invoices.view',
            'required_fields' => ['date', 'supplier_id', 'tracking_numbers'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), supplier_name, supplier_ice, type_invoice (local|export), tracking_numbers[], tax_percentage, due_date (YYYY-MM-DD), payment_delay_days, linked_tracking_numbers[]}, items[]: {designation, quantity, unit_price, unit, notes}',
        ],
        ImageExtractionPermissionGuard::MODULE_CLIENT_INVOICES => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_CLIENT_INVOICES,
            'model' => 'ClientInvoice',
            'label' => 'Client Invoices',
            'accent_color' => '#00838F',
            'hero_gradient' => 'linear-gradient(135deg, #006064 0%, #00838F 40%, #26C6DA 100%)',
            'icon' => 'mdi-file-document-check-outline',
            'route_name' => 'list_client_invoice',
            'create_permissions' => ['client_invoices.create'],
            'view_permissions' => ['client_invoices.view'],
            'notify_permission' => 'client_invoices.view',
            'required_fields' => ['date', 'client_id', 'tracking_numbers'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), client_name, client_ice, type_invoice (local|export), tracking_numbers[], tax_percentage, due_date (YYYY-MM-DD), payment_delay_days, linked_tracking_numbers[]}, items[]: {designation, quantity, unit_price, unit, notes}',
        ],
        ImageExtractionPermissionGuard::MODULE_SUPPLIER_PAYMENTS => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_SUPPLIER_PAYMENTS,
            'model' => 'SupplierPayment',
            'label' => 'Supplier Payments',
            'accent_color' => '#E65100',
            'hero_gradient' => 'linear-gradient(135deg, #E65100 0%, #F57C00 40%, #FFB74D 100%)',
            'icon' => 'mdi-cash-minus',
            'route_name' => 'supplier_settlement',
            'create_permissions' => ['supplier_invoices.settlement', 'supplier_invoices.create'],
            'view_permissions' => ['supplier_invoices.settlement', 'supplier_invoices.view'],
            'notify_permission' => 'supplier_invoices.settlement',
            'required_fields' => ['date', 'supplier_id', 'payment_type', 'amount'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), supplier_name, supplier_ice, invoice_tracking_number, payment_type (cash|check|bank_transfer|bill_of_exchange|offset), amount, bank_name, reference, due_date (YYYY-MM-DD), notes}',
        ],
        ImageExtractionPermissionGuard::MODULE_CLIENT_PAYMENTS => [
            'module_key' => ImageExtractionPermissionGuard::MODULE_CLIENT_PAYMENTS,
            'model' => 'ClientPayment',
            'label' => 'Client Payments',
            'accent_color' => '#00838F',
            'hero_gradient' => 'linear-gradient(135deg, #006064 0%, #00838F 40%, #26C6DA 100%)',
            'icon' => 'mdi-cash-plus',
            'route_name' => 'client_settlement',
            'create_permissions' => ['client_invoices.settlement', 'client_invoices.create'],
            'view_permissions' => ['client_invoices.settlement', 'client_invoices.view'],
            'notify_permission' => 'client_invoices.settlement',
            'required_fields' => ['date', 'client_id', 'payment_type', 'amount'],
            'llm_schema_hint' => 'header: {date (YYYY-MM-DD), client_name, client_ice, invoice_tracking_number, payment_type (cash|check|bank_transfer|bill_of_exchange|offset), amount, bank_name, reference, due_date (YYYY-MM-DD), notes}',
        ],
    ];

    public function __construct(
        private ImageExtractionPermissionGuard $permissionGuard,
        private ?MoroccanTaxService $taxService = null
    ) {
        $this->taxService ??= app(MoroccanTaxService::class);
    }

    /**
     * @return array<int, string>
     */
    public function moduleKeys(): array
    {
        return ImageExtractionPermissionGuard::MODULE_KEYS;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function allModules(): array
    {
        return self::MODULES;
    }

    /**
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    public function getModuleMeta(string $module): array
    {
        $canonical = $this->permissionGuard->normalizeModuleKey($module);
        if ($canonical === null || !isset(self::MODULES[$canonical])) {
            throw new InvalidArgumentException("Unsupported image extraction module '{$module}'.");
        }

        return self::MODULES[$canonical];
    }

    public function buildLlmSchemaPromptSection(?string $targetModule = null): string
    {
        if ($targetModule !== null) {
            $canonical = $this->permissionGuard->normalizeModuleKey($targetModule);
            if ($canonical !== null && isset(self::MODULES[$canonical])) {
                $meta = self::MODULES[$canonical];

                return "TARGET MODULE: {$canonical} ({$meta['label']})\nSCHEMA: {$meta['llm_schema_hint']}";
            }
        }

        $lines = ['SUPPORTED TARGET MODULES (pick the single best matching module_key):'];
        foreach (self::MODULES as $key => $meta) {
            $lines[] = "- {$key}: {$meta['llm_schema_hint']}";
        }

        return implode("\n", $lines);
    }

    /**
     * Return strictly permission-gated dropdown reference catalogs for the requested module.
     *
     * @return array<string, mixed>
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function getReferenceOptionsForModule(User $user, string $module): array
    {
        $canonical = $this->permissionGuard->normalizeModuleKey($module);
        if ($canonical === null) {
            throw new InvalidArgumentException("Unsupported image extraction module '{$module}'.");
        }

        // Strict fresh-DB permission check (ZERO super_admin bypass)
        $this->permissionGuard->assertModuleReadOrCreatePermission($user, $canonical);

        $defaultTvaRate = (float) ($this->taxService->getCompanyFiscalContext()['default_tva_rate'] ?? 0.0);

        return match ($canonical) {
            ImageExtractionPermissionGuard::MODULE_CHARGES => [
                'charge_categories' => $this->loadChargeCategories(),
                'detail_charge_categories' => $this->loadDetailChargeCategories(),
                'suppliers' => $this->loadSuppliers(),
                'fish_types' => $this->loadFishTypes(),
                'guano_types' => $this->loadGuanoTypes(),
                'package_types' => $this->loadPackageTypes(),
                'warehouses' => $this->loadMerchandiseWarehouses(),
                'fisheries' => $this->loadFisheries(),
                'ships' => $this->loadShips(),
                'origins' => $this->loadOrigins(),
                'trucks' => $this->loadTrucks(),
                'default_tva_rate' => $defaultTvaRate,
            ],

            ImageExtractionPermissionGuard::MODULE_SHIPPINGS => [
                'shipping_categories' => $this->loadShippingCategories(),
                'detail_shipping_categories' => $this->loadDetailShippingCategories(),
                'clients' => $this->loadClients(),
                'fish_types' => $this->loadFishTypes(),
                'guano_types' => $this->loadGuanoTypes(),
                'package_types' => $this->loadPackageTypes(),
                'warehouses' => $this->loadMerchandiseWarehouses(),
                'fisheries' => $this->loadFisheries(),
                'ships' => $this->loadShips(),
                'origins' => $this->loadOrigins(),
                'trucks' => $this->loadTrucks(),
                'default_tva_rate' => $defaultTvaRate,
            ],

            ImageExtractionPermissionGuard::MODULE_PRODUCTION => [
                'production_categories' => $this->loadProductionCategories(),
                'detail_production_categories' => $this->loadDetailProductionCategories(),
                'suppliers' => $this->loadSuppliers(),
                'clients' => $this->loadClients(),
                'fish_types' => $this->loadFishTypes(),
                'guano_types' => $this->loadGuanoTypes(),
                'package_types' => $this->loadPackageTypes(),
                'warehouses' => $this->loadMerchandiseWarehouses(),
                'fisheries' => $this->loadFisheries(),
                'ships' => $this->loadShips(),
                'origins' => $this->loadOrigins(),
                'trucks' => $this->loadTrucks(),
                'production_types' => self::PRODUCTION_TYPES,
            ],

            ImageExtractionPermissionGuard::MODULE_FORTNIGHT => [
                'workforces' => $this->loadActiveWorkforces(),
                'corporals' => $this->loadCorporals(),
                'sections' => $this->loadSections(),
                'fortnight_periods' => self::FORTNIGHT_PERIODS,
            ],

            ImageExtractionPermissionGuard::MODULE_SUPPLIER_INVOICES => [
                'suppliers' => $this->loadSuppliers(),
                'uninvoiced_charges' => $this->loadUninvoicedCharges(),
                'uninvoiced_productions' => $this->loadUninvoicedSupplierProductions(),
                'default_tva_rate' => $defaultTvaRate,
            ],

            ImageExtractionPermissionGuard::MODULE_CLIENT_INVOICES => [
                'clients' => $this->loadClients(),
                'uninvoiced_shippings' => $this->loadUninvoicedShippings(),
                'uninvoiced_productions' => $this->loadUninvoicedClientProductions(),
                'default_tva_rate' => $defaultTvaRate,
            ],

            ImageExtractionPermissionGuard::MODULE_SUPPLIER_PAYMENTS => [
                'suppliers' => $this->loadSuppliers(),
                'invoices' => $this->loadSupplierInvoices(),
                'payment_types' => self::PAYMENT_TYPES,
                'bank_names' => $this->loadBankNames(),
            ],

            ImageExtractionPermissionGuard::MODULE_CLIENT_PAYMENTS => [
                'clients' => $this->loadClients(),
                'invoices' => $this->loadClientInvoices(),
                'payment_types' => self::PAYMENT_TYPES,
                'bank_names' => $this->loadBankNames(),
            ],
        };
    }

    /** @return array<int, array<string, mixed>> */
    private function loadChargeCategories(): array
    {
        return ChargeCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'name', 'name_fr', 'name_en', 'name_es',
                'enable_reception_tracking_number', 'enable_tracking_onp_numbers',
                'enable_fishery_id', 'enable_ship_id', 'enable_origin_id',
                'enable_truck_id', 'enable_suppliers', 'is_production', 'enable_invoices',
            ])
            ->map(fn (ChargeCategory $c): array => [
                'id' => (int) $c->id,
                'name' => $c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}")),
                'name_fr' => $c->name_fr,
                'name_en' => $c->name_en,
                'name_es' => $c->name_es,
                'enable_reception_tracking_number' => (bool) $c->enable_reception_tracking_number,
                'enable_tracking_onp_numbers' => (bool) $c->enable_tracking_onp_numbers,
                'enable_fishery_id' => (bool) $c->enable_fishery_id,
                'enable_ship_id' => (bool) $c->enable_ship_id,
                'enable_origin_id' => (bool) $c->enable_origin_id,
                'enable_truck_id' => (bool) $c->enable_truck_id,
                'enable_suppliers' => (bool) $c->enable_suppliers,
                'is_production' => (bool) $c->is_production,
                'enable_invoices' => (bool) $c->enable_invoices,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadDetailChargeCategories(): array
    {
        return DetailChargeCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'charge_category_id', 'name_fr', 'name_en', 'name_es',
                'article_type', 'fish_type_filter', 'allow_weight', 'allow_unit_price',
                'allow_price', 'allow_package_type', 'allow_nbr_box',
                'allow_warehouse', 'warehouse_operation', 'allowed_stock_regimes', 'allow_detail_truck_id', 'include_in_invoice',
            ])
            ->map(fn (DetailChargeCategory $d): array => [
                'id' => (int) $d->id,
                'charge_category_id' => $d->charge_category_id !== null ? (int) $d->charge_category_id : null,
                'name' => $d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}")),
                'name_fr' => $d->name_fr,
                'name_en' => $d->name_en,
                'name_es' => $d->name_es,
                'article_type' => $d->article_type,
                'fish_type_filter' => $d->fish_type_filter,
                'allow_weight' => (bool) $d->allow_weight,
                'allow_unit_price' => (bool) $d->allow_unit_price,
                'allow_price' => (bool) $d->allow_price,
                'allow_package_type' => (bool) $d->allow_package_type,
                'allow_nbr_box' => (bool) $d->allow_nbr_box,
                'allow_warehouse' => (bool) $d->allow_warehouse,
                'warehouse_operation' => $d->warehouse_operation,
                'allowed_stock_regimes' => $d->allowed_stock_regimes,
                'allow_detail_truck_id' => (bool) $d->allow_detail_truck_id,
                'include_in_invoice' => (bool) $d->include_in_invoice,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadShippingCategories(): array
    {
        return ShippingCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'name', 'name_fr', 'name_en', 'name_es',
                'enable_shipping_tracking_number', 'enable_tracking_onp_numbers',
                'enable_fishery_id', 'enable_ship_id', 'enable_origin_id',
                'enable_truck_id', 'enable_clients', 'enable_direction', 'enable_invoices',
            ])
            ->map(fn (ShippingCategory $c): array => [
                'id' => (int) $c->id,
                'name' => $c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}")),
                'name_fr' => $c->name_fr,
                'name_en' => $c->name_en,
                'name_es' => $c->name_es,
                'enable_shipping_tracking_number' => (bool) $c->enable_shipping_tracking_number,
                'enable_tracking_onp_numbers' => (bool) $c->enable_tracking_onp_numbers,
                'enable_fishery_id' => (bool) $c->enable_fishery_id,
                'enable_ship_id' => (bool) $c->enable_ship_id,
                'enable_origin_id' => (bool) $c->enable_origin_id,
                'enable_truck_id' => (bool) $c->enable_truck_id,
                'enable_clients' => (bool) $c->enable_clients,
                'enable_direction' => (bool) $c->enable_direction,
                'enable_invoices' => (bool) $c->enable_invoices,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadDetailShippingCategories(): array
    {
        return DetailShippingCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'shipping_category_id', 'name_fr', 'name_en', 'name_es',
                'article_type', 'fish_type_filter', 'allow_weight', 'allow_unit_price',
                'allow_price', 'allow_package_type', 'allow_nbr_box',
                'allow_warehouse', 'warehouse_operation', 'allowed_stock_regimes', 'allow_detail_truck_id', 'include_in_invoice',
            ])
            ->map(fn (DetailShippingCategory $d): array => [
                'id' => (int) $d->id,
                'shipping_category_id' => $d->shipping_category_id !== null ? (int) $d->shipping_category_id : null,
                'name' => $d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}")),
                'name_fr' => $d->name_fr,
                'name_en' => $d->name_en,
                'name_es' => $d->name_es,
                'article_type' => $d->article_type,
                'fish_type_filter' => $d->fish_type_filter,
                'allow_weight' => (bool) $d->allow_weight,
                'allow_unit_price' => (bool) $d->allow_unit_price,
                'allow_price' => (bool) $d->allow_price,
                'allow_package_type' => (bool) $d->allow_package_type,
                'allow_nbr_box' => (bool) $d->allow_nbr_box,
                'allow_warehouse' => (bool) $d->allow_warehouse,
                'warehouse_operation' => $d->warehouse_operation,
                'allowed_stock_regimes' => $d->allowed_stock_regimes,
                'allow_detail_truck_id' => (bool) $d->allow_detail_truck_id,
                'include_in_invoice' => (bool) $d->include_in_invoice,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadProductionCategories(): array
    {
        return ProductionCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'name', 'name_fr', 'name_en', 'name_es',
                'enable_reception_tracking_number', 'enable_tracking_onp_numbers',
                'enable_production_tracking_number', 'enable_production_type',
                'enable_fishery_id', 'enable_ship_id', 'enable_origin_id',
                'enable_truck_id', 'enable_suppliers', 'enable_clients', 'enable_invoices',
            ])
            ->map(fn (ProductionCategory $c): array => [
                'id' => (int) $c->id,
                'name' => $c->name_fr ?: ($c->name_en ?: ($c->name ?: "Category #{$c->id}")),
                'name_fr' => $c->name_fr,
                'name_en' => $c->name_en,
                'name_es' => $c->name_es,
                'enable_reception_tracking_number' => (bool) $c->enable_reception_tracking_number,
                'enable_tracking_onp_numbers' => (bool) $c->enable_tracking_onp_numbers,
                'enable_production_tracking_number' => (bool) $c->enable_production_tracking_number,
                'enable_production_type' => (bool) $c->enable_production_type,
                'enable_fishery_id' => (bool) $c->enable_fishery_id,
                'enable_ship_id' => (bool) $c->enable_ship_id,
                'enable_origin_id' => (bool) $c->enable_origin_id,
                'enable_truck_id' => (bool) $c->enable_truck_id,
                'enable_suppliers' => (bool) $c->enable_suppliers,
                'enable_clients' => (bool) $c->enable_clients,
                'enable_invoices' => (bool) $c->enable_invoices,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadDetailProductionCategories(): array
    {
        return DetailProductionCategory::query()
            ->orderBy('id')
            ->get([
                'id', 'production_category_id', 'name_fr', 'name_en', 'name_es',
                'article_type', 'fish_type_filter', 'allow_weight', 'allow_unit_price',
                'allow_price', 'allow_package_type', 'allow_nbr_box',
                'allow_warehouse', 'warehouse_operation', 'allowed_stock_regimes', 'allow_detail_truck_id',
                'include_in_invoice', 'allow_secondary_packaging',
            ])
            ->map(fn (DetailProductionCategory $d): array => [
                'id' => (int) $d->id,
                'production_category_id' => $d->production_category_id !== null ? (int) $d->production_category_id : null,
                'name' => $d->name_fr ?: ($d->name_en ?: ($d->name_es ?: "Detail #{$d->id}")),
                'name_fr' => $d->name_fr,
                'name_en' => $d->name_en,
                'name_es' => $d->name_es,
                'article_type' => $d->article_type,
                'fish_type_filter' => $d->fish_type_filter,
                'allow_weight' => (bool) $d->allow_weight,
                'allow_unit_price' => (bool) $d->allow_unit_price,
                'allow_price' => (bool) $d->allow_price,
                'allow_package_type' => (bool) $d->allow_package_type,
                'allow_nbr_box' => (bool) $d->allow_nbr_box,
                'allow_warehouse' => (bool) $d->allow_warehouse,
                'warehouse_operation' => $d->warehouse_operation,
                'allowed_stock_regimes' => $d->allowed_stock_regimes,
                'allow_detail_truck_id' => (bool) $d->allow_detail_truck_id,
                'include_in_invoice' => (bool) $d->include_in_invoice,
                'allow_secondary_packaging' => (bool) $d->allow_secondary_packaging,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadSuppliers(): array
    {
        return Supplier::query()
            ->orderBy('name')
            ->get(['id', 'name', 'ice', 'bank_name', 'payment_delay_days', 'active_status'])
            ->map(fn (Supplier $s): array => [
                'id' => (int) $s->id,
                'name' => (string) $s->name,
                'ice' => $s->ice,
                'bank_name' => $s->bank_name,
                'payment_delay_days' => $s->payment_delay_days !== null ? (int) $s->payment_delay_days : null,
                'active_status' => $s->active_status === null ? true : (bool) $s->active_status,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadClients(): array
    {
        return Client::query()
            ->orderBy('name')
            ->get(['id', 'name', 'ice', 'bank_name', 'payment_delay_days', 'active_status'])
            ->map(fn (Client $c): array => [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
                'ice' => $c->ice,
                'bank_name' => $c->bank_name,
                'payment_delay_days' => $c->payment_delay_days !== null ? (int) $c->payment_delay_days : null,
                'active_status' => $c->active_status === null ? true : (bool) $c->active_status,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadFishTypes(): array
    {
        return FishType::query()
            ->orderBy('name_fr')
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'scientific_name', 'type', 'fish_family_id'])
            ->map(fn (FishType $f): array => [
                'id' => (int) $f->id,
                'name' => $f->name_fr ?: ($f->name_en ?: ($f->name_es ?: "Fish #{$f->id}")),
                'name_fr' => $f->name_fr,
                'name_en' => $f->name_en,
                'name_es' => $f->name_es,
                'name_in_invoice' => $f->name_in_invoice,
                'type' => $f->type,
                'fish_family_id' => $f->fish_family_id !== null ? (int) $f->fish_family_id : null,
                'stockable_type' => 'FishType',
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadGuanoTypes(): array
    {
        return GuanoType::query()
            ->orderBy('name_fr')
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'scientific_name'])
            ->map(fn (GuanoType $g): array => [
                'id' => (int) $g->id,
                'name' => $g->name_fr ?: ($g->name_en ?: ($g->name_es ?: "Guano #{$g->id}")),
                'name_fr' => $g->name_fr,
                'name_en' => $g->name_en,
                'name_es' => $g->name_es,
                'name_in_invoice' => $g->name_in_invoice,
                'stockable_type' => 'GuanoType',
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadPackageTypes(): array
    {
        return PackageType::query()
            ->orderBy('name_fr')
            ->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'size', 'type_emballage'])
            ->map(fn (PackageType $p): array => [
                'id' => (int) $p->id,
                'name' => $p->name_fr ?: ($p->name_en ?: ($p->name_es ?: "Package #{$p->id}")),
                'name_fr' => $p->name_fr,
                'name_en' => $p->name_en,
                'name_es' => $p->name_es,
                'name_in_invoice' => $p->name_in_invoice,
                'size' => $p->size,
                'type_emballage' => $p->type_emballage,
                'stockable_type' => 'PackageType',
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadMerchandiseWarehouses(): array
    {
        return Warehouse::query()
            ->merchandise()
            ->orderBy('name')
            ->get(['id', 'name', 'stock_type', 'warehouse_type', 'is_carton_source', 'client_id', 'supplier_id'])
            ->map(fn (Warehouse $w): array => [
                'id' => (int) $w->id,
                'name' => (string) $w->name,
                'stock_type' => $w->stock_type ?: Warehouse::STOCK_TYPE_COMPANY,
                'warehouse_type' => $w->warehouse_type,
                'is_carton_source' => (bool) $w->is_carton_source,
                'client_id' => $w->client_id !== null ? (int) $w->client_id : null,
                'supplier_id' => $w->supplier_id !== null ? (int) $w->supplier_id : null,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadFisheries(): array
    {
        return Fishery::query()
            ->orderBy('name')
            ->get(['id', 'name', 'name_fr', 'name_en', 'name_es'])
            ->map(fn (Fishery $f): array => [
                'id' => (int) $f->id,
                'name' => $f->name_fr ?: ($f->name ?: ($f->name_en ?: "Fishery #{$f->id}")),
                'name_fr' => $f->name_fr,
                'name_en' => $f->name_en,
                'name_es' => $f->name_es,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadShips(): array
    {
        return Ship::query()
            ->orderBy('name')
            ->get(['id', 'name', 'imo_number'])
            ->map(fn (Ship $s): array => [
                'id' => (int) $s->id,
                'name' => (string) $s->name,
                'imo_number' => $s->imo_number,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadOrigins(): array
    {
        return Origin::query()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Origin $o): array => [
                'id' => (int) $o->id,
                'name' => (string) $o->name,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadTrucks(): array
    {
        return Truck::query()
            ->orderBy('registration_plate')
            ->get(['id', 'registration_plate'])
            ->map(fn (Truck $t): array => [
                'id' => (int) $t->id,
                'registration_plate' => (string) $t->registration_plate,
                'name' => (string) $t->registration_plate,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadActiveWorkforces(): array
    {
        return Workforce::query()
            ->where(function ($q): void {
                $q->whereNull('status')->orWhere('status', '!=', 'left_company');
            })
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'matricule', 'cni', 'daily_price', 'fixed_daily_pay', 'status'])
            ->map(fn (Workforce $w): array => [
                'id' => (int) $w->id,
                'full_name' => (string) $w->full_name,
                'name' => (string) $w->full_name,
                'matricule' => $w->matricule,
                'cni' => $w->cni,
                'daily_price' => $w->daily_price !== null ? round((float) $w->daily_price, 2) : null,
                'fixed_daily_pay' => (bool) $w->fixed_daily_pay,
                'status' => $w->status ?: 'active',
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadCorporals(): array
    {
        return Corporal::query()
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'cni', 'daily_price', 'is_quinzaine'])
            ->map(fn (Corporal $c): array => [
                'id' => (int) $c->id,
                'full_name' => (string) $c->full_name,
                'name' => (string) $c->full_name,
                'cni' => $c->cni,
                'daily_price' => $c->daily_price !== null ? round((float) $c->daily_price, 2) : null,
                'is_quinzaine' => (bool) $c->is_quinzaine,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadSections(): array
    {
        return Section::query()
            ->orderBy('name')
            ->get(['id', 'name', 'daily_price', 'is_price_modifiable'])
            ->map(fn (Section $s): array => [
                'id' => (int) $s->id,
                'name' => (string) $s->name,
                'daily_price' => $s->daily_price !== null ? round((float) $s->daily_price, 2) : null,
                'is_price_modifiable' => (bool) $s->is_price_modifiable,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadUninvoicedCharges(): array
    {
        return Charge::query()
            ->with('supplier:id,name')
            ->where('allow_invoice', true)
            ->whereNull('invoice_id')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'date', 'supplier_id', 'reception_tracking_number', 'total_price', 'total_weight', 'total_ttc'])
            ->map(fn (Charge $c): array => [
                'id' => (int) $c->id,
                'date' => $c->date ? $c->date->format('Y-m-d') : null,
                'supplier_id' => $c->supplier_id !== null ? (int) $c->supplier_id : null,
                'supplier_name' => $c->supplier?->name,
                'reception_tracking_number' => is_array($c->reception_tracking_number) ? $c->reception_tracking_number : [],
                'total_price' => round((float) ($c->total_price ?? 0), 2),
                'total_weight' => round((float) ($c->total_weight ?? 0), 2),
                'total_ttc' => round((float) ($c->total_ttc ?? $c->total_price ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadUninvoicedSupplierProductions(): array
    {
        return Production::query()
            ->with('supplier:id,name')
            ->where('allow_invoice', true)
            ->whereNull('supplier_invoice_id')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'date', 'supplier_id', 'production_tracking_number', 'reception_tracking_number', 'total_price', 'total_weight'])
            ->map(fn (Production $p): array => [
                'id' => (int) $p->id,
                'date' => $p->date ? $p->date->format('Y-m-d') : null,
                'supplier_id' => $p->supplier_id !== null ? (int) $p->supplier_id : null,
                'supplier_name' => $p->supplier?->name,
                'production_tracking_number' => is_array($p->production_tracking_number) ? $p->production_tracking_number : [],
                'reception_tracking_number' => is_array($p->reception_tracking_number) ? $p->reception_tracking_number : [],
                'total_price' => round((float) ($p->total_price ?? 0), 2),
                'total_weight' => round((float) ($p->total_weight ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadUninvoicedShippings(): array
    {
        return Shipping::query()
            ->with('client:id,name')
            ->where('allow_invoice', true)
            ->whereNull('invoice_id')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'date', 'client_id', 'shipping_tracking_number', 'total_price', 'total_weight', 'direction'])
            ->map(fn (Shipping $s): array => [
                'id' => (int) $s->id,
                'date' => $s->date ? $s->date->format('Y-m-d') : null,
                'client_id' => $s->client_id !== null ? (int) $s->client_id : null,
                'client_name' => $s->client?->name,
                'shipping_tracking_number' => is_array($s->shipping_tracking_number) ? $s->shipping_tracking_number : [],
                'total_price' => round((float) ($s->total_price ?? 0), 2),
                'total_weight' => round((float) ($s->total_weight ?? 0), 2),
                'direction' => $s->direction,
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadUninvoicedClientProductions(): array
    {
        return Production::query()
            ->with('client:id,name')
            ->where('allow_invoice', true)
            ->whereNull('client_invoice_id')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['id', 'date', 'client_id', 'production_tracking_number', 'reception_tracking_number', 'total_price', 'total_weight'])
            ->map(fn (Production $p): array => [
                'id' => (int) $p->id,
                'date' => $p->date ? $p->date->format('Y-m-d') : null,
                'client_id' => $p->client_id !== null ? (int) $p->client_id : null,
                'client_name' => $p->client?->name,
                'production_tracking_number' => is_array($p->production_tracking_number) ? $p->production_tracking_number : [],
                'reception_tracking_number' => is_array($p->reception_tracking_number) ? $p->reception_tracking_number : [],
                'total_price' => round((float) ($p->total_price ?? 0), 2),
                'total_weight' => round((float) ($p->total_weight ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadSupplierInvoices(): array
    {
        return SupplierInvoice::query()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(250)
            ->get(['id', 'supplier_id', 'date', 'due_date', 'tracking_numbers', 'total_ttc', 'total_price'])
            ->map(fn (SupplierInvoice $inv): array => [
                'id' => (int) $inv->id,
                'supplier_id' => $inv->supplier_id !== null ? (int) $inv->supplier_id : null,
                'date' => $inv->date ? $inv->date->format('Y-m-d') : null,
                'due_date' => $inv->due_date ? $inv->due_date->format('Y-m-d') : null,
                'tracking_numbers' => is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [],
                'total_ttc' => round((float) ($inv->total_ttc ?? 0), 2),
                'total_price' => round((float) ($inv->total_price ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function loadClientInvoices(): array
    {
        return ClientInvoice::query()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(250)
            ->get(['id', 'client_id', 'date', 'due_date', 'tracking_numbers', 'total_ttc', 'total_price'])
            ->map(fn (ClientInvoice $inv): array => [
                'id' => (int) $inv->id,
                'client_id' => $inv->client_id !== null ? (int) $inv->client_id : null,
                'date' => $inv->date ? $inv->date->format('Y-m-d') : null,
                'due_date' => $inv->due_date ? $inv->due_date->format('Y-m-d') : null,
                'tracking_numbers' => is_array($inv->tracking_numbers) ? $inv->tracking_numbers : [],
                'total_ttc' => round((float) ($inv->total_ttc ?? 0), 2),
                'total_price' => round((float) ($inv->total_price ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /** @return array<int, string> */
    private function loadBankNames(): array
    {
        if (!Schema::hasTable('bank_names')) {
            return [];
        }

        return BankName::query()
            ->orderBy('name')
            ->pluck('name')
            ->filter(static fn ($v): bool => is_string($v) && trim($v) !== '')
            ->values()
            ->all();
    }
}
