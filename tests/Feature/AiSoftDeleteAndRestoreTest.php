<?php

use App\Events\ModelChanged;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\FortnightActivity;
use App\Models\Role;
use App\Models\Section;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Workforce;
use App\Models\WorkforceFortnightPayment;
use App\Services\Ai\Agent\AiToolRegistry;
use App\Services\Ai\DakhlaFiscalPromptBuilder;
use App\Services\Ai\Mutations\AiProposalToolRegistry;
use App\Services\Ai\Tools\ListSoftDeletedRecordsTool;
use App\Services\Ai\Tools\ProposeTrashMutationTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.allowed_modules', ['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash']);
    config()->set('ai_mutations.trash.sync_threshold', 50);
});

function sdCreateUser(array $permissions, bool $isSuperAdmin = false): User
{
    $role = Role::create([
        'name' => 'TrashRole-' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
}

function sdSeedFortnightFixtures(): array
{
    $section = Section::create(['name' => 'Filetage A']);
    $wf1 = Workforce::create(['matricule' => 'WF-001', 'full_name' => 'Ahmed Benali', 'cni' => 'AA10001']);
    $wf2 = Workforce::create(['matricule' => 'WF-002', 'full_name' => 'Fatima Zahra', 'cni' => 'AA10002']);

    $a1 = FortnightActivity::create([
        'workforce_id' => $wf1->id,
        'date' => '2026-12-20',
        'fortnight_period' => 'Q2',
        'section_id' => $section->id,
        'price' => 120.00,
        'is_fixed_price' => false,
    ]);

    $a2 = FortnightActivity::create([
        'workforce_id' => $wf2->id,
        'date' => '2026-12-20',
        'fortnight_period' => 'Q2',
        'section_id' => $section->id,
        'price' => 95.50,
        'is_fixed_price' => true,
    ]);

    $otherDay = FortnightActivity::create([
        'workforce_id' => $wf1->id,
        'date' => '2026-12-21',
        'fortnight_period' => 'Q2',
        'section_id' => $section->id,
        'price' => 110.00,
        'is_fixed_price' => false,
    ]);

    return compact('section', 'wf1', 'wf2', 'a1', 'a2', 'otherDay');
}

test('strict opt-in ai.mutations.delete gates propose_trash_mutation and hard_delete is always prohibited', function () {
    $fx = sdSeedFortnightFixtures();

    // Super admin WITHOUT ai.mutations.delete MUST NOT receive propose_trash_mutation and gets 403
    $noDeleteUser = sdCreateUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'workforce.manage',
    ], isSuperAdmin: true);

    $proposalRegistry = app(AiProposalToolRegistry::class);
    expect(array_keys($proposalRegistry->getAuthorizedTools($noDeleteUser)))
        ->not->toContain('propose_trash_mutation');

    Sanctum::actingAs($noDeleteUser);
    $this->postJson('/api/ai/mutations/trash/proposals', [
        'operation' => 'soft_delete',
        'entity' => 'fortnight_activities',
        'date' => '2026/12/20',
    ])->assertStatus(403);

    // User WITH ai.mutations.delete gets propose_trash_mutation AND status lists 'trash'
    $deleteUser = sdCreateUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.delete',
        'workforce.manage',
    ]);

    expect(array_keys($proposalRegistry->getAuthorizedTools($deleteUser)))
        ->toContain('propose_trash_mutation');

    Sanctum::actingAs($deleteUser);
    $statusRes = $this->getJson('/api/ai/mutations/status')->assertOk();
    expect($statusRes->json('allowed_modules'))->toContain('trash')
        ->and($statusRes->json('permissions.delete'))->toBeTrue();

    // Permanent / hard_delete is ALWAYS strictly prohibited (403) even with ai.mutations.delete
    $this->postJson('/api/ai/mutations/trash/proposals', [
        'operation' => 'hard_delete',
        'entity' => 'fortnight_activities',
        'record_ids' => [$fx['a1']->id],
    ])->assertStatus(403);

    // Sensitive tables (users / roles / invoices) are rejected
    $this->postJson('/api/ai/mutations/trash/proposals', [
        'operation' => 'soft_delete',
        'entity' => 'users',
        'record_ids' => [$deleteUser->id],
    ])->assertStatus(422);

    // Active rows remain completely untouched
    expect(FortnightActivity::count())->toBe(3);
});

test('governed soft_delete, list_soft_deleted_records, restore, and rollback work end-to-end on fortnight_activities with positional realtime_sync', function () {
    $fx = sdSeedFortnightFixtures();

    $user = sdCreateUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.delete',
        'workforce.manage',
    ]);
    Sanctum::actingAs($user);

    // 1. Stage governed soft_delete via ProposeTrashMutationTool using slash date "2026/12/20"
    /** @var ProposeTrashMutationTool $trashTool */
    $trashTool = app(ProposeTrashMutationTool::class);
    $validated = $trashTool->validateArguments([
        'operation' => 'soft_delete',
        'entity' => 'fortnight_activities',
        'date' => '2026/12/20',
        'reason' => 'Remove duplicate entries for 2026/12/20',
    ]);
    expect($validated['valid'])->toBeTrue();

    $staged = $trashTool->execute($user, $validated['arguments']);
    expect($staged['ok'])->toBeTrue()
        ->and($staged['executed'])->toBeFalse()
        ->and($staged['awaiting_confirmation'])->toBeTrue()
        ->and($staged['module_key'])->toBe('trash')
        ->and($staged['action_name'])->toBe('trash.soft_delete')
        ->and($staged['operation_type'])->toBe('soft_delete')
        ->and($staged['target_count'])->toBe(2)
        ->and($staged['proposal']['preview_summary']['affected_dates'])->toBe(['2026-12-20'])
        ->and($staged['proposal']['preview_summary']['recoverable'])->toBeTrue()
        ->and((float) $staged['proposal']['preview_summary']['total_amount'])->toBe(215.5)
        ->and($staged['proposal']['preview_summary']['rows'])->toHaveCount(2);

    // Staging MUST NOT mutate DB yet
    expect(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(2);

    // 2. Confirm + Execute soft_delete and verify ModelChanged + HTTP realtime_sync
    $proposalUuid = $staged['proposal_uuid'];
    $proposalHash = $staged['proposal_hash'];
    $challengePhrase = $staged['proposal']['challenge_phrase'];

    $this->postJson("/api/ai/mutations/proposals/{$proposalUuid}/confirm", [
        'proposal_hash' => $proposalHash,
        'acknowledged' => true,
        'challenge_phrase' => $challengePhrase,
    ])->assertOk();

    Event::fake([ModelChanged::class]);

    $execRes = $this->postJson("/api/ai/mutations/proposals/{$proposalUuid}/execute", [
        'proposal_hash' => $proposalHash,
    ])->assertOk();

    expect($execRes->json('executed'))->toBeTrue()
        ->and($execRes->json('realtime_sync.model_name'))->toBe('FortnightActivity')
        ->and($execRes->json('realtime_sync.action'))->toBe('deleted')
        ->and($execRes->json('realtime_sync.source'))->toBe('ai_mutation')
        ->and($execRes->json('realtime_sync.is_bulk_summary'))->toBeTrue()
        ->and($execRes->json('realtime_sync.requires_refresh'))->toBeTrue()
        ->and($execRes->json('realtime_sync.affected_dates'))->toBe(['2026-12-20'])
        ->and($execRes->json('realtime_sync.affected_months'))->toBe(['2026-12'])
        ->and($execRes->json('realtime_sync.deleted_count'))->toBe(2)
        ->and($execRes->json('realtime_sync.restored'))->toBeFalse();

    // Soft deleted ONLY (still in DB via onlyTrashed, 2026-12-21 untouched!)
    expect(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(0)
        ->and(FortnightActivity::onlyTrashed()->whereDate('date', '2026-12-20')->count())->toBe(2)
        ->and(FortnightActivity::whereDate('date', '2026-12-21')->count())->toBe(1);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event): bool {
        return $event->model === 'FortnightActivity'
            && $event->action === 'deleted'
            && ($event->recordData['affected_dates'] ?? []) === ['2026-12-20']
            && ($event->recordData['source'] ?? null) === 'ai_mutation'
            && ($event->recordData['deleted_count'] ?? 0) === 2;
    });

    // 3. Inspect soft-deleted records via read-only ListSoftDeletedRecordsTool (using friendly alias 'fortnight')
    /** @var ListSoftDeletedRecordsTool $listTool */
    $listTool = app(ListSoftDeletedRecordsTool::class);
    $listArgs = $listTool->validateArguments([
        'entity' => 'fortnight',
        'date' => '2026/12/20',
    ]);
    expect($listArgs['valid'])->toBeTrue();

    $trashedListing = $listTool->execute($user, $listArgs['arguments']);
    expect($trashedListing['ok'])->toBeTrue()
        ->and($trashedListing['entity'])->toBe('fortnight_activities')
        ->and($trashedListing['total_trashed'])->toBe(2)
        ->and($trashedListing['affected_dates'])->toBe(['2026-12-20'])
        ->and($trashedListing['records'])->toHaveCount(2)
        ->and($trashedListing['records'][0]['deleted_at'])->not->toBeNull();

    // 4. Stage, confirm & execute RESTORE via ProposeTrashMutationTool
    $restoreArgs = $trashTool->validateArguments([
        'operation' => 'restore',
        'entity' => 'fortnight_activities',
        'date' => '2026/12/20',
    ]);
    $restoreStaged = $trashTool->execute($user, $restoreArgs['arguments']);
    expect($restoreStaged['ok'])->toBeTrue()
        ->and($restoreStaged['action_name'])->toBe('trash.restore')
        ->and($restoreStaged['operation_type'])->toBe('restore')
        ->and($restoreStaged['target_count'])->toBe(2);

    $this->postJson("/api/ai/mutations/proposals/{$restoreStaged['proposal_uuid']}/confirm", [
        'proposal_hash' => $restoreStaged['proposal_hash'],
        'acknowledged' => true,
        'challenge_phrase' => $restoreStaged['proposal']['challenge_phrase'],
    ])->assertOk();

    Event::fake([ModelChanged::class]);

    $restoreExec = $this->postJson("/api/ai/mutations/proposals/{$restoreStaged['proposal_uuid']}/execute", [
        'proposal_hash' => $restoreStaged['proposal_hash'],
    ])->assertOk();

    expect($restoreExec->json('executed'))->toBeTrue()
        ->and($restoreExec->json('realtime_sync.model_name'))->toBe('FortnightActivity')
        ->and($restoreExec->json('realtime_sync.action'))->toBe('created')
        ->and($restoreExec->json('realtime_sync.restored'))->toBeTrue()
        ->and($restoreExec->json('realtime_sync.restored_count'))->toBe(2)
        ->and($restoreExec->json('realtime_sync.inserted_count'))->toBe(2)
        ->and($restoreExec->json('realtime_sync.affected_dates'))->toBe(['2026-12-20']);

    expect(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(2)
        ->and(FortnightActivity::onlyTrashed()->whereDate('date', '2026-12-20')->count())->toBe(0);

    Event::assertDispatched(ModelChanged::class, function (ModelChanged $event): bool {
        return $event->model === 'FortnightActivity'
            && $event->action === 'created'
            && ($event->recordData['restored'] ?? false) === true
            && ($event->recordData['affected_dates'] ?? []) === ['2026-12-20'];
    });

    // 5. Rollback the restore proposal -> re-soft-deletes cleanly + emits positional realtime_sync
    Event::fake([ModelChanged::class]);

    $rbRes = $this->postJson("/api/ai/mutations/proposals/{$restoreStaged['proposal_uuid']}/rollback")
        ->assertOk();

    expect($rbRes->json('rolled_back'))->toBeTrue()
        ->and($rbRes->json('realtime_sync.action'))->toBe('deleted')
        ->and($rbRes->json('realtime_sync.affected_dates'))->toBe(['2026-12-20'])
        ->and($rbRes->json('realtime_sync.deleted_count'))->toBe(2);

    expect(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(0)
        ->and(FortnightActivity::onlyTrashed()->whereDate('date', '2026-12-20')->count())->toBe(2);

    // Rollback the original soft_delete proposal -> restores cleanly + idempotent second call
    $rbSoftRes = $this->postJson("/api/ai/mutations/proposals/{$proposalUuid}/rollback")
        ->assertOk();

    expect($rbSoftRes->json('rolled_back'))->toBeTrue()
        ->and($rbSoftRes->json('realtime_sync.action'))->toBe('created')
        ->and($rbSoftRes->json('realtime_sync.restored'))->toBeTrue()
        ->and(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(2);

    $rbReplay = $this->postJson("/api/ai/mutations/proposals/{$proposalUuid}/rollback")
        ->assertOk();
    expect($rbReplay->json('idempotent_replay'))->toBeTrue();
});

test('fortnight_activities soft delete refuses already-paid fortnight periods', function () {
    $fx = sdSeedFortnightFixtures();

    WorkforceFortnightPayment::create([
        'workforce_id' => $fx['wf1']->id,
        'year' => 2026,
        'month' => 12,
        'fortnight_period' => 'Q2',
        'is_paid' => true,
        'paid_at' => now(),
    ]);

    $user = sdCreateUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.bulk',
        'ai.mutations.delete',
        'workforce.manage',
    ]);
    Sanctum::actingAs($user);

    $this->postJson('/api/ai/mutations/trash/proposals', [
        'operation' => 'soft_delete',
        'entity' => 'fortnight_activities',
        'date' => '2026-12-20',
    ])->assertStatus(422);

    expect(FortnightActivity::whereDate('date', '2026-12-20')->count())->toBe(2);
});

test('governed soft delete & restore work on charges and system prompt advertises trash tools when authorized', function () {
    $supplier = Supplier::create(['name' => 'Atlantic Catch SARL']);
    $cat = ChargeCategory::create(['name' => 'Fuel & Ice']);
    $charge = Charge::create([
        'date' => '2026-12-20',
        'supplier_id' => $supplier->id,
        'charge_category_id' => $cat->id,
        'total_price' => 4500.00,
    ]);

    $user = sdCreateUser([
        'ai_prompt.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'ai.mutations.delete',
        'charges.view',
        'charges.delete',
    ]);
    Sanctum::actingAs($user);

    // Stage single-record soft_delete (1 row: does NOT require ai.mutations.bulk or ai.mutations.high_impact!)
    $propRes = $this->postJson('/api/ai/mutations/trash/proposals', [
        'operation' => 'soft_delete',
        'entity' => 'charges',
        'record_ids' => [$charge->id],
    ])->assertStatus(201);

    $uuid = $propRes->json('proposal.uuid');
    $hash = $propRes->json('proposal.proposal_hash');

    $this->postJson("/api/ai/mutations/proposals/{$uuid}/confirm", [
        'proposal_hash' => $hash,
        'acknowledged' => true,
    ])->assertOk();

    Event::fake([ModelChanged::class]);
    $execRes = $this->postJson("/api/ai/mutations/proposals/{$uuid}/execute", [
        'proposal_hash' => $hash,
    ])->assertOk();

    expect($execRes->json('executed'))->toBeTrue()
        ->and($execRes->json('realtime_sync.model_name'))->toBe('Charge')
        ->and($execRes->json('realtime_sync.action'))->toBe('deleted')
        ->and(Charge::find($charge->id))->toBeNull()
        ->and(Charge::onlyTrashed()->find($charge->id))->not->toBeNull();

    // Verify list_soft_deleted_records finds the trashed Charge
    $listed = app(ListSoftDeletedRecordsTool::class)->execute($user, [
        'entity' => 'charges',
        'date' => '2026-12-20',
        'limit' => 25,
    ]);
    expect($listed['ok'])->toBeTrue()
        ->and($listed['total_trashed'])->toBe(1)
        ->and($listed['records'][0]['id'])->toBe($charge->id);

    // Verify native agent system prompt explicitly tells the LLM governed soft delete & restore ARE enabled
    $authorizedTools = array_merge(
        app(AiToolRegistry::class)->getAuthorizedTools($user),
        app(AiProposalToolRegistry::class)->getAuthorizedTools($user)
    );
    $prompt = app(DakhlaFiscalPromptBuilder::class)->buildNativeAgentSystemPrompt($user, $authorizedTools);

    expect($prompt)->toContain('propose_trash_mutation')
        ->and($prompt)->toContain('list_soft_deleted_records')
        ->and($prompt)->toContain('GOVERNED SOFT DELETE & TRASH RESTORE ARE ENABLED');
});
