<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveRun;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\Fishery;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FiscalYearClosing;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\Role;
use App\Models\Ship;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Tools\ProposeProductionMutationTool;
use App\Services\Production\ProductionDomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
    Carbon::setTestNow();
    app()->detectEnvironment(static fn (): string => 'testing');
});

/**
 * Create a test user with an isolated role and explicit permissions.
 *
 * @param array<int, string> $permissions
 */
function ppRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    bool $uniqueSuffix = true
): User {
    $name = $uniqueSuffix ? ($roleName . ' ' . Str::random(6)) : $roleName;

    $role = Role::create([
        'name' => $name,
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * Full opt-in permissions for Production pilot operator.
 *
 * @return array<int, string>
 */
function ppFullOperatorPermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
        'production.view',
        'production.create',
        'production.edit',
        'production.delete',
        'warehouses.view',
    ];
}

/**
 * Seed realistic Production ERP dependencies (categories, fish/guano types, warehouses,
 * supplier, client, fishery/ship/origin, secondary packaging config + components).
 *
 * @return array<string, mixed>
 */
function ppSeedDependencies(): array
{
    $productionCategory = ProductionCategory::create([
        'name' => 'Congélation Tunnel ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_production_tracking_number' => true,
        'enable_production_type' => true,
        'enable_fishery_id' => true,
        'enable_ship_id' => true,
        'enable_origin_id' => true,
        'enable_suppliers' => true,
        'enable_clients' => true,
        'enable_detail_package' => true,
    ]);

    $detailCategory = DetailProductionCategory::create([
        'name_fr' => 'Produit Fini Congelé',
        'name_en' => 'Frozen Finished Product',
        'name_es' => 'Producto Congelado',
        'production_category_id' => $productionCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'allow_secondary_packaging' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $chargeCategory = ChargeCategory::create([
        'name' => 'Réception Marée Fraîche ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_suppliers' => true,
    ]);

    $detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'Poisson Frais',
        'name_en' => 'Fresh Fish',
        'name_es' => 'Pescado Fresco',
        'charge_category_id' => $chargeCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_warehouse' => false,
        'include_in_invoice' => true,
    ]);

    $supplier = Supplier::create([
        'name' => 'Armement Dakhla ' . Str::random(5),
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $client = Client::create([
        'name' => 'Client Export Atlantic ' . Str::random(5),
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $fishery = Fishery::create([
        'name' => 'Port Dakhla ' . Str::random(4),
        'name_fr' => 'Port Dakhla',
        'name_en' => 'Dakhla Port',
        'name_es' => 'Puerto Dakhla',
    ]);

    $ship = Ship::create([
        'name' => 'Navire Atlantique ' . Str::random(4),
        'imo_number' => 'IMO-' . Str::upper(Str::random(6)),
    ]);

    $origin = Origin::create([
        'name' => 'Zone FAO 34 ' . Str::random(4),
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Production ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'allow_production_effect' => true,
    ]);

    $packagingWarehouse = Warehouse::create([
        'name' => 'Magasin Emballage Production ' . Str::random(4),
        'warehouse_type' => 'PackageType',
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'is_carton_source' => true,
        'allow_production_effect' => true,
    ]);

    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Pièces ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS,
    ]);

    $fishFamily = FishFamily::create([
        'name_fr' => 'Pélagique ' . Str::random(4),
        'name_en' => 'Pelagic',
        'name_es' => 'Pelágico',
    ]);

    $freshFishType = FishType::create([
        'name_fr' => 'Sardine Fraîche ' . Str::random(4),
        'name_en' => 'Fresh Sardine ' . Str::random(4),
        'name_es' => 'Sardina Fresca ' . Str::random(4),
        'name_in_invoice' => 'SARDINE FRESH ' . Str::random(4),
        'type' => 'fresh',
        'fish_family_id' => $fishFamily->id,
    ]);

    $frozenFishType = FishType::create([
        'name_fr' => 'Sardine Congelée ' . Str::random(4),
        'name_en' => 'Frozen Sardine ' . Str::random(4),
        'name_es' => 'Sardina Congelada ' . Str::random(4),
        'name_in_invoice' => 'SARDINE FROZEN ' . Str::random(4),
        'type' => 'frozen',
        'fish_family_id' => $fishFamily->id,
    ]);

    $guanoType = GuanoType::create([
        'name_fr' => 'Farine Poisson ' . Str::random(4),
        'name_en' => 'Fish Meal ' . Str::random(4),
        'name_es' => 'Harina Pescado ' . Str::random(4),
        'name_in_invoice' => 'GUANO MEAL ' . Str::random(4),
    ]);

    $packageType = PackageType::create([
        'name_fr' => 'Carton 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
    ]);

    $componentPackageType = PackageType::create([
        'name_fr' => 'Sac Polyéthylène Intérieur',
        'name_en' => 'Inner Liner Bag',
        'name_es' => 'Bolsa Interior',
        'size' => 1,
    ]);

    // Seed explicit PackageType stock_in balance in Packaging Warehouse for DetailProductionPackage stock-out & pricing
    $componentPackageBalance = WarehouseBalance::create([
        'warehouse_id' => $packagingWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $componentPackageType->id,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 1000,
        'package_type_id' => $componentPackageType->id,
        'unit_price' => 2.5,
        'total_price' => 2500.0,
        'is_finished' => false,
    ]);

    return compact(
        'productionCategory',
        'detailCategory',
        'chargeCategory',
        'detailChargeCategory',
        'supplier',
        'client',
        'fishery',
        'ship',
        'origin',
        'companyWarehouse',
        'packagingWarehouse',
        'spareWarehouse',
        'fishFamily',
        'freshFishType',
        'frozenFishType',
        'guanoType',
        'packageType',
        'componentPackageType',
        'componentPackageBalance'
    );
}

/**
 * Build a valid create_draft_production payload using seeded dependencies.
 *
 * @param array<string, mixed> $deps
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function ppValidProductionPayload(array $deps, array $overrides = []): array
{
    $base = [
        'date' => now()->toDateString(),
        'production_category_id' => $deps['productionCategory']->id,
        'supplier_id' => $deps['supplier']->id,
        'client_id' => $deps['client']->id,
        'production_type' => 'standard',
        'reception_tracking_number' => ['REC-' . Str::upper(Str::random(6))],
        'tracking_onp_numbers' => ['ONP-' . Str::upper(Str::random(6))],
        'production_tracking_number' => ['PROD-' . Str::upper(Str::random(6))],
        'currency' => 'MAD',
        'details' => [
            [
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 100.0,
                'unit_price' => 25.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 5,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ];

    foreach (['reception_tracking_number', 'tracking_onp_numbers', 'production_tracking_number', 'details', 'package_details'] as $replaceKey) {
        if (array_key_exists($replaceKey, $overrides)) {
            $base[$replaceKey] = $overrides[$replaceKey];
            unset($overrides[$replaceKey]);
        }
    }

    return array_replace_recursive($base, $overrides);
}

/**
 * Stage, confirm, and optionally execute a Production proposal via HTTP endpoints.
 *
 * @param array<string, mixed> $proposeBody
 * @return array{
 *   propose: \Illuminate\Testing\TestResponse,
 *   confirm: \Illuminate\Testing\TestResponse,
 *   execute: ?\Illuminate\Testing\TestResponse,
 *   proposal: AiMutationProposal
 * }
 */
function ppProposeConfirmExecute(
    $testCase,
    array $proposeBody,
    bool $execute = true,
    bool $async = false
): array {
    if (auth()->id()) {
        RateLimiter::clear('ai_att_up:' . auth()->id());
    }

    $proposeRes = $testCase->postJson('/api/ai/mutations/production/proposals', $proposeBody);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $requiresChallenge = (bool) $proposeRes->json('proposal.requires_challenge');
    $challengePhrase = $proposeRes->json('proposal.challenge_phrase');

    $confirmBody = [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Verified Production draft operation',
    ];
    if ($requiresChallenge) {
        $confirmBody['challenge_phrase'] = $challengePhrase;
    }

    $confirmRes = $testCase->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", $confirmBody);
    $confirmRes->assertStatus(200);

    $executeRes = null;
    if ($execute) {
        $executeRes = $testCase->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
            'proposal_hash' => $hash,
            'async' => $async,
        ]);
    }

    $proposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();

    return [
        'propose' => $proposeRes,
        'confirm' => $confirmRes,
        'execute' => $executeRes,
        'proposal' => $proposal,
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Defaults, Kill Switches & Production Env Block
// ─────────────────────────────────────────────────────────────────────────────

it('1. enforces default disabled kill switches and blocks Production execution when execution_allowed=false or in production environment', function () {
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.allowed_modules'))->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash']);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdKillSwitchOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1a. enabled=false -> POST /api/ai/mutations/production/proposals returns 423 with 0 DB writes
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ])
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'kill_switch_blocked',
        ]);

    expect(Production::count())->toBe(0)
        ->and(DetailProduction::count())->toBe(0)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(0)
        ->and(AiMutationProposal::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->where('module_key', 'production')->exists())->toBeTrue();

    // 1b. enabled=true, execution_allowed=false -> staging (201) + confirm (200) work, execute returns 423 execution_disabled
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', false);

    $stagedDisabled = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ], execute: true);

    $stagedDisabled['execute']
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'execution_disabled',
            'executed' => false,
        ]);

    expect(Production::count())->toBe(0)
        ->and(DetailProduction::count())->toBe(0)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $stagedDisabled['proposal']->uuid)->exists())->toBeTrue();

    // 1c. Simulated 'production' env even when enabled=true AND execution_allowed=true -> execute returns 423 execution_disabled
    config()->set('ai_mutations.execution_allowed', true);
    $prodProposal = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ], execute: false);

    $origEnv = app()->environment();
    try {
        app()->detectEnvironment(static fn (): string => 'production');

        expect(app(AiMutationPermissionGuard::class)->isExecutionGloballyAllowed())->toBeFalse();

        $this->getJson('/api/ai/mutations/status')
            ->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'enabled' => true,
                'stage' => '5a_data_entry_enabled',
                'execution_allowed' => false,
                'allowed_modules' => ['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'],
            ]);

        $this->postJson("/api/ai/mutations/proposals/{$prodProposal['proposal']->uuid}/execute", [
            'proposal_hash' => $prodProposal['proposal']->proposal_hash,
        ])
            ->assertStatus(423)
            ->assertJson([
                'ok' => false,
                'status' => 423,
                'code' => 'execution_disabled',
                'executed' => false,
            ]);

        expect(Production::count())->toBe(0)
            ->and(DetailProduction::count())->toBe(0)
            ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(0);
    } finally {
        app()->detectEnvironment(static fn (): string => $origEnv);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Explicit Opt-In RBAC, Mid-Flight Revocation & Per-Tool Exposure
// ─────────────────────────────────────────────────────────────────────────────

it('2. enforces explicit opt-in ai.mutations.* RBAC, module permissions, mid-flight revocation, and tool exposure isolation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    /** @var ProductionDomainService $domain */
    $domain = app(ProductionDomainService::class);
    $seedActor = ppRoleUser('SeedProdOwner', ppFullOperatorPermissions());
    $existingProd = $domain->createDraftProduction(ppValidProductionPayload($deps), $seedActor)['production'];

    // 2a. Super admin WITHOUT explicit ai.mutations.propose / ai.mutations.execute is blocked (403)
    $superAdmin = ppRoleUser('Super Admin', [
        'ai_prompt.view',
        'ai.mutations.manage',
        'ai.manage',
        'production.manage',
        'production.view',
        'production.create',
        'production.edit',
        'production.delete',
    ], isSuperAdmin: true, uniqueSuffix: false);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->canExposeTools($superAdmin))->toBeFalse()
        ->and($proposalRegistry->getOpenAiToolDefinitions($superAdmin))->toBe([]);

    Sanctum::actingAs($superAdmin);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ])->assertStatus(403);

    // 2b. Operator missing production.create / production.edit / production.delete -> 403
    $noCreate = ppRoleUser('ProdNoCreate', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact',
        'production.view', 'production.edit', 'production.delete',
    ]);
    Sanctum::actingAs($noCreate);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'bulk_create_draft_productions',
        'payload' => ['items' => [ppValidProductionPayload($deps), ppValidProductionPayload($deps)]],
    ])->assertStatus(403);

    $noEdit = ppRoleUser('ProdNoEdit', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact',
        'production.view', 'production.create', 'production.delete',
    ]);
    Sanctum::actingAs($noEdit);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'update_draft_production',
        'payload' => ['production_id' => $existingProd->id, 'changes' => ['production_type' => 'intern']],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'submit_draft_production',
        'payload' => ['production_id' => $existingProd->id],
    ])->assertStatus(403);

    $noDelete = ppRoleUser('ProdNoDelete', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'ai.mutations.delete',
        'production.view', 'production.create', 'production.edit',
    ]);
    Sanctum::actingAs($noDelete);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'cancel_draft_production',
        'payload' => ['production_id' => $existingProd->id, 'reason' => 'No delete permission'],
    ])->assertStatus(403);

    // 2c. Revoking production.edit between confirm and execute blocks cleanly (403) with audit log
    $revokableEditUser = ppRoleUser('RevokableProdEdit', ppFullOperatorPermissions());
    Sanctum::actingAs($revokableEditUser);
    $editFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'update_draft_production',
        'payload' => [
            'production_id' => $existingProd->id,
            'changes' => ['production_type' => 'intern'],
        ],
    ], execute: false);

    $revokableEditUser->role->update([
        'permissions' => array_values(array_diff(ppFullOperatorPermissions(), ['production.edit'])),
    ]);

    $this->postJson("/api/ai/mutations/proposals/{$editFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $editFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'status' => 403,
            'code' => 'execution_denied',
            'executed' => false,
        ]);

    expect($existingProd->fresh()->production_type)->toBe('standard')
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $editFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2d. Revoking ai.mutations.execute between confirm and execute blocks cleanly (403) with audit log
    $revokableExecUser = ppRoleUser('RevokableProdExec', ppFullOperatorPermissions());
    Sanctum::actingAs($revokableExecUser);
    $execFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'update_draft_production',
        'payload' => [
            'production_id' => $existingProd->id,
            'changes' => ['production_type' => 'extern'],
        ],
    ], execute: false);

    $revokableExecUser->role->update([
        'permissions' => array_values(array_diff(ppFullOperatorPermissions(), ['ai.mutations.execute'])),
    ]);

    $this->postJson("/api/ai/mutations/proposals/{$execFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $execFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'status' => 403,
            'code' => 'execution_denied',
            'executed' => false,
        ]);

    expect($existingProd->fresh()->production_type)->toBe('standard')
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $execFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2e. User with ONLY production.view + ai.mutations.propose gets ONLY propose_production_mutation
    $prodViewProposer = ppRoleUser('ProdViewProposer', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'production.view',
    ]);

    $toolDefs = $proposalRegistry->getOpenAiToolDefinitions($prodViewProposer);
    $toolNames = array_map(static fn (array $d): string => (string) ($d['function']['name'] ?? ''), $toolDefs);

    expect($toolNames)->toEqualCanonicalizing(['propose_production_mutation', 'propose_data_entry_batch'])
        ->and($toolNames)->not->toContain('propose_charge_mutation')
        ->and($toolNames)->not->toContain('propose_spare_part_mutation')
        ->and($toolNames)->not->toContain('propose_shipping_mutation');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Server-Side Computations, Secondary Packaging, Equilibrium, Lot Traceability & Stock Bounds
// ─────────────────────────────────────────────────────────────────────────────

it('3a. recomputes server-side totals, SecondaryPackagingService costs, equilibrium, lot traceability via charge_id, and yield surplus elevation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdComputeOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Seed an incoming Charge with 200 kg fresh FishType + tracking/fishery/ship/origin
    $lotCharge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $deps['chargeCategory']->id,
        'supplier_id' => $deps['supplier']->id,
        'fishery_id' => $deps['fishery']->id,
        'ship_id' => $deps['ship']->id,
        'origin_id' => $deps['origin']->id,
        'reception_tracking_number' => ['REC-LOT-777'],
        'tracking_onp_numbers' => ['ONP-LOT-777'],
        'total_weight' => 200.0,
        'total_price' => 3000.0,
        'allow_invoice' => false,
    ]);

    DetailCharge::create([
        'charge_id' => $lotCharge->id,
        'detail_charge_category_id' => $deps['detailChargeCategory']->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $deps['freshFishType']->id,
        'weight' => 200.0,
        'unit_price' => 15.0,
        'total_price' => 3000.0,
    ]);

    // 1. Forged totals, packaging cost, equilibrium, AND omitted tracking/supplier/fishery/ship/origin inherited from charge_id
    // Frozen 120 kg @ 30 = 3600 MAD; Guano 40 kg @ 10 = 400 MAD => total_weight=160, total_price=4000, fresh=200, equilibrium=-40 (shortage)
    // Explicit user-entered package_details: 8 boxes * multiplier 4 = 32 units @ 2.5 MAD (WarehouseBalance) = 80.0 MAD
    $forgedPayload = [
        'date' => now()->toDateString(),
        'production_category_id' => $deps['productionCategory']->id,
        'charge_id' => $lotCharge->id,
        'client_id' => $deps['client']->id,
        'production_type' => 'standard',
        'production_tracking_number' => ['PROD-LOT-777'],
        'currency' => 'MAD',
        'total_price' => 1.0,
        'total_weight' => 9999.0,
        'total_secondary_packaging_cost' => 999.0,
        'fresh_reception_weight' => 0.0,
        'frozen_production_weight' => 1.0,
        'guano_production_weight' => 1.0,
        'equilibrium' => 500.0,
        'equilibrium_status' => 'surplus',
        'details' => [
            [
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 120.0,
                'unit_price' => 30.0,
                'total_price' => 5.0,
                'secondary_packaging_cost' => 1.0,
                'secondary_packaging_details' => ['config_id' => 99999],
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 8,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ],
            [
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'GuanoType',
                'stockable_id' => $deps['guanoType']->id,
                'weight' => 40.0,
                'unit_price' => 10.0,
                'total_price' => 1.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
        'package_details' => [
            [
                'package_type_id' => $deps['componentPackageType']->id,
                'nbr_box' => 8,
                'multiplier' => 4,
                'warehouse_id' => $deps['packagingWarehouse']->id,
            ],
        ],
    ];

    $flow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => $forgedPayload,
    ]);

    $propSummary = $flow['propose']->json('proposal.preview_summary.production_summary');
    $warnings = (array) $flow['propose']->json('proposal.preview_summary.warnings');
    $stockImpact = collect((array) $flow['propose']->json('proposal.preview_summary.stock_impact'));

    expect($propSummary['client_totals_overridden'] ?? false)->toBeTrue()
        ->and($warnings)->not->toBeEmpty()
        ->and((float) $propSummary['total_weight_kg'])->toBe(160.0)
        ->and((float) $propSummary['total_price_mad'])->toBe(4000.0)
        ->and((float) $propSummary['total_secondary_packaging_cost_mad'])->toBe(80.0)
        ->and((float) $propSummary['fresh_reception_weight_kg'])->toBe(200.0)
        ->and((float) $propSummary['frozen_production_weight_kg'])->toBe(120.0)
        ->and((float) $propSummary['guano_production_weight_kg'])->toBe(40.0)
        ->and((float) $propSummary['equilibrium_kg'])->toBe(-40.0)
        ->and($propSummary['equilibrium_status'])->toBe('shortage')
        ->and($stockImpact->firstWhere('kind', 'manual_packaging_stock_out'))->not->toBeNull()
        ->and($stockImpact->firstWhere('kind', 'secondary_packaging_stock_out'))->toBeNull();

    $flow['execute']->assertStatus(200);
    $production = Production::with(['detailProductions', 'detailProductionPackages'])->findOrFail((int) $flow['execute']->json('execution_result.production_id'));

    expect((float) $production->total_weight)->toBe(160.0)
        ->and((float) $production->total_price)->toBe(4000.0)
        ->and((float) $production->total_secondary_packaging_cost)->toBe(80.0)
        ->and((float) $production->total_packaging_consumed)->toBe(32.0)
        ->and($production->detailProductionPackages)->toHaveCount(1)
        ->and((float) $production->fresh_reception_weight)->toBe(200.0)
        ->and((float) $production->frozen_production_weight)->toBe(120.0)
        ->and((float) $production->guano_production_weight)->toBe(40.0)
        ->and((float) $production->equilibrium)->toBe(-40.0)
        ->and($production->equilibrium_status)->toBe('shortage')
        ->and((bool) $production->allow_invoice)->toBeFalse()
        ->and((int) $production->charge_id)->toBe($lotCharge->id)
        ->and((int) $production->supplier_id)->toBe($deps['supplier']->id)
        ->and((int) $production->fishery_id)->toBe($deps['fishery']->id)
        ->and((int) $production->ship_id)->toBe($deps['ship']->id)
        ->and((int) $production->origin_id)->toBe($deps['origin']->id)
        ->and($production->reception_tracking_number)->toBe(['REC-LOT-777'])
        ->and($production->tracking_onp_numbers)->toBe(['ONP-LOT-777']);

    $frozenLine = $production->detailProductions->firstWhere('stockable_type', 'FishType');
    expect((float) $frozenLine->total_price)->toBe(3600.0)
        ->and((float) $frozenLine->secondary_packaging_cost)->toBe(0.0)
        ->and($frozenLine->secondary_packaging_details)->toBeNull();

    // 2. Duplicate charge_id (1-to-1) rejected (422)
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'charge_id' => $lotCharge->id,
        ]),
    ])->assertStatus(422);

    // 3. Yield surplus > 115% (120 kg output / 100 kg fresh = 120%) -> surplus equilibrium + RISK_HIGH + warning
    $surplusCharge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $deps['chargeCategory']->id,
        'supplier_id' => $deps['supplier']->id,
        'reception_tracking_number' => ['REC-YIELD-100'],
        'tracking_onp_numbers' => ['ONP-YIELD-100'],
        'total_weight' => 100.0,
        'total_price' => 1500.0,
        'allow_invoice' => false,
    ]);
    DetailCharge::create([
        'charge_id' => $surplusCharge->id,
        'detail_charge_category_id' => $deps['detailChargeCategory']->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $deps['freshFishType']->id,
        'weight' => 100.0,
        'unit_price' => 15.0,
        'total_price' => 1500.0,
    ]);

    $surplusRes = $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'charge_id' => $surplusCharge->id,
            'reception_tracking_number' => ['REC-YIELD-100'],
            'tracking_onp_numbers' => ['ONP-YIELD-100'],
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 120.0,
                'unit_price' => 20.0, // 2400 MAD < 10000 MAD, so high-risk comes purely from >115% yield
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ])->assertStatus(201);

    expect($surplusRes->json('proposal.risk_level'))->toBe(AiMutationProposal::RISK_HIGH)
        ->and($surplusRes->json('proposal.requires_challenge'))->toBeTrue()
        ->and((float) $surplusRes->json('proposal.preview_summary.production_summary.equilibrium_kg'))->toBe(20.0)
        ->and($surplusRes->json('proposal.preview_summary.production_summary.equilibrium_status'))->toBe('surplus')
        ->and((float) $surplusRes->json('proposal.preview_summary.production_summary.yield_percent'))->toBe(120.0)
        ->and(implode(' ', (array) $surplusRes->json('proposal.preview_summary.warnings')))->toContain('115%');

    // 4. Balanced equilibrium (fresh 100 == frozen 100 -> equilibrium=0, balanced)
    $balancedCharge = Charge::create([
        'date' => now()->toDateString(),
        'charge_category_id' => $deps['chargeCategory']->id,
        'supplier_id' => $deps['supplier']->id,
        'reception_tracking_number' => ['REC-BAL-100'],
        'tracking_onp_numbers' => ['ONP-BAL-100'],
        'total_weight' => 100.0,
        'total_price' => 1500.0,
        'allow_invoice' => false,
    ]);
    DetailCharge::create([
        'charge_id' => $balancedCharge->id,
        'detail_charge_category_id' => $deps['detailChargeCategory']->id,
        'stockable_type' => FishType::class,
        'stockable_id' => $deps['freshFishType']->id,
        'weight' => 100.0,
        'unit_price' => 15.0,
        'total_price' => 1500.0,
    ]);

    $balancedRes = $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'charge_id' => $balancedCharge->id,
            'reception_tracking_number' => ['REC-BAL-100'],
            'tracking_onp_numbers' => ['ONP-BAL-100'],
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 100.0,
                'unit_price' => 20.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ])->assertStatus(201);

    expect((float) $balancedRes->json('proposal.preview_summary.production_summary.equilibrium_kg'))->toBe(0.0)
        ->and($balancedRes->json('proposal.preview_summary.production_summary.equilibrium_status'))->toBe('balanced');
});

it('3b. rejects non-MAD currency, prohibited keys, production bounds, spare_parts warehouse, and insufficient stock_out weight', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdBoundsValidator', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Non-MAD currency -> 422
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, ['currency' => 'USD']),
    ])->assertStatus(422);

    // 2. Prohibited keys & allow_invoice -> 422
    foreach ([
        'supplier_invoice_id' => 1,
        'client_invoice_id' => 2,
        'invoice_id' => 3,
        'payment_id' => 4,
        'ledger_entry' => ['debit' => 100],
        'hard_delete' => true,
        'force_delete' => true,
        'raw_sql' => 'DELETE FROM productions',
        'allow_invoice' => true,
    ] as $key => $val) {
        $this->postJson('/api/ai/mutations/production/proposals', [
            'action_name' => 'create_draft_production',
            'payload' => array_merge(ppValidProductionPayload($deps), [$key => $val]),
        ])->assertStatus(422);
    }

    // 3. Operational & financial bounds
    // max_unit_price_mad
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'weight' => 10,
                'unit_price' => 150000, // > 100,000
            ]],
        ]),
    ])->assertStatus(422);

    // max_weight_kg
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'weight' => 600000, // > 500,000
                'unit_price' => 5,
            ]],
        ]),
    ])->assertStatus(422);

    // max_boxes
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'weight' => 100,
                'unit_price' => 20,
                'nbr_box' => 60000, // > 50,000
            ]],
        ]),
    ])->assertStatus(422);

    // max_single_production_mad (100 * 60000 = 6,000,000 > 5,000,000)
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'weight' => 100,
                'unit_price' => 60000,
            ]],
        ]),
    ])->assertStatus(422);

    // max_line_items
    config()->set('ai_mutations.production.max_line_items', 2);
    $threeLines = [];
    for ($i = 0; $i < 3; $i++) {
        $threeLines[] = [
            'detail_production_category_id' => $deps['detailCategory']->id,
            'weight' => 10,
            'unit_price' => 20,
        ];
    }
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, ['details' => $threeLines]),
    ])->assertStatus(422);
    config()->set('ai_mutations.production.max_line_items', 50);

    // Future date -> 422
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'date' => now()->addDay()->toDateString(),
        ]),
    ])->assertStatus(422);

    // 4. Rejects spare_parts warehouse -> 422
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 50,
                'unit_price' => 20,
                'warehouse_id' => $deps['spareWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ])->assertStatus(422);

    // 5. Rejects insufficient stock_out weight -> 422
    $lotNo = 'LOT-OUT-' . Str::upper(Str::random(5));
    WarehouseBalance::create([
        'warehouse_id' => $deps['companyWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $deps['freshFishType']->id,
        'reception_tracking_number' => $lotNo,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 50.0,
        'remaining_weight' => 50.0,
        'unit_price' => 15.0,
        'total_price' => 750.0,
        'is_finished' => false,
    ]);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'reception_tracking_number' => [$lotNo],
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['freshFishType']->id,
                'weight' => 75.0, // > 50.0 available
                'unit_price' => 15.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
            ]],
        ]),
    ])->assertStatus(422);

    expect(Production::count())->toBe(0);
});

it('3c. enforces supplier & client PlafondService (block vs warn+RISK_HIGH), FiscalYearClosing & ClientFiscalYearClosing locks, and duplicate tracking detection', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdPlafondFiscalDupOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1a. Supplier Plafond: block_on_plafond=true -> 422; block_on_plafond=false -> warns + RISK_HIGH
    $deps['supplier']->update([
        'enable_plafond' => true,
        'plafond_amount' => 10000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => true,
    ]);

    $overPlafondPayload = ppValidProductionPayload($deps, [
        'details' => [[
            'detail_production_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['frozenFishType']->id,
            'weight' => 400.0,
            'unit_price' => 30.0, // 12,000 MAD >= 10,000 plafond
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => $overPlafondPayload,
    ])->assertStatus(422);

    $deps['supplier']->update(['block_on_plafond' => false]);
    $supWarnRes = $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => $overPlafondPayload,
    ])->assertStatus(201);

    expect($supWarnRes->json('proposal.risk_level'))->toBe(AiMutationProposal::RISK_HIGH)
        ->and($supWarnRes->json('proposal.requires_challenge'))->toBeTrue()
        ->and($supWarnRes->json('proposal.preview_summary.production_summary.supplier_plafond.is_reached'))->toBeTrue()
        ->and($supWarnRes->json('proposal.preview_summary.production_summary.supplier_plafond.is_blocked'))->toBeFalse()
        ->and(implode(' ', (array) $supWarnRes->json('proposal.preview_summary.warnings')))->toContain('plafond');

    $deps['supplier']->update(['enable_plafond' => false]);

    // 1b. Client Plafond: block_on_plafond=true -> 422; block_on_plafond=false -> warns + RISK_HIGH
    $deps['client']->update([
        'enable_plafond' => true,
        'plafond_amount' => 8000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => true,
    ]);

    $clientOverPayload = ppValidProductionPayload($deps, [
        'details' => [[
            'detail_production_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['frozenFishType']->id,
            'weight' => 300.0,
            'unit_price' => 30.0, // 9,000 MAD >= 8,000 client plafond
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => $clientOverPayload,
    ])->assertStatus(422);

    $deps['client']->update(['block_on_plafond' => false]);
    $cliWarnRes = $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => $clientOverPayload,
    ])->assertStatus(201);

    expect($cliWarnRes->json('proposal.risk_level'))->toBe(AiMutationProposal::RISK_HIGH)
        ->and($cliWarnRes->json('proposal.requires_challenge'))->toBeTrue()
        ->and($cliWarnRes->json('proposal.preview_summary.production_summary.client_plafond.is_reached'))->toBeTrue()
        ->and($cliWarnRes->json('proposal.preview_summary.production_summary.client_plafond.is_blocked'))->toBeFalse();

    $deps['client']->update(['enable_plafond' => false]);

    // 2. Duplicate tracking detection (production_tracking_number, reception_tracking_number, tracking_onp_numbers)
    $seeded = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'production_tracking_number' => ['PROD-UNIQ-100'],
            'reception_tracking_number' => ['REC-UNIQ-100'],
            'tracking_onp_numbers' => ['ONP-UNIQ-100'],
        ]),
    ]);
    $seeded['execute']->assertStatus(200);
    $existingProdId = (int) $seeded['execute']->json('execution_result.production_id');

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'production_tracking_number' => ['PROD-UNIQ-100'],
        ]),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'reception_tracking_number' => ['REC-UNIQ-100'],
        ]),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'tracking_onp_numbers' => ['ONP-UNIQ-100'],
        ]),
    ])->assertStatus(422);

    // 3a. Closed FiscalYearClosing lock (422) on create, update, submit, cancel
    $supplierClosing = FiscalYearClosing::create([
        'year' => (int) now()->year,
        'closing_date' => now()->toDateString(),
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'update_draft_production',
        'payload' => ['production_id' => $existingProdId, 'changes' => ['production_type' => 'intern']],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'submit_draft_production',
        'payload' => ['production_id' => $existingProdId],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'cancel_draft_production',
        'payload' => ['production_id' => $existingProdId, 'reason' => 'Closed supplier year'],
    ])->assertStatus(422);

    // Reopen supplier fiscal year, close ClientFiscalYearClosing -> still blocks 422!
    $supplierClosing->update(['is_closed' => false]);
    ClientFiscalYearClosing::create([
        'year' => (int) now()->year,
        'closing_date' => now()->toDateString(),
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'update_draft_production',
        'payload' => ['production_id' => $existingProdId, 'changes' => ['production_type' => 'intern']],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'submit_draft_production',
        'payload' => ['production_id' => $existingProdId],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'cancel_draft_production',
        'payload' => ['production_id' => $existingProdId, 'reason' => 'Closed client year'],
    ])->assertStatus(422);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Full Production Lifecycle & Reversal (Primary + Secondary Packaging Warehouse Ops)
// ─────────────────────────────────────────────────────────────────────────────

it('4. executes full Production lifecycle (create -> update -> submit -> cancel) with primary & secondary FIFO warehouse reversal, invoice/QC locks, and prohibited ops block', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdLifecycleOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    $pkgBalance = $deps['componentPackageBalance'];

    // 4a. create_draft_production -> allow_invoice=false, supplier_invoice_id=null, client_invoice_id=null,
    //     primary WarehouseBalance (stock_in) + explicit DetailProductionPackage FIFO WarehouseBalanceOperation (5 boxes * 2 = 10 units @ 2.5 = 25.0 MAD)
    $createFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 100.0,
                'unit_price' => 20.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 5,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
            'package_details' => [[
                'package_type_id' => $deps['componentPackageType']->id,
                'nbr_box' => 5,
                'multiplier' => 2,
                'warehouse_id' => $deps['packagingWarehouse']->id,
            ]],
        ]),
    ]);
    $createFlow['execute']->assertStatus(200);
    $prodId = (int) $createFlow['execute']->json('execution_result.production_id');
    $prod = Production::with(['detailProductions', 'detailProductionPackages'])->findOrFail($prodId);
    $oldDetailId = (int) $prod->detailProductions->firstOrFail()->id;
    $oldPkgId = (int) $prod->detailProductionPackages->firstOrFail()->id;

    expect((bool) $prod->allow_invoice)->toBeFalse()
        ->and($prod->supplier_invoice_id)->toBeNull()
        ->and($prod->client_invoice_id)->toBeNull()
        ->and((float) $prod->total_price)->toBe(2000.0)
        ->and((float) $prod->total_packaging_consumed)->toBe(10.0)
        ->and((float) $prod->total_secondary_packaging_cost)->toBe(25.0)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $oldDetailId)->count())->toBe(1)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailProductionPackage')->where('source_id', $oldPkgId)->sum('package_count'))->toBe(10.0);

    // 4b. update_draft_production -> reverses old primary + DetailProductionPackage ops, replaces details & packages, re-applies new ops (8 boxes * 2 = 16 units @ 2.5 = 40.0 MAD), allow_invoice stays false
    $updateFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'update_draft_production',
        'payload' => [
            'production_id' => $prodId,
            'changes' => [
                'production_type' => 'intern',
                'details' => [[
                    'detail_production_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'FishType',
                    'stockable_id' => $deps['frozenFishType']->id,
                    'weight' => 150.0,
                    'unit_price' => 22.0,
                    'package_type_id' => $deps['packageType']->id,
                    'nbr_box' => 8,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_in',
                ]],
                'package_details' => [[
                    'package_type_id' => $deps['componentPackageType']->id,
                    'nbr_box' => 8,
                    'multiplier' => 2,
                    'warehouse_id' => $deps['packagingWarehouse']->id,
                ]],
            ],
        ],
    ]);
    $updateFlow['execute']->assertStatus(200);

    $prod = $prod->fresh(['detailProductions', 'detailProductionPackages']);
    $newDetailId = (int) $prod->detailProductions->firstOrFail()->id;
    $newPkgId = (int) $prod->detailProductionPackages->firstOrFail()->id;
    expect($newDetailId)->not->toBe($oldDetailId)
        ->and($newPkgId)->not->toBe($oldPkgId)
        ->and((bool) $prod->allow_invoice)->toBeFalse()
        ->and($prod->production_type)->toBe('intern')
        ->and((float) $prod->total_weight)->toBe(150.0)
        ->and((float) $prod->total_price)->toBe(3300.0)
        ->and((float) $prod->total_packaging_consumed)->toBe(16.0)
        ->and((float) $prod->total_secondary_packaging_cost)->toBe(40.0)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $oldDetailId)->count())->toBe(0)
        ->and(WarehouseBalanceOperation::where('source_type', 'DetailProductionPackage')->where('source_id', $oldPkgId)->count())->toBe(0)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $newDetailId)->count())->toBe(1)
        ->and((float) WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $newDetailId)->firstOrFail()->total_weight)->toBe(150.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailProductionPackage')->where('source_id', $newPkgId)->sum('package_count'))->toBe(16.0);

    // 4c. submit_draft_production -> requires ai.mutations.high_impact + typed CONFIRM-XXXXXX, flips allow_invoice=true with 0 invoices/payments created
    $noHighImpact = ppRoleUser('NoHighImpactProdSubmit', array_values(array_diff(ppFullOperatorPermissions(), ['ai.mutations.high_impact'])));
    Sanctum::actingAs($noHighImpact);
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'submit_draft_production',
        'payload' => ['production_id' => $prodId],
    ])->assertStatus(403);

    Sanctum::actingAs($user);
    $submitFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'submit_draft_production',
        'payload' => ['production_id' => $prodId, 'notes' => 'Prêt pour facturation manuelle'],
    ]);
    expect($submitFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $submitFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $submitFlow['execute']->assertStatus(200);

    expect((bool) $prod->fresh()->allow_invoice)->toBeTrue()
        ->and($prod->fresh()->supplier_invoice_id)->toBeNull()
        ->and($prod->fresh()->client_invoice_id)->toBeNull()
        ->and(SupplierInvoice::count())->toBe(0)
        ->and(ClientInvoice::count())->toBe(0)
        ->and(SupplierPayment::count())->toBe(0)
        ->and(ClientPayment::count())->toBe(0);

    // 4d. cancel_draft_production -> requires ai.mutations.delete + ai.mutations.high_impact + typed challenge;
    //     soft-deletes & reverses BOTH primary WarehouseBalance AND DetailProductionPackage WarehouseBalanceOperation cleanly
    $toCancelFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'details' => [[
                'detail_production_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 80.0,
                'unit_price' => 25.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 4,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
            'package_details' => [[
                'package_type_id' => $deps['componentPackageType']->id,
                'nbr_box' => 4,
                'multiplier' => 2,
                'warehouse_id' => $deps['packagingWarehouse']->id,
            ]],
        ]),
    ]);
    $cancelProdId = (int) $toCancelFlow['execute']->json('execution_result.production_id');
    $cancelDetailId = (int) DetailProduction::where('production_id', $cancelProdId)->firstOrFail()->id;
    $cancelPkgId = (int) DetailProductionPackage::where('production_id', $cancelProdId)->firstOrFail()->id;

    expect(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $cancelDetailId)->count())->toBe(1)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailProductionPackage')->where('source_id', $cancelPkgId)->sum('package_count'))->toBe(8.0);

    $cancelFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'cancel_draft_production',
        'payload' => ['production_id' => $cancelProdId, 'reason' => 'Lot annulé'],
    ]);
    expect($cancelFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $cancelFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $cancelFlow['execute']->assertStatus(200);

    $trashedProd = Production::withTrashed()->findOrFail($cancelProdId);
    expect(Production::find($cancelProdId))->toBeNull()
        ->and($trashedProd->deleted_at)->not->toBeNull()
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->where('source_id', $cancelDetailId)->count())->toBe(0)
        ->and(WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailProductionPackage')->where('source_id', $cancelPkgId)->count())->toBe(0)
        ->and($pkgBalance->fresh()->is_finished)->toBeFalse();

    // 4e. Blocks update, submit, cancel on supplier-invoiced & client-invoiced productions (422)
    $supplierInvoice = SupplierInvoice::create([
        'date' => now()->toDateString(),
        'supplier_id' => $deps['supplier']->id,
        'tracking_numbers' => ['FAC-SUP-PROD-01'],
        'type_invoice' => 'local',
    ]);
    $supInvProdFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ]);
    $supInvProdId = (int) $supInvProdFlow['execute']->json('execution_result.production_id');
    Production::whereKey($supInvProdId)->update(['supplier_invoice_id' => $supplierInvoice->id]);

    foreach (['update_draft_production', 'submit_draft_production', 'cancel_draft_production'] as $lockedAction) {
        $payload = $lockedAction === 'update_draft_production'
            ? ['production_id' => $supInvProdId, 'changes' => ['production_type' => 'extern']]
            : ['production_id' => $supInvProdId];

        $this->postJson('/api/ai/mutations/production/proposals', [
            'action_name' => $lockedAction,
            'payload' => $payload,
        ])->assertStatus(422);
    }

    $clientInvoice = ClientInvoice::create([
        'date' => now()->toDateString(),
        'client_id' => $deps['client']->id,
        'tracking_numbers' => ['FAC-CLI-PROD-01'],
        'type_invoice' => 'export',
    ]);
    $cliInvProdFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ]);
    $cliInvProdId = (int) $cliInvProdFlow['execute']->json('execution_result.production_id');
    Production::whereKey($cliInvProdId)->update(['client_invoice_id' => $clientInvoice->id]);

    foreach (['update_draft_production', 'submit_draft_production', 'cancel_draft_production'] as $lockedAction) {
        $payload = $lockedAction === 'update_draft_production'
            ? ['production_id' => $cliInvProdId, 'changes' => ['production_type' => 'extern']]
            : ['production_id' => $cliInvProdId];

        $this->postJson('/api/ai/mutations/production/proposals', [
            'action_name' => $lockedAction,
            'payload' => $payload,
        ])->assertStatus(422);
    }

    // 4f. Blocks update, submit, cancel on approved-QC productions (QualityControl with approval_status='approved')
    $qcProdFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ]);
    $qcProdId = (int) $qcProdFlow['execute']->json('execution_result.production_id');
    QualityControl::create([
        'production_id' => $qcProdId,
        'inspection_date' => now()->toDateString(),
        'approval_status' => 'approved',
        'approved_by' => $user->id,
        'created_by' => $user->id,
    ]);

    foreach (['update_draft_production', 'submit_draft_production', 'cancel_draft_production'] as $lockedAction) {
        $payload = $lockedAction === 'update_draft_production'
            ? ['production_id' => $qcProdId, 'changes' => ['production_type' => 'extern']]
            : ['production_id' => $qcProdId];

        $this->postJson('/api/ai/mutations/production/proposals', [
            'action_name' => $lockedAction,
            'payload' => $payload,
        ])->assertStatus(422);
    }

    // 4g. Blocks prohibited hard_delete / raw_sql / generic_eloquent
    foreach (['hard_delete', 'raw_sql', 'generic_eloquent'] as $prohibitedOp) {
        $this->postJson('/api/ai/mutations/production/proposals', [
            'action_name' => 'cancel_draft_production',
            'operation_type' => $prohibitedOp,
            'payload' => ['production_id' => $prodId],
        ])->assertStatus(422);
    }

    expect(AiMutationAuditLog::where('event_type', 'prohibited_operation_blocked')->where('module_key', 'production')->count())->toBeGreaterThanOrEqual(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Optimistic Concurrency, Idempotency, Hash Binding & Expiry
// ─────────────────────────────────────────────────────────────────────────────

it('5. enforces optimistic concurrency (409 + 0 broadcasts), idempotent replay (200), hash mismatch (409), and TTL expiry (409)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdConcurrencyOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 5a. Concurrent QC approval / update between proposal and execute -> 409 concurrency_conflict & 0 domain broadcasts
    $initial = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ]);
    $prodId = (int) $initial['execute']->json('execution_result.production_id');

    $updateFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'update_draft_production',
        'payload' => [
            'production_id' => $prodId,
            'changes' => ['production_type' => 'extern'],
        ],
    ], execute: false);

    // External concurrent change (linking approved QualityControl)
    QualityControl::create([
        'production_id' => $prodId,
        'inspection_date' => now()->toDateString(),
        'approval_status' => 'approved',
        'approved_by' => $user->id,
        'created_by' => $user->id,
    ]);

    Event::fake([ModelChanged::class]);
    $this->postJson("/api/ai/mutations/proposals/{$updateFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $updateFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJson([
            'ok' => false,
            'status' => 409,
            'code' => 'concurrency_conflict',
            'executed' => false,
        ]);

    $domainBroadcasts = Event::dispatched(ModelChanged::class)->map(static fn ($args) => $args[0])
        ->filter(static fn (ModelChanged $e): bool => in_array($e->model, ['Production', 'WarehouseBalance'], true));
    expect($domainBroadcasts)->toHaveCount(0)
        ->and($updateFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT)
        ->and(Production::findOrFail($prodId)->production_type)->toBe('standard');

    // 5b. Double POST /execute -> 200 idempotent replay without duplicate Production or WarehouseBalance rows
    $idemFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'idempotency_key' => 'pp-idem-' . Str::random(8),
        'payload' => ppValidProductionPayload($deps),
    ]);
    $idemFlow['execute']->assertStatus(200)->assertJsonPath('idempotent_replay', false);
    $prodsBeforeReplay = Production::count();
    $balancesBeforeReplay = WarehouseBalance::count();

    $this->postJson("/api/ai/mutations/proposals/{$idemFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $idemFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'executed' => true,
            'idempotent_replay' => true,
        ]);

    expect(Production::count())->toBe($prodsBeforeReplay)
        ->and(WarehouseBalance::count())->toBe($balancesBeforeReplay)
        ->and(AiMutationAuditLog::where('event_type', 'execution_idempotent_replay')->where('proposal_uuid', $idemFlow['proposal']->uuid)->exists())->toBeTrue();

    // 5c. Hash mismatch (409)
    $hashFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ], execute: false);

    $this->postJson("/api/ai/mutations/proposals/{$hashFlow['proposal']->uuid}/execute", [
        'proposal_hash' => str_repeat('f', 64),
    ])
        ->assertStatus(409)
        ->assertJson([
            'ok' => false,
            'status' => 409,
            'code' => 'hash_mismatch',
            'executed' => false,
        ]);

    // 5d. Expired proposal (409)
    Carbon::setTestNow(Carbon::parse('2026-12-17 08:00:00', 'UTC'));
    $expFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
    ], execute: false);

    Carbon::setTestNow(Carbon::parse('2026-12-17 08:11:00', 'UTC'));
    $this->postJson("/api/ai/mutations/proposals/{$expFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $expFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJson([
            'ok' => false,
            'status' => 409,
            'code' => 'execution_expired',
            'executed' => false,
        ]);
    expect($expFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Bulk bulk_create_draft_productions (Sync + Queued Chunked + All-or-Nothing Rollback)
// ─────────────────────────────────────────────────────────────────────────────

it('6a. executes sync bulk_create_draft_productions with reject vs skip duplicate policies and consolidated D13 broadcast', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdBulkSyncOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Seed an existing production to trigger DB duplicate detection
    $existing = ppProposeConfirmExecute($this, [
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps, [
            'production_tracking_number' => ['PROD-DB-DUP'],
            'reception_tracking_number' => ['REC-DB-DUP'],
            'tracking_onp_numbers' => ['ONP-DB-DUP'],
        ]),
    ]);
    $existing['execute']->assertStatus(200);

    // 1. duplicate_policy='reject' rejects DB duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'bulk_create_draft_productions',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-NEW-1']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-DB-DUP']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Production::count())->toBe(1);

    // 2. duplicate_policy='reject' rejects intra-batch duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'bulk_create_draft_productions',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-INTRA-1']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-INTRA-1']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Production::count())->toBe(1);

    // 3. duplicate_policy='skip' skips DB + intra-batch duplicates and creates remaining valid drafts with consolidated D13 broadcast
    Event::fake([ModelChanged::class]);

    $skipFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_productions',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-DB-DUP']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-KEEP-1']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-KEEP-1']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-KEEP-2']]),
            ],
        ],
    ]);

    $skipFlow['execute']
        ->assertStatus(200)
        ->assertJsonPath('execution_result.created_count', 2)
        ->assertJsonPath('execution_result.skipped_count', 2);

    expect(Production::count())->toBe(3)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(3);

    $prodBroadcasts = Event::dispatched(ModelChanged::class)->map(static fn ($args) => $args[0])
        ->filter(static fn (ModelChanged $e): bool => $e->model === 'Production');

    expect($prodBroadcasts)->toHaveCount(1)
        ->and($prodBroadcasts->first()->recordData['is_bulk_summary'] ?? false)->toBeTrue();
});

it('6b. queues bulk_create_draft_productions (> sync_bulk_threshold) on database/ai-mutations, executes atomically, and rolls back ALL items on mid-batch stock_out or plafond failure', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdBulkQueuedOp', ppFullOperatorPermissions());
    Sanctum::actingAs($user);

    Queue::fake();

    // 1. Queued bulk (3 items > threshold 2) -> 202 queued on database / ai-mutations -> executes all 3 atomically
    $queuedFlow = ppProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_productions',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-Q-1']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-Q-2']]),
                ppValidProductionPayload($deps, ['production_tracking_number' => ['PROD-Q-3']]),
            ],
        ],
    ], execute: true, async: false);

    $queuedFlow['execute']->assertStatus(202)->assertJsonPath('queued', true);
    Queue::assertPushedOn('ai-mutations', ExecuteAiMutationProposalJob::class);

    $queuedProp = $queuedFlow['proposal']->fresh();
    expect($queuedProp->status)->toBe(AiMutationProposal::STATUS_QUEUED);

    (new ExecuteAiMutationProposalJob((int) $queuedProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($queuedProp->fresh()->status)->toBe(AiMutationProposal::STATUS_EXECUTED)
        ->and(Production::count())->toBe(3)
        ->and(DetailProduction::count())->toBe(3)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(3);

    // 2. Mid-batch plafond failure in chunk 2 after chunk 1 writes items 1 & 2 rolls back ALL 3 items atomically
    $rollbackSupplier = Supplier::create([
        'name' => 'Armement Plafond Batch ' . Str::random(4),
        'payment_delay_days' => 30,
        'enable_plafond' => true,
        'plafond_amount' => 10000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => false,
    ]);

    $failBatch = ppProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_productions',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, ['supplier_id' => $rollbackSupplier->id, 'production_tracking_number' => ['PROD-RB-1']]),
                ppValidProductionPayload($deps, ['supplier_id' => $rollbackSupplier->id, 'production_tracking_number' => ['PROD-RB-2']]),
                ppValidProductionPayload($deps, ['supplier_id' => $rollbackSupplier->id, 'production_tracking_number' => ['PROD-RB-3']]),
            ],
        ],
    ], execute: true, async: false);

    $failBatch['execute']->assertStatus(202);
    $failProp = $failBatch['proposal']->fresh();

    // Lower plafond so item 3 trips PlafondService inside chunk 2 after chunk 1 created items 1-2 (2500+2500=5000 ok; +2500=7500 >= 6000 blocked)
    $rollbackSupplier->update([
        'block_on_plafond' => true,
        'plafond_amount' => 6000.0,
    ]);

    (new ExecuteAiMutationProposalJob((int) $failProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($failProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Production::where('supplier_id', $rollbackSupplier->id)->count())->toBe(0)
        ->and(Production::count())->toBe(3)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(3);

    // 3. Mid-batch stock_out failure rolls back ALL items atomically with 0 orphan rows
    $stockInBalance = WarehouseBalance::create([
        'warehouse_id' => $deps['companyWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $deps['freshFishType']->id,
        'reception_tracking_number' => 'LOT-BULK-OUT-' . Str::upper(Str::random(5)),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 150.0,
        'remaining_weight' => 150.0,
        'unit_price' => 15.0,
        'total_price' => 2250.0,
        'is_finished' => false,
    ]);

    $stockFailBatch = ppProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_productions',
        'payload' => [
            'items' => [
                ppValidProductionPayload($deps, [
                    'reception_tracking_number' => [],
                    'production_tracking_number' => ['PROD-SO-1'],
                    'details' => [[
                        'detail_production_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['freshFishType']->id,
                        'weight' => 40.0,
                        'unit_price' => 15.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                    ]],
                ]),
                ppValidProductionPayload($deps, [
                    'reception_tracking_number' => [],
                    'production_tracking_number' => ['PROD-SO-2'],
                    'details' => [[
                        'detail_production_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['freshFishType']->id,
                        'weight' => 40.0,
                        'unit_price' => 15.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                    ]],
                ]),
                ppValidProductionPayload($deps, [
                    'reception_tracking_number' => [],
                    'production_tracking_number' => ['PROD-SO-3'],
                    'details' => [[
                        'detail_production_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['freshFishType']->id,
                        'weight' => 40.0,
                        'unit_price' => 15.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                    ]],
                ]),
            ],
        ],
    ], execute: true, async: false);

    $stockFailBatch['execute']->assertStatus(202);
    $stockFailProp = $stockFailBatch['proposal']->fresh();

    // External stock consumption leaves only 90 kg (< 120 kg required by batch)
    WarehouseBalanceOperation::create([
        'warehouse_balance_id' => $stockInBalance->id,
        'date' => now()->toDateString(),
        'weight' => 60.0,
        'unit_price' => 15.0,
        'total_price' => 900.0,
        'package_count' => 0,
        'source_type' => 'ManualOut',
        'source_id' => 999,
    ]);
    $stockInBalance->recalculateRemaining();

    (new ExecuteAiMutationProposalJob((int) $stockFailProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($stockFailProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Production::count())->toBe(3)
        ->and(DetailProduction::count())->toBe(3)
        ->and(WarehouseBalance::where('source_type', 'DetailProduction')->count())->toBe(3)
        ->and((float) $stockInBalance->fresh()->remaining_weight)->toBe(90.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Tool, Proactive, Shipping Block & 7-Year Hash-Chained Audit
// ─────────────────────────────────────────────────────────────────────────────

it('7. keeps AiToolRegistry strictly 13 read-only tools, stages ProposeProductionMutationTool & Proactive handoffs safely, blocks shippings/invoices/payments, and passes 7-year hash-chain verification', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_proactive.enabled', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = ppSeedDependencies();
    $user = ppRoleUser('ProdScopeAndAuditOp', array_merge(ppFullOperatorPermissions(), [
        'ai.proactive.view',
        'shippings.view',
        'shippings.create',
        'supplier_invoices.view',
        'supplier_invoices.settlement',
        'client_invoices.view',
        'inventories.view',
        'warehouse_transfers.view',
    ]));
    Sanctum::actingAs($user);

    // 7a. AiToolRegistry stays exact 13 read-only tools
    /** @var AiToolRegistry $readOnlyRegistry */
    $readOnlyRegistry = app(AiToolRegistry::class);
    $allReadOnly = $readOnlyRegistry->all();
    expect($allReadOnly)->toHaveCount(13)
        ->and(array_keys($allReadOnly))->toEqualCanonicalizing([
            'query_erp_database',
            'warehouse_stock_overview',
            'article_wap_history',
            'client_wap_analytics',
            'invoice_settlement_summary',
            'spare_parts_inventory',
            'analyze_spreadsheet',
            'inspect_attachment',
            'app_navigation',
            'render_ui_blueprint',
            'list_soft_deleted_records',
            'search_business_knowledge',
            'calculate_business_rule',
        ]);
    foreach ($allReadOnly as $tool) {
        expect($tool->isReadOnly())->toBeTrue();
    }

    // 7b. ProposeProductionMutationTool::execute() stages awaiting_confirmation with executed:false and 0 DB writes
    /** @var ProposeProductionMutationTool $prodTool */
    $prodTool = app(ProposeProductionMutationTool::class);
    $validatedArgs = $prodTool->validateArguments([
        'action_name' => 'create_draft_production',
        'payload' => ppValidProductionPayload($deps),
        'summary' => 'Stage draft production from AI tool',
    ]);
    expect($validatedArgs['valid'])->toBeTrue();

    $toolRes = $prodTool->execute($user, $validatedArgs['arguments']);
    expect($toolRes['ok'])->toBeTrue()
        ->and($toolRes['executed'])->toBeFalse()
        ->and($toolRes['awaiting_confirmation'])->toBeTrue()
        ->and($toolRes['module_key'])->toBe('production')
        ->and($toolRes['action_name'])->toBe('create_draft_production')
        ->and(Production::count())->toBe(0);

    // 7c. Proactive handoff: allowlisted create_draft_production -> executable=true; advisory production.review_production -> executable=false
    $run = AiProactiveRun::create([
        'run_uuid' => (string) Str::uuid(),
        'trigger_mode' => AiProactiveRun::TRIGGER_MANUAL,
        'monitor_key' => 'production',
        'status' => AiProactiveRun::STATUS_COMPLETED,
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $execAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'production',
        'category' => 'production_draft_suggestion',
        'severity' => AiProactiveAlert::SEVERITY_MEDIUM,
        'required_permission' => 'production.view',
        'module_key' => 'production',
        'fingerprint' => 'pp-exec-alert-' . Str::random(8),
        'title' => 'Lot ready for frozen production',
        'summary' => 'Stage draft production for incoming sardine lot.',
        'entity_type' => 'production',
        'entity_id' => 0,
        'recommended_action' => [
            'module' => 'production',
            'action_type' => 'production.create_draft_production',
            'action_name' => 'create_draft_production',
            'executable' => true,
            'prefill' => ppValidProductionPayload($deps),
        ],
    ]);

    $advisoryAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'production',
        'category' => 'production_equilibrium_advisory',
        'severity' => AiProactiveAlert::SEVERITY_HIGH,
        'required_permission' => 'production.view',
        'module_key' => 'production',
        'fingerprint' => 'pp-adv-alert-' . Str::random(8),
        'title' => 'Production equilibrium variance review',
        'summary' => 'Advisory production equilibrium review only.',
        'entity_type' => 'production',
        'entity_id' => 1,
        'recommended_action' => [
            'module' => 'production',
            'action_type' => 'production.review_production',
            'executable' => false,
            'prefill' => ['production_category_id' => $deps['productionCategory']->id],
        ],
    ]);

    $execPrepare = $this->postJson("/api/ai/proactive/alerts/{$execAlert->id}/prepare-proposal")
        ->assertStatus(201);
    expect($execPrepare->json('proposal.module_key'))->toBe('production')
        ->and($execPrepare->json('proposal.action_name'))->toBe('create_draft_production')
        ->and($execPrepare->json('proposal.executable'))->toBeTrue()
        ->and($execPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and(Production::count())->toBe(0);

    $advPrepare = $this->postJson("/api/ai/proactive/alerts/{$advisoryAlert->id}/prepare-proposal")
        ->assertStatus(201);
    $advUuid = (string) $advPrepare->json('proposal.uuid');
    $advHash = (string) $advPrepare->json('proposal.proposal_hash');
    expect($advPrepare->json('proposal.module_key'))->toBe('production')
        ->and($advPrepare->json('proposal.executable'))->toBeFalse()
        ->and($advPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/confirm", [
        'proposal_hash' => $advHash,
        'acknowledged' => true,
    ])->assertStatus(200)->assertJsonPath('executable', false);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/execute", [
        'proposal_hash' => $advHash,
    ])->assertStatus(403)->assertJsonPath('code', 'execution_blocked_stage_4a');

    // 7d. shippings + invoices + payments + warehouse_transfers + inventories remain strictly blocked (403)
    /** @var AiMutationPermissionGuard $mutGuard */
    $mutGuard = app(AiMutationPermissionGuard::class);
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    foreach ([
        'warehouse_transfers',
        'supplier_invoices',
        'client_invoices',
        'supplier_payments',
        'client_payments',
        'inventories',
    ] as $blockedModule) {
        expect($mutGuard->isExecutionAllowedInCurrentStage($blockedModule))->toBeFalse();

        // Reject via Production endpoint
        $this->postJson('/api/ai/mutations/production/proposals', [
            'module_key' => $blockedModule,
            'action_name' => 'create_draft_production',
            'payload' => ppValidProductionPayload($deps),
        ])->assertStatus(422);

        // Even if a Stage 4A non-executable draft exists, execution is strictly blocked with 403
        $blockedProp = $proposalService->proposeAndStage($user, [
            'module_key' => $blockedModule,
            'action_name' => 'draft_blocked',
            'operation_type' => 'create',
            'domain_service' => 'App\\Services\\Blocked\\BlockedService',
            'executable' => false,
            'target_count' => 1,
            'normalized_payload' => ['module' => $blockedModule],
        ], ['summary_text' => "Blocked {$blockedModule}"]);

        $this->postJson("/api/ai/mutations/proposals/{$blockedProp->uuid}/confirm", [
            'proposal_hash' => $blockedProp->proposal_hash,
            'acknowledged' => true,
        ])->assertStatus(200)->assertJsonPath('executable', false);

        $this->postJson("/api/ai/mutations/proposals/{$blockedProp->uuid}/execute", [
            'proposal_hash' => $blockedProp->proposal_hash,
        ])->assertStatus(403);
    }

    // 7e. Execute the valid staged Production proposal and verify 7-year hash-chained audit
    $execUuid = (string) $execPrepare->json('proposal.uuid');
    $execHash = (string) $execPrepare->json('proposal.proposal_hash');
    $this->postJson("/api/ai/mutations/proposals/{$execUuid}/confirm", [
        'proposal_hash' => $execHash,
        'acknowledged' => true,
    ])->assertStatus(200);
    $this->postJson("/api/ai/mutations/proposals/{$execUuid}/execute", [
        'proposal_hash' => $execHash,
    ])->assertStatus(200)->assertJsonPath('executed', true);

    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);
    $chain = $auditService->verifyHashChain();
    $fullChain = $auditService->verifyFullHashChain();

    expect($chain['ok'])->toBeTrue()
        ->and($chain['checked'])->toBeGreaterThanOrEqual(5)
        ->and($chain['errors'])->toBe([])
        ->and($fullChain['ok'])->toBeTrue();

    $execAudit = AiMutationAuditLog::where('event_type', 'mutation_executed')
        ->where('proposal_uuid', $execUuid)
        ->firstOrFail();

    expect($execAudit->retention_until)->not->toBeNull()
        ->and($execAudit->created_at)->not->toBeNull()
        ->and((int) $execAudit->retention_until->year)->toBe((int) $execAudit->created_at->year + 7);
});
