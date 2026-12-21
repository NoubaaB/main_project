<?php

use App\Events\ModelChanged;
use App\Models\FortnightActivity;
use App\Models\Role;
use App\Models\Section;
use App\Models\User;
use App\Models\Workforce;
use App\Observers\ModelChangeObserver;
use App\Support\BroadcastPayloadHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    ModelChangeObserver::resetMutes();
    config()->set('ai_mutations.enabled', true);
    config()->set('ai_mutations.execution_allowed', true);
    config()->set('ai_mutations.queue_connection', 'sync');
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

    $role = Role::create([
        'name' => 'FortnightPosSync_' . uniqid(),
        'permissions' => [
            'workforce.view',
            'workforce.fortnight',
            'workforce.create',
            'workforce.edit',
            'workforce.delete',
            'ai_prompt.view',
            'ai.mutations.propose',
            'ai.mutations.execute',
            'ai.mutations.bulk',
            'ai.mutations.high_impact',
        ],
        'is_super_admin' => false,
    ]);

    $this->actor = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);
    Sanctum::actingAs($this->actor);

    $this->section = Section::create([
        'name' => 'Section PosSync',
        'daily_price' => 150,
        'is_price_modifiable' => true,
    ]);
    $this->wf1 = Workforce::create([
        'full_name' => 'Worker One PosSync',
        'matricule' => 'MAT-POS-1',
        'cni' => 'CNI-POS-1',
        'daily_price' => 150,
    ]);
    $this->wf2 = Workforce::create([
        'full_name' => 'Worker Two PosSync',
        'matricule' => 'MAT-POS-2',
        'cni' => 'CNI-POS-2',
        'daily_price' => 180,
    ]);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

test('REST FortnightActivity store, update (same-day and date move), destroy, and bulkDeleteByDate broadcast exact affected_dates and old_date', function () {
    // 1. store -> single created with normalized date & affected_dates
    Event::fake([ModelChanged::class]);
    $storeRes = $this->postJson('/api/fortnight-activities', [
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-01',
        'section_id' => $this->section->id,
        'price' => 150,
    ])->assertStatus(201);

    $actId = (int) $storeRes->json('activity.id');
    $createdEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'created');

    expect($createdEv)->not->toBeNull()
        ->and($createdEv->recordId)->toBe($actId)
        ->and($createdEv->recordData['date'])->toBe('2026-12-01')
        ->and($createdEv->recordData['affected_dates'])->toBe(['2026-12-01'])
        ->and($createdEv->recordData['workforce_id'])->toBe($this->wf1->id)
        ->and($createdEv->recordData['workforce_ids'])->toBe([$this->wf1->id]);

    // 2. update moving date 2026-12-01 -> 2026-12-03 includes old_date AND both dates in affected_dates
    Event::fake([ModelChanged::class]);
    $this->putJson("/api/fortnight-activities/{$actId}", [
        'date' => '2026-12-03',
        'price' => 175,
    ])->assertStatus(200);

    $movedEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'updated');

    expect($movedEv)->not->toBeNull()
        ->and($movedEv->recordId)->toBe($actId)
        ->and($movedEv->recordData['date'])->toBe('2026-12-03')
        ->and($movedEv->recordData['old_date'])->toBe('2026-12-01')
        ->and($movedEv->recordData['affected_dates'])->toBe(['2026-12-01', '2026-12-03'])
        ->and($movedEv->recordData['workforce_ids'])->toBe([$this->wf1->id]);

    // 3. update on same date does NOT set old_date and sends single affected_date
    Event::fake([ModelChanged::class]);
    $this->putJson("/api/fortnight-activities/{$actId}", [
        'price' => 190,
    ])->assertStatus(200);

    $sameDayEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'updated');

    expect($sameDayEv)->not->toBeNull()
        ->and($sameDayEv->recordData)->not->toHaveKey('old_date')
        ->and($sameDayEv->recordData['date'])->toBe('2026-12-03')
        ->and($sameDayEv->recordData['affected_dates'])->toBe(['2026-12-03']);

    // 4. destroy sends non-empty recordData with id, date, workforce_id, price, affected_dates, deleted_count
    Event::fake([ModelChanged::class]);
    $this->deleteJson("/api/fortnight-activities/{$actId}")->assertStatus(200);

    $deletedEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'deleted');

    expect($deletedEv)->not->toBeNull()
        ->and($deletedEv->recordId)->toBe($actId)
        ->and($deletedEv->recordData['id'])->toBe($actId)
        ->and($deletedEv->recordData['date'])->toBe('2026-12-03')
        ->and($deletedEv->recordData['workforce_id'])->toBe($this->wf1->id)
        ->and($deletedEv->recordData['workforce_ids'])->toBe([$this->wf1->id])
        ->and((float) $deletedEv->recordData['price'])->toBe(190.0)
        ->and($deletedEv->recordData['affected_dates'])->toBe(['2026-12-03'])
        ->and($deletedEv->recordData['deleted_count'])->toBe(1);

    // 5. bulkDeleteByDate broadcasts affected_dates, affected_months, workforce_ids, deleted_count, is_bulk_summary
    FortnightActivity::create([
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-05',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 150,
    ]);
    FortnightActivity::create([
        'workforce_id' => $this->wf2->id,
        'date' => '2026-12-07',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 180,
    ]);

    Event::fake([ModelChanged::class]);
    $bulkDelRes = $this->postJson('/api/fortnight-activities/bulk-delete', [
        'dates' => ['2026-12-07', '2026-12-05'],
        'workforce_ids' => [$this->wf1->id, $this->wf2->id],
    ])->assertStatus(200);

    expect($bulkDelRes->json('deleted_count'))->toBe(2)
        ->and($bulkDelRes->json('affected_dates'))->toBe(['2026-12-05', '2026-12-07'])
        ->and($bulkDelRes->json('affected_dates_truncated'))->toBeFalse();

    $bulkDelEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'deleted');

    expect($bulkDelEv)->not->toBeNull()
        ->and($bulkDelEv->recordId)->toBe(0)
        ->and($bulkDelEv->recordData['is_bulk_summary'])->toBeTrue()
        ->and($bulkDelEv->recordData['requires_refresh'])->toBeTrue()
        ->and($bulkDelEv->recordData['deleted_count'])->toBe(2)
        ->and($bulkDelEv->recordData['affected_count'])->toBe(2)
        ->and($bulkDelEv->recordData['affected_dates'])->toBe(['2026-12-05', '2026-12-07'])
        ->and($bulkDelEv->recordData['affected_dates_truncated'])->toBeFalse()
        ->and($bulkDelEv->recordData['affected_months'])->toBe(['2026-12'])
        ->and($bulkDelEv->recordData['workforce_ids'])->toEqualCanonicalizing([$this->wf1->id, $this->wf2->id]);
});

test('GraphQL FortnightActivity mutations and date-scoped queries carry positional affected_dates and support dates[] filtering', function () {
    // 1. createFortnightActivity via GraphQL
    Event::fake([ModelChanged::class]);
    $createGql = $this->postJson('/api/graphql', [
        'query' => 'mutation($wf: Int!, $date: String!, $price: Float!, $sec: Int) { createFortnightActivity(workforce_id: $wf, date: $date, price: $price, section_id: $sec) { activity { id date price } } }',
        'variables' => ['wf' => $this->wf1->id, 'date' => '2026-12-10', 'price' => 160, 'sec' => $this->section->id],
    ])->assertStatus(200);

    $gqlId = (int) $createGql->json('data.createFortnightActivity.activity.id');
    expect($gqlId)->toBeGreaterThan(0);

    $gqlCreateEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'created');
    expect($gqlCreateEv->recordData['affected_dates'])->toBe(['2026-12-10']);

    // Create a second activity on another day
    FortnightActivity::create([
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-12',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 170,
    ]);

    // 2. GraphQL date-scoped fortnightActivities & fortnightDailyTotals (no year/month required!)
    $gqlActs = $this->postJson('/api/graphql', [
        'query' => 'query($dates: [String], $wfs: [Int]) { fortnightActivities(dates: $dates, workforce_ids: $wfs) { id date price } }',
        'variables' => ['dates' => ['2026-12-10'], 'wfs' => [$this->wf1->id]],
    ])->assertStatus(200);

    expect($gqlActs->json('data.fortnightActivities'))->toHaveCount(1)
        ->and((int) $gqlActs->json('data.fortnightActivities.0.id'))->toBe($gqlId);

    $gqlTotals = $this->postJson('/api/graphql', [
        'query' => 'query($dates: [String]) { fortnightDailyTotals(dates: $dates) { date total_price count } }',
        'variables' => ['dates' => ['2026-12-10', '2026-12-11']],
    ])->assertStatus(200);

    expect($gqlTotals->json('data.fortnightDailyTotals'))->toHaveCount(1)
        ->and($gqlTotals->json('data.fortnightDailyTotals.0.date'))->toBe('2026-12-10')
        ->and((float) $gqlTotals->json('data.fortnightDailyTotals.0.total_price'))->toBe(160.0);

    // 3. deleteFortnightActivity via GraphQL includes affected_dates
    Event::fake([ModelChanged::class]);
    $this->postJson('/api/graphql', [
        'query' => 'mutation($id: ID!) { deleteFortnightActivity(id: $id) }',
        'variables' => ['id' => (string) $gqlId],
    ])->assertStatus(200)->assertJsonPath('data.deleteFortnightActivity', true);

    $gqlDelEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'deleted');
    expect($gqlDelEv)->not->toBeNull()
        ->and($gqlDelEv->recordData['affected_dates'])->toBe(['2026-12-10'])
        ->and($gqlDelEv->recordData['workforce_id'])->toBe($this->wf1->id);

    // 4. bulkDeleteFortnightActivities via GraphQL returns and broadcasts affected_dates
    Event::fake([ModelChanged::class]);
    $this->postJson('/api/graphql', [
        'query' => 'mutation($dates: [String]) { bulkDeleteFortnightActivities(dates: $dates) { deleted_count affected_dates affected_dates_truncated } }',
        'variables' => ['dates' => ['2026-12-12']],
    ])->assertStatus(200)
        ->assertJsonPath('data.bulkDeleteFortnightActivities.deleted_count', 1)
        ->assertJsonPath('data.bulkDeleteFortnightActivities.affected_dates', ['2026-12-12']);

    $gqlBulkEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'deleted');
    expect($gqlBulkEv->recordData['affected_dates'])->toBe(['2026-12-12'])
        ->and($gqlBulkEv->recordData['is_bulk_summary'])->toBeTrue();
});

test('REST GET /api/fortnight-activities and /api/fortnight-activities/daily-totals support dates[] and comma-separated dates with validation and backwards compatibility', function () {
    FortnightActivity::create([
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-01',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 100,
    ]);
    FortnightActivity::create([
        'workforce_id' => $this->wf2->id,
        'date' => '2026-12-01',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 200,
    ]);
    FortnightActivity::create([
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-02',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 120,
    ]);
    FortnightActivity::create([
        'workforce_id' => $this->wf1->id,
        'date' => '2026-12-03',
        'fortnight_period' => 'Q1',
        'section_id' => $this->section->id,
        'price' => 140,
    ]);

    // 1. Array dates[] on index (without year/month) returns ONLY matching dates for selected workforce
    $idxArray = $this->getJson('/api/fortnight-activities?dates[]=2026-12-01&dates[]=2026-12-03&workforce_ids[]=' . $this->wf1->id)
        ->assertStatus(200);
    $returnedDates = collect($idxArray->json('activities'))
        ->map(fn ($a) => substr((string) $a['date'], 0, 10))
        ->values()
        ->all();
    expect($returnedDates)->toBe(['2026-12-01', '2026-12-03'])
        ->and($idxArray->json('activities.0.section.id'))->toBe($this->section->id)
        ->and($idxArray->json('activities.0.workforce.id'))->toBe($this->wf1->id);

    // 2. Comma-separated dates on index works too
    $idxCsv = $this->getJson('/api/fortnight-activities?dates=2026-12-02&workforce_id=' . $this->wf1->id)
        ->assertStatus(200);
    expect($idxCsv->json('activities'))->toHaveCount(1)
        ->and(substr((string) $idxCsv->json('activities.0.date'), 0, 10))->toBe('2026-12-02');

    // 3. Array dates[] on daily-totals (without year/month) returns ONLY matching dates with accurate aggregates
    $dtRes = $this->getJson('/api/fortnight-activities/daily-totals?dates[]=2026-12-01&dates[]=2026-12-09')
        ->assertStatus(200);
    expect($dtRes->json('daily_totals'))->toHaveCount(1)
        ->and($dtRes->json('daily_totals.0.date'))->toBe('2026-12-01')
        ->and((float) $dtRes->json('daily_totals.0.total_price'))->toBe(300.0)
        ->and($dtRes->json('daily_totals.0.count'))->toBe(2);

    // 4. daily-totals with optional workforce_ids[] filter scopes totals to that workforce
    $dtWfRes = $this->getJson('/api/fortnight-activities/daily-totals?dates=2026-12-01&workforce_ids[]=' . $this->wf1->id)
        ->assertStatus(200);
    expect($dtWfRes->json('daily_totals'))->toHaveCount(1)
        ->and((float) $dtWfRes->json('daily_totals.0.total_price'))->toBe(100.0)
        ->and($dtWfRes->json('daily_totals.0.count'))->toBe(1);

    // 5. Backwards compatibility: year + month without dates still returns entire month
    $fullMonth = $this->getJson('/api/fortnight-activities/daily-totals?year=2026&month=12')
        ->assertStatus(200);
    expect($fullMonth->json('daily_totals'))->toHaveCount(3);

    // 6. Validation: > 31 dates or malformed date returns 422
    $tooMany = [];
    for ($i = 1; $i <= 32; $i++) {
        $tooMany[] = sprintf('2026-%02d-%02d', $i <= 31 ? 1 : 2, $i <= 31 ? $i : 1);
    }
    $this->getJson('/api/fortnight-activities/daily-totals?' . http_build_query(['dates' => $tooMany]))
        ->assertStatus(422);
    $this->getJson('/api/fortnight-activities/daily-totals?dates[]=2026-02-30')
        ->assertStatus(422);
});

test('AiDataEntryExecutionService execute and rollback emit exact affected_dates (with >31 cap & truncation flag) and BroadcastPayloadHelper preserves them', function () {
    // 1. Small batch (2 dates) -> affected_dates exact, affected_dates_truncated=false
    $propose = $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'rows' => [
            ['workforce_id' => $this->wf1->id, 'date' => '2026-12-14', 'section_id' => $this->section->id, 'price' => 150],
            ['workforce_id' => $this->wf2->id, 'date' => '2026-12-10', 'section_id' => $this->section->id, 'price' => 180],
        ],
    ])->assertStatus(201);

    $proposal = $propose->json('proposal');
    $batch = $propose->json('batch');

    $confirmBody = ['proposal_hash' => $proposal['proposal_hash'], 'acknowledged' => true];
    if (!empty($proposal['requires_challenge']) && !empty($proposal['challenge_phrase'])) {
        $confirmBody['challenge_phrase'] = $proposal['challenge_phrase'];
    }
    $this->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/confirm", $confirmBody)->assertStatus(200);

    Event::fake([ModelChanged::class]);
    $execRes = $this->postJson("/api/ai/mutations/proposals/{$proposal['uuid']}/execute", [
        'proposal_hash' => $proposal['proposal_hash'],
    ])->assertStatus(200);

    expect($execRes->json('execution_result.affected_dates'))->toBe(['2026-12-10', '2026-12-14'])
        ->and($execRes->json('execution_result.affected_dates_truncated'))->toBeFalse();

    $execEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'created');

    expect($execEv)->not->toBeNull()
        ->and($execEv->recordData['affected_dates'])->toBe(['2026-12-10', '2026-12-14'])
        ->and($execEv->recordData['affected_dates_truncated'])->toBeFalse()
        ->and($execEv->recordData['workforce_ids'])->toEqualCanonicalizing([$this->wf1->id, $this->wf2->id]);

    // Rollback also includes affected_dates on both HTTP response and ModelChanged broadcast
    Event::fake([ModelChanged::class]);
    $rbRes = $this->postJson("/api/ai/data-entry/batches/{$batch['uuid']}/rollback")
        ->assertStatus(200);

    expect($rbRes->json('affected_dates'))->toBe(['2026-12-10', '2026-12-14'])
        ->and($rbRes->json('affected_dates_truncated'))->toBeFalse();

    $rbEv = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity' && $e->action === 'deleted');

    expect($rbEv)->not->toBeNull()
        ->and($rbEv->recordData['affected_dates'])->toBe(['2026-12-10', '2026-12-14'])
        ->and($rbEv->recordData['affected_dates_truncated'])->toBeFalse();

    // 2. Batch spanning 33 distinct dates -> capped at 31 + affected_dates_truncated=true
    $rows33 = [];
    for ($d = 1; $d <= 31; $d++) {
        $rows33[] = ['workforce_id' => $this->wf1->id, 'date' => sprintf('2026-10-%02d', $d), 'section_id' => $this->section->id, 'price' => 100];
    }
    $rows33[] = ['workforce_id' => $this->wf1->id, 'date' => '2026-11-01', 'section_id' => $this->section->id, 'price' => 100];
    $rows33[] = ['workforce_id' => $this->wf1->id, 'date' => '2026-11-02', 'section_id' => $this->section->id, 'price' => 100];

    $prop33 = $this->postJson('/api/ai/data-entry/batches/propose', [
        'target_table' => 'fortnight_activities',
        'operation_type' => 'insert',
        'rows' => $rows33,
    ])->assertStatus(201)->json('proposal');

    $this->postJson("/api/ai/mutations/proposals/{$prop33['uuid']}/confirm", [
        'proposal_hash' => $prop33['proposal_hash'],
        'acknowledged' => true,
        'challenge_phrase' => $prop33['challenge_phrase'],
    ])->assertStatus(200);

    Event::fake([ModelChanged::class]);
    $exec33 = $this->postJson("/api/ai/mutations/proposals/{$prop33['uuid']}/execute", [
        'proposal_hash' => $prop33['proposal_hash'],
    ])->assertStatus(200);

    $ev33 = Event::dispatched(ModelChanged::class)
        ->map(fn ($args) => $args[0])
        ->first(fn (ModelChanged $e) => $e->model === 'FortnightActivity');

    expect($ev33)->not->toBeNull()
        ->and($ev33->recordData['affected_dates'])->toHaveCount(31)
        ->and($ev33->recordData['affected_dates_truncated'])->toBeTrue()
        ->and($exec33->json('execution_result.affected_dates_truncated'))->toBeTrue();

    // 3. BroadcastPayloadHelper preserves positional keys even when heavy noise fields trigger Pass 4/5 compaction
    $heavyWithPositional = [
        'id' => 55,
        'date' => '2026-12-01T00:00:00.000000Z',
        'old_date' => '2026-11-30T00:00:00.000000Z',
        'workforce_id' => 7,
        'workforce_ids' => [7, 8],
        'price' => 150.5,
        'deleted_count' => 0,
        'inserted_count' => 2,
        'affected_dates' => ['2026-11-30', '2026-12-01'],
        'affected_dates_truncated' => false,
        'description' => str_repeat('Verbose noise ', 700),
        'extra_blob' => array_fill(0, 120, str_repeat('Heavy element ', 10)),
    ];
    $compacted = BroadcastPayloadHelper::compact('FortnightActivity', $heavyWithPositional);
    expect($compacted['date'])->toBe('2026-12-01')
        ->and($compacted['old_date'])->toBe('2026-11-30')
        ->and($compacted['affected_dates'])->toBe(['2026-11-30', '2026-12-01'])
        ->and($compacted['affected_dates_truncated'])->toBeFalse()
        ->and($compacted['workforce_id'])->toBe(7)
        ->and($compacted['workforce_ids'])->toBe([7, 8])
        ->and((float) $compacted['price'])->toBe(150.5)
        ->and($compacted['inserted_count'])->toBe(2)
        ->and(BroadcastPayloadHelper::fitsWireBudget($compacted))->toBeTrue();
});
