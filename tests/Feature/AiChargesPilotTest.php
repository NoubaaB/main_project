<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiMutationProposalJob;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveRun;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\CompanySetting;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FiscalYearClosing;
use App\Models\Notification;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Observers\ModelChangeObserver;
use App\Rules\WarehouseStockScopeRule;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Mutations\ChargesMutationCatalog;
use App\Services\Ai\Tools\ProposeChargeMutationTool;
use App\Services\Charges\ChargesDomainService;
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
function cpRoleUser(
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
 * Full opt-in permissions for Charges pilot operator.
 *
 * @return array<int, string>
 */
function cpFullOperatorPermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
        'charges.view',
        'charges.create',
        'charges.edit',
        'charges.delete',
        'warehouses.view',
    ];
}

/**
 * Seed realistic Charges ERP dependencies (categories, fish type, warehouses, supplier, package).
 *
 * @return array{
 *   chargeCategory: ChargeCategory,
 *   altChargeCategory: ChargeCategory,
 *   detailCategory: DetailChargeCategory,
 *   altDetailCategory: DetailChargeCategory,
 *   supplier: Supplier,
 *   companyWarehouse: Warehouse,
 *   spareWarehouse: Warehouse,
 *   fishFamily: FishFamily,
 *   fishType: FishType,
 *   packageType: PackageType,
 *   productionCategory: ProductionCategory
 * }
 */
function cpSeedDependencies(): array
{
    $chargeCategory = ChargeCategory::create([
        'name' => 'Achat Poisson Frais ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_suppliers' => true,
    ]);

    $altChargeCategory = ChargeCategory::create([
        'name' => 'Charges Glace & Transport ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_suppliers' => true,
    ]);

    $detailCategory = DetailChargeCategory::create([
        'name_fr' => 'Matière Première Poisson',
        'name_en' => 'Raw Fish Purchase',
        'name_es' => 'Materia Prima Pescado',
        'charge_category_id' => $chargeCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $altDetailCategory = DetailChargeCategory::create([
        'name_fr' => 'Frais Logistique',
        'name_en' => 'Logistics Fee',
        'name_es' => 'Gastos Logistica',
        'charge_category_id' => $altChargeCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $supplier = Supplier::create([
        'name' => 'Pêcherie Atlantique ' . Str::random(5),
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Froide Société ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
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

    $fishType = FishType::create([
        'name_fr' => 'Sardine Atlantique',
        'name_en' => 'Atlantic Sardine',
        'name_es' => 'Sardina Atlántica',
        'name_in_invoice' => 'SARDINE',
        'fish_family_id' => $fishFamily->id,
    ]);

    $packageType = PackageType::create([
        'name_fr' => 'Caisse 20KG',
        'name_en' => 'Box 20KG',
        'name_es' => 'Caja 20KG',
        'size' => 20,
    ]);

    $productionCategory = ProductionCategory::create([
        'name' => 'Congélation Tunnel ' . Str::random(4),
    ]);

    return compact(
        'chargeCategory',
        'altChargeCategory',
        'detailCategory',
        'altDetailCategory',
        'supplier',
        'companyWarehouse',
        'spareWarehouse',
        'fishFamily',
        'fishType',
        'packageType',
        'productionCategory'
    );
}

/**
 * Build a valid create_draft_charge payload using seeded dependencies.
 *
 * @param array<string, mixed> $deps
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function cpValidChargePayload(array $deps, array $overrides = []): array
{
    $base = [
        'date' => now()->toDateString(),
        'charge_category_id' => $deps['chargeCategory']->id,
        'supplier_id' => $deps['supplier']->id,
        'reception_tracking_number' => ['REC-' . Str::upper(Str::random(6))],
        'tracking_onp_numbers' => ['ONP-' . Str::upper(Str::random(6))],
        'description' => 'Réception marée fraîche Dakhla',
        'currency' => 'MAD',
        'details' => [
            [
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 100.0,
                'unit_price' => 25.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 5,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ],
        ],
    ];

    return array_replace_recursive($base, $overrides);
}

/**
 * Stage, confirm, and optionally execute a Charges proposal via HTTP endpoints.
 *
 * @param array<string, mixed> $proposeBody
 * @return array{
 *   propose: \Illuminate\Testing\TestResponse,
 *   confirm: \Illuminate\Testing\TestResponse,
 *   execute: ?\Illuminate\Testing\TestResponse,
 *   proposal: AiMutationProposal
 * }
 */
function cpProposeConfirmExecute(
    $testCase,
    array $proposeBody,
    bool $execute = true,
    bool $async = false
): array {
    if (auth()->id()) {
        RateLimiter::clear('ai_att_up:' . auth()->id());
    }
    $proposeRes = $testCase->postJson('/api/ai/mutations/charges/proposals', $proposeBody);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $hash = (string) $proposeRes->json('proposal.proposal_hash');
    $requiresChallenge = (bool) $proposeRes->json('proposal.requires_challenge');
    $challengePhrase = $proposeRes->json('proposal.challenge_phrase');

    $confirmBody = [
        'proposal_hash' => $hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Verified Charges draft operation',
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
// 1. Kill switches, defaults & production environment block
// ─────────────────────────────────────────────────────────────────────────────

it('1. enforces default disabled kill switches and blocks Charges execution when execution_allowed=false or in production environment', function () {
    expect(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.allowed_modules'))->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash']);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('ChargesKillSwitchOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1a. enabled=false -> POST /api/ai/mutations/charges/proposals returns 423 with 0 DB writes
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ])
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'kill_switch_blocked',
        ]);

    expect(Charge::count())->toBe(0)
        ->and(DetailCharge::count())->toBe(0)
        ->and(WarehouseBalance::count())->toBe(0)
        ->and(AiMutationProposal::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->where('module_key', 'charges')->exists())->toBeTrue();

    // 1b. enabled=true, execution_allowed=false -> staging (201) + confirm (200) work, execute returns 423 execution_disabled
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', false);

    $stagedDisabled = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ], execute: true);

    $stagedDisabled['execute']
        ->assertStatus(423)
        ->assertJson([
            'ok' => false,
            'status' => 423,
            'code' => 'execution_disabled',
            'executed' => false,
        ]);

    expect(Charge::count())->toBe(0)
        ->and(WarehouseBalance::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $stagedDisabled['proposal']->uuid)->exists())->toBeTrue();

    // 1c. Simulated 'production' env even when enabled=true AND execution_allowed=true -> execute returns 423 execution_disabled
    config()->set('ai_mutations.execution_allowed', true);
    $prodProposal = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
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

        expect(Charge::count())->toBe(0)
            ->and(DetailCharge::count())->toBe(0)
            ->and(WarehouseBalance::count())->toBe(0);
    } finally {
        app()->detectEnvironment(static fn (): string => $origEnv);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Explicit opt-in RBAC & revocation checks
// ─────────────────────────────────────────────────────────────────────────────

it('2. enforces explicit opt-in ai.mutations.* RBAC, module permissions, mid-flight revocation, and tool exposure isolation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    /** @var ChargesDomainService $domain */
    $domain = app(ChargesDomainService::class);
    $seedActor = cpRoleUser('SeedChargeOwner', cpFullOperatorPermissions());
    $existingCharge = $domain->createDraftCharge(cpValidChargePayload($deps), $seedActor)['charge'];

    // 2a. Super admin WITHOUT explicit ai.mutations.propose / ai.mutations.execute is blocked (403)
    $superAdmin = cpRoleUser('Super Admin', [
        'ai_prompt.view',
        'ai.mutations.manage',
        'ai.manage',
        'charges.manage',
        'charges.view',
        'charges.create',
        'charges.edit',
        'charges.delete',
    ], isSuperAdmin: true, uniqueSuffix: false);

    /** @var AiProposalToolRegistry $proposalRegistry */
    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect($proposalRegistry->canExposeTools($superAdmin))->toBeFalse()
        ->and($proposalRegistry->getOpenAiToolDefinitions($superAdmin))->toBe([]);

    Sanctum::actingAs($superAdmin);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ])->assertStatus(403);

    // 2b. User with ai.mutations.propose (+ execute/high_impact/delete/bulk) but missing charges.create / charges.edit / charges.delete -> 403
    $noCreate = cpRoleUser('ChargesNoCreate', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.bulk', 'ai.mutations.high_impact',
        'charges.view', 'charges.edit', 'charges.delete',
    ]);
    Sanctum::actingAs($noCreate);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'bulk_create_draft_charges',
        'payload' => ['items' => [cpValidChargePayload($deps), cpValidChargePayload($deps)]],
    ])->assertStatus(403);

    $noEdit = cpRoleUser('ChargesNoEdit', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact',
        'charges.view', 'charges.create', 'charges.delete',
    ]);
    Sanctum::actingAs($noEdit);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'update_draft_charge',
        'payload' => ['charge_id' => $existingCharge->id, 'changes' => ['description' => 'Unauthorized edit']],
    ])->assertStatus(403);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'submit_draft_charge',
        'payload' => ['charge_id' => $existingCharge->id],
    ])->assertStatus(403);

    $noDelete = cpRoleUser('ChargesNoDelete', [
        'ai_prompt.view', 'ai.mutations.propose', 'ai.mutations.execute', 'ai.mutations.high_impact', 'ai.mutations.delete',
        'charges.view', 'charges.create', 'charges.edit',
    ]);
    Sanctum::actingAs($noDelete);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'cancel_draft_charge',
        'payload' => ['charge_id' => $existingCharge->id, 'reason' => 'No delete permission'],
    ])->assertStatus(403);

    // 2c. Revoking charges.edit between confirm and execute blocks execution (403) with audit log
    $revokableEditUser = cpRoleUser('RevokableChargesEdit', cpFullOperatorPermissions());
    Sanctum::actingAs($revokableEditUser);
    $editFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'update_draft_charge',
        'payload' => [
            'charge_id' => $existingCharge->id,
            'changes' => ['description' => 'Updated before edit revocation'],
        ],
    ], execute: false);

    $revokableEditUser->role->update([
        'permissions' => array_values(array_diff(cpFullOperatorPermissions(), ['charges.edit'])),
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

    expect($existingCharge->fresh()->description)->toBe('Réception marée fraîche Dakhla')
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $editFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2d. Revoking ai.mutations.execute between confirm and execute blocks execution (403) with audit log
    $revokableExecUser = cpRoleUser('RevokableMutExecute', cpFullOperatorPermissions());
    Sanctum::actingAs($revokableExecUser);
    $execFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'update_draft_charge',
        'payload' => [
            'charge_id' => $existingCharge->id,
            'changes' => ['description' => 'Updated before execute revocation'],
        ],
    ], execute: false);

    $revokableExecUser->role->update([
        'permissions' => array_values(array_diff(cpFullOperatorPermissions(), ['ai.mutations.execute'])),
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

    expect($existingCharge->fresh()->description)->toBe('Réception marée fraîche Dakhla')
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $execFlow['proposal']->uuid)->exists())->toBeTrue();

    // 2e. User with ONLY charges.view + ai.mutations.propose sees ONLY propose_charge_mutation (not propose_spare_part_mutation)
    $chargesViewProposer = cpRoleUser('ChargesViewProposer', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'charges.view',
    ]);

    $toolDefs = $proposalRegistry->getOpenAiToolDefinitions($chargesViewProposer);
    $toolNames = array_map(static fn (array $d): string => (string) ($d['function']['name'] ?? ''), $toolDefs);

    expect($toolNames)->toEqualCanonicalizing(['propose_charge_mutation', 'propose_data_entry_batch'])
        ->and($toolNames)->not->toContain('propose_spare_part_mutation')
        ->and($toolNames)->not->toContain('propose_production_mutation')
        ->and($toolNames)->not->toContain('propose_shipping_mutation');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Financial safeguards
// ─────────────────────────────────────────────────────────────────────────────

it('3a. recomputes server-side MAD totals & MoroccanTaxService TVA (Casablanca 20%, Dakhla 0%, explicit rate) ignoring forged client totals', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('TaxAndTotalsOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Casablanca standard 20% TVA + forged client total_price, tva_amount, total_ttc
    CompanySetting::setValue('company_city', 'Casablanca');
    CompanySetting::setValue('company_tva_regime', 'auto');
    CompanySetting::setValue('company_tva_rate', null);

    $casaPayload = cpValidChargePayload($deps, [
        'total_price' => 1.0,
        'tva_amount' => 0.0,
        'total_ttc' => 1.0,
        'details' => [[
            'detail_charge_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['fishType']->id,
            'weight' => 100.0,
            'unit_price' => 25.0,
            'total_price' => 9.99,
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]);

    $casaFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => $casaPayload,
    ]);

    $casaProp = $casaFlow['propose']->json('proposal');
    expect($casaProp['preview_summary']['financial_summary']['client_totals_overridden'] ?? false)->toBeTrue()
        ->and($casaProp['preview_summary']['warnings'] ?? [])->not->toBeEmpty()
        ->and((float) $casaProp['preview_summary']['financial_summary']['subtotal_ht'])->toBe(2500.0)
        ->and((float) $casaProp['preview_summary']['financial_summary']['tva_rate'])->toBe(20.0)
        ->and((float) $casaProp['preview_summary']['financial_summary']['tva_amount'])->toBe(500.0)
        ->and((float) $casaProp['preview_summary']['financial_summary']['total_ttc'])->toBe(3000.0);

    $casaFlow['execute']->assertStatus(200);
    $casaCharge = Charge::findOrFail((int) $casaFlow['execute']->json('execution_result.charge_id'));
    expect((float) $casaCharge->total_price)->toBe(2500.0)
        ->and((float) $casaCharge->tva_rate)->toBe(20.0)
        ->and((float) $casaCharge->tva_amount)->toBe(500.0)
        ->and((float) $casaCharge->total_ttc)->toBe(3000.0)
        ->and((bool) $casaCharge->allow_invoice)->toBeFalse()
        ->and($casaCharge->invoice_id)->toBeNull();

    // 2. Explicit tva_rate (10% reduced rate) under Casablanca
    $explicitFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'tva_rate' => 10.0,
            'tva_amount' => 999.0,
            'total_ttc' => 999.0,
        ]),
    ]);
    $explicitFlow['execute']->assertStatus(200);
    $explicitCharge = Charge::findOrFail((int) $explicitFlow['execute']->json('execution_result.charge_id'));
    expect((float) $explicitCharge->total_price)->toBe(2500.0)
        ->and((float) $explicitCharge->tva_rate)->toBe(10.0)
        ->and((float) $explicitCharge->tva_amount)->toBe(250.0)
        ->and((float) $explicitCharge->total_ttc)->toBe(2750.0);

    // 3. Dakhla 0% Hors Champ TVA
    CompanySetting::setValue('company_city', 'Dakhla');
    CompanySetting::setValue('company_tva_regime', 'auto');

    $dakhlaFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'tva_amount' => 500.0,
            'total_ttc' => 3000.0,
        ]),
    ]);
    $dakhlaFlow['execute']->assertStatus(200);
    $dakhlaCharge = Charge::findOrFail((int) $dakhlaFlow['execute']->json('execution_result.charge_id'));
    expect((float) $dakhlaCharge->total_price)->toBe(2500.0)
        ->and((float) $dakhlaCharge->tva_rate)->toBe(0.0)
        ->and((float) $dakhlaCharge->tva_amount)->toBe(0.0)
        ->and((float) $dakhlaCharge->total_ttc)->toBe(2500.0);
});

it('3b. rejects non-MAD currency, prohibited keys (invoice_id, allow_invoice, payment_id, raw_sql, etc.), bounds, and spare_parts warehouse while creating merchandise WarehouseBalance', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('SafeguardsValidator', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. Non-MAD currency -> 422
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, ['currency' => 'EUR']),
    ])->assertStatus(422);

    // 2. Prohibited keys & allow_invoice -> 422
    foreach ([
        'invoice_id' => 1,
        'supplier_invoice_id' => 2,
        'payment_id' => 3,
        'ledger_entry' => ['debit' => 100],
        'hard_delete' => true,
        'force_delete' => true,
        'raw_sql' => 'DELETE FROM charges',
        'allow_invoice' => true,
    ] as $key => $val) {
        $this->postJson('/api/ai/mutations/charges/proposals', [
            'action_name' => 'create_draft_charge',
            'payload' => array_merge(cpValidChargePayload($deps), [$key => $val]),
        ])->assertStatus(422);
    }

    // 3. Financial & operational bounds: max_unit_price_mad, max_weight_kg, max_single_charge_mad, max_line_items, future date
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'weight' => 10,
                'unit_price' => 150000, // > 100,000 max_unit_price_mad
            ]],
        ]),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'weight' => 600000, // > 500,000 max_weight_kg
                'unit_price' => 5,
            ]],
        ]),
    ])->assertStatus(422);

    // Exceeds max_single_charge_mad (5,000,000 MAD) within valid unit_price/weight bounds (100 * 60000 = 6,000,000)
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'weight' => 100,
                'unit_price' => 60000,
            ]],
        ]),
    ])->assertStatus(422);

    // Exceeds max_line_items
    config()->set('ai_mutations.charges.max_line_items', 2);
    $threeLines = [];
    for ($i = 0; $i < 3; $i++) {
        $threeLines[] = [
            'detail_charge_category_id' => $deps['detailCategory']->id,
            'weight' => 10,
            'unit_price' => 20,
        ];
    }
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, ['details' => $threeLines]),
    ])->assertStatus(422);
    config()->set('ai_mutations.charges.max_line_items', 50);

    // Future date -> 422
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'date' => now()->addDay()->toDateString(),
        ]),
    ])->assertStatus(422);

    // 4. Rejects spare_parts warehouse (WarehouseStockScopeRule::SCOPE_MERCHANDISE) -> 422
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 50,
                'unit_price' => 20,
                'warehouse_id' => $deps['spareWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ])->assertStatus(422);

    expect(Charge::count())->toBe(0)
        ->and(WarehouseBalance::count())->toBe(0);

    // 5. Allows company merchandise warehouse and creates accurate WarehouseBalance stock_in
    $okFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 120.5,
                'unit_price' => 30.0,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 6,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ]);
    $okFlow['execute']->assertStatus(200);

    $chargeId = (int) $okFlow['execute']->json('execution_result.charge_id');
    $detail = DetailCharge::where('charge_id', $chargeId)->firstOrFail();
    $balance = WarehouseBalance::where('source_type', 'DetailCharge')
        ->where('source_id', $detail->id)
        ->firstOrFail();

    expect((int) $balance->warehouse_id)->toBe($deps['companyWarehouse']->id)
        ->and($balance->warehouse_operation)->toBe('stock_in')
        ->and((float) $balance->total_weight)->toBe(120.5)
        ->and((float) $balance->remaining_weight)->toBe(120.5)
        ->and((float) $balance->unit_price)->toBe(30.0)
        ->and((float) $balance->total_price)->toBe(3615.0);
});

it('3c. enforces supplier PlafondService (block vs warn+RISK_HIGH), FiscalYearClosing lock, and duplicate tracking number detection', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('PlafondFiscalDupOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 1. PlafondService: block_on_plafond=true blocks (422); block_on_plafond=false warns + RISK_HIGH (requires_challenge=true)
    $deps['supplier']->update([
        'enable_plafond' => true,
        'plafond_amount' => 10000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => true,
    ]);

    $overPlafondPayload = cpValidChargePayload($deps, [
        'details' => [[
            'detail_charge_category_id' => $deps['detailCategory']->id,
            'stockable_type' => 'FishType',
            'stockable_id' => $deps['fishType']->id,
            'weight' => 400.0,
            'unit_price' => 30.0, // 12,000 MAD >= 10,000 plafond
            'warehouse_id' => $deps['companyWarehouse']->id,
            'warehouse_operation' => 'stock_in',
        ]],
    ]);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => $overPlafondPayload,
    ])->assertStatus(422);

    $deps['supplier']->update(['block_on_plafond' => false]);
    $warnRes = $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => $overPlafondPayload,
    ])->assertStatus(201);

    expect($warnRes->json('proposal.risk_level'))->toBe(AiMutationProposal::RISK_HIGH)
        ->and($warnRes->json('proposal.requires_challenge'))->toBeTrue()
        ->and($warnRes->json('proposal.preview_summary.financial_summary.plafond.is_reached'))->toBeTrue()
        ->and($warnRes->json('proposal.preview_summary.financial_summary.plafond.is_blocked'))->toBeFalse()
        ->and(implode(' ', (array) $warnRes->json('proposal.preview_summary.warnings')))->toContain('plafond');

    // Reset supplier plafond for remaining checks
    $deps['supplier']->update(['enable_plafond' => false]);

    // 2. Duplicate (charge_category_id, reception_tracking_number) & (charge_category_id, tracking_onp_numbers) detection
    $seeded = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'reception_tracking_number' => ['REC-UNIQ-100'],
            'tracking_onp_numbers' => ['ONP-UNIQ-200'],
        ]),
    ]);
    $seeded['execute']->assertStatus(200);
    $existingChargeId = (int) $seeded['execute']->json('execution_result.charge_id');

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'reception_tracking_number' => ['REC-UNIQ-100'],
            'tracking_onp_numbers' => ['ONP-OTHER-999'],
        ]),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'reception_tracking_number' => ['REC-OTHER-999'],
            'tracking_onp_numbers' => ['ONP-UNIQ-200'],
        ]),
    ])->assertStatus(422);

    // 3. Closed FiscalYearClosing lock (422) on create, update, submit, and cancel
    FiscalYearClosing::create([
        'year' => (int) now()->year,
        'closing_date' => now()->toDateString(),
        'total_invoices' => 0,
        'total_payments' => 0,
        'carried_forward' => 0,
        'is_closed' => true,
    ]);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'update_draft_charge',
        'payload' => [
            'charge_id' => $existingChargeId,
            'changes' => ['description' => 'Closed year update attempt'],
        ],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'submit_draft_charge',
        'payload' => ['charge_id' => $existingChargeId],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'cancel_draft_charge',
        'payload' => ['charge_id' => $existingChargeId, 'reason' => 'Closed year cancel attempt'],
    ])->assertStatus(422);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Full Charge state transitions, locking & no direct ledger/invoice posting
// ─────────────────────────────────────────────────────────────────────────────

it('4. executes full Charge lifecycle (create -> update -> submit -> cancel), enforces invoice/production locks, and blocks prohibited operations', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('LifecycleChargesOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    // 4a. create_draft_charge -> allow_invoice=false, invoice_id=null, DetailCharge + WarehouseBalance
    $createFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'details' => [[
                'detail_charge_category_id' => $deps['detailCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 100.0,
                'unit_price' => 20.0,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ]),
    ]);
    $createFlow['execute']->assertStatus(200);
    $chargeId = (int) $createFlow['execute']->json('execution_result.charge_id');
    $charge = Charge::with('detailCharges')->findOrFail($chargeId);
    $oldDetailId = (int) $charge->detailCharges->firstOrFail()->id;

    expect((bool) $charge->allow_invoice)->toBeFalse()
        ->and($charge->invoice_id)->toBeNull()
        ->and((float) $charge->total_price)->toBe(2000.0)
        ->and(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $oldDetailId)->count())->toBe(1);

    // 4b. update_draft_charge -> reverses old WarehouseBalance, creates new WarehouseBalance, recomputes totals, allow_invoice stays false
    $updateFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'update_draft_charge',
        'payload' => [
            'charge_id' => $chargeId,
            'changes' => [
                'description' => 'Quantité corrigée après pesée',
                'details' => [[
                    'detail_charge_category_id' => $deps['detailCategory']->id,
                    'stockable_type' => 'FishType',
                    'stockable_id' => $deps['fishType']->id,
                    'weight' => 150.0,
                    'unit_price' => 22.0,
                    'warehouse_id' => $deps['companyWarehouse']->id,
                    'warehouse_operation' => 'stock_in',
                ]],
            ],
        ],
    ]);
    $updateFlow['execute']->assertStatus(200);

    $charge = $charge->fresh(['detailCharges']);
    $newDetailId = (int) $charge->detailCharges->firstOrFail()->id;
    expect($newDetailId)->not->toBe($oldDetailId)
        ->and((bool) $charge->allow_invoice)->toBeFalse()
        ->and($charge->invoice_id)->toBeNull()
        ->and((float) $charge->total_price)->toBe(3300.0)
        ->and(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $oldDetailId)->count())->toBe(0)
        ->and(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $newDetailId)->count())->toBe(1)
        ->and((float) WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $newDetailId)->firstOrFail()->total_weight)->toBe(150.0);

    // 4c. submit_draft_charge -> requires ai.mutations.high_impact + typed challenge, flips allow_invoice false->true, 0 invoices/payments
    $noHighImpact = cpRoleUser('NoHighImpactSubmitter', array_values(array_diff(cpFullOperatorPermissions(), ['ai.mutations.high_impact'])));
    Sanctum::actingAs($noHighImpact);
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'submit_draft_charge',
        'payload' => ['charge_id' => $chargeId],
    ])->assertStatus(403);

    Sanctum::actingAs($user);
    $submitFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'submit_draft_charge',
        'payload' => ['charge_id' => $chargeId, 'notes' => 'Prêt pour facturation'],
    ]);
    expect($submitFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $submitFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $submitFlow['execute']->assertStatus(200);

    expect((bool) $charge->fresh()->allow_invoice)->toBeTrue()
        ->and($charge->fresh()->invoice_id)->toBeNull()
        ->and(SupplierInvoice::count())->toBe(0)
        ->and(SupplierPayment::count())->toBe(0);

    // 4d. cancel_draft_charge -> requires charges.delete + ai.mutations.high_impact + typed challenge; soft-deletes & reverses WarehouseBalance
    $toCancelFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ]);
    $cancelChargeId = (int) $toCancelFlow['execute']->json('execution_result.charge_id');
    $cancelDetailId = (int) DetailCharge::where('charge_id', $cancelChargeId)->firstOrFail()->id;
    expect(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $cancelDetailId)->count())->toBe(1);

    $cancelFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'cancel_draft_charge',
        'payload' => ['charge_id' => $cancelChargeId, 'reason' => 'Saisie annulée'],
    ]);
    expect($cancelFlow['propose']->json('proposal.requires_challenge'))->toBeTrue()
        ->and((string) $cancelFlow['propose']->json('proposal.challenge_phrase'))->toStartWith('CONFIRM-');
    $cancelFlow['execute']->assertStatus(200);

    $trashedCharge = Charge::withTrashed()->findOrFail($cancelChargeId);
    expect(Charge::find($cancelChargeId))->toBeNull()
        ->and($trashedCharge->deleted_at)->not->toBeNull()
        ->and(WarehouseBalance::where('source_type', 'DetailCharge')->where('source_id', $cancelDetailId)->count())->toBe(0);

    // 4e. Blocks update, submit, cancel on invoiced charges (invoice_id !== null)
    $supplierInvoice = SupplierInvoice::create([
        'date' => now()->toDateString(),
        'supplier_id' => $deps['supplier']->id,
        'tracking_numbers' => ['FAC-LOCK-01'],
        'type_invoice' => 'local',
    ]);
    $invoicedChargeFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ]);
    $invoicedChargeId = (int) $invoicedChargeFlow['execute']->json('execution_result.charge_id');
    Charge::whereKey($invoicedChargeId)->update(['allow_invoice' => true, 'invoice_id' => $supplierInvoice->id]);

    foreach (['update_draft_charge', 'submit_draft_charge', 'cancel_draft_charge'] as $lockedAction) {
        RateLimiter::clear('ai_att_up:' . $user->id);
        $payload = $lockedAction === 'update_draft_charge'
            ? ['charge_id' => $invoicedChargeId, 'changes' => ['description' => 'Locked invoiced edit']]
            : ['charge_id' => $invoicedChargeId];

        $this->postJson('/api/ai/mutations/charges/proposals', [
            'action_name' => $lockedAction,
            'payload' => $payload,
        ])->assertStatus(422);
    }

    // 4f. Blocks update and cancel on production-linked charges
    $prodChargeFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ]);
    $prodChargeId = (int) $prodChargeFlow['execute']->json('execution_result.charge_id');
    Production::create([
        'date' => now()->toDateString(),
        'production_category_id' => $deps['productionCategory']->id,
        'charge_id' => $prodChargeId,
        'supplier_id' => $deps['supplier']->id,
        'total_weight' => 100,
        'total_price' => 2500,
    ]);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'update_draft_charge',
        'payload' => ['charge_id' => $prodChargeId, 'changes' => ['description' => 'Prod locked']],
    ])->assertStatus(422);

    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'cancel_draft_charge',
        'payload' => ['charge_id' => $prodChargeId, 'reason' => 'Prod locked cancel'],
    ])->assertStatus(422);

    // 4g. Blocks prohibited hard_delete / raw_sql / generic_eloquent
    foreach (['hard_delete', 'raw_sql', 'generic_eloquent'] as $prohibitedOp) {
        $this->postJson('/api/ai/mutations/charges/proposals', [
            'action_name' => 'cancel_draft_charge',
            'operation_type' => $prohibitedOp,
            'payload' => ['charge_id' => $chargeId],
        ])->assertStatus(422);
    }

    expect(AiMutationAuditLog::where('event_type', 'prohibited_operation_blocked')->count())->toBeGreaterThanOrEqual(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Optimistic concurrency, idempotency, hash binding & expiry
// ─────────────────────────────────────────────────────────────────────────────

it('5. enforces optimistic concurrency (409 + 0 broadcasts), idempotent replay (200), hash mismatch (409), and TTL expiry (409)', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('ConcurrencyIdemOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // 5a. Concurrent edit between propose/confirm and execute -> 409 concurrency_conflict & 0 domain broadcasts
    $initial = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
    ]);
    $chargeId = (int) $initial['execute']->json('execution_result.charge_id');

    $updateFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'update_draft_charge',
        'payload' => [
            'charge_id' => $chargeId,
            'changes' => ['description' => 'Stale update attempt'],
        ],
    ], execute: false);

    // Concurrent external mutation (linking to SupplierInvoice or modifying charge)
    $inv = SupplierInvoice::create([
        'date' => now()->toDateString(),
        'supplier_id' => $deps['supplier']->id,
        'tracking_numbers' => ['FAC-CONC-01'],
        'type_invoice' => 'local',
    ]);
    Charge::whereKey($chargeId)->update(['invoice_id' => $inv->id, 'allow_invoice' => true]);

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
        ->filter(static fn (ModelChanged $e): bool => in_array($e->model, ['Charge', 'WarehouseBalance'], true));
    expect($domainBroadcasts)->toHaveCount(0)
        ->and($updateFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_CONFLICT);

    // 5b. Double POST /execute -> 200 idempotent replay without duplicate Charge or WarehouseBalance rows
    $idemFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'idempotency_key' => 'cp-idem-' . Str::random(8),
        'payload' => cpValidChargePayload($deps),
    ]);
    $idemFlow['execute']->assertStatus(200)->assertJsonPath('idempotent_replay', false);
    $chargesBeforeReplay = Charge::count();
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

    expect(Charge::count())->toBe($chargesBeforeReplay)
        ->and(WarehouseBalance::count())->toBe($balancesBeforeReplay)
        ->and(AiMutationAuditLog::where('event_type', 'execution_idempotent_replay')->where('proposal_uuid', $idemFlow['proposal']->uuid)->exists())->toBeTrue();

    // 5c. Hash mismatch (409)
    $hashFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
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
    $expFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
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
// 6. Bulk bulk_create_draft_charges (sync + queued chunked + all-or-nothing rollback)
// ─────────────────────────────────────────────────────────────────────────────

it('6a. executes sync bulk_create_draft_charges with reject vs skip duplicate policies and consolidated broadcast', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 10);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('BulkSyncOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    // Seed an existing charge to trigger DB duplicate detection
    $existing = cpProposeConfirmExecute($this, [
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps, [
            'reception_tracking_number' => ['REC-DB-DUP'],
            'tracking_onp_numbers' => ['ONP-DB-DUP'],
        ]),
    ]);
    $existing['execute']->assertStatus(200);

    // 1. duplicate_policy='reject' rejects DB duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'bulk_create_draft_charges',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-NEW-1'], 'tracking_onp_numbers' => ['ONP-NEW-1']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-DB-DUP'], 'tracking_onp_numbers' => ['ONP-NEW-2']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Charge::count())->toBe(1);

    // 2. duplicate_policy='reject' rejects intra-batch duplicate -> 0 new rows
    $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'bulk_create_draft_charges',
        'duplicate_policy' => 'reject',
        'payload' => [
            'items' => [
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-INTRA-1'], 'tracking_onp_numbers' => ['ONP-INTRA-1']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-INTRA-1'], 'tracking_onp_numbers' => ['ONP-INTRA-2']]),
            ],
        ],
    ])->assertStatus(422);
    expect(Charge::count())->toBe(1);

    // 3. duplicate_policy='skip' skips DB + intra-batch duplicates and creates remaining valid drafts with consolidated broadcast
    Event::fake([ModelChanged::class]);

    $skipFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_charges',
        'duplicate_policy' => 'skip',
        'payload' => [
            'items' => [
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-DB-DUP'], 'tracking_onp_numbers' => ['ONP-SKIP-1']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-KEEP-1'], 'tracking_onp_numbers' => ['ONP-KEEP-1']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-KEEP-1'], 'tracking_onp_numbers' => ['ONP-KEEP-DUP']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-KEEP-2'], 'tracking_onp_numbers' => ['ONP-KEEP-2']]),
            ],
        ],
    ]);

    $skipFlow['execute']
        ->assertStatus(200)
        ->assertJsonPath('execution_result.created_count', 2)
        ->assertJsonPath('execution_result.skipped_count', 2);

    expect(Charge::count())->toBe(3)
        ->and(WarehouseBalance::count())->toBe(3);

    $chargeBroadcasts = Event::dispatched(ModelChanged::class)->map(static fn ($args) => $args[0])
        ->filter(static fn (ModelChanged $e): bool => $e->model === 'Charge');

    expect($chargeBroadcasts)->toHaveCount(1)
        ->and($chargeBroadcasts->first()->recordData['is_bulk_summary'] ?? false)->toBeTrue();
});

it('6b. queues bulk_create_draft_charges (> sync_bulk_threshold) on database/ai-mutations, executes atomically, and rolls back ALL items on mid-batch failure', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.sync_bulk_threshold', 2);
    config()->set('ai_mutations.bulk_chunk_size', 2);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('BulkQueuedOp', cpFullOperatorPermissions());
    Sanctum::actingAs($user);

    Queue::fake();

    // 1. Queued bulk (3 items > threshold 2) -> 202 queued on database / ai-mutations -> executes all 3 atomically
    $queuedFlow = cpProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_charges',
        'payload' => [
            'items' => [
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-Q-1'], 'tracking_onp_numbers' => ['ONP-Q-1']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-Q-2'], 'tracking_onp_numbers' => ['ONP-Q-2']]),
                cpValidChargePayload($deps, ['reception_tracking_number' => ['REC-Q-3'], 'tracking_onp_numbers' => ['ONP-Q-3']]),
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
        ->and(Charge::count())->toBe(3)
        ->and(DetailCharge::count())->toBe(3)
        ->and(WarehouseBalance::count())->toBe(3);

    // 2. Mid-batch failure (item 3 fails plafond/validation after chunk 1 writes items 1 & 2) rolls back ALL 3 items atomically
    $rollbackSupplier = Supplier::create([
        'name' => 'Fournisseur Plafond Batch ' . Str::random(4),
        'payment_delay_days' => 30,
        'enable_plafond' => true,
        'plafond_amount' => 10000.0,
        'plafond_mode' => 'monthly',
        'block_on_plafond' => false,
    ]);

    $failBatch = cpProposeConfirmExecute($this, [
        'action_name' => 'bulk_create_draft_charges',
        'payload' => [
            'items' => [
                cpValidChargePayload($deps, [
                    'supplier_id' => $rollbackSupplier->id,
                    'reception_tracking_number' => ['REC-RB-1'],
                    'tracking_onp_numbers' => ['ONP-RB-1'],
                ]),
                cpValidChargePayload($deps, [
                    'supplier_id' => $rollbackSupplier->id,
                    'reception_tracking_number' => ['REC-RB-2'],
                    'tracking_onp_numbers' => ['ONP-RB-2'],
                ]),
                cpValidChargePayload($deps, [
                    'supplier_id' => $rollbackSupplier->id,
                    'reception_tracking_number' => ['REC-RB-3'],
                    'tracking_onp_numbers' => ['ONP-RB-3'],
                ]),
            ],
        ],
    ], execute: true, async: false);

    $failBatch['execute']->assertStatus(202);
    $failProp = $failBatch['proposal']->fresh();

    // Turn on block_on_plafond and lower ceiling so item 3 trips PlafondService inside chunk 2 after chunk 1 created items 1-2
    $rollbackSupplier->update([
        'block_on_plafond' => true,
        'plafond_amount' => 6000.0, // 2500 + 2500 = 5000 ok; + 2500 = 7500 >= 6000 blocked on item 3!
    ]);

    (new ExecuteAiMutationProposalJob((int) $failProp->id, (int) $user->id))
        ->handle(app(AiMutationExecutionService::class));

    expect($failProp->fresh()->status)->toBe(AiMutationProposal::STATUS_FAILED)
        ->and(Charge::where('supplier_id', $rollbackSupplier->id)->count())->toBe(0)
        ->and(Charge::count())->toBe(3)
        ->and(WarehouseBalance::count())->toBe(3);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Tool, Proactive & Scope Isolation + 7-Year Hash-Chained Audit
// ─────────────────────────────────────────────────────────────────────────────

it('7. keeps AiToolRegistry strictly 13 read-only tools, stages ProposeChargeMutationTool & Proactive handoffs safely, blocks out-of-scope modules, and passes 7-year hash-chain verification', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_proactive.enabled', true);

    $deps = cpSeedDependencies();
    $user = cpRoleUser('ScopeAndAuditOp', array_merge(cpFullOperatorPermissions(), [
        'ai.proactive.view',
        'production.view',
        'production.create',
        'shippings.view',
        'shippings.create',
        'supplier_invoices.view',
        'supplier_invoices.settlement',
        'client_invoices.view',
    ]));
    Sanctum::actingAs($user);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    // 7a. AiToolRegistry remains exact 13 read-only tools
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

    // 7b. ProposeChargeMutationTool::execute() stages awaiting_confirmation with executed:false and 0 DB writes
    /** @var ProposeChargeMutationTool $chargeTool */
    $chargeTool = app(ProposeChargeMutationTool::class);
    $validatedArgs = $chargeTool->validateArguments([
        'action_name' => 'create_draft_charge',
        'payload' => cpValidChargePayload($deps),
        'summary' => 'Stage draft charge from tool',
    ]);
    expect($validatedArgs['valid'])->toBeTrue();

    $toolRes = $chargeTool->execute($user, $validatedArgs['arguments']);
    expect($toolRes['ok'])->toBeTrue()
        ->and($toolRes['executed'])->toBeFalse()
        ->and($toolRes['awaiting_confirmation'])->toBeTrue()
        ->and($toolRes['module_key'])->toBe('charges')
        ->and($toolRes['action_name'])->toBe('create_draft_charge')
        ->and(Charge::count())->toBe(0);

    // 7c. Proactive handoff: allowlisted create_draft_charge -> executable=true; advisory charges.review_settlement -> executable=false
    $run = AiProactiveRun::create([
        'run_uuid' => (string) Str::uuid(),
        'trigger_mode' => AiProactiveRun::TRIGGER_MANUAL,
        'monitor_key' => 'charges',
        'status' => AiProactiveRun::STATUS_COMPLETED,
        'started_at' => now(),
        'finished_at' => now(),
    ]);

    $execAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'charges',
        'category' => 'charges_draft_suggestion',
        'severity' => AiProactiveAlert::SEVERITY_MEDIUM,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => 'cp-exec-alert-' . Str::random(8),
        'title' => 'Reception ready for draft charge',
        'summary' => 'Stage draft charge for incoming sardine lot.',
        'entity_type' => 'charge',
        'entity_id' => 0,
        'recommended_action' => [
            'module' => 'charges',
            'action_type' => 'charges.create_draft_charge',
            'action_name' => 'create_draft_charge',
            'executable' => true,
            'prefill' => cpValidChargePayload($deps),
        ],
    ]);

    $advisoryAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $run->id,
        'monitor_key' => 'overdue_invoices',
        'category' => AiProactiveAlert::CATEGORY_OVERDUE_INVOICES,
        'severity' => AiProactiveAlert::SEVERITY_HIGH,
        'required_permission' => 'supplier_invoices.view|supplier_invoices.settlement',
        'module_key' => 'charges',
        'fingerprint' => 'cp-adv-alert-' . Str::random(8),
        'title' => 'Overdue supplier settlement review',
        'summary' => 'Advisory review only.',
        'entity_type' => 'supplier_invoice',
        'entity_id' => 1,
        'recommended_action' => [
            'module' => 'charges',
            'action_type' => 'charges.review_settlement',
            'executable' => false,
            'prefill' => ['supplier_id' => $deps['supplier']->id],
        ],
    ]);

    $execPrepare = $this->postJson("/api/ai/proactive/alerts/{$execAlert->id}/prepare-proposal")
        ->assertStatus(201);
    expect($execPrepare->json('proposal.module_key'))->toBe('charges')
        ->and($execPrepare->json('proposal.action_name'))->toBe('create_draft_charge')
        ->and($execPrepare->json('proposal.executable'))->toBeTrue()
        ->and($execPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and(Charge::count())->toBe(0);

    $advPrepare = $this->postJson("/api/ai/proactive/alerts/{$advisoryAlert->id}/prepare-proposal")
        ->assertStatus(201);
    $advUuid = (string) $advPrepare->json('proposal.uuid');
    $advHash = (string) $advPrepare->json('proposal.proposal_hash');
    expect($advPrepare->json('proposal.module_key'))->toBe('charges')
        ->and($advPrepare->json('proposal.executable'))->toBeFalse()
        ->and($advPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/confirm", [
        'proposal_hash' => $advHash,
        'acknowledged' => true,
    ])->assertStatus(200)->assertJsonPath('executable', false);

    $this->postJson("/api/ai/mutations/proposals/{$advUuid}/execute", [
        'proposal_hash' => $advHash,
    ])->assertStatus(403)->assertJsonPath('code', 'execution_blocked_stage_4a');

    // 7d. Out-of-scope modules remain strictly blocked (403)
    /** @var AiMutationPermissionGuard $mutGuard */
    $mutGuard = app(AiMutationPermissionGuard::class);
    /** @var AiMutationProposalService $proposalService */
    $proposalService = app(AiMutationProposalService::class);

    foreach ([
        'warehouse_transfers',
        'inventories',
        'supplier_invoices',
        'client_invoices',
        'supplier_payments',
        'client_payments',
    ] as $blockedModule) {
        expect($mutGuard->isExecutionAllowedInCurrentStage($blockedModule))->toBeFalse();

        // Reject via Charges endpoint
        $this->postJson('/api/ai/mutations/charges/proposals', [
            'module_key' => $blockedModule,
            'action_name' => 'create_draft_charge',
            'payload' => cpValidChargePayload($deps),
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

    // 7e. Execute the valid staged Charges proposal and verify 7-year hash-chained audit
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
