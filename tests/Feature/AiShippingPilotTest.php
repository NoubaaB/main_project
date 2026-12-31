<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveRun;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\ClientInvoice;
use App\Models\ClientPayment;
use App\Models\CompanySetting;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\Fishery;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Role;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\Truck;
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
use App\Services\Ai\Tools\ProposeShippingMutationTool;
use App\Services\Shippings\ShippingsDomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
function spRoleUser(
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
 * Full opt-in permissions for Shippings pilot operator.
 *
 * @return array<int, string>
 */
function spFullOperatorPermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
        'shippings.view',
        'shippings.create',
        'shippings.edit',
        'shippings.delete',
        'warehouses.view',
    ];
}

/**
 * Seed realistic Shippings ERP dependencies (categories, clients, carriers,
 * fish/guano types, merchandise & spare-parts warehouses, primary lot balance,
 * linked PackageType component & secondary packaging balance).
 *
 * @return array<string, mixed>
 */
function spSeedDependencies(): array
{
    $shippingCategory = ShippingCategory::create([
        'name' => 'Expédition Maritime ' . Str::random(4),
        'enable_shipping_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_fishery_id' => true,
        'enable_ship_id' => true,
        'enable_origin_id' => true,
        'enable_truck_id' => true,
        'enable_clients' => true,
        'enable_direction' => true,
    ]);

    $detailCategory = DetailShippingCategory::create([
        'name_fr' => 'Poisson Congelé Export',
        'name_en' => 'Frozen Fish Export',
        'name_es' => 'Pescado Congelado',
        'shipping_category_id' => $shippingCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_out',
        'allow_detail_truck_id' => true,
        'include_in_invoice' => true,
    ]);

    $client = Client::create([
        'name' => 'Atlantic Seafood Buyer ' . Str::random(5),
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $truckA = Truck::create([
        'registration_plate' => '11111-A-' . random_int(10, 99),
    ]);

    $truckB = Truck::create([
        'registration_plate' => '22222-B-' . random_int(10, 99),
    ]);

    $fishery = Fishery::create([
        'name' => 'Port Dakhla ' . Str::random(4),
        'name_fr' => 'Port Dakhla',
        'name_en' => 'Dakhla Port',
        'name_es' => 'Puerto Dakhla',
    ]);

    $ship = Ship::create([
        'name' => 'M/V Atlas ' . Str::random(4),
        'imo_number' => 'IMO-' . Str::upper(Str::random(6)),
    ]);

    $origin = Origin::create([
        'name' => 'Zone FAO 34 ' . Str::random(4),
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Expéditions ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'allow_production_effect' => true,
    ]);

    $otherWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Annexe ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'allow_production_effect' => false,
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

    // Link PackageType -> Component PackageType (ShippingsDomainService matches target_package_type_id)
    PackageTypeComponent::create([
        'package_type_id' => $componentPackageType->id,
        'target_package_type_id' => $packageType->id,
        'multiplier' => 2.0,
    ]);

    // Seed primary incoming FishType lot balance for selected_balance_id traceability
    $primaryLotBalance = WarehouseBalance::create([
        'warehouse_id' => $companyWarehouse->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $frozenFishType->id,
        'reception_tracking_number' => 'LOT-SHIP-' . Str::upper(Str::random(5)),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->toDateString(),
        'total_weight' => 500.0,
        'remaining_weight' => 500.0,
        'package_count' => 25,
        'unit_price' => 15.0,
        'total_price' => 7500.0,
        'is_finished' => false,
    ]);

    // Seed component PackageType stock_in balance in merchandise warehouse for secondary FIFO deduction
    $componentPackageBalance = WarehouseBalance::create([
        'warehouse_id' => $companyWarehouse->id,
        'stockable_type' => 'PackageType',
        'stockable_id' => $componentPackageType->id,
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->toDateString(),
        'total_weight' => 0,
        'remaining_weight' => 0,
        'package_count' => 1000,
        'package_type_id' => $componentPackageType->id,
        'unit_price' => 2.5,
        'total_price' => 2500.0,
        'is_finished' => false,
    ]);

    return compact(
        'shippingCategory',
        'detailCategory',
        'client',
        'truckA',
        'truckB',
        'fishery',
        'ship',
        'origin',
        'companyWarehouse',
        'otherWarehouse',
        'spareWarehouse',
        'fishFamily',
        'frozenFishType',
        'guanoType',
        'packageType',
        'componentPackageType',
        'primaryLotBalance',
        'componentPackageBalance'
    );
}

/**
 * Build a valid create_draft_shipping payload using seeded dependencies.
 *
 * @param array<string, mixed> $deps
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function spValidShippingPayload(array $deps, array $overrides = []): array
{
    $base = [
        'date' => now()->toDateString(),
        'shipping_category_id' => $deps['shippingCategory']->id,
        'client_id' => $deps['client']->id,
        'fishery_id' => $deps['fishery']->id,
        'ship_id' => $deps['ship']->id,
        'origin_id' => $deps['origin']->id,
        'direction' => 'local',
        'truck_ids' => [$deps['truckA']->id],
        'shipping_tracking_number' => ['SHIP-' . Str::upper(Str::random(6))],
        'tracking_onp_numbers' => ['ONP-' . Str::upper(Str::random(6))],
        'currency' => 'MAD',
        'details' => [
            [
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 100.0,
                'unit_price' => 25.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 5,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'truck_id' => $deps['truckA']->id,
                'selected_balance_id' => $deps['primaryLotBalance']->id,
            ],
        ],
    ];

    foreach (['shipping_tracking_number', 'tracking_onp_numbers', 'truck_ids', 'details'] as $replaceKey) {
        if (array_key_exists($replaceKey, $overrides)) {
            $base[$replaceKey] = $overrides[$replaceKey];
            unset($overrides[$replaceKey]);
        }
    }

    return array_replace_recursive($base, $overrides);
}

/**
 * Stage, confirm, and optionally execute a Shippings proposal via HTTP endpoints.
 *
 * @param array<string, mixed> $proposeBody
 * @return array{
 *   propose: \Illuminate\Testing\TestResponse,
 *   confirm: \Illuminate\Testing\TestResponse,
 *   execute: ?\Illuminate\Testing\TestResponse,
 *   proposal: AiMutationProposal
 * }
 */
function spProposeConfirmExecute(
    $testCase,
    array $proposeBody,
    bool $execute = true,
    bool $async = false
): array {
    if (auth()->id()) {
        RateLimiter::clear('ai_att_up:' . auth()->id());
    }

    $proposeRes = $testCase->postJson('/api/ai/mutations/shippings/proposals', $proposeBody);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $requiresChallenge = (bool) $proposeRes->json('proposal.requires_challenge');
    $challengePhrase = $proposeRes->json('proposal.challenge_phrase');

    $confirmBody = [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Verified Shipping draft operation',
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

it('1. enforces default disabled kill switches and blocks Shippings execution when execution_allowed=false or in production environment', function () {
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.allowed_modules'))->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash']);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipKillSwitchOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1a. enabled=false -> POST /api/ai/mutations/shippings/proposals returns 423 with 0 DB writes
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ])
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'kill_switch_blocked',
        ]);

    expect(Shipping::count())->toBe(0)
        ->and(DetailShipping::count())->toBe(0)
        ->and(WarehouseBalanceOperation::count())->toBe(0)
        ->and(AiMutationProposal::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->where('module_key', 'shippings')->exists())->toBeTrue();

    // 1b. enabled=true, execution_allowed=false -> staging (201) + confirm (200) work, execute returns 423 execution_disabled
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', false);

    $stagedDisabled = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ], execute: true);

    $stagedDisabled['execute']
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'execution_disabled',
            'executed' => false,
        ]);

    expect(Shipping::count())->toBe(0)
        ->and(DetailShipping::count())->toBe(0)
        ->and(WarehouseBalanceOperation::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $stagedDisabled['proposal']->uuid)->exists())->toBeTrue();

    // 1c. Simulated 'production' env even when enabled=true AND execution_allowed=true -> execute returns 423 execution_disabled
    config()->set('ai_mutations.execution_allowed', true);
    $prodProposal = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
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

        expect(Shipping::count())->toBe(0)
            ->and(DetailShipping::count())->toBe(0)
            ->and(WarehouseBalanceOperation::count())->toBe(0);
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

    $deps = spSeedDependencies();
    /** @var ShippingsDomainService $domain */
    $domain = app(ShippingsDomainService::class);
    $seedActor = spRoleUser('SeedShipOwner', spFullOperatorPermissions());
    $existingShipping = $domain->createDraftShipping(spValidShippingPayload($deps), $seedActor)['shipping'];

    // 2a. Super admin WITHOUT explicit ai.mutations.propose / ai.mutations.execute is blocked (403)
    $superAdmin = spRoleUser('Super Admin', [
        'ai_prompt.view',
        'ai.mutations.manage',
        'ai.manage',
        'shippings.manage',
        'shippings.view',
        'shippings.create',
        'shippings.edit',
        'shippings.delete',
    ], isSuperAdmin: true, uniqueSuffix: false);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->canExposeTools($superAdmin))->toBeFalse()
        ->and($proposalRegistry->getOpenAiToolDefinitions($superAdmin))->toBe([]);

    Sanctum::actingAs($superAdmin);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ])->assertStatus(403);

    // 2b. Operator missing shippings.create / shippings.edit / shippings.delete -> 403
    $noCreate = spRoleUser('ShipNoCreate', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact',
        'shippings.view', 'shippings.edit', 'shippings.delete',
    ]);
    Sanctum::actingAs($noCreate);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => ['items' => [spValidShippingPayload($deps), spValidShippingPayload($deps)]],
    ])->assertStatus(403);

    $noEdit = spRoleUser('ShipNoEdit', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact',
        'shippings.view', 'shippings.create', 'shippings.delete',
    ]);
    Sanctum::actingAs($noEdit);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'update_draft_shipping',
        'payload' => ['shipping_id' => $existingShipping->id, 'changes' => ['description' => 'Unauthorized edit']],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'submit_draft_shipping',
        'payload' => ['shipping_id' => $existingShipping->id],
    ])->assertStatus(403);

    $noDelete = spRoleUser('ShipNoDelete', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'ai.mutations.delete',
        'shippings.view', 'shippings.create', 'shippings.edit',
    ]);
    Sanctum::actingAs($noDelete);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'cancel_draft_shipping',
        'payload' => ['shipping_id' => $existingShipping->id, 'reason' => 'No delete permission'],
    ])->assertStatus(403);

    // 2c. Revoking shippings.edit between confirm and execute blocks cleanly (403) with audit log
    $revokableEditUser = spRoleUser('RevokableShipEdit', spFullOperatorPermissions());
    Sanctum::actingAs($revokableEditUser);
    $editFlow = spProposeConfirmExecute($this, [
        'action_name' => 'update_draft_shipping',
        'payload' => [
            'shipping_id' => $existingShipping->id,
            'changes' => ['description' => 'Should be blocked after revocation'],
        ],
    ], execute: false);

    $revokableEditUser->role->update([
        'permissions' => array_values(array_diff(spFullOperatorPermissions(), ['shippings.edit'])),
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

    expect($existingShipping->fresh()->description)->toBeNull()
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $editFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2d. Revoking ai.mutations.execute between confirm and execute blocks cleanly (403) with audit log
    $revokableExecUser = spRoleUser('RevokableShipExec', spFullOperatorPermissions());
    Sanctum::actingAs($revokableExecUser);
    $execFlow = spProposeConfirmExecute($this, [
        'action_name' => 'update_draft_shipping',
        'payload' => [
            'shipping_id' => $existingShipping->id,
            'changes' => ['description' => 'Should fail execute revocation'],
        ],
    ], execute: false);

    $revokableExecUser->role->update([
        'permissions' => array_values(array_diff(spFullOperatorPermissions(), ['ai.mutations.execute'])),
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

    expect($existingShipping->fresh()->description)->toBeNull()
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $execFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2e. User with ONLY shippings.view + ai.mutations.propose gets ONLY propose_shipping_mutation
    $shipViewProposer = spRoleUser('ShipViewProposer', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'shippings.view',
    ]);

    $toolDefs = $proposalRegistry->getOpenAiToolDefinitions($shipViewProposer);
    $toolNames = array_map(static fn (array $d): string => (string) ($d['function']['name'] ?? ''), $toolDefs);

    expect($toolNames)->toEqualCanonicalizing(['propose_shipping_mutation', 'propose_data_entry_batch'])
        ->and($toolNames)->not->toContain('propose_production_mutation')
        ->and($toolNames)->not->toContain('propose_charge_mutation')
        ->and($toolNames)->not->toContain('propose_spare_part_mutation');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Server-Side Tax/Totals, Bounds, Carrier/Stock Traceability, Plafond & Fiscal
// ─────────────────────────────────────────────────────────────────────────────

it('3a. recomputes server-side MAD totals and MoroccanTaxService (Casablanca local 20%, Dakhla local 0%, export 0% Art. 92-I-1° CGI) ignoring forged totals', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipTaxComputeOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Casablanca local -> 20% TVA (100 kg * 25 MAD = 2500 HT, 500 TVA, 3000 TTC), forged client totals ignored + warned
    CompanySetting::setValue('company_city', 'Casablanca');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $forgedCasaPayload = spValidShippingPayload($deps, [
        'direction' => 'local',
        'total_price' => 1.0,
        'total_weight' => 9999.0,
        'tva_amount' => 0.0,
        'total_ttc' => 1.0,
        'details' => [[
            'detail_shipping_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['frozenFishType']->id,
            'weight' => 100.0,
            'unit_price' => 25.0,
            'total_price' => 12.0,
            'package_type_id' => $deps['packageType']->id,
            'nbr_box' => 5,
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_out',
            'selected_balance_id' => $deps['primaryLotBalance']->id,
        ]],
    ]);

    $casaFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => $forgedCasaPayload,
    ]);

    $casaSummary = $casaFlow['propose']->json('proposal.preview_summary.shipping_summary');
    $casaWarnings = (array) $casaFlow['propose']->json('proposal.preview_summary.warnings');

    expect($casaSummary['client_totals_overridden'] ?? false)->toBeTrue()
        ->and($casaWarnings)->not->toBeEmpty()
        ->and((float) $casaSummary['total_weight_kg'])->toBe(100.0)
        ->and((float) $casaSummary['subtotal_ht'])->toBe(2500.0)
        ->and((float) $casaSummary['tva_rate'])->toBe(20.0)
        ->and((float) $casaSummary['tva_amount'])->toBe(500.0)
        ->and((float) $casaSummary['total_ttc'])->toBe(3000.0);

    $casaFlow['execute']->assertStatus(200);
    $casaShip = Shipping::with('detailShippings')->findOrFail((int) $casaFlow['execute']->json('execution_result.shipping_id'));
    expect((float) $casaShip->total_price)->toBe(2500.0)
        ->and((float) $casaShip->tva_rate)->toBe(20.0)
        ->and((float) $casaShip->tva_amount)->toBe(500.0)
        ->and((float) $casaShip->total_ttc)->toBe(3000.0)
        ->and((bool) $casaShip->allow_invoice)->toBeFalse()
        ->and($casaShip->invoice_id)->toBeNull()
        ->and((float) $casaShip->detailShippings->firstOrFail()->total_price)->toBe(2500.0);

    // 2. Casablanca export -> 0% TVA (Art. 92-I-1° CGI)
    $exportFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'direction' => 'export',
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 80.0,
                'unit_price' => 30.0, // 2400 HT
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $deps['primaryLotBalance']->id,
            ]],
        ]),
    ]);
    $exportFlow['execute']->assertStatus(200);
    $exportShip = Shipping::findOrFail((int) $exportFlow['execute']->json('execution_result.shipping_id'));
    expect($exportShip->direction)->toBe('export')
        ->and((float) $exportShip->total_price)->toBe(2400.0)
        ->and((float) $exportShip->tva_rate)->toBe(0.0)
        ->and((float) $exportShip->tva_amount)->toBe(0.0)
        ->and((float) $exportShip->total_ttc)->toBe(2400.0);

    // 3. Dakhla local -> 0% Hors Champ TVA
    CompanySetting::setValue('company_city', 'Dakhla');
    $dakhlaFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'direction' => 'local',
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 50.0,
                'unit_price' => 20.0, // 1000 HT
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $deps['primaryLotBalance']->id,
            ]],
        ]),
    ]);
    $dakhlaFlow['execute']->assertStatus(200);
    $dakhlaShip = Shipping::findOrFail((int) $dakhlaFlow['execute']->json('execution_result.shipping_id'));
    expect($dakhlaShip->direction)->toBe('local')
        ->and((float) $dakhlaShip->total_price)->toBe(1000.0)
        ->and((float) $dakhlaShip->tva_rate)->toBe(0.0)
        ->and((float) $dakhlaShip->tva_amount)->toBe(0.0)
        ->and((float) $dakhlaShip->total_ttc)->toBe(1000.0);
});

it('3b. rejects non-MAD currency, prohibited keys, bounds, inactive/non-existent client/trucks/ship/origin, spare_parts warehouse, and invalid/insufficient selected_balance_id', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipBoundsValidator', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Non-MAD currency -> 422
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, ['currency' => 'EUR']),
    ])->assertStatus(422);

    // 2. Prohibited keys & allow_invoice -> 422
    foreach ([
        'invoice_id' => 1,
        'client_invoice_id' => 2,
        'supplier_invoice_id' => 3,
        'payment_id' => 4,
        'ledger_entry' => ['debit' => 100],
        'hard_delete' => true,
        'force_delete' => true,
        'raw_sql' => 'DELETE FROM shippings',
        'allow_invoice' => true,
    ] as $key => $val) {
        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'action_name' => 'create_draft_shipping',
            'payload' => array_merge(spValidShippingPayload($deps), [$key => $val]),
        ])->assertStatus(422);
    }

    // 3. Operational & financial bounds
    // max_unit_price_mad
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'weight' => 10,
                'unit_price' => 150000, // > 100,000
            ]],
        ]),
    ])->assertStatus(422);

    // max_weight_kg
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'weight' => 600000, // > 500,000
                'unit_price' => 5,
            ]],
        ]),
    ])->assertStatus(422);

    // max_boxes
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'weight' => 100,
                'unit_price' => 20,
                'nbr_box' => 60000, // > 50,000
            ]],
        ]),
    ])->assertStatus(422);

    // max_single_shipping_mad (100 * 60000 = 6,000,000 > 5,000,000)
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'weight' => 100,
                'unit_price' => 60000,
            ]],
        ]),
    ])->assertStatus(422);

    // max_line_items
    config()->set('ai_mutations.shippings.max_line_items', 2);
    $threeLines = [];
    for ($i = 0; $i < 3; $i++) {
        $threeLines[] = [
            'detail_shipping_category_id' => $deps['detailCategory']->id,
            'weight' => 10,
            'unit_price' => 20,
        ];
    }
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, ['details' => $threeLines]),
    ])->assertStatus(422);
    config()->set('ai_mutations.shippings.max_line_items', 50);

    // Future date -> 422
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'date' => now()->addDay()->toDateString(),
        ]),
    ])->assertStatus(422);

    // 4. Inactive (soft-deleted) & non-existent client_id / truck_ids / ship_id / origin_id -> 422
    $deletedClient = Client::create(['name' => 'Deleted Client']);
    $deletedClient->delete();
    $deletedTruck = Truck::create(['registration_plate' => 'DEL-TRK-1']);
    $deletedTruck->delete();
    $deletedShip = Ship::create(['name' => 'Deleted Ship']);
    $deletedShip->delete();
    $deletedOrigin = Origin::create(['name' => 'Deleted Origin']);
    $deletedOrigin->delete();

    foreach ([
        ['client_id' => 999999],
        ['client_id' => $deletedClient->id],
        ['truck_ids' => [999999]],
        ['truck_ids' => [$deletedTruck->id]],
        ['ship_id' => 999999],
        ['ship_id' => $deletedShip->id],
        ['origin_id' => 999999],
        ['origin_id' => $deletedOrigin->id],
    ] as $badRef) {
        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'action_name' => 'create_draft_shipping',
            'payload' => spValidShippingPayload($deps, $badRef),
        ])->assertStatus(422);
    }

    // 5. Rejects spare_parts warehouse -> 422
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 50,
                'unit_price' => 20,
                'warehouse_id' => $deps['spareWarehouse']->id,
                'warehouse_operation' => 'stock_out',
            ]],
        ]),
    ])->assertStatus(422);

    // 6. Invalid / finished / mismatched selected_balance_id & insufficient stock_out weight -> 422
    $finishedBalance = WarehouseBalance::create([
        'warehouse_id' => $deps['companyWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $deps['frozenFishType']->id,
        'reception_tracking_number' => 'LOT-FIN-' . Str::random(4),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 100.0,
        'remaining_weight' => 0.0,
        'unit_price' => 15.0,
        'total_price' => 1500.0,
        'is_finished' => true,
    ]);

    $guanoBalance = WarehouseBalance::create([
        'warehouse_id' => $deps['companyWarehouse']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $deps['guanoType']->id,
        'reception_tracking_number' => 'LOT-GUANO-' . Str::random(4),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 100.0,
        'remaining_weight' => 100.0,
        'unit_price' => 10.0,
        'total_price' => 1000.0,
        'is_finished' => false,
    ]);

    $otherWhBalance = WarehouseBalance::create([
        'warehouse_id' => $deps['otherWarehouse']->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $deps['frozenFishType']->id,
        'reception_tracking_number' => 'LOT-OTH-' . Str::random(4),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 200.0,
        'remaining_weight' => 200.0,
        'unit_price' => 15.0,
        'total_price' => 3000.0,
        'is_finished' => false,
    ]);

    foreach ([
        // Non-existent balance
        ['selected_balance_id' => 999999, 'weight' => 50.0],
        // Already finished balance
        ['selected_balance_id' => $finishedBalance->id, 'weight' => 50.0],
        // Mismatched stockable (GuanoType balance passed for FishType line)
        ['selected_balance_id' => $guanoBalance->id, 'weight' => 50.0],
        // Mismatched warehouse
        ['selected_balance_id' => $otherWhBalance->id, 'weight' => 50.0],
        // Insufficient weight in primaryLotBalance (500 kg available, requesting 600 kg)
        ['selected_balance_id' => $deps['primaryLotBalance']->id, 'weight' => 600.0],
    ] as $detailOverride) {
        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'action_name' => 'create_draft_shipping',
            'payload' => spValidShippingPayload($deps, [
                'details' => [array_merge([
                    'detail_shipping_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'FishType',
                    'stockable_id' => $deps['frozenFishType']->id,
                    'unit_price' => 20.0,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                ], $detailOverride)],
            ]),
        ])->assertStatus(422);
    }

    // FIFO stock_out without selected_balance_id exceeding total available warehouse stock -> 422
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 700.0, // primaryLotBalance has 500 kg
                'unit_price' => 20.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
            ]],
        ]),
    ])->assertStatus(422);

    expect(Shipping::count())->toBe(0);
});

it('3c. enforces PlafondService::checkClientPlafond (block vs warn+RISK_HIGH), ClientFiscalYearClosing lock, and duplicate tracking detection', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipPlafondFiscalDupOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Client Plafond: block_on_plafond=true -> 422; block_on_plafond=false -> warns + RISK_HIGH
    $deps['client']->update([
        'enable_plafond' => true,
        'plafond_amount' => 4000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => true,
    ]);

    $overPlafondPayload = spValidShippingPayload($deps, [
        'details' => [[
            'detail_shipping_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['frozenFishType']->id,
            'weight' => 200.0,
            'unit_price' => 25.0, // 5,000 MAD >= 4,000 plafond
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_out',
            'selected_balance_id' => $deps['primaryLotBalance']->id,
        ]],
    ]);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => $overPlafondPayload,
    ])->assertStatus(422);

    $deps['client']->update(['block_on_plafond' => false]);
    $warnRes = $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => $overPlafondPayload,
    ])->assertStatus(201);

    expect($warnRes->json('proposal.risk_level'))->toBe(AiMutationProposal::RISK_HIGH)
        ->and($warnRes->json('proposal.requires_challenge'))->toBeTrue()
        ->and($warnRes->json('proposal.preview_summary.shipping_summary.client_plafond.is_reached'))->toBeTrue()
        ->and($warnRes->json('proposal.preview_summary.shipping_summary.client_plafond.is_blocked'))->toBeFalse()
        ->and(implode(' ', (array) $warnRes->json('proposal.preview_summary.warnings')))->toContain('plafond');

    $deps['client']->update(['enable_plafond' => false]);

    // 2. Duplicate tracking detection (shipping_tracking_number, tracking_onp_numbers)
    $seeded = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'shipping_tracking_number' => ['SHIP-UNIQ-100'],
            'tracking_onp_numbers' => ['ONP-SHIP-UNIQ-100'],
        ]),
    ]);
    $seeded['execute']->assertStatus(200);
    $existingShipId = (int) $seeded['execute']->json('execution_result.shipping_id');

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'shipping_tracking_number' => ['SHIP-UNIQ-100'],
        ]),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'tracking_onp_numbers' => ['ONP-SHIP-UNIQ-100'],
        ]),
    ])->assertStatus(422);

    // 3. Closed ClientFiscalYearClosing lock (422) on create, update, submit, cancel
    ClientFiscalYearClosing::create([
        'year' => (int) now()->year,
        'closing_date' => now()->toDateString(),
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'update_draft_shipping',
        'payload' => ['shipping_id' => $existingShipId, 'changes' => ['description' => 'Closed year update']],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'submit_draft_shipping',
        'payload' => ['shipping_id' => $existingShipId],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'cancel_draft_shipping',
        'payload' => ['shipping_id' => $existingShipId, 'reason' => 'Closed client year'],
    ])->assertStatus(422);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Full Shipping Lifecycle, Lot selected_balance_id & Explicit PackageType Stock-Out Reversal
// ─────────────────────────────────────────────────────────────────────────────

it('4. executes full Shipping lifecycle (create -> update -> submit -> cancel) with FishType & explicit PackageType stock_out reversal (zero implicit PackageTypeComponent deduction), invoice locks, and prohibited ops block', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    CompanySetting::setValue('company_city', 'Casablanca');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipLifecycleOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    /** @var WarehouseBalance $lotBalance */
    $lotBalance = $deps['primaryLotBalance'];
    /** @var WarehouseBalance $pkgBalance */
    $pkgBalance = $deps['componentPackageBalance'];

    // 4a. create_draft_shipping -> allow_invoice=false, invoice_id=null, shipping_truck synced,
    //     primary FishType WarehouseBalanceOperation (stock_out 100kg on selected_balance_id) AND
    //     explicit PackageType stock_out detail (10 units on $pkgBalance). Even though a legacy
    //     PackageTypeComponent link exists in DB, the FishType line MUST NOT implicitly deduct from $pkgBalance.
    $createFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'direction' => 'local',
            'truck_ids' => [$deps['truckA']->id],
            'details' => [
                [
                    'detail_shipping_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'FishType',
                    'stockable_id' => $deps['frozenFishType']->id,
                    'weight' => 100.0,
                    'unit_price' => 20.0, // 2000 HT
                    'package_type_id' => $deps['packageType']->id,
                    'nbr_box' => 5,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                    'truck_id' => $deps['truckA']->id,
                    'selected_balance_id' => $lotBalance->id,
                ],
                [
                    'detail_shipping_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'PackageType',
                    'stockable_id' => $deps['componentPackageType']->id,
                    'weight' => 0.0,
                    'unit_price' => 2.5, // 10 * 2.5 = 25 HT -> combined 2025 HT -> 2430 TTC (20%)
                    'package_type_id' => $deps['componentPackageType']->id,
                    'nbr_box' => 10,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                    'truck_id' => $deps['truckA']->id,
                    'selected_balance_id' => $pkgBalance->id,
                ],
            ],
        ]),
    ]);
    $createFlow['execute']->assertStatus(200);
    $shipId = (int) $createFlow['execute']->json('execution_result.shipping_id');
    $shipping = Shipping::with(['detailShippings', 'trucks'])->findOrFail($shipId);
    $oldFishDetail = $shipping->detailShippings->first(fn ($d) => str_contains((string) $d->stockable_type, 'FishType'));
    $oldPkgDetail = $shipping->detailShippings->first(fn ($d) => str_contains((string) $d->stockable_type, 'PackageType'));
    expect($oldFishDetail)->not->toBeNull()
        ->and($oldPkgDetail)->not->toBeNull();
    $oldFishDetailId = (int) $oldFishDetail->id;
    $oldPkgDetailId = (int) $oldPkgDetail->id;

    expect((bool) $shipping->allow_invoice)->toBeFalse()
        ->and($shipping->invoice_id)->toBeNull()
        ->and($shipping->trucks->pluck('id')->all())->toBe([$deps['truckA']->id])
        ->and((float) $shipping->total_weight)->toBe(100.0)
        ->and((float) $shipping->total_price)->toBe(2025.0)
        ->and((float) $shipping->tva_rate)->toBe(20.0)
        ->and((float) $shipping->tva_amount)->toBe(405.0)
        ->and((float) $shipping->total_ttc)->toBe(2430.0)
        ->and((float) $lotBalance->fresh()->remaining_weight)->toBe(400.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $lotBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $oldFishDetailId)->sum('weight'))->toBe(100.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $oldFishDetailId)->sum('package_count'))->toBe(0.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $oldPkgDetailId)->sum('package_count'))->toBe(10.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'))->toBe(10.0);

    // 4b. update_draft_shipping -> reverses old FishType + explicit PackageType ops, updates trucks/direction/TVA/details,
    //     applies new warehouse ops (150kg FishType out, 16 explicit PackageType units out), allow_invoice stays false
    $updateFlow = spProposeConfirmExecute($this, [
        'action_name' => 'update_draft_shipping',
        'payload' => [
            'shipping_id' => $shipId,
            'changes' => [
                'direction' => 'export',
                'tva_rate' => null,
                'truck_ids' => [$deps['truckB']->id],
                'description' => 'Updated export shipment',
                'details' => [
                    [
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 150.0,
                        'unit_price' => 22.0, // 3300 HT
                        'package_type_id' => $deps['packageType']->id,
                        'nbr_box' => 8,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'truck_id' => $deps['truckB']->id,
                        'selected_balance_id' => $lotBalance->id,
                    ],
                    [
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'PackageType',
                        'stockable_id' => $deps['componentPackageType']->id,
                        'weight' => 0.0,
                        'unit_price' => 2.5, // 16 * 2.5 = 40 HT -> combined 3340 HT -> 3340 TTC (0% export)
                        'package_type_id' => $deps['componentPackageType']->id,
                        'nbr_box' => 16,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'truck_id' => $deps['truckB']->id,
                        'selected_balance_id' => $pkgBalance->id,
                    ],
                ],
            ],
        ],
    ]);
    $updateFlow['execute']->assertStatus(200);

    $shipping = $shipping->fresh(['detailShippings', 'trucks']);
    $newFishDetail = $shipping->detailShippings->first(fn ($d) => str_contains((string) $d->stockable_type, 'FishType'));
    $newPkgDetail = $shipping->detailShippings->first(fn ($d) => str_contains((string) $d->stockable_type, 'PackageType'));
    expect($newFishDetail)->not->toBeNull()
        ->and($newPkgDetail)->not->toBeNull();
    $newFishDetailId = (int) $newFishDetail->id;
    $newPkgDetailId = (int) $newPkgDetail->id;

    expect($newFishDetailId)->not->toBe($oldFishDetailId)
        ->and($newPkgDetailId)->not->toBe($oldPkgDetailId)
        ->and((bool) $shipping->allow_invoice)->toBeFalse()
        ->and($shipping->invoice_id)->toBeNull()
        ->and($shipping->direction)->toBe('export')
        ->and($shipping->description)->toBe('Updated export shipment')
        ->and($shipping->trucks->pluck('id')->all())->toBe([$deps['truckB']->id])
        ->and((float) $shipping->total_weight)->toBe(150.0)
        ->and((float) $shipping->total_price)->toBe(3340.0)
        ->and((float) $shipping->tva_rate)->toBe(0.0)
        ->and((float) $shipping->tva_amount)->toBe(0.0)
        ->and((float) $shipping->total_ttc)->toBe(3340.0)
        ->and(WarehouseBalanceOperation::where('source_type', 'DetailShipping')->whereIn('source_id', [$oldFishDetailId, $oldPkgDetailId])->count())->toBe(0)
        ->and((float) $lotBalance->fresh()->remaining_weight)->toBe(350.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $lotBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $newFishDetailId)->sum('weight'))->toBe(150.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $newFishDetailId)->sum('package_count'))->toBe(0.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $newPkgDetailId)->sum('package_count'))->toBe(16.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'))->toBe(16.0);

    // 4c. submit_draft_shipping -> requires ai.mutations.high_impact + typed CONFIRM-XXXXXX, flips allow_invoice=true with 0 invoices/payments created
    $noHighImpact = spRoleUser('NoHighImpactShipSubmit', array_values(array_diff(spFullOperatorPermissions(), ['ai.mutations.high_impact'])));
    Sanctum::actingAs($noHighImpact);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'submit_draft_shipping',
        'payload' => ['shipping_id' => $shipId],
    ])->assertStatus(403);

    Sanctum::actingAs($user);
    $submitFlow = spProposeConfirmExecute($this, [
        'action_name' => 'submit_draft_shipping',
        'payload' => ['shipping_id' => $shipId, 'notes' => 'Prêt pour facturation manuelle'],
    ]);
    expect($submitFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $submitFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $submitFlow['execute']->assertStatus(200);

    expect((bool) $shipping->fresh()->allow_invoice)->toBeTrue()
        ->and($shipping->fresh()->invoice_id)->toBeNull()
        ->and(ClientInvoice::count())->toBe(0)
        ->and(SupplierInvoice::count())->toBe(0)
        ->and(ClientPayment::count())->toBe(0)
        ->and(SupplierPayment::count())->toBe(0);

    // 4d. cancel_draft_shipping -> requires ai.mutations.delete + ai.mutations.high_impact + typed challenge;
    //     soft-deletes & reverses BOTH primary FishType op AND explicit PackageType stock_out op restoring remaining_weight & package_count
    $weightBeforeCancel = (float) $lotBalance->fresh()->remaining_weight; // 350.0
    $pkgOutBeforeCancel = (float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'); // 16.0

    $toCancelFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'details' => [
                [
                    'detail_shipping_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'FishType',
                    'stockable_id' => $deps['frozenFishType']->id,
                    'weight' => 80.0,
                    'unit_price' => 25.0,
                    'package_type_id' => $deps['packageType']->id,
                    'nbr_box' => 4,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                    'selected_balance_id' => $lotBalance->id,
                ],
                [
                    'detail_shipping_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'PackageType',
                    'stockable_id' => $deps['componentPackageType']->id,
                    'weight' => 0.0,
                    'unit_price' => 2.5,
                    'package_type_id' => $deps['componentPackageType']->id,
                    'nbr_box' => 8, // explicit PackageType stock_out of 8 units from $pkgBalance
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_out',
                    'selected_balance_id' => $pkgBalance->id,
                ],
            ],
        ]),
    ]);
    $cancelShipId = (int) $toCancelFlow['execute']->json('execution_result.shipping_id');
    $cancelDetails = DetailShipping::where('shipping_id', $cancelShipId)->get();
    $cancelFishDetailId = (int) $cancelDetails->first(fn ($d) => str_contains((string) $d->stockable_type, 'FishType'))->id;
    $cancelPkgDetailId = (int) $cancelDetails->first(fn ($d) => str_contains((string) $d->stockable_type, 'PackageType'))->id;

    expect((float) $lotBalance->fresh()->remaining_weight)->toBe($weightBeforeCancel - 80.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $cancelFishDetailId)->sum('package_count'))->toBe(0.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->where('source_type', 'DetailShipping')->where('source_id', $cancelPkgDetailId)->sum('package_count'))->toBe(8.0)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'))->toBe($pkgOutBeforeCancel + 8.0);

    $noDeletePerm = spRoleUser('NoAiDeleteShip', array_values(array_diff(spFullOperatorPermissions(), ['ai.mutations.delete'])));
    Sanctum::actingAs($noDeletePerm);
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'cancel_draft_shipping',
        'payload' => ['shipping_id' => $cancelShipId, 'reason' => 'No ai.mutations.delete'],
    ])->assertStatus(403);

    Sanctum::actingAs($user);
    $cancelFlow = spProposeConfirmExecute($this, [
        'action_name' => 'cancel_draft_shipping',
        'payload' => ['shipping_id' => $cancelShipId, 'reason' => 'Expédition annulée'],
    ]);
    expect($cancelFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $cancelFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $cancelFlow['execute']->assertStatus(200);

    $trashedShip = Shipping::withTrashed()->findOrFail($cancelShipId);
    expect(Shipping::find($cancelShipId))->toBeNull()
        ->and($trashedShip->deleted_at)->not->toBeNull()
        ->and(WarehouseBalanceOperation::where('source_type', 'DetailShipping')->whereIn('source_id', [$cancelFishDetailId, $cancelPkgDetailId])->count())->toBe(0)
        ->and((float) $lotBalance->fresh()->remaining_weight)->toBe($weightBeforeCancel)
        ->and((float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'))->toBe($pkgOutBeforeCancel)
        ->and((float) $pkgBalance->fresh()->package_count - (float) WarehouseBalanceOperation::where('warehouse_balance_id', $pkgBalance->id)->sum('package_count'))->toBe(1000.0 - $pkgOutBeforeCancel)
        ->and($pkgBalance->fresh()->is_finished)->toBeFalse();

    // 4e. Blocks update, submit, cancel on invoiced shipments (invoice_id !== null) -> 422
    $clientInvoice = ClientInvoice::create([
        'date' => now()->toDateString(),
        'client_id' => $deps['client']->id,
        'tracking_numbers' => ['FAC-CLI-SHIP-01'],
        'type_invoice' => 'local',
    ]);
    $invoicedShipFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ]);
    $invoicedShipId = (int) $invoicedShipFlow['execute']->json('execution_result.shipping_id');
    Shipping::whereKey($invoicedShipId)->update(['invoice_id' => $clientInvoice->id]);

    foreach (['update_draft_shipping', 'submit_draft_shipping', 'cancel_draft_shipping'] as $lockedAction) {
        $payload = $lockedAction === 'update_draft_shipping'
            ? ['shipping_id' => $invoicedShipId, 'changes' => ['description' => 'Should block invoiced']]
            : ['shipping_id' => $invoicedShipId];

        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'action_name' => $lockedAction,
            'payload' => $payload,
        ])->assertStatus(422);
    }

    // 4f. Blocks prohibited hard_delete / raw_sql / generic_eloquent
    foreach (['hard_delete', 'raw_sql', 'generic_eloquent'] as $prohibitedOp) {
        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'action_name' => 'cancel_draft_shipping',
            'operation_type' => $prohibitedOp,
            'payload' => ['shipping_id' => $shipId],
        ])->assertStatus(422);
    }

    expect(AiMutationAuditLog::where('event_type', 'prohibited_operation_blocked')->where('module_key', 'shippings')->count())->toBeGreaterThanOrEqual(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Optimistic Concurrency, Idempotency, Hash Binding & Expiry
// ─────────────────────────────────────────────────────────────────────────────

it('5. enforces optimistic concurrency (409 + 0 broadcasts), idempotent replay (200), hash mismatch (409), and TTL expiry (409)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipConcurrencyOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 5a. Concurrent edit / linking ClientInvoice between proposal and execute -> 409 concurrency_conflict & 0 domain broadcasts
    $initial = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
    ]);
    $shipId = (int) $initial['execute']->json('execution_result.shipping_id');

    $updateFlow = spProposeConfirmExecute($this, [
        'action_name' => 'update_draft_shipping',
        'payload' => [
            'shipping_id' => $shipId,
            'changes' => ['description' => 'Stale concurrent update'],
        ],
    ], execute: false);

    // External concurrent change (linking a ClientInvoice to the Shipping)
    $clientInvoice = ClientInvoice::create([
        'date' => now()->toDateString(),
        'client_id' => $deps['client']->id,
        'tracking_numbers' => ['FAC-CONC-01'],
        'type_invoice' => 'local',
    ]);
    Shipping::whereKey($shipId)->update(['invoice_id' => $clientInvoice->id]);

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
        ->filter(static fn (ModelChanged $e): bool => in_array($e->model, ['Shipping', 'WarehouseBalance'], true));
    expect($domainBroadcasts)->toHaveCount(0)
        ->and($updateFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT)
        ->and(Shipping::findOrFail($shipId)->description)->toBeNull();

    // 5b. Double POST /execute -> 200 idempotent replay without duplicate Shipping or WarehouseBalanceOperation rows
    $idemFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'idempotency_key' => 'sp-idem-' . Str::random(8),
        'payload' => spValidShippingPayload($deps),
    ]);
    $idemFlow['execute']->assertStatus(200)->assertJsonPath('idempotent_replay', false);
    $shipsBeforeReplay = Shipping::count();
    $opsBeforeReplay = WarehouseBalanceOperation::count();

    $this->postJson("/api/ai/mutations/proposals/{$idemFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $idemFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'executed' => true,
            'idempotent_replay' => true,
        ]);

    expect(Shipping::count())->toBe($shipsBeforeReplay)
        ->and(WarehouseBalanceOperation::count())->toBe($opsBeforeReplay)
        ->and(AiMutationAuditLog::where('event_type', 'execution_idempotent_replay')->where('proposal_uuid', $idemFlow['proposal']->uuid)->exists())->toBeTrue();

    // 5c. Hash mismatch (409)
    $hashFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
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
    $expFlow = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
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
// 6. Bulk bulk_create_draft_shippings (Sync + Queued Chunked + All-or-Nothing Rollback)
// ─────────────────────────────────────────────────────────────────────────────

it('6a. executes sync bulk_create_draft_shippings with reject vs skip duplicate policies and consolidated D13 broadcast', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipBulkSyncOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Seed an existing shipping to trigger DB duplicate detection
    $existing = spProposeConfirmExecute($this, [
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps, [
            'shipping_tracking_number' => ['SHIP-DB-DUP'],
            'tracking_onp_numbers' => ['ONP-SHIP-DB-DUP'],
            'details' => [[
                'detail_shipping_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['frozenFishType']->id,
                'weight' => 40.0,
                'unit_price' => 25.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'selected_balance_id' => $deps['primaryLotBalance']->id,
            ]],
        ]),
    ]);
    $existing['execute']->assertStatus(200);

    // 1. duplicate_policy='reject' rejects DB duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'bulk_create_draft_shippings',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-NEW-1']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-DB-DUP']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Shipping::count())->toBe(1);

    // 2. duplicate_policy='reject' rejects intra-batch duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'bulk_create_draft_shippings',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-INTRA-1']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-INTRA-1']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Shipping::count())->toBe(1);

    // 3. duplicate_policy='skip' skips DB + intra-batch duplicates and creates remaining valid drafts with consolidated D13 broadcast
    Event::fake([ModelChanged::class]);

    $skipFlow = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-DB-DUP']]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-KEEP-1'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 50.0,
                        'unit_price' => 25.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $deps['primaryLotBalance']->id,
                    ]],
                ]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-KEEP-1']]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-KEEP-2'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 50.0,
                        'unit_price' => 25.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $deps['primaryLotBalance']->id,
                    ]],
                ]),
            ],
        ],
    ]);

    $skipFlow['execute']
        ->assertStatus(200)
        ->assertJsonPath('execution_result.created_count', 2)
        ->assertJsonPath('execution_result.skipped_count', 2);

    expect(Shipping::count())->toBe(3)
        ->and((float) $deps['primaryLotBalance']->fresh()->remaining_weight)->toBe(360.0); // 500 - 40 - 50 - 50

    $shipBroadcasts = Event::dispatched(ModelChanged::class)->map(static fn ($args) => $args[0])
        ->filter(static fn (ModelChanged $e): bool => $e->model === 'Shipping');

    expect($shipBroadcasts)->toHaveCount(1)
        ->and($shipBroadcasts->first()->recordData['is_bulk_summary'] ?? false)->toBeTrue();
});

it('6b. queues bulk_create_draft_shippings (> sync_bulk_threshold) on database/ai-mutations, executes atomically, and rolls back ALL items on mid-batch stock_out or plafond failure', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipBulkQueuedOp', spFullOperatorPermissions());
    Sanctum::actingAs($user);

    Queue::fake();

    // 1. Queued bulk (3 items > threshold 2) -> 202 queued on database / ai-mutations -> executes all 3 atomically
    $queuedFlow = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-Q-1'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 30.0,
                        'unit_price' => 25.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $deps['primaryLotBalance']->id,
                    ]],
                ]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-Q-2'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 30.0,
                        'unit_price' => 25.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $deps['primaryLotBalance']->id,
                    ]],
                ]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-Q-3'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'FishType',
                        'stockable_id' => $deps['frozenFishType']->id,
                        'weight' => 30.0,
                        'unit_price' => 25.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $deps['primaryLotBalance']->id,
                    ]],
                ]),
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
        ->and(Shipping::count())->toBe(3)
        ->and(DetailShipping::count())->toBe(3)
        ->and((float) $deps['primaryLotBalance']->fresh()->remaining_weight)->toBe(410.0);

    // 2. Mid-batch plafond failure in chunk 2 after chunk 1 writes items 1 & 2 rolls back ALL 3 items atomically
    $rollbackClient = Client::create([
        'name' => 'Client Plafond Batch ' . Str::random(4),
        'payment_delay_days' => 30,
        'enable_plafond' => true,
        'plafond_amount' => 10000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => false,
    ]);

    $failBatch = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['client_id' => $rollbackClient->id, 'shipping_tracking_number' => ['SHIP-RB-1']]),
                spValidShippingPayload($deps, ['client_id' => $rollbackClient->id, 'shipping_tracking_number' => ['SHIP-RB-2']]),
                spValidShippingPayload($deps, ['client_id' => $rollbackClient->id, 'shipping_tracking_number' => ['SHIP-RB-3']]),
            ],
        ],
    ], execute: true, async: false);

    $failBatch['execute']->assertStatus(202);
    $failProp = $failBatch['proposal']->fresh();

    // Lower plafond so item 3 trips PlafondService inside chunk 2 after chunk 1 wrote items 1-2 (2500+2500=5000 ok; +2500=7500 >= 6000 blocked)
    $rollbackClient->update([
        'block_on_plafond' => true,
        'plafond_amount' => 6000.0,
    ]);

    (new ExecuteAiMutationProposalJob((int) $failProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($failProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Shipping::where('client_id', $rollbackClient->id)->count())->toBe(0)
        ->and(Shipping::count())->toBe(3)
        ->and((float) $deps['primaryLotBalance']->fresh()->remaining_weight)->toBe(410.0);

    // 3. Mid-batch stock_out failure rolls back ALL items atomically with 0 orphan rows
    $stockInBalance = WarehouseBalance::create([
        'warehouse_id' => $deps['companyWarehouse']->id,
        'stockable_type' => 'GuanoType',
        'stockable_id' => $deps['guanoType']->id,
        'reception_tracking_number' => 'LOT-BULK-OUT-' . Str::upper(Str::random(5)),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDay()->toDateString(),
        'total_weight' => 150.0,
        'remaining_weight' => 150.0,
        'unit_price' => 10.0,
        'total_price' => 1500.0,
        'is_finished' => false,
    ]);

    $stockFailBatch = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-SO-1'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'GuanoType',
                        'stockable_id' => $deps['guanoType']->id,
                        'weight' => 40.0,
                        'unit_price' => 12.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $stockInBalance->id,
                    ]],
                ]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-SO-2'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'GuanoType',
                        'stockable_id' => $deps['guanoType']->id,
                        'weight' => 40.0,
                        'unit_price' => 12.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $stockInBalance->id,
                    ]],
                ]),
                spValidShippingPayload($deps, [
                    'shipping_tracking_number' => ['SHIP-SO-3'],
                    'details' => [[
                        'detail_shipping_category_id' => $deps['detailCategory']->id,
                        'stockable_type' => 'GuanoType',
                        'stockable_id' => $deps['guanoType']->id,
                        'weight' => 40.0,
                        'unit_price' => 12.0,
                        'warehouse_id' => $deps['companyWarehouse']->id,
                        'warehouse_operation' => 'stock_out',
                        'selected_balance_id' => $stockInBalance->id,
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
        'unit_price' => 10.0,
        'total_price' => 600.0,
        'package_count' => 0,
        'source_type' => 'ManualOut',
        'source_id' => 999,
    ]);
    $stockInBalance->recalculateRemaining();

    (new ExecuteAiMutationProposalJob((int) $stockFailProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($stockFailProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Shipping::count())->toBe(3)
        ->and(DetailShipping::count())->toBe(3)
        ->and(WarehouseBalanceOperation::where('warehouse_balance_id', $stockInBalance->id)->where('source_type', 'DetailShipping')->count())->toBe(0)
        ->and((float) $stockInBalance->fresh()->remaining_weight)->toBe(90.0);

    // 4. Mid-batch validation/foreign-key failure in item 3 rolls back ALL items atomically
    $fkFailBatch = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK-1']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK-2']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK-3']]),
            ],
        ],
    ], execute: true, async: false);

    $fkFailBatch['execute']->assertStatus(202);
    $fkFailProp = $fkFailBatch['proposal']->fresh();

    // Tamper stored normalized payload item 3's client_id to deleted client? No—hash integrity would fail!
    // Instead, soft-delete truckB after assigning it ONLY to item 3 so hash remains valid and item 3 fails mid-batch!
    $tempTruck = Truck::create(['registration_plate' => 'TEMP-MIDFAIL-3']);
    $fkFailBatch2 = spProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_shippings',
        'payload' => [
            'items' => [
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK2-1']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK2-2']]),
                spValidShippingPayload($deps, ['shipping_tracking_number' => ['SHIP-FK2-3'], 'truck_ids' => [$tempTruck->id]]),
            ],
        ],
    ], execute: true, async: false);

    $fkFailBatch2['execute']->assertStatus(202);
    $fkFailProp2 = $fkFailBatch2['proposal']->fresh();
    $tempTruck->delete();

    (new ExecuteAiMutationProposalJob((int) $fkFailProp2->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($fkFailProp2->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Shipping::count())->toBe(3)
        ->and(DetailShipping::count())->toBe(3)
        ->and((float) $deps['primaryLotBalance']->fresh()->remaining_weight)->toBe(410.0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Tool, Proactive, Out-of-Scope Isolation & 7-Year Hash-Chained Audit
// ─────────────────────────────────────────────────────────────────────────────

it('7. keeps AiToolRegistry strictly 13 read-only tools, stages ProposeShippingMutationTool & Proactive handoffs safely, blocks out-of-scope modules, and passes 7-year hash-chain verification', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_proactive.enabled', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $deps = spSeedDependencies();
    $user = spRoleUser('ShipScopeAndAuditOp', array_merge(spFullOperatorPermissions(), [
        'ai.proactive.view',
        'supplier_invoices.view',
        'supplier_invoices.settlement',
        'client_invoices.view',
        'client_payments.view',
        'supplier_payments.view',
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

    // 7b. ProposeShippingMutationTool::execute() stages awaiting_confirmation with executed:false and 0 shippings DB writes
    /** @var ProposeShippingMutationTool $shipTool */
    $shipTool = app(ProposeShippingMutationTool::class);
    $validatedArgs = $shipTool->validateArguments([
        'action_name' => 'create_draft_shipping',
        'payload' => spValidShippingPayload($deps),
        'summary' => 'Stage draft shipping from AI tool',
    ]);
    expect($validatedArgs['valid'])->toBeTrue();

    $toolRes = $shipTool->execute($user, $validatedArgs['arguments']);
    expect($toolRes['ok'])->toBeTrue()
        ->and($toolRes['executed'])->toBeFalse()
        ->and($toolRes['awaiting_confirmation'])->toBeTrue()
        ->and($toolRes['module_key'])->toBe('shippings')
        ->and($toolRes['action_name'])->toBe('create_draft_shipping')
        ->and(Shipping::count())->toBe(0);

    // 7c. Proactive handoff: allowlisted create_draft_shipping -> executable=true; advisory shippings.review_shipping -> executable=false (Stage 4A)
    $run = AiProactiveRun::create([
        'run_uuid' => (string) Str::uuid(),
        'trigger_mode' => AiProactiveRun::TRIGGER_MANUAL,
        'monitor_key' => 'shippings',
        'status' => AiProactiveRun::STATUS_COMPLETED,
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $execAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'shippings',
        'category' => 'shipping_draft_suggestion',
        'severity' => AiProactiveAlert::SEVERITY_MEDIUM,
        'required_permission' => 'shippings.view',
        'module_key' => 'shippings',
        'fingerprint' => 'sp-exec-alert-' . Str::random(8),
        'title' => 'Lot ready for export shipment',
        'summary' => 'Stage draft shipping for frozen sardine lot.',
        'entity_type' => 'shipping',
        'entity_id' => 0,
        'recommended_action' => [
            'module' => 'shippings',
            'action_type' => 'shippings.create_draft_shipping',
            'action_name' => 'create_draft_shipping',
            'executable' => true,
            'prefill' => spValidShippingPayload($deps),
        ],
    ]);

    $advisoryAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'shippings',
        'category' => 'shipping_margin_advisory',
        'severity' => AiProactiveAlert::SEVERITY_HIGH,
        'required_permission' => 'shippings.view',
        'module_key' => 'shippings',
        'fingerprint' => 'sp-adv-alert-' . Str::random(8),
        'title' => 'Shipping export compliance advisory review',
        'summary' => 'Advisory shipping compliance review only.',
        'entity_type' => 'shipping',
        'entity_id' => 1,
        'recommended_action' => [
            'module' => 'shippings',
            'action_type' => 'shippings.review_shipping',
            'executable' => false,
            'prefill' => ['shipping_category_id' => $deps['shippingCategory']->id],
        ],
    ]);

    $execPrepare = $this->postJson("/api/ai/proactive/alerts/{$execAlert->id}/prepare-proposal")
        ->assertStatus(201);
    expect($execPrepare->json('proposal.module_key'))->toBe('shippings')
        ->and($execPrepare->json('proposal.action_name'))->toBe('create_draft_shipping')
        ->and($execPrepare->json('proposal.executable'))->toBeTrue()
        ->and($execPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and(Shipping::count())->toBe(0);

    $advPrepare = $this->postJson("/api/ai/proactive/alerts/{$advisoryAlert->id}/prepare-proposal")
        ->assertStatus(201);
    $advUuid = (string) $advPrepare->json('proposal.uuid');
    $advHash = (string) $advPrepare->json('proposal.proposal_hash');
    expect($advPrepare->json('proposal.module_key'))->toBe('shippings')
        ->and($advPrepare->json('proposal.action_name'))->toBe('review_shipping')
        ->and($advPrepare->json('proposal.executable'))->toBeFalse()
        ->and($advPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/confirm", [
        'proposal_hash' => $advHash,
        'acknowledged' => true,
    ])->assertStatus(200)->assertJsonPath('executable', false);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/execute", [
        'proposal_hash' => $advHash,
    ])->assertStatus(403)->assertJsonPath('code', 'execution_blocked_stage_4a');

    // 7d. Forbidden modules remain strictly blocked (403)
    /** @var AiMutationPermissionGuard $mutGuard */
    $mutGuard = app(AiMutationPermissionGuard::class);
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    foreach ([
        'supplier_invoices',
        'client_invoices',
        'supplier_payments',
        'client_payments',
        'warehouse_transfers',
        'inventories',
    ] as $blockedModule) {
        expect($mutGuard->isExecutionAllowedInCurrentStage($blockedModule))->toBeFalse();

        // Reject via Shippings endpoint
        $this->postJson('/api/ai/mutations/shippings/proposals', [
            'module_key' => $blockedModule,
            'action_name' => 'create_draft_shipping',
            'payload' => spValidShippingPayload($deps),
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

    // 7e. Execute the valid staged Shipping proposal and verify 7-year hash-chained audit
    $execUuid = (string) $execPrepare->json('proposal.uuid');
    $execHash = (string) $execPrepare->json('proposal.proposal_hash');
    $execChallenge = $execPrepare->json('proposal.challenge_phrase');
    $confirmExecBody = [
        'proposal_hash' => $execHash,
        'acknowledged' => true,
    ];
    if ($execPrepare->json('proposal.requires_challenge')) {
        $confirmExecBody['challenge_phrase'] = $execChallenge;
    }

    $this->postJson("/api/ai/mutations/proposals/{$execUuid}/confirm", $confirmExecBody)->assertStatus(200);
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
