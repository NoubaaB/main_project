<?php

use App\Events\ModelChanged;
use App\Jobs\ExecuteAiDataEntryBatchJob;
use App\Models\AiDataEntryBatch;
use App\Models\AiDataEntryChunk;
use App\Models\AiMutationAuditLog;
use App\Models\AiMutationProposal;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\Client;
use App\Models\Corporal;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\Fishery;
use App\Models\FortnightActivity;
use App\Models\GuanoType;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\Role;
use App\Models\Section;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\DataEntry\AiDataEntryExecutionService;
use App\Services\Ai\Mutations\AiMutationAuditService;
use App\Services\Ai\Mutations\AiMutationExecutionService;
use App\Services\Ai\Mutations\AiMutationPermissionGuard;
use App\Services\Ai\Mutations\AiMutationProposalService;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    Storage::fake('local');
    ModelChangeObserver::resetMutes();
    // Prevent single-process PHPUnit heap accumulation across hundreds of preceding
    // tests from prematurely tripping the 192 MB worker chunk continuation budget.
    config()->set(
        'ai_mutations.data_entry.chunk_memory_mb',
        max(512, (int) ceil(memory_get_usage(true) / (1024 * 1024)) + 256)
    );
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
    Carbon::setTestNow();
});

/**
 * @param array<int, string> $permissions
 */
function s5acRoleUser(
    string $roleName,
    array $permissions = [],
    bool $isSuperAdmin = false,
    bool $isActive = true
): User {
    $role = Role::create([
        'name' => $roleName . ' ' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * @return array<int, string>
 */
function s5acFullPermissions(): array
{
    return [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'ai.mutations.delete',
        'ai.mutations.view_audit',
        'workforce.view',
        'workforce.fortnight',
        'workforce.create',
        'workforce.edit',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
        'spare_parts.stock_in',
        'spare_parts.stock_out',
        'charges.view',
        'charges.create',
        'charges.edit',
        'charges.delete',
        'production.view',
        'production.create',
        'production.edit',
        'production.delete',
        'shippings.view',
        'shippings.create',
        'shippings.edit',
        'shippings.delete',
        'warehouses.view',
        'settings.fish',
        'settings.manage',
    ];
}

/**
 * @return array{workforces: array<int, Workforce>, section: Section, corporal: Corporal}
 */
function s5acSeedWorkforceFixtures(int $workforceCount = 4): array
{
    $section = Section::create([
        'name' => 'S5AC Section ' . Str::random(4),
        'daily_price' => 150.00,
        'is_price_modifiable' => true,
    ]);

    $corporal = Corporal::create([
        'full_name' => 'S5AC Caporal ' . Str::random(4),
        'sex' => 'male',
        'daily_price' => 180.00,
    ]);

    $workforces = [];
    for ($i = 1; $i <= $workforceCount; $i++) {
        $workforces[] = Workforce::create([
            'full_name' => "S5AC Worker {$i}",
            'matricule' => 'S5AC-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '-' . Str::random(3),
            'sex' => $i % 2 === 0 ? 'female' : 'male',
            'daily_price' => 120.00,
        ]);
    }

    return [
        'workforces' => $workforces,
        'section' => $section,
        'corporal' => $corporal,
    ];
}

/**
 * @param array{workforces: array<int, Workforce>, section: Section, corporal: Corporal} $fixtures
 * @return array<int, array<string, mixed>>
 */
function s5acBuildWorkforceRows(array $fixtures, int $count, string $startDate = '2026-10-01', float $price = 150.0): array
{
    $rows = [];
    $baseDate = Carbon::parse($startDate);
    $wfList = $fixtures['workforces'];
    $wfCount = count($wfList);

    for ($i = 0; $i < $count; $i++) {
        $wf = $wfList[$i % $wfCount];
        $dayOffset = intdiv($i, $wfCount);
        $rows[] = [
            'workforce_id' => $wf->id,
            'date' => $baseDate->copy()->addDays($dayOffset)->toDateString(),
            'section_id' => $fixtures['section']->id,
            'price' => $price,
        ];
    }

    return $rows;
}

/**
 * Confirm a staged proposal using its canonical hash + bound challenge phrase.
 */
function s5acConfirmProposal(\Tests\TestCase $test, AiMutationProposal $proposal): \Illuminate\Testing\TestResponse
{
    $body = [
        'proposal_hash' => (string) $proposal->proposal_hash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Stage 5A-C certification confirmation',
    ];
    if ($proposal->requires_challenge && is_string($proposal->challenge_phrase) && $proposal->challenge_phrase !== '') {
        $body['challenge_phrase'] = $proposal->challenge_phrase;
    }

    return $test->postJson("/api/ai/mutations/proposals/{$proposal->uuid}/confirm", $body);
}

/**
 * Propose, optionally confirm, and optionally execute a Data Entry batch via HTTP endpoints.
 *
 * @param array<string, mixed> $proposePayload
 * @return array{
 *   propose: \Illuminate\Testing\TestResponse,
 *   confirm: ?\Illuminate\Testing\TestResponse,
 *   execute: ?\Illuminate\Testing\TestResponse,
 *   proposal: AiMutationProposal,
 *   batch: AiDataEntryBatch
 * }
 */
function s5acProposeConfirmExecuteDataEntry(
    \Tests\TestCase $test,
    array $proposePayload,
    bool $confirm = true,
    bool $execute = true,
    bool $async = false
): array {
    if (auth()->id()) {
        RateLimiter::clear('ai_att_up:' . auth()->id());
    }

    $proposeRes = $test->postJson('/api/ai/data-entry/batches/propose', $proposePayload);
    $proposeRes->assertStatus(201);

    $uuid = (string) $proposeRes->json('proposal.uuid');
    $proposal = AiMutationProposal::where('uuid', $uuid)->firstOrFail();

    $confirmRes = null;
    if ($confirm) {
        $confirmRes = s5acConfirmProposal($test, $proposal);
        $confirmRes->assertStatus(200);
        $proposal->refresh();
    }

    $executeRes = null;
    if ($execute) {
        $executeRes = $test->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
            'proposal_hash' => (string) $proposal->proposal_hash,
            'async' => $async,
        ]);
    }

    $proposal->refresh();
    $batch = AiDataEntryBatch::where('proposal_id', $proposal->id)->firstOrFail();

    return [
        'propose' => $proposeRes,
        'confirm' => $confirmRes,
        'execute' => $executeRes,
        'proposal' => $proposal,
        'batch' => $batch,
    ];
}

/**
 * Seed dependencies needed across Spare Parts, Charges, Production, and Shippings pilots.
 *
 * @return array<string, mixed>
 */
function s5acSeedAllPilotDeps(): array
{
    $spCategory = SparePartCategory::create([
        'name_fr' => 'S5AC Catégorie Pièces ' . Str::random(4),
        'name_en' => 'S5AC Parts Category',
        'name_es' => 'S5AC Categoría Repuestos',
        'code' => 'S5P-' . Str::upper(Str::random(4)),
    ]);

    $spareWarehouse = Warehouse::create([
        'name' => 'S5AC Magasin Pièces ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS,
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'S5AC Chambre Froide ' . Str::random(4),
        'stock_type' => Warehouse::STOCK_TYPE_COMPANY,
        'allow_production_effect' => true,
    ]);

    $supplier = Supplier::create([
        'name' => 'S5AC Armement ' . Str::random(4),
        'payment_delay_days' => 30,
    ]);

    $client = Client::create([
        'name' => 'S5AC Client ' . Str::random(4),
        'payment_delay_days' => 30,
        'enable_plafond' => false,
        'block_on_plafond' => false,
    ]);

    $fishery = Fishery::create([
        'name' => 'S5AC Port ' . Str::random(4),
        'name_fr' => 'S5AC Port',
        'name_en' => 'S5AC Port',
        'name_es' => 'S5AC Puerto',
    ]);

    $ship = Ship::create([
        'name' => 'S5AC M/V ' . Str::random(4),
        'imo_number' => 'IMO-' . Str::upper(Str::random(6)),
    ]);

    $origin = Origin::create([
        'name' => 'S5AC Zone ' . Str::random(4),
    ]);

    $truck = Truck::create([
        'registration_plate' => '55555-A-' . random_int(10, 99),
    ]);

    $fishFamily = FishFamily::create([
        'name_fr' => 'S5AC Pélagique ' . Str::random(4),
        'name_en' => 'S5AC Pelagic',
        'name_es' => 'S5AC Pelágico',
    ]);

    $fishType = FishType::create([
        'name_fr' => 'S5AC Sardine ' . Str::random(4),
        'name_en' => 'S5AC Sardine ' . Str::random(4),
        'name_es' => 'S5AC Sardina ' . Str::random(4),
        'name_in_invoice' => 'S5AC SARDINE ' . Str::random(4),
        'type' => 'frozen',
        'fish_family_id' => $fishFamily->id,
    ]);

    $packageType = PackageType::create([
        'name_fr' => 'S5AC Carton 20KG',
        'name_en' => 'S5AC Box 20KG',
        'name_es' => 'S5AC Caja 20KG',
        'size' => 20,
    ]);

    $chargeCategory = ChargeCategory::create([
        'name' => 'S5AC Charge Cat ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_suppliers' => true,
    ]);

    $detailChargeCategory = DetailChargeCategory::create([
        'name_fr' => 'S5AC Poisson Frais',
        'name_en' => 'S5AC Fresh Fish',
        'name_es' => 'S5AC Pescado Fresco',
        'charge_category_id' => $chargeCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $productionCategory = ProductionCategory::create([
        'name' => 'S5AC Production Cat ' . Str::random(4),
        'enable_reception_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_production_tracking_number' => true,
        'enable_production_type' => true,
        'enable_fishery_id' => true,
        'enable_ship_id' => true,
        'enable_origin_id' => true,
        'enable_suppliers' => true,
        'enable_clients' => true,
    ]);

    $detailProductionCategory = DetailProductionCategory::create([
        'name_fr' => 'S5AC Produit Fini',
        'name_en' => 'S5AC Finished Product',
        'name_es' => 'S5AC Producto Final',
        'production_category_id' => $productionCategory->id,
        'allow_weight' => true,
        'allow_unit_price' => true,
        'allow_price' => true,
        'allow_package_type' => true,
        'allow_nbr_box' => true,
        'allow_warehouse' => true,
        'warehouse_operation' => 'stock_in',
        'include_in_invoice' => true,
    ]);

    $shippingCategory = ShippingCategory::create([
        'name' => 'S5AC Shipping Cat ' . Str::random(4),
        'enable_shipping_tracking_number' => true,
        'enable_tracking_onp_numbers' => true,
        'enable_fishery_id' => true,
        'enable_ship_id' => true,
        'enable_origin_id' => true,
        'enable_truck_id' => true,
        'enable_clients' => true,
        'enable_direction' => true,
    ]);

    $detailShippingCategory = DetailShippingCategory::create([
        'name_fr' => 'S5AC Expédition Congelée',
        'name_en' => 'S5AC Frozen Shipping',
        'name_es' => 'S5AC Envío Congelado',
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

    $primaryLotBalance = WarehouseBalance::create([
        'warehouse_id' => $companyWarehouse->id,
        'stockable_type' => 'FishType',
        'stockable_id' => $fishType->id,
        'reception_tracking_number' => 'S5AC-LOT-' . Str::upper(Str::random(5)),
        'warehouse_operation' => 'stock_in',
        'date' => now()->subDays(2)->toDateString(),
        'total_weight' => 1000.0,
        'remaining_weight' => 1000.0,
        'package_count' => 50,
        'unit_price' => 15.0,
        'total_price' => 15000.0,
        'is_finished' => false,
    ]);

    return compact(
        'spCategory',
        'spareWarehouse',
        'companyWarehouse',
        'supplier',
        'client',
        'fishery',
        'ship',
        'origin',
        'truck',
        'fishFamily',
        'fishType',
        'packageType',
        'chargeCategory',
        'detailChargeCategory',
        'productionCategory',
        'detailProductionCategory',
        'shippingCategory',
        'detailShippingCategory',
        'primaryLotBalance'
    );
}

// ─────────────────────────────────────────────────────────────────────────────
// 1. Unconfirmed Execution & Resume Rejected
// ─────────────────────────────────────────────────────────────────────────────

it('1. rejects unconfirmed execution via HTTP, direct executeProposal service call, and resume on staged READY batches', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACUnconfirmedOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $staged = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => s5acBuildWorkforceRows($fixtures, 2),
    ], confirm: false, execute: false);

    $proposal = $staged['proposal'];
    $batch = $staged['batch'];

    expect($proposal->status)->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and($proposal->confirmed_at)->toBeNull()
        ->and($batch->status)->toBe(AiDataEntryBatch::STATUS_READY)
        ->and($batch->isResumable())->toBeFalse()
        ->and($batch->canRollback())->toBeFalse();

    // 1a. Direct HTTP POST /api/ai/mutations/proposals/{uuid}/execute before confirmation -> 409
    $this->postJson("/api/ai/mutations/proposals/{$proposal->uuid}/execute", [
        'proposal_hash' => $proposal->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('executed', false);

    // 1b. Direct service call AiDataEntryExecutionService::executeProposal() on unconfirmed proposal -> 409
    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);
    $svcRes = $execService->executeProposal($user, $proposal);
    expect($svcRes['ok'])->toBeFalse()
        ->and($svcRes['status'])->toBe(409)
        ->and($svcRes['code'])->toBe('confirmation_required');

    // 1c. POST /api/ai/data-entry/batches/{batch}/resume on unconfirmed STATUS_READY batch -> 409
    $this->postJson("/api/ai/data-entry/batches/{$batch->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('code', 'confirmation_required');

    // 1d. Confirm proposal (still STATUS_READY, never executed) -> resume still rejected 409 batch_not_resumable
    s5acConfirmProposal($this, $proposal)->assertStatus(200);
    $batch->refresh();
    expect($batch->status)->toBe(AiDataEntryBatch::STATUS_READY)
        ->and($batch->isResumable())->toBeFalse();

    $this->postJson("/api/ai/data-entry/batches/{$batch->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('code', 'batch_not_resumable');

    expect(FortnightActivity::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2. Altered Payload / Hash / Chunk Rejected
// ─────────────────────────────────────────────────────────────────────────────

it('2. rejects execution with 0 DB writes when chunk JSON on disk, canonical_hash, normalized_payload, or target_table is altered after confirmation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACTamperOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // 2a. Alter chunk JSON on staging disk (checksum mismatch) -> rejected with 0 writes
    $chunkTamper = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    $chunk0 = AiDataEntryChunk::where('batch_id', $chunkTamper['batch']->id)->firstOrFail();
    $tamperedPayload = json_encode([
        ['row_number' => 1, 'data' => ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-10-01', 'fortnight_period' => 'Q1', 'section_id' => $fixtures['section']->id, 'corporal_id' => null, 'price' => 9999.00, 'is_fixed_price' => false]],
    ], JSON_THROW_ON_ERROR);
    Storage::disk('local')->put((string) $chunk0->chunk_payload_path, $tamperedPayload);

    $this->postJson("/api/ai/mutations/proposals/{$chunkTamper['proposal']->uuid}/execute", [
        'proposal_hash' => $chunkTamper['proposal']->proposal_hash,
    ])->assertStatus(422);

    expect(FortnightActivity::count())->toBe(0)
        ->and($chunkTamper['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_FAILED)
        ->and($chunkTamper['batch']->fresh()->error_summary)->toContain('Checksum mismatch');

    // 2b. Alter batch.canonical_hash after confirmation -> 409 hash_mismatch
    $hashTamper = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-05'),
    ], confirm: true, execute: false);

    DB::table('ai_data_entry_batches')
        ->where('id', $hashTamper['batch']->id)
        ->update(['canonical_hash' => str_repeat('b', 64)]);

    $this->postJson("/api/ai/mutations/proposals/{$hashTamper['proposal']->uuid}/execute", [
        'proposal_hash' => $hashTamper['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');
    expect(FortnightActivity::count())->toBe(0);

    // 2c. Alter proposal.normalized_payload after confirmation -> 409 hash_mismatch
    $payloadTamper = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-08'),
    ], confirm: true, execute: false);

    $np = $payloadTamper['proposal']->normalized_payload;
    $np['valid_rows'] = 999;
    DB::table('ai_mutation_proposals')
        ->where('id', $payloadTamper['proposal']->id)
        ->update(['normalized_payload' => json_encode($np, JSON_THROW_ON_ERROR)]);

    $this->postJson("/api/ai/mutations/proposals/{$payloadTamper['proposal']->uuid}/execute", [
        'proposal_hash' => $payloadTamper['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');
    expect(FortnightActivity::count())->toBe(0);

    // 2d. Alter batch.target_table after confirmation -> 409 hash_mismatch
    $tableTamper = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-10'),
    ], confirm: true, execute: false);

    DB::table('ai_data_entry_batches')
        ->where('id', $tableTamper['batch']->id)
        ->update(['target_table' => 'spare_parts']);

    $this->postJson("/api/ai/mutations/proposals/{$tableTamper['proposal']->uuid}/execute", [
        'proposal_hash' => $tableTamper['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');
    expect(FortnightActivity::count())->toBe(0)
        ->and(SparePart::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3. Changed Duplicate Policy Invalidates Confirmation
// ─────────────────────────────────────────────────────────────────────────────

it('3. invalidates confirmation and blocks execution with 409 hash_mismatch when batch.duplicate_policy is mutated after confirmation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACDupTamperOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    // Mutate duplicate_policy reject -> skip after confirmation
    DB::table('ai_data_entry_batches')
        ->where('id', $flow['batch']->id)
        ->update(['duplicate_policy' => AiDataEntryBatch::DUPLICATE_SKIP]);

    $this->postJson("/api/ai/mutations/proposals/{$flow['proposal']->uuid}/execute", [
        'proposal_hash' => $flow['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch')
        ->assertJsonPath('executed', false);

    // Mutate duplicate_policy -> update after confirmation
    DB::table('ai_data_entry_batches')
        ->where('id', $flow['batch']->id)
        ->update(['duplicate_policy' => AiDataEntryBatch::DUPLICATE_UPDATE]);

    $this->postJson("/api/ai/mutations/proposals/{$flow['proposal']->uuid}/execute", [
        'proposal_hash' => $flow['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch')
        ->assertJsonPath('executed', false);

    expect(FortnightActivity::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'hash_mismatch')->where('proposal_uuid', $flow['proposal']->uuid)->count())->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 4. Confirmation Cannot Be Reused Across Batches
// ─────────────────────────────────────────────────────────────────────────────

it('4. prevents reusing confirmation across different batches or mismatched batch_uuid bindings', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACBatchReuseOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flowA = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    $flowB = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-10'),
    ], confirm: false, execute: false);

    // 4a. Point Batch B's proposal_id to confirmed Proposal A -> executeQueuedBatch / resume rejected 409 hash_mismatch
    DB::table('ai_data_entry_batches')
        ->where('id', $flowB['batch']->id)
        ->update([
            'proposal_id' => $flowA['proposal']->id,
            'status' => AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
        ]);

    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);
    $reusedQueued = $execService->executeQueuedBatch($user, $flowB['batch']->fresh(), $flowA['proposal']);
    expect($reusedQueued['ok'])->toBeFalse()
        ->and($reusedQueued['status'])->toBe(409)
        ->and($reusedQueued['code'])->toBe('hash_mismatch');

    $this->postJson("/api/ai/data-entry/batches/{$flowB['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');

    // 4b. Mismatch normalized_payload['batch_uuid'] on a fresh confirmed Proposal A2 -> 409 hash_mismatch on execute
    $flowA2 = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-15'),
    ], confirm: true, execute: false);

    $np = $flowA2['proposal']->normalized_payload;
    $np['batch_uuid'] = $flowB['batch']->uuid;
    DB::table('ai_mutation_proposals')
        ->where('id', $flowA2['proposal']->id)
        ->update(['normalized_payload' => json_encode($np, JSON_THROW_ON_ERROR)]);

    $this->postJson("/api/ai/mutations/proposals/{$flowA2['proposal']->uuid}/execute", [
        'proposal_hash' => $flowA2['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');

    // 4c. Cross-user cannot execute or resume another user's batch
    $otherUser = s5acRoleUser('S5ACOtherUser', s5acFullPermissions());
    Sanctum::actingAs($otherUser);
    $this->postJson("/api/ai/mutations/proposals/{$flowA['proposal']->uuid}/execute", [
        'proposal_hash' => $flowA['proposal']->proposal_hash,
    ])->assertStatus(404);
    $this->postJson("/api/ai/data-entry/batches/{$flowB['batch']->uuid}/resume")
        ->assertStatus(404);

    expect(FortnightActivity::count())->toBe(0);
});

// ─────────────────────────────────────────────────────────────────────────────
// 5. Expired Confirmation Rejected
// ─────────────────────────────────────────────────────────────────────────────

it('5. rejects expired confirmation across synchronous execute, queued job execution, and resume, transitioning cleanly to expired', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(3);
    $user = s5acRoleUser('S5ACExpiryOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // 5a. Synchronous execute after expiry -> 409 execution_expired, proposal transitions to expired
    $syncFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    DB::table('ai_mutation_proposals')
        ->where('id', $syncFlow['proposal']->id)
        ->update(['expires_at' => now()->subMinutes(5)]);

    $this->postJson("/api/ai/mutations/proposals/{$syncFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $syncFlow['proposal']->proposal_hash,
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'execution_expired')
        ->assertJsonPath('executed', false);

    expect($syncFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and(FortnightActivity::count())->toBe(0);

    // 5b. Queued job execution after expiry -> transitions proposal to expired, 0 writes
    config()->set('ai_mutations.queue_connection', 'database');
    config()->set('ai_mutations.data_entry.sync_threshold', 1);

    $queuedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 3, '2026-10-05'),
    ], confirm: true, execute: true);
    $queuedFlow['execute']->assertStatus(202);

    DB::table('ai_mutation_proposals')
        ->where('id', $queuedFlow['proposal']->id)
        ->update(['expires_at' => now()->subMinutes(2)]);

    (new ExecuteAiDataEntryBatchJob((int) $queuedFlow['batch']->id, (int) $queuedFlow['proposal']->id, (int) $user->id))
        ->handle(app(AiDataEntryExecutionService::class));

    expect($queuedFlow['proposal']->fresh()->status)->toBe(AiMutationProposal::STATUS_EXPIRED)
        ->and($queuedFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_FAILED)
        ->and(FortnightActivity::count())->toBe(0)
        ->and(AiMutationAuditLog::where('event_type', 'execution_expired')->where('proposal_uuid', $queuedFlow['proposal']->uuid)->exists())->toBeTrue();

    // 5c. Resume after expiry on partial_completed batch -> 409 execution_expired
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);

    $partialFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-10'),
    ], confirm: true, execute: false);

    $chunk1 = AiDataEntryChunk::where('batch_id', $partialFlow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $chunk1Backup = Storage::disk('local')->get((string) $chunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $chunk1->chunk_payload_path);

    $this->postJson("/api/ai/mutations/proposals/{$partialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $partialFlow['proposal']->proposal_hash,
    ])->assertStatus(422);

    expect($partialFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and(FortnightActivity::count())->toBe(2);

    Storage::disk('local')->put((string) $chunk1->chunk_payload_path, (string) $chunk1Backup);
    DB::table('ai_mutation_proposals')
        ->where('id', $partialFlow['proposal']->id)
        ->update(['expires_at' => now()->subMinute()]);

    $this->postJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'execution_expired');

    expect(FortnightActivity::count())->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 6. Resume Without Valid Confirmation Rejected
// ─────────────────────────────────────────────────────────────────────────────

it('6. rejects resume when linked proposal lacks confirmation proof, is expired, is cancelled, or is hash-tampered', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACResumeGuardOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-01'),
    ], confirm: true, execute: false);

    $chunk1 = AiDataEntryChunk::where('batch_id', $flow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $chunk1Backup = Storage::disk('local')->get((string) $chunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $chunk1->chunk_payload_path);

    $this->postJson("/api/ai/mutations/proposals/{$flow['proposal']->uuid}/execute", [
        'proposal_hash' => $flow['proposal']->proposal_hash,
    ])->assertStatus(422);

    Storage::disk('local')->put((string) $chunk1->chunk_payload_path, (string) $chunk1Backup);
    expect($flow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and(FortnightActivity::count())->toBe(2);

    $proposalId = $flow['proposal']->id;
    $origRow = DB::table('ai_mutation_proposals')->where('id', $proposalId)->first();

    // 6a. Missing confirmed_at / acknowledged_at
    DB::table('ai_mutation_proposals')->where('id', $proposalId)->update([
        'confirmed_at' => null,
        'acknowledged_at' => null,
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$flow['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'confirmation_required');

    // 6b. Status expired
    DB::table('ai_mutation_proposals')->where('id', $proposalId)->update([
        'confirmed_at' => $origRow->confirmed_at,
        'acknowledged_at' => $origRow->acknowledged_at,
        'status' => AiMutationProposal::STATUS_EXPIRED,
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$flow['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'execution_expired');

    // 6c. Status cancelled
    DB::table('ai_mutation_proposals')->where('id', $proposalId)->update([
        'status' => AiMutationProposal::STATUS_CANCELLED,
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$flow['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'proposal_cancelled');

    // 6d. Hash tampered (restore batch/proposal status back to failed/partial_completed first)
    DB::table('ai_data_entry_batches')->where('id', $flow['batch']->id)->update([
        'status' => AiDataEntryBatch::STATUS_PARTIAL_COMPLETED,
    ]);
    DB::table('ai_mutation_proposals')->where('id', $proposalId)->update([
        'status' => AiMutationProposal::STATUS_FAILED,
        'proposal_hash' => str_repeat('c', 64),
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$flow['batch']->uuid}/resume")
        ->assertStatus(409)
        ->assertJsonPath('code', 'hash_mismatch');

    expect(FortnightActivity::count())->toBe(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 7. Kill Switch Disabled Between Chunks Prevents Next Write
// ─────────────────────────────────────────────────────────────────────────────

it('7. halts before next chunk when kill switch (enabled or execution_allowed) is disabled between chunks', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACKillSwitchOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // 7a. Flip ai_mutations.enabled = false after Chunk 0 finishes
    $flowA = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 6, '2026-10-01'),
    ], confirm: true, execute: false);

    $flippedEnabled = false;
    $batchAId = $flowA['batch']->id;
    AiDataEntryChunk::updated(function (AiDataEntryChunk $chunk) use (&$flippedEnabled, $batchAId): void {
        if (!$flippedEnabled && (int) $chunk->batch_id === (int) $batchAId && (int) $chunk->chunk_index === 0 && $chunk->status === AiDataEntryChunk::STATUS_COMPLETED) {
            $flippedEnabled = true;
            config()->set('ai_mutations.enabled', false);
        }
    });

    $this->postJson("/api/ai/mutations/proposals/{$flowA['proposal']->uuid}/execute", [
        'proposal_hash' => $flowA['proposal']->proposal_hash,
    ])
        ->assertStatus(423)
        ->assertJsonPath('code', 'kill_switch_blocked');

    $batchA = $flowA['batch']->fresh();
    expect($flippedEnabled)->toBeTrue()
        ->and($batchA->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and($batchA->processed_chunks)->toBe(1)
        ->and($batchA->inserted_count)->toBe(2)
        ->and(FortnightActivity::count())->toBe(2)
        ->and(AiMutationAuditLog::where('event_type', 'kill_switch_blocked')->where('proposal_uuid', $flowA['proposal']->uuid)->exists())->toBeTrue();

    // 7b. Flip ai_mutations.execution_allowed = false after Chunk 0 finishes
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);

    $flowB = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 6, '2026-10-10'),
    ], confirm: true, execute: false);

    $flippedExec = false;
    $batchBId = $flowB['batch']->id;
    AiDataEntryChunk::updated(function (AiDataEntryChunk $chunk) use (&$flippedExec, $batchBId): void {
        if (!$flippedExec && (int) $chunk->batch_id === (int) $batchBId && (int) $chunk->chunk_index === 0 && $chunk->status === AiDataEntryChunk::STATUS_COMPLETED) {
            $flippedExec = true;
            config()->set('ai_mutations.execution_allowed', false);
        }
    });

    $this->postJson("/api/ai/mutations/proposals/{$flowB['proposal']->uuid}/execute", [
        'proposal_hash' => $flowB['proposal']->proposal_hash,
    ])
        ->assertStatus(423)
        ->assertJsonPath('code', 'execution_disabled');

    $batchB = $flowB['batch']->fresh();
    expect($flippedExec)->toBeTrue()
        ->and($batchB->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and($batchB->processed_chunks)->toBe(1)
        ->and($batchB->inserted_count)->toBe(2)
        ->and(FortnightActivity::count())->toBe(4)
        ->and(AiMutationAuditLog::where('event_type', 'execution_disabled_blocked')->where('proposal_uuid', $flowB['proposal']->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 8. Permission Revoked Between Chunks Prevents Next Write
// ─────────────────────────────────────────────────────────────────────────────

it('8. revokes role permissions in DB between chunks without refreshing in-memory User and blocks Chunk 1 before write', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $permsWithoutCreate = array_values(array_diff(s5acFullPermissions(), ['workforce.create']));
    $user = s5acRoleUser('S5ACPermRevokeOp', $permsWithoutCreate);
    $user->load('role'); // deliberately cache stale role in memory
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 6, '2026-10-01'),
    ], confirm: true, execute: false);

    $revoked = false;
    $flowBatchId = $flow['batch']->id;
    AiDataEntryChunk::updated(function (AiDataEntryChunk $chunk) use (&$revoked, $flowBatchId, $user, $permsWithoutCreate): void {
        if (!$revoked && (int) $chunk->batch_id === (int) $flowBatchId && (int) $chunk->chunk_index === 0 && $chunk->status === AiDataEntryChunk::STATUS_COMPLETED) {
            $revoked = true;
            // Strip workforce.fortnight from DB role WITHOUT refreshing in-memory $user
            Role::whereKey($user->role_id)->update([
                'permissions' => array_values(array_diff($permsWithoutCreate, ['workforce.fortnight'])),
            ]);
        }
    });

    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);
    $res = $execService->executeProposal($user, $flow['proposal']);

    $batch = $flow['batch']->fresh();
    expect($revoked)->toBeTrue()
        ->and($res['ok'])->toBeFalse()
        ->and($res['status'])->toBe(403)
        ->and($res['code'])->toBe('execution_denied')
        ->and(FortnightActivity::count())->toBe(2)
        ->and($batch->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED)
        ->and($batch->processed_chunks)->toBe(1)
        ->and($batch->inserted_count)->toBe(2)
        ->and(AiMutationAuditLog::where('event_type', 'execution_denied')->where('proposal_uuid', $flow['proposal']->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 9. Inactive & Soft-Deleted Actor Prevents Execution
// ─────────────────────────────────────────────────────────────────────────────

it('9. blocks inactive and soft-deleted actors across execute, queued job, resume, and rollback', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);

    // Prepare deactivated actor test
    $inactiveUser = s5acRoleUser('S5ACInactiveOp', s5acFullPermissions());
    Sanctum::actingAs($inactiveUser);

    $execFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    $partialFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-05'),
    ], confirm: true, execute: false);

    $chunk1 = AiDataEntryChunk::where('batch_id', $partialFlow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $chunk1Backup = Storage::disk('local')->get((string) $chunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $chunk1->chunk_payload_path);
    $this->postJson("/api/ai/mutations/proposals/{$partialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $partialFlow['proposal']->proposal_hash,
    ])->assertStatus(422);
    Storage::disk('local')->put((string) $chunk1->chunk_payload_path, (string) $chunk1Backup);

    $completedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-12'),
    ], confirm: true, execute: true);
    $completedFlow['execute']->assertStatus(200);
    $countBeforeDeactivate = FortnightActivity::count(); // 2 (partial chunk 0) + 2 (completed) = 4

    // Deactivate actor
    $inactiveUser->update(['is_active' => false]);

    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);

    // 9a. Execute blocked
    $execRes = $execService->executeProposal($inactiveUser, $execFlow['proposal']);
    expect($execRes['status'])->toBe(403)->and($execRes['code'])->toBe('actor_unavailable');

    // 9b. Queued ExecuteAiDataEntryBatchJob blocked
    (new ExecuteAiDataEntryBatchJob((int) $execFlow['batch']->id, (int) $execFlow['proposal']->id, (int) $inactiveUser->id))
        ->handle($execService);
    expect($execFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_FAILED);

    // 9c. Resume blocked (HTTP + Service)
    $this->postJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}/resume")
        ->assertStatus(403)
        ->assertJsonPath('code', 'actor_unavailable');

    // 9d. Rollback blocked (HTTP + Service)
    $this->postJson("/api/ai/data-entry/batches/{$completedFlow['batch']->uuid}/rollback")
        ->assertStatus(403)
        ->assertJsonPath('code', 'actor_unavailable');

    expect(FortnightActivity::count())->toBe($countBeforeDeactivate);

    // 9e. Soft-deleted actor also blocked across execute, queued job, resume, rollback
    $deletedUser = s5acRoleUser('S5ACDeletedOp', s5acFullPermissions());
    Sanctum::actingAs($deletedUser);

    $delExecFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-11-01'),
    ], confirm: true, execute: false);

    $delCompletedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-11-05'),
    ], confirm: true, execute: true);
    $delCompletedFlow['execute']->assertStatus(200);

    $delPartialFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-11-10'),
    ], confirm: true, execute: false);
    $delChunk1 = AiDataEntryChunk::where('batch_id', $delPartialFlow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $delChunk1Backup = Storage::disk('local')->get((string) $delChunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $delChunk1->chunk_payload_path);
    $this->postJson("/api/ai/mutations/proposals/{$delPartialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $delPartialFlow['proposal']->proposal_hash,
    ])->assertStatus(422);
    Storage::disk('local')->put((string) $delChunk1->chunk_payload_path, (string) $delChunk1Backup);

    $countBeforeDelete = FortnightActivity::count();
    $deletedUser->delete();

    expect($execService->executeProposal($deletedUser, $delExecFlow['proposal'])['code'])->toBe('actor_unavailable');

    (new ExecuteAiDataEntryBatchJob((int) $delExecFlow['batch']->id, (int) $delExecFlow['proposal']->id, (int) $deletedUser->id))
        ->handle($execService);
    expect($delExecFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_FAILED);

    expect($execService->resumeBatch($deletedUser, $delPartialFlow['batch']->fresh())['code'])->toBe('actor_unavailable')
        ->and($execService->rollbackBatch($deletedUser, $delCompletedFlow['batch']->fresh())['code'])->toBe('actor_unavailable')
        ->and(FortnightActivity::count())->toBe($countBeforeDelete);
});

// ─────────────────────────────────────────────────────────────────────────────
// 10. APP_ENV=production Guard Blocks ALL Mutation Paths
// ─────────────────────────────────────────────────────────────────────────────

it('10. blocks ALL mutation paths in APP_ENV=production even when enabled=true and execution_allowed=true', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 2);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $user = s5acRoleUser('S5ACProdGuardOp', s5acFullPermissions(), isSuperAdmin: true);
    Sanctum::actingAs($user);

    $deps = s5acSeedAllPilotDeps();
    $fixtures = s5acSeedWorkforceFixtures(2);

    // Stage & confirm Spare Parts pilot
    $spPropose = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'S5AC Prod Guard Bearing',
            'spare_part_category_id' => $deps['spCategory']->id,
            'warehouse_id' => $deps['spareWarehouse']->id,
            'unit_price' => 120,
        ],
    ])->assertStatus(201);
    $spProposal = AiMutationProposal::where('uuid', $spPropose->json('proposal.uuid'))->firstOrFail();
    s5acConfirmProposal($this, $spProposal)->assertStatus(200);
    $spProposal->refresh();

    // Stage & confirm Charges pilot
    RateLimiter::clear('ai_att_up:' . $user->id);
    $chPropose = $this->postJson('/api/ai/mutations/charges/proposals', [
        'action_name' => 'create_draft_charge',
        'payload' => [
            'date' => now()->toDateString(),
            'charge_category_id' => $deps['chargeCategory']->id,
            'supplier_id' => $deps['supplier']->id,
            'reception_tracking_number' => ['REC-S5AC-01'],
            'tracking_onp_numbers' => ['ONP-S5AC-01'],
            'currency' => 'MAD',
            'details' => [[
                'detail_charge_category_id' => $deps['detailChargeCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 50,
                'unit_price' => 20,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ],
    ])->assertStatus(201);
    $chProposal = AiMutationProposal::where('uuid', $chPropose->json('proposal.uuid'))->firstOrFail();
    s5acConfirmProposal($this, $chProposal)->assertStatus(200);
    $chProposal->refresh();

    // Stage & confirm Production pilot
    RateLimiter::clear('ai_att_up:' . $user->id);
    $prPropose = $this->postJson('/api/ai/mutations/production/proposals', [
        'action_name' => 'create_draft_production',
        'payload' => [
            'date' => now()->toDateString(),
            'production_category_id' => $deps['productionCategory']->id,
            'supplier_id' => $deps['supplier']->id,
            'client_id' => $deps['client']->id,
            'production_type' => 'standard',
            'reception_tracking_number' => ['REC-PR-01'],
            'tracking_onp_numbers' => ['ONP-PR-01'],
            'production_tracking_number' => ['PROD-S5AC-01'],
            'currency' => 'MAD',
            'details' => [[
                'detail_production_category_id' => $deps['detailProductionCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 50,
                'unit_price' => 20,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 2,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_in',
            ]],
        ],
    ])->assertStatus(201);
    $prProposal = AiMutationProposal::where('uuid', $prPropose->json('proposal.uuid'))->firstOrFail();
    s5acConfirmProposal($this, $prProposal)->assertStatus(200);
    $prProposal->refresh();

    // Stage & confirm Shipping pilot
    RateLimiter::clear('ai_att_up:' . $user->id);
    $shPropose = $this->postJson('/api/ai/mutations/shippings/proposals', [
        'action_name' => 'create_draft_shipping',
        'payload' => [
            'date' => now()->toDateString(),
            'shipping_category_id' => $deps['shippingCategory']->id,
            'client_id' => $deps['client']->id,
            'fishery_id' => $deps['fishery']->id,
            'ship_id' => $deps['ship']->id,
            'origin_id' => $deps['origin']->id,
            'direction' => 'local',
            'truck_ids' => [$deps['truck']->id],
            'shipping_tracking_number' => ['SHIP-S5AC-01'],
            'tracking_onp_numbers' => ['ONP-SH-01'],
            'currency' => 'MAD',
            'details' => [[
                'detail_shipping_category_id' => $deps['detailShippingCategory']->id,
                'stockable_type' => 'FishType',
                'stockable_id' => $deps['fishType']->id,
                'weight' => 40,
                'unit_price' => 25,
                'package_type_id' => $deps['packageType']->id,
                'nbr_box' => 2,
                'warehouse_id' => $deps['companyWarehouse']->id,
                'warehouse_operation' => 'stock_out',
                'truck_id' => $deps['truck']->id,
                'selected_balance_id' => $deps['primaryLotBalance']->id,
            ]],
        ],
    ])->assertStatus(201);
    $shProposal = AiMutationProposal::where('uuid', $shPropose->json('proposal.uuid'))->firstOrFail();
    s5acConfirmProposal($this, $shProposal)->assertStatus(200);
    $shProposal->refresh();

    // Stage & confirm Data Entry sync (<= sync_threshold=2)
    $deSyncFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: false);

    // Stage & confirm Data Entry queued (> sync_threshold=2)
    $deQueuedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-04'),
    ], confirm: true, execute: false);

    // Create a partial_completed Data Entry batch for resume test in production
    $dePartialFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-08'),
    ], confirm: true, execute: false);
    $pChunk1 = AiDataEntryChunk::where('batch_id', $dePartialFlow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $pChunk1Backup = Storage::disk('local')->get((string) $pChunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $pChunk1->chunk_payload_path);
    $this->postJson("/api/ai/mutations/proposals/{$dePartialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $dePartialFlow['proposal']->proposal_hash,
    ]);
    expect($dePartialFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_PARTIAL_COMPLETED);
    Storage::disk('local')->put((string) $pChunk1->chunk_payload_path, (string) $pChunk1Backup);

    // Create a completed Data Entry batch for rollback test in production
    $deCompletedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-12'),
    ], confirm: true, execute: true);
    $deCompletedFlow['execute']->assertStatus(200);

    $baselineActivities = FortnightActivity::count(); // 2 + 2 = 4

    $origEnv = app()->environment();
    try {
        app()->detectEnvironment(static fn (): string => 'production');
        config()->set('ai_mutations.enabled', true);
        config()->set('ai_mutations.execution_allowed', true);

        expect(app(AiMutationPermissionGuard::class)->isExecutionGloballyAllowed())->toBeFalse();

        // Pilot 1: Spare Parts -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$spProposal->uuid}/execute", [
            'proposal_hash' => $spProposal->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Pilot 2: Charges -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$chProposal->uuid}/execute", [
            'proposal_hash' => $chProposal->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Pilot 3: Production -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$prProposal->uuid}/execute", [
            'proposal_hash' => $prProposal->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Pilot 4: Shipping -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$shProposal->uuid}/execute", [
            'proposal_hash' => $shProposal->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Data Entry sync HTTP -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$deSyncFlow['proposal']->uuid}/execute", [
            'proposal_hash' => $deSyncFlow['proposal']->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Data Entry queued HTTP -> 423 execution_disabled
        $this->postJson("/api/ai/mutations/proposals/{$deQueuedFlow['proposal']->uuid}/execute", [
            'proposal_hash' => $deQueuedFlow['proposal']->proposal_hash,
        ])->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Direct AiMutationExecutionService::executeSynchronously() -> 423 execution_disabled
        $syncSvcRes = app(AiMutationExecutionService::class)->executeSynchronously($user, $deSyncFlow['proposal']);
        expect($syncSvcRes['status'])->toBe(423)->and($syncSvcRes['code'])->toBe('execution_disabled');

        // Direct ExecuteAiDataEntryBatchJob::handle() -> blocked with 0 writes
        (new ExecuteAiDataEntryBatchJob((int) $deQueuedFlow['batch']->id, (int) $deQueuedFlow['proposal']->id, (int) $user->id))
            ->handle(app(AiDataEntryExecutionService::class));

        // Data Entry resume -> 423 execution_disabled
        $this->postJson("/api/ai/data-entry/batches/{$dePartialFlow['batch']->uuid}/resume")
            ->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Data Entry rollback -> 423 execution_disabled
        $this->postJson("/api/ai/data-entry/batches/{$deCompletedFlow['batch']->uuid}/rollback")
            ->assertStatus(423)->assertJsonPath('code', 'execution_disabled');

        // Legacy POST /api/ai/actions/execute -> 410
        $this->postJson('/api/ai/actions/execute', [
            'action' => [
                'operation' => 'insert',
                'table' => 'spare_parts',
                'records' => [['name' => 'Legacy Prod Blocked', 'unit_price' => 10]],
            ],
        ])->assertStatus(410);

        expect(SparePart::count())->toBe(0)
            ->and(Charge::count())->toBe(0)
            ->and(DetailCharge::count())->toBe(0)
            ->and(Production::count())->toBe(0)
            ->and(DetailProduction::count())->toBe(0)
            ->and(Shipping::count())->toBe(0)
            ->and(DetailShipping::count())->toBe(0)
            ->and(FortnightActivity::count())->toBe($baselineActivities);
    } finally {
        app()->detectEnvironment(static fn (): string => $origEnv);
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// 11. Queue Retries Are Idempotent
// ─────────────────────────────────────────────────────────────────────────────

it('11. guarantees idempotent queue retries and deterministic chunk->idempotencyKey() without duplicate rows', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'database');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 2);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACIdempotentJobOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-01'),
    ], confirm: true, execute: true);
    $flow['execute']->assertStatus(202);

    $batch = $flow['batch']->fresh();
    $proposal = $flow['proposal']->fresh();
    $chunks = AiDataEntryChunk::where('batch_id', $batch->id)->orderBy('chunk_index')->get();
    expect($chunks)->toHaveCount(2);

    // Deterministic chunk idempotency keys
    $key0A = $chunks[0]->idempotencyKey($batch->uuid);
    $key0B = $chunks[0]->idempotencyKey();
    $key1 = $chunks[1]->idempotencyKey($batch->uuid);
    expect($key0A)->toHaveLength(64)
        ->and($key0A)->toBe($key0B)
        ->and($key0A)->not->toBe($key1);

    /** @var AiDataEntryExecutionService $execService */
    $execService = app(AiDataEntryExecutionService::class);
    $job = new ExecuteAiDataEntryBatchJob((int) $batch->id, (int) $proposal->id, (int) $user->id);

    // First job run completes both chunks
    $job->handle($execService);
    expect($batch->fresh()->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($batch->fresh()->inserted_count)->toBe(4)
        ->and(FortnightActivity::count())->toBe(4);

    // Retry job handle & executeQueuedBatch -> idempotent, zero duplicate rows, chunk attempts remain 1
    $job->handle($execService);
    $retryRes = $execService->executeQueuedBatch($user, $batch->fresh(), $proposal->fresh());
    expect($retryRes['ok'])->toBeTrue()
        ->and($retryRes['idempotent_replay'])->toBeTrue()
        ->and(FortnightActivity::count())->toBe(4)
        ->and($chunks[0]->fresh()->attempts)->toBe(1)
        ->and($chunks[1]->fresh()->attempts)->toBe(1);

    // Simulate mid-batch crash retry: chunk 0 completed, chunk 1 pending, batch still running -> retry skips chunk 0 and finishes chunk 1
    $flowCrash = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 4, '2026-10-10'),
    ], confirm: true, execute: false);

    $crashBatch = $flowCrash['batch'];
    $crashProposal = $flowCrash['proposal'];
    $crashChunks = AiDataEntryChunk::where('batch_id', $crashBatch->id)->orderBy('chunk_index')->get();

    // Run only chunk 0 by setting max_chunks_per_job = 1
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 1);
    (new ExecuteAiDataEntryBatchJob((int) $crashBatch->id, (int) $crashProposal->id, (int) $user->id))
        ->handle($execService);

    expect($crashChunks[0]->fresh()->status)->toBe(AiDataEntryChunk::STATUS_COMPLETED)
        ->and($crashChunks[1]->fresh()->status)->toBe(AiDataEntryChunk::STATUS_PENDING)
        ->and(FortnightActivity::count())->toBe(6);

    // Now run retry job with chunk 0 already completed -> chunk 0 skipped cleanly (attempts stays 1), chunk 1 executed
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 50);
    (new ExecuteAiDataEntryBatchJob((int) $crashBatch->id, (int) $crashProposal->id, (int) $user->id))
        ->handle($execService);

    expect($crashBatch->fresh()->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($crashBatch->fresh()->inserted_count)->toBe(4)
        ->and($crashChunks[0]->fresh()->attempts)->toBe(1)
        ->and($crashChunks[1]->fresh()->attempts)->toBe(1)
        ->and(FortnightActivity::count())->toBe(8);
});

// ─────────────────────────────────────────────────────────────────────────────
// 12. Continuation Beyond Worker Budget & Between-Chunk Cancellation
// ─────────────────────────────────────────────────────────────────────────────

it('12. continues automatically beyond max_chunks_per_job budget and stops cleanly on between-chunk cancellation', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACContCancelOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // 12a. max_chunks_per_job = 2 on a 5-chunk batch (10 rows, chunk_size = 2) with sync queue -> all 5 chunks complete
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 2);
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 2);

    $contFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 10, '2026-10-01'),
    ], confirm: true, execute: true);
    expect(in_array($contFlow['execute']->status(), [200, 202], true))->toBeTrue();

    $contBatch = $contFlow['batch']->fresh();
    expect($contBatch->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($contBatch->total_chunks)->toBe(5)
        ->and($contBatch->processed_chunks)->toBe(5)
        ->and($contBatch->inserted_count)->toBe(10)
        ->and(FortnightActivity::count())->toBe(10);

    // 12b. Cancel proposal via POST /api/ai/mutations/proposals/{uuid}/cancel between chunks (max_chunks_per_job = 1, database queue)
    config()->set('ai_mutations.queue_connection', 'database');
    config()->set('ai_mutations.data_entry.max_chunks_per_job', 1);

    $cancelFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 6, '2026-11-01'),
    ], confirm: true, execute: true);
    $cancelFlow['execute']->assertStatus(202);

    // Run 1st queued job (processes Chunk 0 only, dispatches continuation job into DB `jobs` table)
    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'ai-mutations',
        '--once' => true,
        '--tries' => 1,
    ]);

    $cBatch = $cancelFlow['batch']->fresh();
    $cProp = $cancelFlow['proposal']->fresh();
    expect($cBatch->processed_chunks)->toBe(1)
        ->and($cBatch->inserted_count)->toBe(2)
        ->and($cBatch->status)->toBe(AiDataEntryBatch::STATUS_QUEUED)
        ->and($cProp->status)->toBe(AiMutationProposal::STATUS_EXECUTING)
        ->and(FortnightActivity::count())->toBe(12);

    // Cancel via HTTP endpoint while in executing / between chunks
    $this->postJson("/api/ai/mutations/proposals/{$cProp->uuid}/cancel", [
        'reason' => 'Operator cancelled between chunks',
    ])
        ->assertStatus(200)
        ->assertJsonPath('proposal.status', AiMutationProposal::STATUS_CANCELLED);

    expect($cBatch->fresh()->status)->toBe(AiDataEntryBatch::STATUS_CANCELLED);

    // Process the queued continuation job -> respects cancellation, writes 0 additional rows
    Artisan::call('queue:work', [
        'connection' => 'database',
        '--queue' => 'ai-mutations',
        '--once' => true,
        '--tries' => 1,
    ]);

    $cBatch->refresh();
    $remainingPending = AiDataEntryChunk::where('batch_id', $cBatch->id)
        ->where('status', AiDataEntryChunk::STATUS_PENDING)
        ->count();

    expect($cBatch->status)->toBe(AiDataEntryBatch::STATUS_CANCELLED)
        ->and($cBatch->processed_chunks)->toBe(1)
        ->and($cBatch->inserted_count)->toBe(2)
        ->and($remainingPending)->toBe(2)
        ->and(FortnightActivity::count())->toBe(12);
});

// ─────────────────────────────────────────────────────────────────────────────
// 13. Batch-Scoped Rollback & Conflict Protection Against Concurrent/Later Edits
// ─────────────────────────────────────────────────────────────────────────────

it('13. enforces batch-scoped SoftDelete/snapshot rollback and refuses to overwrite concurrent/later edits or other batches', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(4);
    $user = s5acRoleUser('S5ACRollbackScopeOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // Seed pre-existing row R_upd to be updated by Batch A
    $rUpd = FortnightActivity::create([
        'workforce_id' => $fixtures['workforces'][0]->id,
        'date' => '2026-10-01',
        'fortnight_period' => 'Q1',
        'section_id' => $fixtures['section']->id,
        'corporal_id' => null,
        'price' => 100.00,
        'is_fixed_price' => false,
    ]);

    // Batch A: updates R_upd (100 -> 200), inserts R_ins_conflict and R_ins_clean
    $batchAFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'update',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-10-01', 'corporal_id' => $fixtures['corporal']->id, 'price' => 200.00, 'is_fixed_price' => true],
            ['workforce_id' => $fixtures['workforces'][1]->id, 'date' => '2026-10-02', 'section_id' => $fixtures['section']->id, 'price' => 150.00],
            ['workforce_id' => $fixtures['workforces'][2]->id, 'date' => '2026-10-03', 'section_id' => $fixtures['section']->id, 'price' => 160.00],
        ],
    ], confirm: true, execute: true);
    $batchAFlow['execute']->assertStatus(200);

    $rInsConflict = FortnightActivity::where('workforce_id', $fixtures['workforces'][1]->id)->whereDate('date', '2026-10-02')->firstOrFail();
    $rInsClean = FortnightActivity::where('workforce_id', $fixtures['workforces'][2]->id)->whereDate('date', '2026-10-03')->firstOrFail();

    // Batch B: independent batch inserting R_b
    $batchBFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'reject',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][3]->id, 'date' => '2026-10-04', 'section_id' => $fixtures['section']->id, 'price' => 175.00],
        ],
    ], confirm: true, execute: true);
    $batchBFlow['execute']->assertStatus(200);
    $rBatchB = FortnightActivity::where('workforce_id', $fixtures['workforces'][3]->id)->whereDate('date', '2026-10-04')->firstOrFail();

    // External later legitimate edits to R_upd AND R_ins_conflict after Batch A completed
    $rUpd->update(['price' => 250.00]);
    $rInsConflict->update(['price' => 199.00]);

    // Rollback Batch A -> 409 rollback_partial_conflict (reverts R_ins_clean only, refuses to overwrite/delete R_upd & R_ins_conflict, leaves Batch B untouched)
    $rbARes = $this->postJson("/api/ai/data-entry/batches/{$batchAFlow['batch']->uuid}/rollback")
        ->assertStatus(409)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('code', 'rollback_partial_conflict')
        ->assertJsonPath('rolled_back', false)
        ->assertJsonPath('partial_rollback', true)
        ->assertJsonPath('reverted_count', 1);

    expect(count($rbARes->json('conflicts') ?? []))->toBe(2)
        ->and((float) $rUpd->fresh()->price)->toBe(250.00)
        ->and($rUpd->fresh()->deleted_at)->toBeNull()
        ->and((float) $rInsConflict->fresh()->price)->toBe(199.00)
        ->and($rInsConflict->fresh()->deleted_at)->toBeNull()
        ->and(FortnightActivity::withTrashed()->find($rInsClean->id)?->deleted_at)->not->toBeNull()
        ->and($rBatchB->fresh()->deleted_at)->toBeNull()
        ->and((float) $rBatchB->fresh()->price)->toBe(175.00)
        ->and($batchAFlow['batch']->fresh()->status)->toBe(AiDataEntryBatch::STATUS_COMPLETED)
        ->and($batchAFlow['batch']->fresh()->compensation_log_json['conflict_count'] ?? 0)->toBe(2)
        ->and(AiMutationAuditLog::where('event_type', 'data_entry_rollback_conflict')->where('target_id', $batchAFlow['batch']->uuid)->exists())->toBeTrue();

    // Pure conflict batch (Batch C): 1 inserted row, later edited -> 409 rollback_conflict (0 reverted, partial_rollback=false)
    $batchCFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][3]->id, 'date' => '2026-10-06', 'section_id' => $fixtures['section']->id, 'price' => 140.00],
        ],
    ], confirm: true, execute: true);
    $rBatchC = FortnightActivity::where('workforce_id', $fixtures['workforces'][3]->id)->whereDate('date', '2026-10-06')->firstOrFail();
    $rBatchC->update(['price' => 185.00]);

    $this->postJson("/api/ai/data-entry/batches/{$batchCFlow['batch']->uuid}/rollback")
        ->assertStatus(409)
        ->assertJsonPath('code', 'rollback_conflict')
        ->assertJsonPath('partial_rollback', false)
        ->assertJsonPath('reverted_count', 0);

    expect((float) $rBatchC->fresh()->price)->toBe(185.00)
        ->and($rBatchC->fresh()->deleted_at)->toBeNull();

    // Clean non-conflicted rollback on Batch B -> 200 rolled_back=true, SoftDelete only (row still in DB with deleted_at)
    $this->postJson("/api/ai/data-entry/batches/{$batchBFlow['batch']->uuid}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('batch.status', AiDataEntryBatch::STATUS_ROLLED_BACK)
        ->assertJsonPath('batch.rolled_back_count', 1);

    $softDeletedB = FortnightActivity::withTrashed()->find($rBatchB->id);
    expect($softDeletedB)->not->toBeNull()
        ->and($softDeletedB->deleted_at)->not->toBeNull()
        ->and(AiMutationAuditLog::where('event_type', 'data_entry_batch_rolled_back')->where('target_id', $batchBFlow['batch']->uuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 14. Rollback Requires Permissions / Active User & Is Idempotent
// ─────────────────────────────────────────────────────────────────────────────

it('14. requires valid permissions and active actor for rollback and handles repeated rollback idempotently', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACRbAuthOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: true);
    $flow['execute']->assertStatus(200);
    $batchUuid = $flow['batch']->uuid;

    // 14a. Revoke workforce table permissions (workforce.fortnight + workforce.create) -> rollback denied 403
    Role::whereKey($user->role_id)->update([
        'permissions' => array_values(array_diff(s5acFullPermissions(), ['workforce.fortnight', 'workforce.create'])),
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$batchUuid}/rollback")
        ->assertStatus(403)
        ->assertJsonPath('code', 'execution_denied');
    expect(FortnightActivity::count())->toBe(2);

    // 14b. Revoke ai.mutations.execute -> rollback denied 403
    Role::whereKey($user->role_id)->update([
        'permissions' => array_values(array_diff(s5acFullPermissions(), ['ai.mutations.execute'])),
    ]);
    $this->postJson("/api/ai/data-entry/batches/{$batchUuid}/rollback")
        ->assertStatus(403)
        ->assertJsonPath('code', 'execution_denied');

    // Restore permissions, deactivate user -> rollback denied 403 actor_unavailable
    Role::whereKey($user->role_id)->update(['permissions' => s5acFullPermissions()]);
    $user->update(['is_active' => false]);
    $this->postJson("/api/ai/data-entry/batches/{$batchUuid}/rollback")
        ->assertStatus(403)
        ->assertJsonPath('code', 'actor_unavailable');

    // Reactivate user -> first rollback succeeds 200
    $user->update(['is_active' => true]);
    $this->postJson("/api/ai/data-entry/batches/{$batchUuid}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('batch.rolled_back_count', 2);

    expect(FortnightActivity::count())->toBe(0);

    // Second rollback -> idempotent 200 replay with audit log data_entry_rollback_idempotent_replay
    $this->postJson("/api/ai/data-entry/batches/{$batchUuid}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('rolled_back', true)
        ->assertJsonPath('idempotent_replay', true)
        ->assertJsonPath('batch.rolled_back_count', 2);

    expect(AiMutationAuditLog::where('event_type', 'data_entry_rollback_idempotent_replay')->where('target_id', $batchUuid)->exists())->toBeTrue();
});

// ─────────────────────────────────────────────────────────────────────────────
// 15. Reconciliation & Audit
// ─────────────────────────────────────────────────────────────────────────────

it('15. accurately reconciles submitted, valid, invalid, inserted, updated, skipped, failed, pending, and rolled_back totals', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    config()->set('ai_mutations.data_entry.chunk_size', 2);
    config()->set('ai_mutations.data_entry.sync_threshold', 10);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(3);
    $user = s5acRoleUser('S5ACReconcileOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    // Seed 1 existing row for duplicate update
    FortnightActivity::create([
        'workforce_id' => $fixtures['workforces'][0]->id,
        'date' => '2026-10-01',
        'fortnight_period' => 'Q1',
        'section_id' => $fixtures['section']->id,
        'price' => 100.00,
    ]);

    // 15a. Mixed valid + invalid + insert + update batch (5 submitted: 1 invalid, 4 valid => 3 inserted + 1 updated)
    $mixedFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'duplicate_policy' => 'update',
        'rows' => [
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-10-01', 'section_id' => $fixtures['section']->id, 'price' => 210.0], // update
            ['workforce_id' => $fixtures['workforces'][1]->id, 'date' => '2026-10-01', 'section_id' => $fixtures['section']->id, 'price' => 150.0], // insert
            ['workforce_id' => $fixtures['workforces'][2]->id, 'date' => '2026-10-01', 'section_id' => $fixtures['section']->id, 'price' => 150.0], // insert
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-10-02', 'section_id' => $fixtures['section']->id, 'price' => 150.0], // insert
            ['workforce_id' => $fixtures['workforces'][0]->id, 'date' => '2026-10-03', 'price' => 150.0], // invalid: missing section/corporal
        ],
    ], confirm: true, execute: true);
    $mixedFlow['execute']->assertStatus(200);

    $statusRes = $this->getJson("/api/ai/data-entry/batches/{$mixedFlow['batch']->uuid}")
        ->assertStatus(200);

    expect($statusRes->json('batch.reconciliation'))->toMatchArray([
        'submitted_rows' => 5,
        'valid_rows' => 4,
        'invalid_rows' => 1,
        'inserted_count' => 3,
        'updated_count' => 1,
        'skipped_count' => 0,
        'failed_count' => 0,
        'rolled_back_count' => 0,
        'pending_rows' => 0,
        'is_reconciled' => true,
    ]);

    // 15b. Partial completion + resume + rollback reconciliation
    $partialFlow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 6, '2026-10-10'),
    ], confirm: true, execute: false);

    $chunk1 = AiDataEntryChunk::where('batch_id', $partialFlow['batch']->id)->where('chunk_index', 1)->firstOrFail();
    $chunk1Backup = Storage::disk('local')->get((string) $chunk1->chunk_payload_path);
    Storage::disk('local')->delete((string) $chunk1->chunk_payload_path);

    $this->postJson("/api/ai/mutations/proposals/{$partialFlow['proposal']->uuid}/execute", [
        'proposal_hash' => $partialFlow['proposal']->proposal_hash,
    ])->assertStatus(422);

    $partialShow = $this->getJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}")->assertStatus(200);
    expect($partialShow->json('batch.reconciliation'))->toMatchArray([
        'submitted_rows' => 6,
        'valid_rows' => 6,
        'invalid_rows' => 0,
        'inserted_count' => 2,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 2,
        'pending_rows' => 2,
        'is_reconciled' => false,
    ]);

    // Resume and verify final reconciled totals
    Storage::disk('local')->put((string) $chunk1->chunk_payload_path, (string) $chunk1Backup);
    $this->postJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}/resume")->assertStatus(200);

    $resumedShow = $this->getJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}")->assertStatus(200);
    expect($resumedShow->json('batch.reconciliation'))->toMatchArray([
        'submitted_rows' => 6,
        'valid_rows' => 6,
        'inserted_count' => 6,
        'failed_count' => 0,
        'pending_rows' => 0,
        'is_reconciled' => true,
    ]);

    // Rollback and verify rolled_back_count reconciliation
    $this->postJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}/rollback")->assertStatus(200);
    $rolledBackShow = $this->getJson("/api/ai/data-entry/batches/{$partialFlow['batch']->uuid}")->assertStatus(200);
    expect($rolledBackShow->json('batch.reconciliation.rolled_back_count'))->toBe(6);
});

// ─────────────────────────────────────────────────────────────────────────────
// 16. Audit Hash-Chain Integrity & Regression Safety Invariants
// ─────────────────────────────────────────────────────────────────────────────

it('16. preserves audit hash-chain integrity across Stage 5A-C flows and protects pilot/read-only invariants', function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $fixtures = s5acSeedWorkforceFixtures(2);
    $user = s5acRoleUser('S5ACAuditChainOp', s5acFullPermissions());
    Sanctum::actingAs($user);

    $flow = s5acProposeConfirmExecuteDataEntry($this, [
        'target_table' => 'fortnight_activities',
        'rows' => s5acBuildWorkforceRows($fixtures, 2, '2026-10-01'),
    ], confirm: true, execute: true);
    $flow['execute']->assertStatus(200);

    $this->postJson("/api/ai/data-entry/batches/{$flow['batch']->uuid}/rollback")->assertStatus(200);

    /** @var AiMutationAuditService $auditService */
    $auditService = app(AiMutationAuditService::class);
    $chain = $auditService->verifyHashChain();

    expect($chain['ok'])->toBeTrue()
        ->and($chain['checked'])->toBeGreaterThanOrEqual(4)
        ->and($chain['errors'])->toBeEmpty();

    // Registry & default config invariants
    $readTools = app(AiToolRegistry::class)->all();
    $proposalTools = app(AiProposalToolRegistry::class)->all();
    expect($readTools)->toHaveCount(13)
        ->and(array_keys($readTools))->toEqualCanonicalizing([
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
        ])
        ->and($proposalTools)->toHaveCount(6)
        ->and(array_keys($proposalTools))->toEqualCanonicalizing([
            'propose_spare_part_mutation',
            'propose_charge_mutation',
            'propose_production_mutation',
            'propose_shipping_mutation',
            'propose_data_entry_batch',
            'propose_trash_mutation',
        ])
        ->and(config('ai_mutations.data_entry.max_bulk_items'))->toBe(0);
});
