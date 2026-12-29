<?php

namespace App\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Role extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * High-risk AI mutation permissions that require explicit role opt-in
     * (never granted implicitly via super-admin bypass or wildcard *.manage).
     */
    public const AI_MUTATION_PERMISSIONS = [
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
    ];

    /**
     * Stage 8B Accounting & FEC Export permissions requiring explicit role opt-in
     * (zero Admin/Super Admin implicit bypass or wildcard *.manage expansion).
     */
    public const ACCOUNTING_FEC_PERMISSIONS = [
        'accounting.fec.view',
        'accounting.fec.validate',
        'accounting.fec.backfill',
        'accounting.fec.manage_mappings',
        'accounting.fec.export',
    ];

    /**
     * Business Knowledge & Rules Center permissions requiring explicit role opt-in
     * (never granted implicitly via super-admin bypass or wildcard *.manage).
     */
    public const AI_BUSINESS_KNOWLEDGE_PERMISSIONS = [
        'ai.business_knowledge.view',
        'ai.business_knowledge.use',
        'ai.business_knowledge.create',
        'ai.business_knowledge.edit',
        'ai.business_knowledge.test',
        'ai.business_knowledge.approve',
        'ai.business_knowledge.archive',
    ];

    /**
     * AI Chat segment permissions requiring explicit role opt-in
     * (never granted implicitly via super-admin bypass or wildcard *.manage).
     */
    public const AI_CHAT_PERMISSIONS = [
        'ai.chat.view',
    ];

    /**
     * AI Triggers & Watchers segment permissions requiring explicit role opt-in
     * (never granted implicitly via super-admin bypass or wildcard *.manage).
     */
    public const AI_TRIGGER_PERMISSIONS = [
        'ai.triggers.view',
        'ai.triggers.create',
        'ai.triggers.edit',
        'ai.triggers.delete',
    ];

    /**
     * AI Proactive Monitoring & Alerts segment permissions requiring explicit role opt-in
     * (never granted implicitly via super-admin bypass or wildcard *.manage).
     */
    public const AI_PROACTIVE_PERMISSIONS = [
        'ai.proactive.view',
        'ai.proactive.run',
    ];

    /**
     * All explicit opt-in permissions across the application (never bypassed by is_super_admin).
     */
    public const EXPLICIT_OPT_IN_PERMISSIONS = [
        ...self::AI_CHAT_PERMISSIONS,
        ...self::AI_TRIGGER_PERMISSIONS,
        ...self::AI_PROACTIVE_PERMISSIONS,
        ...self::AI_MUTATION_PERMISSIONS,
        ...self::AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
        ...self::ACCOUNTING_FEC_PERMISSIONS,
    ];

    protected $fillable = ['name', 'is_super_admin', 'permissions', 'allowed_ai_models', 'default_ai_model'];

    protected $casts = [
        'is_super_admin' => 'boolean',
        'permissions' => 'array',
        'allowed_ai_models' => 'array',
    ];

    /**
     * Determine whether a permission key requires explicit opt-in (no super-admin or wildcard bypass).
     */
    public static function isExplicitOptInPermission(string $key): bool
    {
        return str_starts_with($key, 'ai.chat.')
            || str_starts_with($key, 'ai.triggers.')
            || str_starts_with($key, 'ai.proactive.')
            || str_starts_with($key, 'ai.mutations.')
            || str_starts_with($key, 'ai.business_knowledge.')
            || str_starts_with($key, 'accounting.fec.')
            || in_array($key, self::EXPLICIT_OPT_IN_PERMISSIONS, true);
    }

    /**
     * Check if this role has a specific permission.
     * Super admins bypass standard checks, except explicit opt-in permissions.
     */
    public function hasPermission(string $key): bool
    {
        $perms = is_array($this->permissions) ? $this->permissions : [];

        if (self::isExplicitOptInPermission($key)) {
            return in_array($key, $perms, true);
        }

        if ($this->is_super_admin) {
            return true;
        }

        if (in_array($key, $perms, true)) {
            return true;
        }

        // Master-key patterns: <module>.manage grants all <module>.* sub-permissions across every module
        if (str_contains($key, '.')) {
            $module = explode('.', $key, 2)[0];
            if ($key !== $module . '.manage' && in_array($module . '.manage', $perms, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all available permission keys in the system.
     */
    public static function allPermissionKeys(): array
    {
        return [
            // Core Analytics
            'dashboard.view',
            'user_statistics.view',
            'ai_prompt.view',
            'ai.select_model',
            'ai.view_thinking',
            'ai.view_sql',
            ...self::AI_CHAT_PERMISSIONS,
            ...self::AI_TRIGGER_PERMISSIONS,
            ...self::AI_PROACTIVE_PERMISSIONS,
            ...self::AI_MUTATION_PERMISSIONS,
            ...self::AI_BUSINESS_KNOWLEDGE_PERMISSIONS,

            // User & Role Management
            'users.manage',
            'users.roles',

            // Charges & Purchases
            'charges.view',
            'charges.create',
            'charges.edit',
            'charges.delete',

            // Production
            'production.view',
            'production.create',
            'production.edit',
            'production.delete',
            'production.charge_management',

            // Quality Control
            'quality_control.view',
            'quality_control.manage',
            'quality_control.create',
            'quality_control.edit',
            'quality_control.delete',

            // Shippings / Sales
            'shippings.view',
            'shippings.create',
            'shippings.edit',
            'shippings.delete',

            // Warehouses & Storage
            'warehouses.view',
            'warehouses.create',
            'warehouses.edit',
            'warehouses.delete',
            'warehouses.storage_invoices',
            'warehouses.sejour_rates',

            // Warehouse Transfers
            'warehouse_transfers.view',
            'warehouse_transfers.create',
            'warehouse_transfers.edit',
            'warehouse_transfers.delete',

            // Inventory
            'inventory.view',
            'inventory.create',
            'inventory.edit',
            'inventory.delete',

            // Workforce / Human Resources
            'workforce.view',
            'workforce.manage',
            'workforce.create',
            'workforce.edit',
            'workforce.delete',
            'workforce.corporals',
            'workforce.teams',
            'workforce.sections',
            'workforce.fortnight',
            'workforce.absence',
            'workforce.statistics',

            // Supplier Invoices & Payments
            'supplier_invoices.view',
            'supplier_invoices.manage',
            'supplier_invoices.create',
            'supplier_invoices.edit',
            'supplier_invoices.delete',
            'supplier_invoices.settlement',

            // Client Invoices & Payments
            'client_invoices.view',
            'client_invoices.manage',
            'client_invoices.create',
            'client_invoices.edit',
            'client_invoices.delete',
            'client_invoices.settlement',

            // Accounting
            'accounting.chef',
            ...self::ACCOUNTING_FEC_PERMISSIONS,

            // Order Transfers
            'order_transfers.view',
            'order_transfers.create',
            'order_transfers.edit',
            'order_transfers.delete',

            // Spare Parts Storekeeper (Magasin Pièces de Rechange)
            'spare_parts.view',
            'spare_parts.create',
            'spare_parts.edit',
            'spare_parts.delete',
            'spare_parts.stock_in',
            'spare_parts.stock_out',

            // Settings & Master Parameters
            'settings.manage',
            'settings.warehouses',
            'settings.fish',
            'settings.charges',
            'settings.shippings',
            'settings.production',
            'settings.quality',
            'settings.inventory_categories',
            'settings.transfer_categories',
            'settings.guano',
            'settings.packages',
            'settings.banks',
            'settings.company',
            'settings.fortnight',
            'settings.charts',
            'settings.static_charges',
            'settings.cost_configuration',
        ];
    }

    /**
     * Permission keys grouped by module for UI display.
     */
    public static function permissionGroups(): array
    {
        return [
            'dashboard' => ['dashboard.view'],
            'user_statistics' => ['user_statistics.view'],
            'ai_prompt' => ['ai_prompt.view', 'ai.select_model', 'ai.view_thinking', 'ai.view_sql'],
            'ai_chat' => self::AI_CHAT_PERMISSIONS,
            'ai_triggers' => self::AI_TRIGGER_PERMISSIONS,
            'ai_proactive' => self::AI_PROACTIVE_PERMISSIONS,
            'ai_mutations' => self::AI_MUTATION_PERMISSIONS,
            'ai_business_knowledge' => self::AI_BUSINESS_KNOWLEDGE_PERMISSIONS,
            'user_management' => ['users.manage', 'users.roles'],
            'charges' => [
                'charges.view',
                'charges.create',
                'charges.edit',
                'charges.delete',
            ],
            'production' => [
                'production.view',
                'production.create',
                'production.edit',
                'production.delete',
                'production.charge_management',
            ],
            'quality_control' => [
                'quality_control.manage',
                'quality_control.view',
                'quality_control.create',
                'quality_control.edit',
                'quality_control.delete',
            ],
            'shippings' => [
                'shippings.view',
                'shippings.create',
                'shippings.edit',
                'shippings.delete',
            ],
            'warehouses' => [
                'warehouses.view',
                'warehouses.create',
                'warehouses.edit',
                'warehouses.delete',
                'warehouses.storage_invoices',
                'warehouses.sejour_rates',
            ],
            'warehouse_transfers' => [
                'warehouse_transfers.view',
                'warehouse_transfers.create',
                'warehouse_transfers.edit',
                'warehouse_transfers.delete',
            ],
            'inventory' => [
                'inventory.view',
                'inventory.create',
                'inventory.edit',
                'inventory.delete',
            ],
            'workforce' => [
                'workforce.manage',
                'workforce.view',
                'workforce.create',
                'workforce.edit',
                'workforce.delete',
                'workforce.corporals',
                'workforce.teams',
                'workforce.sections',
                'workforce.fortnight',
                'workforce.absence',
                'workforce.statistics',
            ],
            'supplier_invoices' => [
                'supplier_invoices.manage',
                'supplier_invoices.view',
                'supplier_invoices.create',
                'supplier_invoices.edit',
                'supplier_invoices.delete',
                'supplier_invoices.settlement',
            ],
            'client_invoices' => [
                'client_invoices.manage',
                'client_invoices.view',
                'client_invoices.create',
                'client_invoices.edit',
                'client_invoices.delete',
                'client_invoices.settlement',
            ],
            'accounting' => [
                'accounting.chef',
                ...self::ACCOUNTING_FEC_PERMISSIONS,
            ],
            'order_transfers' => [
                'order_transfers.view',
                'order_transfers.create',
                'order_transfers.edit',
                'order_transfers.delete',
            ],
            'spare_parts' => [
                'spare_parts.view',
                'spare_parts.create',
                'spare_parts.edit',
                'spare_parts.delete',
                'spare_parts.stock_in',
                'spare_parts.stock_out',
            ],
            'settings' => [
                'settings.manage',
                'settings.warehouses',
                'settings.fish',
                'settings.charges',
                'settings.shippings',
                'settings.production',
                'settings.quality',
                'settings.inventory_categories',
                'settings.transfer_categories',
                'settings.guano',
                'settings.packages',
                'settings.banks',
                'settings.company',
                'settings.fortnight',
                'settings.charts',
                'settings.static_charges',
                'settings.cost_configuration',
            ],
        ];
    }

    function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
