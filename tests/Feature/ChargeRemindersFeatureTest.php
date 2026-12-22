<?php

use App\Events\ModelChanged;
use App\Models\AiTrigger;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\ChargeReminder;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\Notification;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Mutations\AiMutationCatalogRegistry;
use App\Services\Ai\Mutations\ChargesMutationCatalog;
use App\Services\Ai\UnslothClient;
use App\Services\Charges\ChargeReminderEvaluatorService;
use App\Services\WebPushService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);

    // Bind an empty MockHandler so any accidental Unsloth HTTP call fails loudly.
    $mock = new MockHandler([]);
    $guzzle = new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]);
    $this->app->instance(UnslothClient::class, new UnslothClient(
        $guzzle,
        'http://127.0.0.1:8888',
        'http://127.0.0.1:8888/v1',
        'lmstudio-community/Qwen3.8-27B-GGUF',
        30
    ));
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * @param array<int, string> $permissions
 */
function r8aUser(array $permissions, bool $isSuperAdmin = false, string $roleName = 'R8ARole', bool $isActive = true): User
{
    $role = Role::create([
        'name' => $roleName . '_' . uniqid(),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    return User::factory()->create([
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
}

/**
 * @return array{category: ChargeCategory, detail_category: DetailChargeCategory, supplier: Supplier}
 */
function r8aDeps(): array
{
    $category = ChargeCategory::create([
        'name' => 'Reception Fish ' . uniqid(),
    ]);
    $detailCategory = DetailChargeCategory::create([
        'name' => 'Fresh Fish Line ' . uniqid(),
        'charge_category_id' => $category->id,
    ]);
    $supplier = Supplier::create([
        'name' => 'Atlantique Supplier ' . uniqid(),
        'payment_delay_days' => 15,
    ]);

    return [
        'category' => $category,
        'detail_category' => $detailCategory,
        'supplier' => $supplier,
    ];
}

function r8aCharge(
    array $deps,
    float $weight = 1000.0,
    float $price = 10000.0,
    ?float $ttc = 10000.0,
    float $tvaRate = 0.0,
    float $tvaAmount = 0.0,
    array $tracking = ['TRK-8A-001']
): Charge {
    return Charge::create([
        'date' => '2026-12-22',
        'charge_category_id' => $deps['category']->id,
        'supplier_id' => $deps['supplier']->id,
        'reception_tracking_number' => $tracking,
        'total_weight' => $weight,
        'total_price' => $price,
        'tva_rate' => $tvaRate,
        'tva_amount' => $tvaAmount,
        'total_ttc' => $ttc,
        'allow_invoice' => true,
    ]);
}

/**
 * @return array<int, array<string, mixed>>
 */
function r8aParseSse(string $body): array
{
    $events = [];
    $blocks = preg_split("/\r?\n\r?\n/", trim($body)) ?: [];
    foreach ($blocks as $block) {
        $eventName = null;
        $dataLines = [];
        foreach (preg_split("/\r?\n/", $block) ?: [] as $line) {
            if (str_starts_with($line, 'event:')) {
                $eventName = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $dataLines[] = trim(substr($line, 5));
            }
        }
        if ($eventName !== null) {
            $rawData = implode("\n", $dataLines);
            $decoded = json_decode($rawData, true);
            $events[] = [
                'event' => $eventName,
                'data' => is_array($decoded) ? $decoded : $rawData,
            ];
        }
    }

    return $events;
}

test('1. threshold crossing via observer fires exactly once and ignores subsequent updates', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 4000.0, price: 20000.0, ttc: 20000.0);

    $reminder = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    expect(Notification::where('type', 'charge_reminder')->count())->toBe(0);

    Event::fake([ModelChanged::class]);

    $charge->update(['total_weight' => 5250.00]);

    $reminder->refresh();
    expect($reminder->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and($reminder->triggered_charge_id)->toBe($charge->id)
        ->and((float) $reminder->triggered_value)->toBe(5250.0)
        ->and($reminder->triggered_at)->not->toBeNull()
        ->and($reminder->last_notified_at)->not->toBeNull()
        ->and($reminder->suppressed_reason)->toBeNull();

    $notifs = Notification::where('type', 'charge_reminder')->where('user_id', $owner->id)->get();
    expect($notifs)->toHaveCount(1);

    $notif = $notifs->first();
    expect($notif->action)->toBe('threshold_reached')
        ->and((int) $notif->record_id)->toBe($charge->id)
        ->and($notif->permission_key)->toBe('charges.view')
        ->and((int) $notif->data['charge_id'])->toBe($charge->id)
        ->and($notif->data['metric'])->toBe('total_weight')
        ->and((float) $notif->data['threshold_value'])->toBe(5000.0)
        ->and((float) $notif->data['actual_value'])->toBe(5250.0);

    // Broadcast events stay strictly on owner's private channel and include owner/notification metadata for live WS
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $e) use ($owner, $charge, $notif) {
        if (
            $e->model !== 'charge_reminder'
            || $e->action !== 'threshold_reached'
            || $e->recordId !== $charge->id
            || $e->extraChannels !== ['App.Models.User.' . $owner->id]
        ) {
            return false;
        }

        $wireData = $e->broadcastWith()['record_data'] ?? [];

        return ($e->recordData['target_user_id'] ?? null) === $owner->id
            && ($e->recordData['user_id'] ?? null) === $owner->id
            && ($e->recordData['notification_id'] ?? null) === $notif->id
            && ($e->recordData['triggered_charge_id'] ?? null) === $charge->id
            && (float) ($e->recordData['triggered_value'] ?? 0) === 5250.0
            && (float) ($e->recordData['actual_value'] ?? 0) === 5250.0
            && ($wireData['target_user_id'] ?? null) === $owner->id
            && ($wireData['user_id'] ?? null) === $owner->id
            && ($wireData['notification_id'] ?? null) === $notif->id;
    });

    // Subsequent updates NEVER duplicate the notification
    $charge->update(['total_weight' => 7500.00]);
    DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $deps['detail_category']->id,
        'weight' => 1000.00,
        'unit_price' => 10.00,
        'total_price' => 10000.00,
    ]);

    expect(Notification::where('type', 'charge_reminder')->count())->toBe(1);
});

test('2. DetailCharge delete-and-recreate inside DB::transaction evaluates final committed totals only once', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 2000.0, price: 10000.0, ttc: 10000.0);

    $existingDetail = DetailCharge::create([
        'charge_id' => $charge->id,
        'detail_charge_category_id' => $deps['detail_category']->id,
        'weight' => 2000.00,
        'unit_price' => 5.00,
        'total_price' => 10000.00,
    ]);

    $reminder = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    DB::transaction(function () use ($charge, $existingDetail, $deps) {
        $existingDetail->delete();
        DetailCharge::create([
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $deps['detail_category']->id,
            'weight' => 3000.00,
            'unit_price' => 5.00,
            'total_price' => 15000.00,
        ]);
        DetailCharge::create([
            'charge_id' => $charge->id,
            'detail_charge_category_id' => $deps['detail_category']->id,
            'weight' => 2500.00,
            'unit_price' => 5.00,
            'total_price' => 12500.00,
        ]);
    });

    $reminder->refresh();
    $charge->refresh();

    expect((float) $charge->total_weight)->toBe(5500.0)
        ->and($reminder->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and((float) $reminder->triggered_value)->toBe(5500.0)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(1);
});

test('3. below-threshold charges and null total_ttc never trigger reminders', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 4999.99, price: 49999.99, ttc: null);

    $rWeight = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $rPrice = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_PRICE_HT,
        'operator' => '>=',
        'threshold_value' => 50000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $rTtc = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_PRICE_TTC,
        'operator' => '>=',
        'threshold_value' => 100.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $charge->update(['description' => 'Updated note only']);
    $this->artisan('charges:check-reminders')->assertExitCode(0);

    expect($rWeight->fresh()->status)->toBe(ChargeReminder::STATUS_ACTIVE)
        ->and($rPrice->fresh()->status)->toBe(ChargeReminder::STATUS_ACTIVE)
        ->and($rTtc->fresh()->status)->toBe(ChargeReminder::STATUS_ACTIVE)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(0);
});

test('4. global reminder (charge_id = null) fires once on first crossing charge and ignores later charges', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);

    $global = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => null,
        'metric' => ChargeReminder::METRIC_PRICE_HT,
        'operator' => '>=',
        'threshold_value' => 100000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'ai_chat',
    ]);

    r8aCharge($deps, weight: 1000.0, price: 50000.0, ttc: 50000.0, tracking: ['TRK-A']);
    expect($global->fresh()->status)->toBe(ChargeReminder::STATUS_ACTIVE)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(0);

    $crossingCharge = r8aCharge($deps, weight: 2000.0, price: 120000.0, ttc: 120000.0, tracking: ['TRK-B']);
    $global->refresh();

    expect($global->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and($global->triggered_charge_id)->toBe($crossingCharge->id)
        ->and((float) $global->triggered_value)->toBe(120000.0)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(1);

    // A third huge charge must NOT re-trigger the one-shot reminder
    r8aCharge($deps, weight: 5000.0, price: 300000.0, ttc: 300000.0, tracking: ['TRK-C']);
    expect(Notification::where('type', 'charge_reminder')->count())->toBe(1)
        ->and($global->fresh()->triggered_charge_id)->toBe($crossingCharge->id);
});

test('5. already-passed thresholds fire deterministically via charges:check-reminders sweep command', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);

    $chargeA = r8aCharge($deps, weight: 8000.0, price: 40000.0, ttc: 40000.0);
    $chargeB = r8aCharge($deps, weight: 3000.0, price: 75000.0, ttc: 90000.0, tvaRate: 20.0, tvaAmount: 15000.0);

    $specific = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $chargeA->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $global = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => null,
        'metric' => ChargeReminder::METRIC_PRICE_TTC,
        'operator' => '>=',
        'threshold_value' => 85000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    expect(Notification::where('type', 'charge_reminder')->count())->toBe(0);

    $this->artisan('charges:check-reminders')->assertExitCode(0);

    expect($specific->fresh()->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and($specific->fresh()->triggered_charge_id)->toBe($chargeA->id)
        ->and($global->fresh()->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and($global->fresh()->triggered_charge_id)->toBe($chargeB->id)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(2);

    // Repeat sweep must not duplicate
    $this->artisan('charges:check-reminders')->assertExitCode(0);
    expect(Notification::where('type', 'charge_reminder')->count())->toBe(2);
});

test('6. cancelled reminder stays soft status cancelled and never fires on observer or sweep', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 1000.0, price: 10000.0, ttc: 10000.0);

    $reminder = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    Sanctum::actingAs($owner);
    $this->postJson("/api/charge-reminders/{$reminder->id}/cancel")
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('reminder.status', ChargeReminder::STATUS_CANCELLED)
        ->assertJsonPath('snackbar.color', '#42A5F5');

    $fresh = ChargeReminder::withTrashed()->find($reminder->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->deleted_at)->toBeNull()
        ->and($fresh->status)->toBe(ChargeReminder::STATUS_CANCELLED);

    $charge->update(['total_weight' => 9500.00]);
    $this->artisan('charges:check-reminders')->assertExitCode(0);

    expect($fresh->fresh()->status)->toBe(ChargeReminder::STATUS_CANCELLED)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(0);
});

test('7. cancellation-vs-evaluation race and concurrent double-fire prevention', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 9000.0, price: 90000.0, ttc: 90000.0);
    $evaluator = app(ChargeReminderEvaluatorService::class);

    // (a) Cancellation wins over stale evaluation attempt
    $rCancelled = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    ChargeReminder::whereKey($rCancelled->id)->update(['status' => ChargeReminder::STATUS_CANCELLED]);

    $raceOutcome = $evaluator->evaluateSingleCandidate($rCancelled->id, $charge->id);
    expect($raceOutcome)->toBe('skipped')
        ->and($rCancelled->fresh()->status)->toBe(ChargeReminder::STATUS_CANCELLED)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(0);

    // (b) Concurrent / repeated evaluation calls emit exactly 1 notification
    $rActive = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    expect($evaluator->evaluateSingleCandidate($rActive->id, $charge->id))->toBe('triggered')
        ->and($evaluator->evaluateSingleCandidate($rActive->id, $charge->id))->toBe('skipped');

    $evalStats = $evaluator->evaluateForCharge($charge->id);
    $sweepStats = $evaluator->evaluateAllActive();

    expect($evalStats['triggered'])->toBe(0)
        ->and($sweepStats['triggered'])->toBe(0)
        ->and(Notification::where('type', 'charge_reminder')->count())->toBe(1);
});

test('8. ownership and user isolation across listing, cancelling, proposals, and notifications', function () {
    $deps = r8aDeps();
    $ownerA = r8aUser(['ai_prompt.view', 'charges.view'], false, 'OwnerA');
    $userB = r8aUser(['ai_prompt.view', 'charges.view'], false, 'UserB');
    $charge = r8aCharge($deps, weight: 4000.0, price: 20000.0, ttc: 20000.0);

    $remA = ChargeReminder::create([
        'user_id' => $ownerA->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $remB = ChargeReminder::create([
        'user_id' => $userB->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 9000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    // Trigger Owner A's reminder only
    $charge->update(['total_weight' => 6000.00]);

    $notifA = Notification::where('type', 'charge_reminder')->where('user_id', $ownerA->id)->first();
    expect($notifA)->not->toBeNull()
        ->and(Notification::where('type', 'charge_reminder')->where('user_id', $userB->id)->count())->toBe(0);

    // Owner A stages a proposal via chat
    Sanctum::actingAs($ownerA);
    $propRes = $this->postJson('/api/ai/chat', [
        'message' => "remind me when charge {$charge->id} reaches 12000 kg",
    ])->assertOk();
    $proposalUuid = $propRes->json('charge_reminder_proposal.proposal_uuid');
    expect($proposalUuid)->not->toBeEmpty();

    // User B cannot see A's reminder, cannot cancel A's active reminder, cannot access A's notification or proposal
    $remA2 = ChargeReminder::create([
        'user_id' => $ownerA->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 15000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    Sanctum::actingAs($userB);
    $listRes = $this->getJson('/api/charge-reminders')->assertOk();
    $returnedIds = array_column($listRes->json('reminders'), 'id');
    expect($returnedIds)->toBe([$remB->id])
        ->and($returnedIds)->not->toContain($remA->id)
        ->and($returnedIds)->not->toContain($remA2->id);

    $this->postJson("/api/charge-reminders/{$remA2->id}/cancel")->assertStatus(403);
    $this->deleteJson("/api/charge-reminders/{$remA2->id}")->assertStatus(403);
    expect($remA2->fresh()->status)->toBe(ChargeReminder::STATUS_ACTIVE);

    $this->getJson("/api/notifications/{$notifA->id}")->assertStatus(404);
    $this->postJson("/api/charge-reminders/proposals/{$proposalUuid}/confirm")->assertStatus(404);
    $this->postJson("/api/charge-reminders/proposals/{$proposalUuid}/cancel")->assertStatus(404);
});

test('9. zero Admin/Super Admin bypass and permission revocation suppression across REST, AI, delivery, and notifications', function () {
    $deps = r8aDeps();
    $charge = r8aCharge($deps, weight: 1000.0, price: 10000.0, ttc: 10000.0);

    // (a) Super Admin WITHOUT explicit charges.view is denied 403 everywhere
    $superNoCharges = r8aUser(['ai_prompt.view'], true, 'Super Admin');
    Sanctum::actingAs($superNoCharges);

    $this->getJson('/api/charge-reminders')->assertStatus(403);
    $this->postJson('/api/charge-reminders', [
        'charge_id' => $charge->id,
        'metric' => 'total_weight',
        'threshold_value' => 5000,
        'confirmed' => true,
    ])->assertStatus(403);
    $this->postJson('/api/ai/chat', [
        'message' => "remind me when charge {$charge->id} reaches 5000 kg",
    ])->assertStatus(403);
    $this->postJson('/api/ai/chat/stream', [
        'message' => "remind me when charge {$charge->id} reaches 5000 kg",
    ])->assertStatus(403);
    expect(ChargeReminder::count())->toBe(0);

    // (b) Super Admin WITH charges.view but WITHOUT ai_prompt.view is allowed REST, denied AI chat 403
    $superNoAi = r8aUser(['charges.view'], true, 'Super Admin');
    Sanctum::actingAs($superNoAi);
    $this->getJson('/api/charge-reminders')->assertOk();
    $this->postJson('/api/ai/chat', [
        'message' => "remind me when charge {$charge->id} reaches 5000 kg",
    ])->assertStatus(403);

    // (c) Permission revoked after reminder creation suppresses delivery (even if role becomes Super Admin without charges.view)
    $revokedRole = Role::create([
        'name' => 'RevocableRole_' . uniqid(),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $owner = User::factory()->create(['role_id' => $revokedRole->id, 'is_active' => true]);

    $suppressedReminder = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $revokedRole->update([
        'is_super_admin' => true,
        'permissions' => ['ai_prompt.view'],
    ]);

    $charge->update(['total_weight' => 6000.00]);

    $suppressedReminder->refresh();
    expect($suppressedReminder->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and($suppressedReminder->last_notified_at)->toBeNull()
        ->and($suppressedReminder->suppressed_reason)->toBe('missing_permission:charges.view')
        ->and(Notification::where('type', 'charge_reminder')->where('user_id', $owner->id)->count())->toBe(0);

    // (d) Inactive user suppresses delivery
    $inactiveOwner = r8aUser(['ai_prompt.view', 'charges.view'], false, 'ActiveThenInactive', true);
    $charge2 = r8aCharge($deps, weight: 1000.0, price: 10000.0, ttc: 10000.0, tracking: ['TRK-INACT']);
    $remInactive = ChargeReminder::create([
        'user_id' => $inactiveOwner->id,
        'charge_id' => $charge2->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);
    $inactiveOwner->update(['is_active' => false]);
    $charge2->update(['total_weight' => 7000.00]);

    expect($remInactive->fresh()->suppressed_reason)->toBe('user_inactive')
        ->and($remInactive->fresh()->last_notified_at)->toBeNull()
        ->and(Notification::where('type', 'charge_reminder')->where('user_id', $inactiveOwner->id)->count())->toBe(0);

    // (e) Permission revoked AFTER Notification creation -> 403 on GET /api/notifications/{id} and redacted in index
    $notifRole = Role::create([
        'name' => 'NotifCheckRole_' . uniqid(),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view', 'charges.view'],
    ]);
    $notifUser = User::factory()->create(['role_id' => $notifRole->id, 'is_active' => true]);
    $charge3 = r8aCharge($deps, weight: 1000.0, price: 10000.0, ttc: 10000.0, tracking: ['TRK-NOTIF']);
    ChargeReminder::create([
        'user_id' => $notifUser->id,
        'charge_id' => $charge3->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);
    $charge3->update(['total_weight' => 6500.00]);

    $notif = Notification::where('type', 'charge_reminder')->where('user_id', $notifUser->id)->firstOrFail();

    Sanctum::actingAs($notifUser);
    $this->getJson("/api/notifications/{$notif->id}")
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('notification.id', $notif->id);

    // Revoke charges.view even with is_super_admin=true
    $notifRole->update([
        'is_super_admin' => true,
        'permissions' => ['ai_prompt.view'],
    ]);

    $this->getJson("/api/notifications/{$notif->id}")
        ->assertStatus(403)
        ->assertJsonPath('permission_denied', true);

    $indexRes = $this->getJson('/api/notifications')->assertOk();
    $found = collect($indexRes->json('data'))->firstWhere('id', $notif->id);
    expect($found['permission_denied'] ?? false)->toBeTrue()
        ->and($found['data']['redacted'] ?? false)->toBeTrue();
});

test('10. HT vs TTC are never silently substituted', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 2000.0, price: 45000.0, ttc: 54000.0, tvaRate: 20.0, tvaAmount: 9000.0);

    Sanctum::actingAs($owner);

    // Default FR price phrase -> strictly total_price (HT)
    $htProposal = $this->postJson('/api/ai/chat', [
        'message' => "préviens-moi quand la charge {$charge->id} dépasse 50 000 DH",
    ])->assertOk();
    expect($htProposal->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_PRICE_HT)
        ->and((float) $htProposal->json('charge_reminder_proposal.threshold_value'))->toBe(50000.0);

    $convId = $htProposal->json('conversation_id');
    $this->postJson('/api/ai/chat', [
        'message' => 'oui',
        'conversation_id' => $convId,
    ])->assertOk()->assertJsonPath('charge_reminder_event.operation', 'created');

    // Sweep must NOT trigger since HT=45000 < 50000 even though TTC=54000 >= 50000
    $this->artisan('charges:check-reminders')->assertExitCode(0);
    expect(Notification::where('type', 'charge_reminder')->count())->toBe(0);

    // Updating HT to 51000 triggers it
    $charge->update(['total_price' => 51000.00]);
    expect(Notification::where('type', 'charge_reminder')->count())->toBe(1);

    // Explicit TTC phrase -> strictly total_ttc
    $chargeB = r8aCharge($deps, weight: 2000.0, price: 45000.0, ttc: 54000.0, tvaRate: 20.0, tvaAmount: 9000.0, tracking: ['TRK-TTC']);
    $ttcProposal = $this->postJson('/api/ai/chat', [
        'message' => "préviens-moi quand la charge {$chargeB->id} dépasse 50 000 DH TTC",
    ])->assertOk();
    expect($ttcProposal->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_PRICE_TTC);

    $this->postJson('/api/charge-reminders/proposals/' . $ttcProposal->json('charge_reminder_proposal.proposal_uuid') . '/confirm')
        ->assertStatus(201);

    $this->artisan('charges:check-reminders')->assertExitCode(0);
    expect(Notification::where('type', 'charge_reminder')->count())->toBe(2);
});

test('11. tonnes to kg deterministic conversion across EN, FR, and Arabic', function () {
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    Sanctum::actingAs($owner);

    $en = $this->postJson('/api/ai/chat', [
        'message' => 'remind me when any charge reaches 10 tons',
    ])->assertOk();
    expect($en->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_WEIGHT)
        ->and($en->json('charge_reminder_proposal.unit'))->toBe('kg')
        ->and((float) $en->json('charge_reminder_proposal.threshold_value'))->toBe(10000.0)
        ->and($en->json('charge_reminder_proposal.charge_id'))->toBeNull();

    $ar = $this->postJson('/api/ai/chat', [
        'message' => 'فكرني إلا وصلات أي شارج لـ ١٠ طن',
    ])->assertOk();
    expect($ar->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_WEIGHT)
        ->and((float) $ar->json('charge_reminder_proposal.threshold_value'))->toBe(10000.0);

    $fr = $this->postJson('/api/ai/chat', [
        'message' => 'préviens-moi quand toute charge dépasse 2.5 tonnes',
    ])->assertOk();
    expect($fr->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_WEIGHT)
        ->and((float) $fr->json('charge_reminder_proposal.threshold_value'))->toBe(2500.0);

    expect(ChargeReminder::count())->toBe(0);
});

test('12. multilingual Darija/Arabic/FR chat creation, SSE stream, list, cancel, and AiTrigger non-interference', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $otherUser = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps, weight: 1000.0, price: 10000.0, ttc: 10000.0);

    ChargeReminder::create([
        'user_id' => $otherUser->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 9999.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    Sanctum::actingAs($owner);

    // (a) Darija specific weight + Darija confirmation ("واخا")
    $darijaProp = $this->postJson('/api/ai/chat', [
        'message' => "فكرني إلا وصلات الشارج رقم {$charge->id} لـ 5000 كيلو",
    ])->assertOk();

    expect($darijaProp->json('charge_reminder_proposal.charge_id'))->toBe($charge->id)
        ->and($darijaProp->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_WEIGHT)
        ->and((float) $darijaProp->json('charge_reminder_proposal.threshold_value'))->toBe(5000.0)
        ->and($darijaProp->json('charge_reminder_proposal.status'))->toBe('awaiting_confirmation')
        ->and(ChargeReminder::where('user_id', $owner->id)->count())->toBe(0);

    $darijaConf = $this->postJson('/api/ai/chat', [
        'message' => 'واخا',
        'conversation_id' => $darijaProp->json('conversation_id'),
    ])->assertOk();

    $rem1Id = $darijaConf->json('charge_reminder_event.reminder.id');
    expect($darijaConf->json('charge_reminder_event.operation'))->toBe('created')
        ->and(ChargeReminder::where('user_id', $owner->id)->count())->toBe(1);

    // (b) Darija global price
    $darijaGlobal = $this->postJson('/api/ai/chat', [
        'message' => 'أي شارج وصل 100000 درهم صيفط ليا notification',
    ])->assertOk();
    expect($darijaGlobal->json('charge_reminder_proposal.charge_id'))->toBeNull()
        ->and($darijaGlobal->json('charge_reminder_proposal.metric'))->toBe(ChargeReminder::METRIC_PRICE_HT)
        ->and((float) $darijaGlobal->json('charge_reminder_proposal.threshold_value'))->toBe(100000.0);

    // (c) FR specific price via /api/ai/chat/stream SSE + confirm via SSE
    $streamPropRes = $this->post('/api/ai/chat/stream', [
        'message' => "préviens-moi quand la charge {$charge->id} dépasse 50 000 DH",
    ], ['Accept' => 'text/event-stream'])->assertOk();

    $sseEvents = r8aParseSse($streamPropRes->streamedContent());
    $propEvent = collect($sseEvents)->firstWhere('event', 'charge_reminder_proposal');
    $doneEvent = collect($sseEvents)->firstWhere('event', 'done');
    expect($propEvent)->not->toBeNull()
        ->and($propEvent['data']['proposal']['metric'])->toBe(ChargeReminder::METRIC_PRICE_HT)
        ->and((float) $propEvent['data']['proposal']['threshold_value'])->toBe(50000.0)
        ->and($doneEvent)->not->toBeNull();

    $streamConvId = $doneEvent['data']['conversation_id'];

    $streamConfRes = $this->post('/api/ai/chat/stream', [
        'message' => 'oui',
        'conversation_id' => $streamConvId,
    ], ['Accept' => 'text/event-stream'])->assertOk();

    $confSseEvents = r8aParseSse($streamConfRes->streamedContent());
    $createdSse = collect($confSseEvents)->firstWhere('event', 'charge_reminder_event');
    expect($createdSse)->not->toBeNull()
        ->and($createdSse['data']['operation'])->toBe('created');

    // Legacy AiTrigger table must remain completely untouched
    expect(AiTrigger::count())->toBe(0);

    // (d) List own reminders in chat (must not include otherUser's 9999 reminder)
    $listChat = $this->postJson('/api/ai/chat', [
        'message' => 'liste mes rappels',
    ])->assertOk();
    $tableRows = $listChat->json('ui_components.0.rows');
    expect($listChat->json('intent'))->toBe('charge_reminder_list')
        ->and($tableRows)->toHaveCount(2)
        ->and(json_encode($tableRows))->not->toContain('9 999.00');

    // (e) Cancel reminder via chat
    $cancelChat = $this->postJson('/api/ai/chat', [
        'message' => "annuler rappel #{$rem1Id}",
    ])->assertOk();
    expect($cancelChat->json('charge_reminder_event.operation'))->toBe('cancelled')
        ->and(ChargeReminder::find($rem1Id)->status)->toBe(ChargeReminder::STATUS_CANCELLED)
        ->and(ChargeReminder::find($rem1Id)->deleted_at)->toBeNull();
});

test('13. ambiguous or invalid inputs ask for clarification and never create reminders or proposals', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps);

    Sanctum::actingAs($owner);

    $ambiguousPrompts = [
        "فكرني إلا وصلات الشارج {$charge->id} لـ 5000",
        "remind me when charge {$charge->id} reaches 5000 kg or 50000 DH",
        "préviens-moi quand la charge {$charge->id} dépasse 50 000 DH HT ou TTC",
        'préviens-moi quand la charge 999999 dépasse 50 000 DH',
        'remind me when any charge reaches 0 kg',
        'remind me when any charge reaches -100 DH',
        'remind me when a charge reaches 5000 kg',
    ];

    foreach ($ambiguousPrompts as $prompt) {
        $res = $this->postJson('/api/ai/chat', ['message' => $prompt])->assertOk();
        expect($res->json('intent'))->toBe('charge_reminder_clarification')
            ->and($res->json('charge_reminder_proposal'))->toBeNull()
            ->and($res->json('charge_reminder_event'))->toBeNull();
    }

    expect(ChargeReminder::count())->toBe(0);
});

test('14. confirmation is strictly required before create and double-confirm returns 409', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge($deps);

    Sanctum::actingAs($owner);

    // Direct API without confirmed: true fails 422
    $this->postJson('/api/charge-reminders', [
        'charge_id' => $charge->id,
        'metric' => 'total_weight',
        'threshold_value' => 5000,
    ])->assertStatus(422);

    $this->postJson('/api/charge-reminders', [
        'charge_id' => $charge->id,
        'metric' => 'total_weight',
        'threshold_value' => 5000,
        'confirmed' => false,
    ])->assertStatus(422);

    expect(ChargeReminder::count())->toBe(0);

    // Stage proposal via AI chat -> still 0 reminders
    $prop = $this->postJson('/api/ai/chat', [
        'message' => "remind me when charge {$charge->id} reaches 5000 kg",
    ])->assertOk();
    $uuid = $prop->json('charge_reminder_proposal.proposal_uuid');
    expect(ChargeReminder::count())->toBe(0);

    // Confirm via REST proposal endpoint -> 201 + 1 active reminder
    $this->postJson("/api/charge-reminders/proposals/{$uuid}/confirm")
        ->assertStatus(201)
        ->assertJsonPath('ok', true)
        ->assertJsonPath('reminder.status', ChargeReminder::STATUS_ACTIVE)
        ->assertJsonPath('proposal.status', 'confirmed')
        ->assertJsonPath('snackbar.color', '#42A5F5');

    expect(ChargeReminder::count())->toBe(1);

    // Double confirm -> 409, zero duplicates
    $this->postJson("/api/charge-reminders/proposals/{$uuid}/confirm")
        ->assertStatus(409);
    expect(ChargeReminder::count())->toBe(1);

    // Stage & cancel a second proposal -> 0 new reminders
    $prop2 = $this->postJson('/api/ai/chat', [
        'message' => "remind me when charge {$charge->id} reaches 7000 kg",
    ])->assertOk();
    $uuid2 = $prop2->json('charge_reminder_proposal.proposal_uuid');

    $this->postJson("/api/charge-reminders/proposals/{$uuid2}/cancel")
        ->assertOk()
        ->assertJsonPath('proposal.status', 'cancelled');
    expect(ChargeReminder::count())->toBe(1);

    // Direct API with confirmed: true succeeds
    $this->postJson('/api/charge-reminders', [
        'charge_id' => $charge->id,
        'metric' => 'total_price',
        'threshold_value' => 25000,
        'confirmed' => true,
    ])->assertStatus(201)
        ->assertJsonPath('reminder.created_via', 'api')
        ->assertJsonPath('reminder.status', ChargeReminder::STATUS_ACTIVE);

    expect(ChargeReminder::count())->toBe(2);
});

test('15. Web Push stays generic lock-screen-safe, reminders never mutate Charge totals, and AI write scope is unchanged', function () {
    $deps = r8aDeps();
    $owner = r8aUser(['ai_prompt.view', 'charges.view']);
    $charge = r8aCharge(
        $deps,
        weight: 6000.00,
        price: 30000.00,
        ttc: 36000.00,
        tvaRate: 20.00,
        tvaAmount: 6000.00,
        tracking: ['TRK-SECRET-888']
    );

    // Verify generic lock-screen-safe WebPush payload
    $webPush = app(WebPushService::class);
    $pushPayload = $webPush->buildModelPayload(
        'charge_reminder',
        'threshold_reached',
        $charge->id,
        'System',
        [
            'charge_id' => $charge->id,
            'charge_number' => 'TRK-SECRET-888',
            'supplier' => $deps['supplier']->name,
            'metric' => 'total_weight',
            'threshold_value' => 5000,
            'actual_value' => 6000,
            'weight' => 6000,
            'price' => 30000,
        ]
    );

    $visiblePushText = $pushPayload['title'] . ' ' . $pushPayload['body'];
    expect($visiblePushText)
        ->not->toContain((string) $charge->id)
        ->not->toContain('TRK-SECRET-888')
        ->not->toContain($deps['supplier']->name)
        ->not->toContain('6000')
        ->not->toContain('5000')
        ->not->toContain('30000')
        ->and($pushPayload['data']['type'])->toBe('charge_reminder')
        ->and($pushPayload['data']['url'])->toBe("/charges/view_charge/{$charge->id}");

    // Reminder triggering NEVER mutates Charge financial/weight totals
    $reminder = ChargeReminder::create([
        'user_id' => $owner->id,
        'charge_id' => $charge->id,
        'metric' => ChargeReminder::METRIC_WEIGHT,
        'operator' => '>=',
        'threshold_value' => 5000.00,
        'status' => ChargeReminder::STATUS_ACTIVE,
        'created_via' => 'api',
    ]);

    $this->artisan('charges:check-reminders')->assertExitCode(0);

    $freshCharge = $charge->fresh();
    expect($reminder->fresh()->status)->toBe(ChargeReminder::STATUS_TRIGGERED)
        ->and((float) $freshCharge->total_weight)->toBe(6000.0)
        ->and((float) $freshCharge->total_price)->toBe(30000.0)
        ->and((float) $freshCharge->tva_rate)->toBe(20.0)
        ->and((float) $freshCharge->tva_amount)->toBe(6000.0)
        ->and((float) $freshCharge->total_ttc)->toBe(36000.0);

    // AI write scope is NOT widened for Stage 8A
    expect(AiMutationCatalogRegistry::isAllowlistedModule('charge_reminders'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('charge_reminder'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('notifications'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('supplier_invoices'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::isAllowlistedModule('client_invoices'))->toBeFalse()
        ->and(AiMutationCatalogRegistry::allowedModules())->toBe([
            'spare_parts',
            'charges',
            'production',
            'shippings',
            'data_entry',
            'trash',
        ])
        ->and(ChargesMutationCatalog::actionNames())->not->toContain('create_charge_reminder')
        ->and(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse();
});
