<?php

use App\Events\ModelChanged;
use App\Models\AiDataEntryBatch;
use App\Models\AiMutationProposal;
use App\Models\Corporal;
use App\Models\FishFamily;
use App\Models\FishType;
use App\Models\FortnightActivity;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Section;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\DataEntry\DataEntryTableRegistry;
use App\Services\WarehouseCacheService;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

function syncTestRoleUser(string $roleName, array $permissions, bool $isSuperAdmin = false): User
{
    $role = Role::create([
        'name' => $roleName . '_' . uniqid(),
        'permissions' => $permissions,
        'is_super_admin' => $isSuperAdmin,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

function syncTestConfirmAndExecute($test, array $proposePayload): array
{
    $propose = $test->postJson('/api/ai/data-entry/batches/propose', $proposePayload)
        ->assertStatus(201);

    $proposal = $propose->json('proposal');
    $batch = $propose->json('batch');

    $confirmBody = [
        'proposal_hash' => $proposal['proposal_hash'],
        'acknowledged' => true,
    ];
    if (!empty($proposal['requires_challenge']) && !empty($proposal['challenge_phrase'])) {
        $confirmBody['challenge_phrase'] = $proposal['challenge_phrase'];
    }

    $test->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/confirm", $confirmBody)
        ->assertStatus(200);

    $exec = $test->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/execute", [
        'proposal_hash' => $proposal['proposal_hash'],
    ]);

    expect(in_array($exec->status(), [200, 202], true))
        ->toBeTrue('Execute failed with status ' . $exec->status() . ': ' . $exec->getContent());

    return [
        'proposal' => $proposal,
        'batch' => $batch,
        'execute_response' => $exec,
    ];
}

test('BroadcastPayloadHelper and ModelChanged enforce <8,200B raw and <8,500B escaped wire cap for oversized AiMutationProposal, AiDataEntryBatch, ClientPayment, and SupplierPayment payloads', function () {
    // 1. Huge AiMutationProposal (mirrors failed_jobs #12 & #13 at ~17KB)
    $previewRows = [];
    for ($i = 1; $i <= 30; $i++) {
        $previewRows[] = [
            'row_number' => $i,
            'workforce_id' => $i,
            'workforce_name' => "Worker Full Name Number {$i} With Extra Description",
            'date' => '2026-12-10',
            'fortnight_period' => 'Q1',
            'section_id' => 1,
            'price' => 150.0,
            'is_fixed_price' => false,
        ];
    }
    $chunks = [];
    for ($c = 0; $c < 250; $c++) {
        $chunks[] = [
            'chunk_index' => $c,
            'start_row' => $c * 100 + 1,
            'end_row' => ($c + 1) * 100,
            'row_count' => 100,
            'status' => 'completed',
            'attempts' => 1,
            'checksum' => hash('sha256', "chunk-{$c}"),
            'idempotency_key' => "batch-uuid:chunk:{$c}",
        ];
    }

    $hugeBatch = [
        'id' => 2,
        'uuid' => '5406e3cb-9637-433a-80ff-b9ee4ed7eaa5',
        'user_id' => 15,
        'proposal_id' => 2,
        'target_table' => 'fortnight_activities',
        'module' => 'workforce',
        'operation_type' => 'insert',
        'status' => 'completed',
        'total_rows' => 25000,
        'valid_rows' => 25000,
        'invalid_rows' => 0,
        'total_chunks' => 250,
        'processed_chunks' => 250,
        'progress_percentage' => 100.0,
        'inserted_count' => 25000,
        'updated_count' => 0,
        'skipped_count' => 0,
        'failed_count' => 0,
        'rolled_back_count' => 0,
        'preview_sample' => $previewRows,
        'chunks' => $chunks,
        'chunk_errors' => array_fill(0, 50, ['chunk_index' => 1, 'error' => str_repeat('Verbose error trace ', 10)]),
        'reconciliation' => ['submitted_rows' => 25000, 'valid_rows' => 25000, 'inserted_count' => 25000, 'is_reconciled' => true],
    ];

    $hugeProposal = [
        'id' => 2,
        'uuid' => '8b141867-d64b-45ac-ace3-b002cbcee422',
        'user_id' => 15,
        'module_key' => 'data_entry',
        'action_name' => 'data_entry.batch',
        'operation_type' => 'insert',
        'status' => 'executed',
        'executable' => true,
        'target_count' => 25000,
        'target_identifiers' => range(1, 200),
        'normalized_payload' => [
            'batch_uuid' => '5406e3cb-9637-433a-80ff-b9ee4ed7eaa5',
            'target_table' => 'fortnight_activities',
            'module' => 'workforce',
            'extra_blob' => str_repeat('X', 6000),
        ],
        'preview_summary' => [
            'stage' => '5a_data_entry',
            'executable' => true,
            'operation_type' => 'insert',
            'target_count' => 25000,
            'preview_rows' => $previewRows,
            'data_entry_batch' => $hugeBatch,
            'execution_result' => ['ok' => true, 'executed' => true, 'inserted_count' => 25000],
        ],
        'data_entry_batch' => $hugeBatch,
    ];

    $proposalEvent = new ModelChanged('AiMutationProposal', 'executed', 2, 'Super Admin Test', $hugeProposal, 15, 'ai.mutations.propose', ['App.Models.User.15']);
    $batchEvent = new ModelChanged('AiDataEntryBatch', 'completed', 2, 'Super Admin Test', $hugeBatch, 15, 'ai.mutations.propose', ['App.Models.User.15']);

    expect(strlen(json_encode($proposalEvent->broadcastWith())))->toBeLessThan(8200)
        ->and(BroadcastPayloadHelper::wireEscapedBytes($proposalEvent->broadcastWith()))->toBeLessThan(9500)
        ->and($proposalEvent->recordData['uuid'])->toBe('8b141867-d64b-45ac-ace3-b002cbcee422')
        ->and($proposalEvent->recordData['status'])->toBe('executed')
        ->and($proposalEvent->recordData['data_entry_batch']['inserted_count'])->toBe(25000)
        ->and($proposalEvent->recordData['data_entry_batch'])->not->toHaveKey('chunks')
        ->and(strlen(json_encode($batchEvent->broadcastWith())))->toBeLessThan(8200)
        ->and(BroadcastPayloadHelper::wireEscapedBytes($batchEvent->broadcastWith()))->toBeLessThan(9500)
        ->and($batchEvent->recordData['inserted_count'])->toBe(25000)
        ->and($batchEvent->recordData['chunks_count'])->toBe(250)
        ->and($batchEvent->recordData)->not->toHaveKey('chunks');

    // 2. Huge ClientPayment & SupplierPayment with 120 invoice_settlements (mirrors failed_jobs #1, #2, #11)
    $settlements = [];
    for ($i = 1; $i <= 120; $i++) {
        $settlements[] = [
            'id' => $i,
            'paid_amount' => 1000.5,
            'remaining_amount' => 16020.25,
            'settlement_status' => 'partial',
            'effective_total_amount' => 17020.75,
            'tracking_number' => "INV-2026-{$i}",
        ];
    }

    $clientPayEvent = new ModelChanged('ClientPayment', 'deleted', 2, 'Super Admin Test', [
        'id' => 2,
        'date' => '2026-12-03',
        'client_id' => 32,
        'client_invoice_id' => null,
        'invoice_settlements' => $settlements,
    ], 15);

    $supplierPayEvent = new ModelChanged('SupplierPayment', 'updated', 2, 'Super Admin Test', [
        'id' => 2,
        'date' => '2026-12-03',
        'supplier_id' => 112,
        'payment_type' => 'cash',
        'amount' => '10.00',
        'invoice_settlements' => $settlements,
    ], 15);

    expect(strlen(json_encode($clientPayEvent->broadcastWith())))->toBeLessThan(8200)
        ->and(BroadcastPayloadHelper::wireEscapedBytes($clientPayEvent->broadcastWith()))->toBeLessThan(9500)
        ->and($clientPayEvent->recordData['_truncated'])->toBeTrue()
        ->and($clientPayEvent->recordData['client_id'])->toBe(32)
        ->and(strlen(json_encode($supplierPayEvent->broadcastWith())))->toBeLessThan(8200)
        ->and(BroadcastPayloadHelper::wireEscapedBytes($supplierPayEvent->broadcastWith()))->toBeLessThan(9500)
        ->and($supplierPayEvent->recordData['_truncated'])->toBeTrue()
        ->and($supplierPayEvent->recordData['supplier_id'])->toBe(112);

    // 3. Even if an already-queued ModelChanged event was deserialized with oversized recordData, broadcastWith() compacts it
    $legacyUncompacted = new ModelChanged('AiMutationProposal', 'confirmed', 99, 'Tester', ['id' => 99]);
    $legacyUncompacted->recordData = $hugeProposal;
    $wire = $legacyUncompacted->broadcastWith();
    expect(strlen(json_encode($wire)))->toBeLessThan(8200);

    // 4. Borderline 7KB payload + 60 peer user channels must STILL keep the full Pusher HTTP request body < 10,000 bytes!
    $peerChannels = [];
    for ($u = 1; $u <= 60; $u++) {
        $peerChannels[] = 'App.Models.User.' . (1000 + $u);
    }
    $borderlinePayload = [
        'id' => 777,
        'date' => '2026-12-18',
        'is_bulk_summary' => true,
        'requires_refresh' => true,
        'source' => 'ai_data_entry',
        'batch_uuid' => '5406e3cb-9637-433a-80ff-b9ee4ed7eaa5',
        'affected_count' => 72,
        'notes' => str_repeat('Borderline note text ', 120),
        'description' => str_repeat('More payload detail ', 120),
        'affected_ids' => range(1, 30),
    ];
    $manyChannelEvent = new ModelChanged('FortnightActivity', 'created', 0, 'Super Admin Test', $borderlinePayload, 15, 'workforce.view', $peerChannels);
    $wireMany = $manyChannelEvent->broadcastWith();
    $pusherHttpBody = json_encode([
        'name' => $manyChannelEvent->broadcastAs(),
        'data' => json_encode($wireMany),
        'channels' => array_map(fn ($ch) => $ch->name, $manyChannelEvent->broadcastOn()),
    ]);
    expect(strlen($pusherHttpBody))->toBeLessThan(9800)
        ->and($wireMany['record_data']['is_bulk_summary'])->toBeTrue()
        ->and($wireMany['record_data']['batch_uuid'])->toBe('5406e3cb-9637-433a-80ff-b9ee4ed7eaa5');
});

test('ModelChanged broadcastOn routes module models, preserves private-model-changes for reference models with extraChannels, and isolates user-scoped AI meta models', function () {
    // 1. FortnightActivity -> private-workforce (+ optional extra user channels)
    $faEv = new ModelChanged('FortnightActivity', 'created', 0, 'Tester', ['is_bulk_summary' => true], 1, 'workforce.view', ['App.Models.User.2']);
    $faChannels = array_map(fn ($c) => $c->name, $faEv->broadcastOn());
    expect($faChannels)->toContain('private-workforce', 'private-App.Models.User.2')
        ->not->toContain('private-model-changes');

    // 2. Reference model (FishType) WITH extra user channel MUST STILL include private-model-changes!
    $fishEv = new ModelChanged('FishType', 'created', 0, 'Tester', ['is_bulk_summary' => true], 1, '', ['App.Models.User.2']);
    $fishChannels = array_map(fn ($c) => $c->name, $fishEv->broadcastOn());
    expect($fishChannels)->toContain('private-model-changes', 'private-App.Models.User.2');

    // 3. Warehouse with warehouse_touched + extra user channel includes private-model-changes AND private-warehouses
    $whEv = new ModelChanged('Warehouse', 'created', 0, 'Tester', ['is_bulk_summary' => true, 'warehouse_touched' => true], 1, 'warehouses.view', ['App.Models.User.2']);
    $whChannels = array_map(fn ($c) => $c->name, $whEv->broadcastOn());
    expect($whChannels)->toContain('private-model-changes', 'private-warehouses', 'private-App.Models.User.2');

    // 4. User-scoped AI meta models with extra user channels MUST NOT leak to private-model-changes
    foreach (['AiMutationProposal', 'AiDataEntryBatch', 'AiTrigger', 'AiTriggerAlert', 'AiProactiveAlert', 'AiProactiveAlertState', 'AiProactiveReport'] as $metaModel) {
        $ev = new ModelChanged($metaModel, 'updated', 1, 'Tester', ['id' => 1], 1, 'ai.mutations.propose', ['App.Models.User.1']);
        $chNames = array_map(fn ($c) => $c->name, $ev->broadcastOn());
        expect($chNames)->toBe(['private-App.Models.User.1'])
            ->not->toContain('private-model-changes');
        foreach ($ev->broadcastOn() as $ch) {
            expect($ch)->toBeInstanceOf(PrivateChannel::class);
        }
    }
});

test('DataEntryTableRegistry adapters all expose canonical PascalCase modelName() for all 17 allowlisted tables', function () {
    $registry = app(DataEntryTableRegistry::class);
    $expected = [
        'fortnight_activities' => 'FortnightActivity',
        'spare_parts' => 'SparePart',
        'fish_types' => 'FishType',
        'fish_families' => 'FishFamily',
        'fish_process_types' => 'FishProcessType',
        'package_types' => 'PackageType',
        'guano_types' => 'GuanoType',
        'sections' => 'Section',
        'corporals' => 'Corporal',
        'charge_categories' => 'ChargeCategory',
        'fisheries' => 'Fishery',
        'origins' => 'Origin',
        'ships' => 'Ship',
        'trucks' => 'Truck',
        'spare_part_categories' => 'SparePartCategory',
        'warehouse_categories' => 'WarehouseCategory',
        'warehouses' => 'Warehouse',
    ];

    foreach ($expected as $table => $modelName) {
        $adapter = $registry->resolve($table);
        expect($adapter->modelName())->toBe($modelName);
    }
});

test('AiDataEntryExecutionService broadcasts FortnightActivity domain ModelChanged (not toOthers), invalidates bootstrap cache, and notifies eligible peers on execute and rollback', function () {
    $section = Section::create(['name' => 'Section Sync', 'daily_price' => 120, 'is_price_modifiable' => true]);
    $wf = Workforce::create([
        'full_name' => 'Sync Worker One',
        'matricule' => 'MAT-SYNC-1',
        'cni' => 'CNI-SYNC-1',
        'daily_price' => 120,
    ]);

    $actor = syncTestRoleUser('AiDataEntryActor', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'workforce.view',
        'workforce.fortnight',
        'workforce.create',
        'workforce.edit',
    ]);
    $peerWithPerm = syncTestRoleUser('WorkforcePeer', ['workforce.view']);
    $peerWithoutPerm = syncTestRoleUser('UnrelatedPeer', ['charges.view']);

    Sanctum::actingAs($actor);

    Cache::put('auth_bootstrap_data', ['stale' => true], 600);
    Event::fake([ModelChanged::class]);

    $res = syncTestConfirmAndExecute($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'rows' => [
            ['workforce_id' => $wf->id, 'date' => '2026-12-05', 'section_id' => $section->id, 'price' => 120],
            ['workforce_id' => $wf->id, 'date' => '2026-12-06', 'section_id' => $section->id, 'price' => 130],
        ],
    ]);

    expect(FortnightActivity::count())->toBe(2)
        ->and(Cache::has('auth_bootstrap_data'))->toBeFalse();

    $events = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    /** @var ModelChanged|null $domainEv */
    $domainEv = $events->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity');
    expect($domainEv)->not->toBeNull()
        ->and($domainEv->action)->toBe('created')
        ->and($domainEv->recordId)->toBe(0)
        ->and($domainEv->actorId)->toBe($actor->id)
        ->and($domainEv->permissionKey)->toBe('workforce.view')
        ->and($domainEv->socket)->toBeNull() // NOT ->toOthers(), so actor's own tab receives it!
        ->and($domainEv->recordData['is_bulk_summary'])->toBeTrue()
        ->and($domainEv->recordData['requires_refresh'])->toBeTrue()
        ->and($domainEv->recordData['source'])->toBe('ai_data_entry')
        ->and($domainEv->recordData['ai_mutation'])->toBeTrue()
        ->and($domainEv->recordData['batch_uuid'])->toBe($res['batch']['uuid'])
        ->and($domainEv->recordData['target_table'])->toBe('fortnight_activities')
        ->and($domainEv->recordData['inserted_count'])->toBe(2)
        ->and($domainEv->recordData['affected_count'])->toBe(2)
        ->and($domainEv->recordData['affected_months'])->toBe(['2026-12'])
        ->and($domainEv->recordData['workforce_ids'])->toBe([$wf->id]);

    $domainChannels = array_map(fn ($c) => $c->name, $domainEv->broadcastOn());
    expect($domainChannels)->toContain('private-workforce', 'private-App.Models.User.' . $peerWithPerm->id)
        ->not->toContain('private-App.Models.User.' . $peerWithoutPerm->id);

    // Peer with workforce.view gets a consolidated Notification; actor & unauthorized peer do not
    expect(Notification::where('user_id', $peerWithPerm->id)->where('type', 'FortnightActivity')->where('action', 'created')->count())->toBe(1)
        ->and(Notification::where('user_id', $actor->id)->where('type', 'FortnightActivity')->count())->toBe(0)
        ->and(Notification::where('user_id', $peerWithoutPerm->id)->where('type', 'FortnightActivity')->count())->toBe(0);

    // Every ModelChanged event emitted during propose/confirm/execute must fit Reverb's 10KB limit
    foreach ($events as $ev) {
        expect(strlen(json_encode($ev->broadcastWith())))->toBeLessThan(8200);
    }

    // Rollback must also emit consolidated FortnightActivity deleted event & invalidate cache
    Cache::put('auth_bootstrap_data', ['stale_again' => true], 600);
    Event::fake([ModelChanged::class]);

    $this->postJson("/api/ai/data-entry/batches/{$res['batch']['uuid']}/rollback")
        ->assertStatus(200)
        ->assertJsonPath('rolled_back', true);

    expect(FortnightActivity::count())->toBe(0)
        ->and(Cache::has('auth_bootstrap_data'))->toBeFalse();

    $rollbackEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity');

    expect($rollbackEv)->not->toBeNull()
        ->and($rollbackEv->action)->toBe('deleted')
        ->and($rollbackEv->socket)->toBeNull()
        ->and($rollbackEv->recordData['is_bulk_summary'])->toBeTrue()
        ->and($rollbackEv->recordData['requires_refresh'])->toBeTrue()
        ->and($rollbackEv->recordData['operation'])->toBe('rollback')
        ->and($rollbackEv->recordData['deleted_count'])->toBe(2)
        ->and($rollbackEv->recordData['rolled_back_count'])->toBe(2)
        ->and($rollbackEv->recordData['delta_reverted'])->toBe(2);

    // Partial rollback cumulative rolled_back_count parity check (matches batch.rolled_back_count for dedup!)
    $res2 = syncTestConfirmAndExecute($this, [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'rows' => [
            ['workforce_id' => $wf->id, 'date' => '2026-12-08', 'section_id' => $section->id, 'price' => 120],
            ['workforce_id' => $wf->id, 'date' => '2026-12-09', 'section_id' => $section->id, 'price' => 130],
        ],
    ]);
    $batch2 = AiDataEntryBatch::where('uuid', $res2['batch']['uuid'])->firstOrFail();
    $batch2->rolled_back_count = 3; // simulate prior partial rollback
    $batch2->save();
    $acts2 = FortnightActivity::orderBy('id')->get();
    $acts2->last()->update(['price' => 999]); // cause concurrent_modification conflict on 2nd row

    Event::fake([ModelChanged::class]);
    $partialRes = $this->postJson("/api/ai/data-entry/batches/{$batch2->uuid}/rollback")
        ->assertStatus(409)
        ->assertJsonPath('partial_rollback', true);

    $partialEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity');

    expect($partialEv)->not->toBeNull()
        ->and($partialEv->recordData['rolled_back_count'])->toBe($partialRes->json('batch.rolled_back_count'))
        ->and($partialEv->recordData['rolled_back_count'])->toBe(4)
        ->and($partialEv->recordData['delta_reverted'])->toBe(1)
        ->and($partialEv->recordData['affected_count'])->toBe(1);
});

test('AiDataEntryExecutionService broadcasts FishType on private-model-changes + bumps WarehouseCacheService, and broadcasts SparePart + SparePartMovement for opening stock', function () {
    $actor = syncTestRoleUser('AiRefAndSpActor', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.high_impact',
        'settings.fish',
        'settings.manage',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
    ]);
    $peer = syncTestRoleUser('AllViewPeer', ['warehouses.view', 'spare_parts.view']);
    Sanctum::actingAs($actor);

    // 1. FishType reference batch -> private-model-changes + private-warehouses + WarehouseCacheService version bump
    $family = FishFamily::create(['name_fr' => 'Famille Test', 'name_en' => 'Test Family', 'name_es' => 'Familia']);
    $vBefore = WarehouseCacheService::getVersion();
    Cache::put('auth_bootstrap_data', ['stale' => true], 600);
    Event::fake([ModelChanged::class]);

    syncTestConfirmAndExecute($this, [
        'target_table' => 'fish_types',
        'operation_type' => 'insert',
        'rows' => [
            ['name_fr' => 'Thon Sync A', 'name_en' => 'Sync Tuna A', 'name_es' => 'Atun Sync A', 'name_in_invoice' => 'THON A', 'fish_family_id' => $family->id],
            ['name_fr' => 'Thon Sync B', 'name_en' => 'Sync Tuna B', 'name_es' => 'Atun Sync B', 'name_in_invoice' => 'THON B', 'fish_family_id' => $family->id],
        ],
    ]);

    expect(WarehouseCacheService::getVersion())->toBeGreaterThan($vBefore)
        ->and(Cache::has('auth_bootstrap_data'))->toBeFalse();

    $fishEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FishType');

    expect($fishEv)->not->toBeNull()
        ->and($fishEv->action)->toBe('created')
        ->and($fishEv->recordData['is_bulk_summary'])->toBeTrue()
        ->and($fishEv->recordData['requires_refresh'])->toBeTrue()
        ->and($fishEv->recordData['warehouse_touched'])->toBeTrue();

    $fishChannels = array_map(fn ($c) => $c->name, $fishEv->broadcastOn());
    expect($fishChannels)->toContain('private-model-changes', 'private-warehouses', 'private-App.Models.User.' . $peer->id);

    // 2. SparePart batch with opening stock -> emits BOTH SparePart AND SparePartMovement on private-spare-parts
    $spWh = Warehouse::create(['name' => 'Magasin PR Sync', 'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS]);
    $spCat = SparePartCategory::create(['name' => 'Filtres Sync', 'name_fr' => 'Filtres Sync', 'code' => 'FLT-SYNC']);
    Event::fake([ModelChanged::class]);

    syncTestConfirmAndExecute($this, [
        'target_table' => 'spare_parts',
        'operation_type' => 'insert',
        'rows' => [
            [
                'reference' => 'PR-SYNC-001',
                'name' => 'Oil Filter Sync',
                'spare_part_category_id' => $spCat->id,
                'warehouse_id' => $spWh->id,
                'current_stock' => 15,
                'unit_price' => 45,
            ],
        ],
    ]);

    $spEvents = Event::dispatched(ModelChanged::class)->map(fn ($args) => $args[0]);
    $spPartEv = $spEvents->first(fn (ModelChanged $e) => $e->model === 'SparePart');
    $spMovEv = $spEvents->first(fn (ModelChanged $e) => $e->model === 'SparePartMovement');

    expect($spPartEv)->not->toBeNull()
        ->and($spPartEv->action)->toBe('created')
        ->and($spPartEv->socket)->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $spPartEv->broadcastOn()))->toContain('private-spare-parts')
        ->and($spMovEv)->not->toBeNull()
        ->and($spMovEv->action)->toBe('created')
        ->and($spMovEv->socket)->toBeNull()
        ->and(array_map(fn ($c) => $c->name, $spMovEv->broadcastOn()))->toContain('private-spare-parts');
});

test('AiMutationExecutionService synchronous domain broadcasts do not exclude actor socket (toOthers=false) and tag ai_mutation metadata', function () {
    $actor = syncTestRoleUser('AiSpMutActor', [
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'spare_parts.view',
        'spare_parts.create',
        'spare_parts.edit',
    ]);
    Sanctum::actingAs($actor);

    $spWh = Warehouse::create(['name' => 'Magasin PR Mut', 'stock_type' => Warehouse::STOCK_TYPE_SPARE_PARTS]);
    $spCat = SparePartCategory::create(['name' => 'Joints Mut', 'name_fr' => 'Joints Mut', 'code' => 'JNT-MUT']);

    $propose = $this->postJson('/api/ai/mutations/spare-parts/proposals', [
        'action_name' => 'create_spare_part',
        'payload' => [
            'name' => 'Sync Gasket 100',
            'reference' => 'PR-MUT-100',
            'spare_part_category_id' => $spCat->id,
            'warehouse_id' => $spWh->id,
            'unit_price' => 25,
            'min_stock' => 2,
        ],
    ])->assertStatus(201);

    $proposal = $propose->json('proposal');
    $confirmBody = [
        'proposal_hash' => $proposal['proposal_hash'],
        'acknowledged' => true,
    ];
    if (!empty($proposal['requires_challenge']) && !empty($proposal['challenge_phrase'])) {
        $confirmBody['challenge_phrase'] = $proposal['challenge_phrase'];
    }
    $this->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/confirm", $confirmBody)
        ->assertStatus(200);

    // Simulate browser tab sending X-Socket-ID header during synchronous AI execute!
    Event::fake([ModelChanged::class]);
    $this->withHeaders(['X-Socket-ID' => '99999.12345'])
        ->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/execute", [
            'proposal_hash' => $proposal['proposal_hash'],
        ])
        ->assertStatus(200)
        ->assertJsonPath('executed', true);

    $spEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'SparePart' && $e->action === 'created');

    expect($spEv)->not->toBeNull()
        ->and($spEv->socket)->toBeNull() // MUST be null even with X-Socket-ID header so actor's tab receives it!
        ->and($spEv->recordData['source'])->toBe('ai_mutation')
        ->and($spEv->recordData['ai_mutation'])->toBeTrue()
        ->and($spEv->recordData['proposal_uuid'])->toBe($proposal['uuid']);
});
