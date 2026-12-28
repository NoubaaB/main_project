<?php

use App\Events\ModelChanged;
use App\Jobs\DeliverAiAlertReverbJob;
use App\Jobs\DeliverAiAlertWebPushJob;
use App\Jobs\EvaluateAiChangeBatchJob;
use App\Models\AiAlertDelivery;
use App\Models\AiChangeEvaluation;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiUserAlertPreference;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\PushSubscription;
use App\Models\Role;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\Supplier;
use App\Models\SupplierPaymentOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Proactive\AiProactivePermissionGuard;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeCaptureService;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeEvaluationService;
use App\Services\Ai\Proactive\ChangeIntelligence\AiChangeUnslothEvaluator;
use App\Services\Ai\UnslothClient;
use App\Services\WebPushService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
    AiChangeCaptureService::resetState();
    config()->set('services.unsloth.probe_local_models', false);
    config()->set('services.unsloth.preflight_status_check', false);
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
    AiChangeCaptureService::resetState();
    Carbon::setTestNow();
    app()->detectEnvironment(static fn () => 'testing');
    Mockery::close();
});

/**
 * @param array<int, string> $permissions
 */
function s6FeatureUser(
    string $name = 'Stage6User',
    array $permissions = ['ai_prompt.view'],
    bool $isSuperAdmin = false,
    bool $isActive = true,
    string $locale = 'en'
): User {
    $role = Role::create([
        'name' => $name . 'Role_' . Str::random(6),
        'is_super_admin' => $isSuperAdmin,
        'permissions' => $permissions,
    ]);

    $user = User::factory()->create([
        'name' => $name,
        'role_id' => $role->id,
        'is_active' => $isActive,
    ]);
    $user->locale = $locale;

    return $user;
}

function s6EnableStage6(bool $aiEnabled = false, bool $webPushEnabled = true): void
{
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.allow_in_production', false);
    config()->set('ai_proactive.change_intelligence.enabled', true);
    config()->set('ai_proactive.change_intelligence.ai_enabled', $aiEnabled);
    config()->set('ai_proactive.change_intelligence.debounce_seconds', 0);
    config()->set('ai_proactive.change_intelligence.cooldown_seconds', 180);
    config()->set('ai_proactive.change_intelligence.bulk_mute_threshold', 15);
    config()->set('ai_proactive.web_push.enabled', $webPushEnabled);
    config()->set('ai_proactive.web_push.domain_dedup_window_seconds', 45);
}

function s6MakeCharge(float $totalPrice = 15000, float $totalWeight = 600): Charge
{
    $cat = ChargeCategory::first() ?? ChargeCategory::create([
        'name' => 'Poisson Frais ' . Str::random(4),
        'name_fr' => 'Poisson Frais',
        'name_en' => 'Fresh Fish',
        'name_es' => 'Pescado Fresco',
    ]);

    $supplier = Supplier::first() ?? Supplier::create([
        'name' => 'Fournisseur Atlantique SARL',
        'payment_delay_days' => 30,
    ]);

    return Charge::create([
        'date' => '2026-12-17',
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_price' => $totalPrice,
        'total_weight' => $totalWeight,
        'total_weight_invoice' => $totalWeight,
        'reception_tracking_number' => ['REC-S6-' . Str::upper(Str::random(4))],
        'allow_invoice' => true,
    ]);
}

function s6MakeSubscription(User $user, string $suffix = ''): PushSubscription
{
    return PushSubscription::create([
        'user_id' => $user->id,
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/s6-device-' . $user->id . '-' . ($suffix ?: Str::random(6)),
        'public_key' => 'BDf9V8cM62zP0YVj9s56B6f_test_' . Str::random(8),
        'auth_token' => 'auth_tok_' . Str::random(8),
        'content_encoding' => 'aes128gcm',
        'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0.0.0',
    ]);
}

/**
 * Bind a WebPushService backed by a mocked Minishlink\WebPush\WebPush transport
 * that never performs real network calls and records every queued payload.
 *
 * @param callable(string): array{status: int, success: bool, reason: string} $outcomeResolver
 * @return array{service: WebPushService, sent: array<int, array{endpoint: string, payload: array<string, mixed>}>}
 */
function s6BindMockWebPush(?callable $outcomeResolver = null): object
{
    $recorder = new stdClass();
    $recorder->sent = [];
    $queued = [];

    $mockWebPush = Mockery::mock(WebPush::class);
    $mockWebPush->shouldReceive('queueNotification')
        ->andReturnUsing(static function (Subscription $sub, ?string $payloadJson = null) use (&$queued, $recorder): void {
            $endpoint = $sub->getEndpoint();
            $decoded = json_decode((string) $payloadJson, true);
            $queued[] = $endpoint;
            $recorder->sent[] = [
                'endpoint' => $endpoint,
                'payload' => is_array($decoded) ? $decoded : [],
            ];
        });

    $mockWebPush->shouldReceive('flush')
        ->andReturnUsing(static function () use (&$queued, $outcomeResolver): Generator {
            $batch = $queued;
            $queued = [];
            foreach ($batch as $endpoint) {
                $outcome = $outcomeResolver
                    ? $outcomeResolver($endpoint)
                    : ['status' => 201, 'success' => true, 'reason' => 'OK'];

                yield new MessageSentReport(
                    new GuzzleRequest('POST', $endpoint),
                    new GuzzleResponse((int) $outcome['status']),
                    (bool) $outcome['success'],
                    (string) $outcome['reason']
                );
            }
        });

    $service = new WebPushService();
    $prop = new ReflectionProperty(WebPushService::class, 'webPush');
    $prop->setAccessible(true);
    $prop->setValue($service, $mockWebPush);

    app()->instance(WebPushService::class, $service);
    $recorder->service = $service;

    return $recorder;
}

// ─────────────────────────────────────────────────────────────────────────────
// 1) Post-Commit Capture & Transaction Rollback Isolation
// ─────────────────────────────────────────────────────────────────────────────

it('emits ZERO batches, evaluations, or alerts when a database transaction is rolled back', function () {
    $actor = s6FeatureUser('RollbackActor', ['ai_prompt.view', 'charges.view']);
    $cat = ChargeCategory::create([
        'name' => 'Rollback Cat',
        'name_fr' => 'Rollback Cat',
        'name_en' => 'Rollback Cat',
        'name_es' => 'Rollback Cat',
    ]);
    $supplier = Supplier::create([
        'name' => 'Rollback Supplier',
        'payment_delay_days' => 30,
    ]);
    $this->actingAs($actor);

    s6EnableStage6();
    Queue::fake();

    DB::beginTransaction();
    $charge = Charge::create([
        'date' => '2026-12-17',
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_price' => 18000,
        'total_weight' => 750,
        'total_weight_invoice' => 750,
        'reception_tracking_number' => ['REC-RB-001'],
        'allow_invoice' => true,
    ]);
    $charge->delete();
    DB::rollBack();

    Queue::assertNothingPushed();
    expect(AiChangeEvaluation::count())->toBe(0)
        ->and(AiProactiveAlert::count())->toBe(0);
});

it('captures committed soft delete, hard delete, status cancel, and bulk delete, persisting alert and evaluation BEFORE delivery dispatch', function () {
    $actor = s6FeatureUser('CaptureActor', ['ai_prompt.view', 'charges.view', 'supplier_invoices.view']);
    $this->actingAs($actor);

    // Pre-seed records while Stage 6 is disabled so setup does not emit baseline alerts
    $chargeSoft = s6MakeCharge(22000, 950);
    $chargeHard = s6MakeCharge(31000, 1200);
    $supplier = Supplier::firstOrFail();
    $order = SupplierPaymentOrder::create([
        'order_number' => 'PO-S6-' . Str::upper(Str::random(5)),
        'date' => '2026-12-17',
        'supplier_id' => $supplier->id,
        'beneficiary_name' => 'Fournisseur Atlantique SARL',
        'total_amount' => 48000,
        'status' => 'issued',
        'created_by' => $actor->id,
    ]);
    $bulkCharges = [];
    for ($i = 0; $i < 16; $i++) {
        $bulkCharges[] = s6MakeCharge(1000 + $i, 50);
    }

    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    AiChangeCaptureService::resetState();
    Cache::flush();

    // 1. Committed soft delete -> queues EvaluateAiChangeBatchJob
    Queue::fake();
    $chargeSoft->delete();

    Queue::assertPushed(EvaluateAiChangeBatchJob::class, 1);
    $pushedJobs = Queue::pushed(EvaluateAiChangeBatchJob::class);
    /** @var EvaluateAiChangeBatchJob $batchJob */
    $batchJob = $pushedJobs[0];

    // Run EvaluateAiChangeBatchJob while Queue::fake() intercepts downstream delivery jobs
    $batchJob->handle(app(AiChangeEvaluationService::class));

    expect(AiProactiveAlert::count())->toBe(1)
        ->and(AiChangeEvaluation::count())->toBe(1);

    $softAlert = AiProactiveAlert::firstOrFail();
    $softEval = AiChangeEvaluation::firstOrFail();
    expect($softAlert->category)->toBe(AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE)
        ->and($softAlert->severity)->toBe('critical')
        ->and($softAlert->metrics['operation'])->toBe('soft_deleted')
        ->and($softAlert->metrics['pre_delete_snapshot']['total_price'] ?? null)->not->toBeNull()
        ->and($softEval->ai_proactive_alert_id)->toBe($softAlert->id)
        ->and($softEval->final_decision)->toBe(AiChangeEvaluation::FINAL_ALERT);

    Queue::assertPushed(DeliverAiAlertReverbJob::class, fn (DeliverAiAlertReverbJob $j) => $j->alertId === $softAlert->id);
    Queue::assertPushed(DeliverAiAlertWebPushJob::class, fn (DeliverAiAlertWebPushJob $j) => $j->alertId === $softAlert->id);

    // 2. Committed hard delete -> hard_deleted mandatory critical alert
    Cache::flush();
    Queue::fake();

    $chargeHard->forceDelete();

    $hardJobs = Queue::pushed(EvaluateAiChangeBatchJob::class);
    expect($hardJobs)->toHaveCount(1);
    $hardJobs[0]->handle(app(AiChangeEvaluationService::class));

    $hardEval = AiChangeEvaluation::orderByDesc('id')->firstOrFail();
    expect($hardEval->operation)->toBe('hard_deleted')
        ->and($hardEval->final_decision)->toBe(AiChangeEvaluation::FINAL_ALERT)
        ->and($hardEval->severity)->toBe('critical');

    // 3. Committed status cancel -> cancelled mandatory critical alert
    Cache::flush();
    Queue::fake();

    $order->update(['status' => 'cancelled']);

    $cancelJobs = Queue::pushed(EvaluateAiChangeBatchJob::class);
    expect($cancelJobs)->toHaveCount(1);
    $cancelJobs[0]->handle(app(AiChangeEvaluationService::class));

    $cancelEval = AiChangeEvaluation::orderByDesc('id')->firstOrFail();
    expect($cancelEval->operation)->toBe('cancelled')
        ->and($cancelEval->table_name)->toBe('supplier_payment_orders')
        ->and($cancelEval->final_decision)->toBe(AiChangeEvaluation::FINAL_ALERT)
        ->and($cancelEval->severity)->toBe('critical');

    // 4. Committed bulk delete (16 records inside bulk mute) -> ONE consolidated batch/alert
    Cache::flush();
    Queue::fake();

    ModelChangeObserver::withoutAllBroadcasts(function () use ($bulkCharges): void {
        foreach ($bulkCharges as $c) {
            $c->delete();
        }
    });

    $bulkJobs = Queue::pushed(EvaluateAiChangeBatchJob::class);
    expect($bulkJobs)->toHaveCount(1);

    $alertsBeforeBulk = AiProactiveAlert::count();
    $bulkJobs[0]->handle(app(AiChangeEvaluationService::class));
    expect(AiProactiveAlert::count())->toBe($alertsBeforeBulk + 1);

    $bulkAlert = AiProactiveAlert::orderByDesc('id')->firstOrFail();
    expect($bulkAlert->metrics['is_bulk'])->toBeTrue()
        ->and($bulkAlert->metrics['record_count'])->toBe(16)
        ->and($bulkAlert->metrics['rule_code'])->toBe('BULK_DESTRUCTIVE_CRITICAL_OPERATION');
});

// ─────────────────────────────────────────────────────────────────────────────
// 2) RBAC, Actor Exclusion & Warehouse Scope Security
// ─────────────────────────────────────────────────────────────────────────────

it('excludes actor, inactive users, users lacking permissions or warehouse scope, and rechecks authorization on alert open', function () {
    $actor = s6FeatureUser('ActorUser', ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view', 'spare_parts.view']);
    $authorizedUser = s6FeatureUser('StorekeeperAuthorized', ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view', 'spare_parts.view']);
    $missingModuleUser = s6FeatureUser('MissingSparePartsPerm', ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view']); // lacks spare_parts.view
    $missingAiUser = s6FeatureUser('MissingAiPromptPerm', ['warehouses.view', 'spare_parts.view']); // lacks ai.proactive.view
    $inactiveUser = s6FeatureUser('InactiveStorekeeper', ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view', 'spare_parts.view'], isActive: false);

    s6MakeSubscription($actor, 'actor');
    $authSub = s6MakeSubscription($authorizedUser, 'auth');
    s6MakeSubscription($missingModuleUser, 'nomod');
    s6MakeSubscription($missingAiUser, 'noai');
    s6MakeSubscription($inactiveUser, 'inactive');

    // Create a spare_parts warehouse + alert scoped to that warehouse
    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Pièces S6',
        'stock_type' => 'spare_parts',
    ]);

    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:warehouses',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'warehouses.view',
        'module_key' => 'warehouses',
        'fingerprint' => hash('sha256', 'scope-test-' . Str::random(8)),
        'title' => 'Negative warehouse balance detected (#401)',
        'summary' => 'Spare parts warehouse balance dropped below zero.',
        'entity_type' => 'WarehouseBalance',
        'entity_id' => 401,
        'route_path' => '/spare-parts',
        'metrics' => [
            'module' => 'warehouses',
            'table_name' => 'warehouse_balances',
            'operation' => 'updated',
            'record_id' => 401,
            'record_count' => 1,
            'actor_user_id' => $actor->id,
            'permission_codes' => ['warehouses.view'],
            'scope_context' => [
                'warehouse_id' => $spareWarehouse->id,
            ],
            'dedup_key' => 'ci:scope-test-401',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    (new DeliverAiAlertReverbJob($alert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    // Only $authorizedUser received Reverb + WebPush
    Event::assertDispatched(ModelChanged::class, 1);
    Event::assertDispatched(ModelChanged::class, function (ModelChanged $ev) use ($authorizedUser): bool {
        return $ev->model === 'AiProactiveAlert'
            && in_array('App.Models.User.' . $authorizedUser->id, $ev->extraChannels, true);
    });

    expect($pushRecorder->sent)->toHaveCount(1)
        ->and($pushRecorder->sent[0]['endpoint'])->toBe($authSub->endpoint)
        ->and(AiAlertDelivery::where('ai_proactive_alert_id', $alert->id)->pluck('user_id')->unique()->values()->all())
        ->toBe([$authorizedUser->id]);

    // Deep-link show endpoint authorization checks
    // 1. Authorized -> 200
    Sanctum::actingAs($authorizedUser);
    $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(200)
        ->assertJsonPath('alert.alert_uuid', $alert->alert_uuid);

    // 2. Missing spare_parts warehouse scope -> 403 with ZERO leaked record details
    Sanctum::actingAs($missingModuleUser);
    $deniedResp = $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'permission_denied',
            'access_denied' => true,
        ]);
    expect($deniedResp->json('alert'))->toBeNull()
        ->and($deniedResp->json('evaluation'))->toBeNull()
        ->and($deniedResp->getContent())->not->toContain('Negative warehouse balance');

    // 3. Permission revoked after alert creation -> 403 immediately
    $authorizedUser->role->update(['permissions' => ['ai_prompt.view', 'ai.proactive.view']]);
    $authorizedUser->refresh();
    Sanctum::actingAs($authorizedUser);
    $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(403)
        ->assertJsonPath('code', 'permission_denied');

    // 4. Super Admin with explicit ai.proactive.view (no module perm) MUST be denied access to the spare-parts alert (zero bypass),
    //    while missing alert UUID returns 404 (and Super Admin without ai.proactive.view gets 403 even on missing UUID)
    $superAdmin = s6FeatureUser('SuperAdminReader', ['ai_prompt.view', 'ai.proactive.view'], isSuperAdmin: true);
    Sanctum::actingAs($superAdmin);
    $superDeniedResp = $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'permission_denied',
            'access_denied' => true,
        ]);
    expect($superDeniedResp->json('alert'))->toBeNull()
        ->and($superDeniedResp->json('evaluation'))->toBeNull()
        ->and($superDeniedResp->getContent())->not->toContain('Negative warehouse balance');

    $this->getJson('/api/ai/proactive/alerts/' . Str::uuid())
        ->assertStatus(404);

    $superAdminNoAi = s6FeatureUser('SuperAdminNoAi', [], isSuperAdmin: true);
    Sanctum::actingAs($superAdminNoAi);
    $this->getJson('/api/ai/proactive/alerts/' . Str::uuid())
        ->assertStatus(403)
        ->assertJsonPath('code', 'permission_denied');
});

// ─────────────────────────────────────────────────────────────────────────────
// 3) Generic Lock-Screen WebPush Payload Guarantee
// ─────────────────────────────────────────────────────────────────────────────

it('guarantees WebPush payloads are generic and lock-screen safe across locales with zero sensitive data', function () {
    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    $pushRecorder = s6BindMockWebPush();

    $recipientFr = s6FeatureUser('FrenchViewer', ['ai_prompt.view', 'ai.proactive.view', 'charges.view'], locale: 'fr');
    s6MakeSubscription($recipientFr, 'fr');

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'lockscreen-' . Str::random(8)),
        'title' => 'Deleted Charge for Supplier Atlantic Fish SARL — INV-2026-9988',
        'summary' => 'Client Atlas Seafood amount 125400.50 MAD and remaining_weight 420.75 kg changed_fields total_ttc.',
        'entity_type' => 'Charge',
        'entity_id' => 777,
        'route_path' => '/charges/view_charge/777',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'charges',
            'operation' => 'soft_deleted',
            'record_id' => 777,
            'permission_codes' => ['charges.view'],
            'changed_fields' => ['total_ttc' => ['before' => 125400.50, 'after' => 0]],
            'pre_delete_snapshot' => ['total_ttc' => 125400.50, 'remaining_weight' => 420.75],
            'dedup_key' => 'ci:lockscreen-777',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    /** @var WebPushService $wpService */
    $wpService = app(WebPushService::class);
    foreach (['en', 'fr', 'es'] as $loc) {
        $directPayload = $wpService->buildGenericAiAlertPayload($alert, $loc);
        $serialized = json_encode($directPayload, JSON_UNESCAPED_UNICODE);

        expect($serialized)
            ->not->toContain('Atlantic Fish')
            ->not->toContain('Atlas Seafood')
            ->not->toContain('125400')
            ->not->toContain('INV-2026-9988')
            ->not->toContain('420.75')
            ->not->toContain('changed_fields')
            ->not->toContain('total_ttc')
            ->and($directPayload['tag'])->toBe("ai-alert-{$alert->alert_uuid}")
            ->and($directPayload['data']['type'])->toBe('ai_change_alert')
            ->and($directPayload['data']['url'])->toBe("/?ai_alert={$alert->alert_uuid}");
    }

    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        $wpService
    );

    expect($pushRecorder->sent)->toHaveCount(1);
    $wireJson = json_encode($pushRecorder->sent[0]['payload'], JSON_UNESCAPED_UNICODE);
    expect($wireJson)
        ->not->toContain('Atlantic Fish')
        ->not->toContain('Atlas Seafood')
        ->not->toContain('125400')
        ->not->toContain('INV-2026-9988')
        ->not->toContain('420.75')
        ->not->toContain('changed_fields');
});

// ─────────────────────────────────────────────────────────────────────────────
// 4) Independent Channels, Preferences, Quiet Hours, Idempotency & 410 Cleanup
// ─────────────────────────────────────────────────────────────────────────────

it('enforces independent channel delivery, preferences, quiet hours, read skip, idempotency on retry, and 404/410 subscription cleanup', function () {
    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    Event::fake([ModelChanged::class]);

    Carbon::setTestNow(Carbon::parse('2026-12-17 23:30:00', 'Africa/Casablanca'));

    // User 1: in_app disabled, push enabled -> reverb skipped_pref, web_push sent
    $userNoInApp = s6FeatureUser('NoInApp', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    AiUserAlertPreference::create([
        'user_id' => $userNoInApp->id,
        'in_app_enabled' => false,
        'push_enabled' => true,
        'min_push_severity' => 'warning',
    ]);
    $subNoInApp = s6MakeSubscription($userNoInApp, 'u1');

    // User 2: push disabled -> reverb sent, web_push skipped_pref
    $userNoPush = s6FeatureUser('NoPush', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    AiUserAlertPreference::create([
        'user_id' => $userNoPush->id,
        'in_app_enabled' => true,
        'push_enabled' => false,
        'min_push_severity' => 'info',
    ]);
    s6MakeSubscription($userNoPush, 'u2');

    // User 3: min_push_severity=critical on a warning alert -> reverb sent, web_push skipped_pref
    $userCriticalOnly = s6FeatureUser('CriticalOnly', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    AiUserAlertPreference::create([
        'user_id' => $userCriticalOnly->id,
        'in_app_enabled' => true,
        'push_enabled' => true,
        'min_push_severity' => 'critical',
    ]);
    s6MakeSubscription($userCriticalOnly, 'u3');

    // User 4: muted module 'charges' -> both skipped_pref
    $userMuted = s6FeatureUser('MutedCharges', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    AiUserAlertPreference::create([
        'user_id' => $userMuted->id,
        'in_app_enabled' => true,
        'push_enabled' => true,
        'min_push_severity' => 'info',
        'muted_modules' => ['charges'],
    ]);
    s6MakeSubscription($userMuted, 'u4');

    // User 5: active quiet hours (22:00 -> 07:00) -> reverb sent, web_push skipped_quiet
    $userQuiet = s6FeatureUser('QuietUser', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    AiUserAlertPreference::create([
        'user_id' => $userQuiet->id,
        'in_app_enabled' => true,
        'push_enabled' => true,
        'min_push_severity' => 'info',
        'quiet_hours_enabled' => true,
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '07:00',
        'quiet_hours_timezone' => 'Africa/Casablanca',
    ]);
    s6MakeSubscription($userQuiet, 'u5');

    // User 6: already read alert -> both skipped_read
    $userRead = s6FeatureUser('AlreadyReadUser', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    s6MakeSubscription($userRead, 'u6');

    // User 7: expired 410 subscription -> dead PushSubscription purged, delivery marked expired
    $userExpired = s6FeatureUser('ExpiredSubUser', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    $deadSub = s6MakeSubscription($userExpired, 'dead410');

    $pushRecorder = s6BindMockWebPush(function (string $endpoint) use ($deadSub): array {
        if ($endpoint === $deadSub->endpoint) {
            return ['status' => 410, 'success' => false, 'reason' => '410 Gone'];
        }

        return ['status' => 201, 'success' => true, 'reason' => 'Created'];
    });

    $warningAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_WARNING,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'indep-warn-' . Str::random(8)),
        'title' => 'Warning delta on charges',
        'summary' => 'Moderate charge edit flagged.',
        'entity_type' => 'Charge',
        'entity_id' => 812,
        'route_path' => '/charges/view_charge/812',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'charges',
            'operation' => 'updated',
            'record_id' => 812,
            'permission_codes' => ['charges.view'],
            'dedup_key' => 'ci:indep-warn-812',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    AiProactiveAlertState::create([
        'alert_id' => $warningAlert->id,
        'user_id' => $userRead->id,
        'read_at' => now()->subMinute(),
    ]);

    // Execute both jobs, then RETRY both jobs to verify idempotency
    $reverbJob = new DeliverAiAlertReverbJob($warningAlert->id);
    $pushJob = new DeliverAiAlertWebPushJob($warningAlert->id);

    $reverbJob->handle(app(AiProactivePermissionGuard::class));
    $reverbJob->handle(app(AiProactivePermissionGuard::class)); // retry

    $pushJob->handle(app(AiProactivePermissionGuard::class), app(WebPushService::class));
    $pushJob->handle(app(AiProactivePermissionGuard::class), app(WebPushService::class)); // retry

    // Verify independent per-user, per-channel delivery statuses
    $reverbStatus = static fn (User $u) => AiAlertDelivery::where('ai_proactive_alert_id', $warningAlert->id)
        ->where('user_id', $u->id)
        ->where('channel', AiAlertDelivery::CHANNEL_REVERB)
        ->firstOrFail();

    $pushStatus = static fn (User $u) => AiAlertDelivery::where('ai_proactive_alert_id', $warningAlert->id)
        ->where('user_id', $u->id)
        ->where('channel', AiAlertDelivery::CHANNEL_WEB_PUSH)
        ->firstOrFail();

    expect($reverbStatus($userNoInApp)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_PREF)
        ->and($pushStatus($userNoInApp)->status)->toBe(AiAlertDelivery::STATUS_SENT)
        ->and($pushStatus($userNoInApp)->attempt_count)->toBe(1)

        ->and($reverbStatus($userNoPush)->status)->toBe(AiAlertDelivery::STATUS_SENT)
        ->and($pushStatus($userNoPush)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_PREF)

        ->and($reverbStatus($userCriticalOnly)->status)->toBe(AiAlertDelivery::STATUS_SENT)
        ->and($pushStatus($userCriticalOnly)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_PREF)

        ->and($reverbStatus($userMuted)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_PREF)
        ->and($pushStatus($userMuted)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_PREF)

        ->and($reverbStatus($userQuiet)->status)->toBe(AiAlertDelivery::STATUS_SENT)
        ->and($pushStatus($userQuiet)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_QUIET)

        ->and($reverbStatus($userRead)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_READ)
        ->and($pushStatus($userRead)->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_READ)

        ->and($reverbStatus($userExpired)->status)->toBe(AiAlertDelivery::STATUS_SENT)
        ->and($pushStatus($userExpired)->status)->toBe(AiAlertDelivery::STATUS_EXPIRED);

    // Dead 410 subscription removed; healthy subscription kept
    expect(PushSubscription::find($deadSub->id))->toBeNull()
        ->and(PushSubscription::find($subNoInApp->id))->not->toBeNull();

    // Idempotency: exactly 7 reverb rows and 7 web_push rows; push sent only once per eligible device (u1 + dead410 = 2 total dispatches across 2 runs)
    expect(AiAlertDelivery::where('ai_proactive_alert_id', $warningAlert->id)->count())->toBe(14)
        ->and($pushRecorder->sent)->toHaveCount(2);

    Event::assertDispatched(ModelChanged::class, 4); // u2, u3, u5, u7 (once each despite retry)
});

// ─────────────────────────────────────────────────────────────────────────────
// 5) Legacy Domain WebPush Deduplication
// ─────────────────────────────────────────────────────────────────────────────

it('skips Stage 6 WebPush with skipped_dedup when a legacy domain service recently pushed for the same event', function () {
    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    $pushRecorder = s6BindMockWebPush();

    $recipient = s6FeatureUser('DedupRecipient', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    s6MakeSubscription($recipient, 'dedup');

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'domain-dedup-' . Str::random(8)),
        'title' => 'Soft deleted on charges #909',
        'summary' => 'Charge #909 soft deleted.',
        'entity_type' => 'Charge',
        'entity_id' => 909,
        'route_path' => '/charges/view_charge/909',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'charges',
            'operation' => 'soft_deleted',
            'record_id' => 909,
            'permission_codes' => ['charges.view'],
            'dedup_key' => 'ci:domain-dedup-909',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    /** @var WebPushService $wpService */
    $wpService = app(WebPushService::class);
    $wpService->recordDomainPushDispatch([$recipient->id], 'Charge:deleted:909');

    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        $wpService
    );

    expect($pushRecorder->sent)->toHaveCount(0);

    $delivery = AiAlertDelivery::where('ai_proactive_alert_id', $alert->id)
        ->where('user_id', $recipient->id)
        ->where('channel', AiAlertDelivery::CHANNEL_WEB_PUSH)
        ->firstOrFail();

    expect($delivery->status)->toBe(AiAlertDelivery::STATUS_SKIPPED_DEDUP)
        ->and($delivery->skip_reason)->toBe('recent_domain_push');
});

// ─────────────────────────────────────────────────────────────────────────────
// 6) Devices, Preferences & Observability APIs
// ─────────────────────────────────────────────────────────────────────────────

it('enforces ownership on push devices API, validates preferences API, and scopes observability API by RBAC', function () {
    s6EnableStage6(aiEnabled: true, webPushEnabled: true);

    $owner = s6FeatureUser('DeviceOwner', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    $other = s6FeatureUser('OtherUser', ['ai_prompt.view', 'ai.proactive.view', 'production.view']);
    $noAi = s6FeatureUser('NoAiUser', ['charges.view']);
    $superAdminNoModule = s6FeatureUser('ObservabilitySuperAdminNoModule', ['ai_prompt.view', 'ai.proactive.view'], isSuperAdmin: true);
    $observabilityAdmin = s6FeatureUser(
        'ObservabilityAdmin',
        ['ai_prompt.view', 'ai.proactive.view', 'charges.view', 'production.view', 'settings.manage'],
        isSuperAdmin: true
    );

    $ownerSub = s6MakeSubscription($owner, 'own');
    $otherSub = s6MakeSubscription($other, 'oth');

    // 1. Push Devices Ownership
    Sanctum::actingAs($owner);
    $this->getJson('/api/webpush/devices')
        ->assertStatus(200)
        ->assertJsonPath('device_count', 1)
        ->assertJsonPath('devices.0.id', $ownerSub->id);

    $this->deleteJson("/api/webpush/devices/{$otherSub->id}")
        ->assertStatus(403);
    expect(PushSubscription::find($otherSub->id))->not->toBeNull();

    $this->deleteJson("/api/webpush/devices/{$ownerSub->id}")
        ->assertStatus(200)
        ->assertJsonPath('deleted_id', $ownerSub->id);
    expect(PushSubscription::find($ownerSub->id))->toBeNull();

    // 2. Preferences GET / PUT + Validation + Permission Guard
    Sanctum::actingAs($noAi);
    $this->getJson('/api/ai/proactive/preferences')->assertStatus(403);
    $this->putJson('/api/ai/proactive/preferences', ['push_enabled' => false])->assertStatus(403);

    Sanctum::actingAs($owner);
    $this->getJson('/api/ai/proactive/preferences')
        ->assertStatus(200)
        ->assertJsonPath('preferences.in_app_enabled', true)
        ->assertJsonPath('preferences.push_enabled', true);

    $this->putJson('/api/ai/proactive/preferences', [
        'min_push_severity' => 'invalid_level',
    ])->assertStatus(422);

    $this->putJson('/api/ai/proactive/preferences', [
        'in_app_enabled' => true,
        'push_enabled' => false,
        'min_push_severity' => 'critical',
        'quiet_hours_enabled' => true,
        'quiet_hours_start' => '22:00',
        'quiet_hours_end' => '06:30',
        'quiet_hours_timezone' => 'Africa/Casablanca',
        'muted_modules' => ['warehouses'],
        'muted_tables' => ['detail_charges'],
    ])->assertStatus(200)
        ->assertJsonPath('preferences.push_enabled', false)
        ->assertJsonPath('preferences.min_push_severity', 'critical')
        ->assertJsonPath('preferences.quiet_hours_enabled', true)
        ->assertJsonPath('preferences.muted_modules', ['warehouses']);

    $this->assertDatabaseHas('ai_user_alert_preferences', [
        'user_id' => $owner->id,
        'push_enabled' => 0,
        'min_push_severity' => 'critical',
        'quiet_hours_start' => '22:00',
    ]);

    // 3. Observability API (denied without ai_prompt.view, module-scoped for normal users, full for super admin)
    AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'obs-batch-charges',
        'module' => 'charges',
        'table_name' => 'charges',
        'operation' => 'updated',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'warning',
        'latency_ms' => 12,
        'evaluated_at' => now(),
    ]);
    AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'obs-batch-prod',
        'module' => 'productions',
        'table_name' => 'productions',
        'operation' => 'soft_deleted',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 15,
        'evaluated_at' => now(),
    ]);

    app(AiChangeUnslothEvaluator::class)->recordFailure('Sensitive internal stack details');

    Sanctum::actingAs($noAi);
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);

    Sanctum::actingAs($owner);
    $ownerObs = $this->getJson('/api/ai/proactive/observability')
        ->assertStatus(200)
        ->assertJsonStructure([
            'change_intelligence_enabled',
            'change_ai_enabled',
            'web_push_enabled',
            'circuit_breaker' => ['open', 'failures', 'threshold', 'cooldown_seconds'],
            'active_push_devices_count',
            'recent_evaluations',
        ]);

    $ownerModules = collect($ownerObs->json('recent_evaluations'))->pluck('module')->all();
    expect($ownerModules)->toContain('charges')
        ->not->toContain('productions')
        ->and($ownerObs->json('active_push_devices_count'))->toBe(1)
        ->and($ownerObs->json('circuit_breaker.last_error'))->toBeNull();

    // Super Admin WITHOUT module/diagnostic permissions gets zero unauthorized evaluations and null last_error
    Sanctum::actingAs($superAdminNoModule);
    $unauthSuperObs = $this->getJson('/api/ai/proactive/observability')->assertStatus(200);
    expect($unauthSuperObs->json('recent_evaluations'))->toBe([])
        ->and($unauthSuperObs->json('last_change_evaluation'))->toBeNull()
        ->and($unauthSuperObs->json('circuit_breaker.last_error'))->toBeNull();

    // Explicitly authorized Super Admin receives module-permitted evaluations and diagnostic last_error
    Sanctum::actingAs($observabilityAdmin);
    $adminObs = $this->getJson('/api/ai/proactive/observability')->assertStatus(200);
    $adminModules = collect($adminObs->json('recent_evaluations'))->pluck('module')->all();
    expect($adminModules)->toContain('charges', 'productions')
        ->and($adminObs->json('circuit_breaker.last_error'))->toContain('Sensitive internal stack details');
});

// ─────────────────────────────────────────────────────────────────────────────
// 7) Production Guard & Safe Default Flags Verification
// ─────────────────────────────────────────────────────────────────────────────

it('blocks Stage 6 runtime execution in production when allow_in_production is false', function () {
    s6EnableStage6(aiEnabled: true, webPushEnabled: true);
    config()->set('ai_proactive.allow_in_production', false);
    app()->detectEnvironment(static fn () => 'production');

    Queue::fake();
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    expect(app(AiChangeCaptureService::class)->isEnabled())->toBeFalse()
        ->and(app(AiChangeEvaluationService::class)->isRuntimeAllowed())->toBeFalse()
        ->and(app(AiChangeUnslothEvaluator::class)->isAiEvaluationEnabled())->toBeFalse();

    $charge = s6MakeCharge(50000, 2000);
    $charge->delete();
    Queue::assertNothingPushed();
    expect(AiChangeEvaluation::count())->toBe(0);

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'prod-guard-' . Str::random(8)),
        'title' => 'Prod guard alert',
        'summary' => 'Should not dispatch in production without allow_in_production.',
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    (new DeliverAiAlertReverbJob($alert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    Event::assertNotDispatched(ModelChanged::class, static fn (ModelChanged $ev): bool => $ev->model === 'AiProactiveAlert');
    expect($pushRecorder->sent)->toHaveCount(0)
        ->and(AiAlertDelivery::count())->toBe(0);
});

it('keeps Stage 6 runtime flags defaulted to false in committed config, .env.example, and phpunit.xml', function () {
    // 1. Runtime test config defaults
    expect(config('ai_proactive.enabled'))->toBeFalse()
        ->and(config('ai_proactive.allow_in_production'))->toBeFalse()
        ->and(config('ai_proactive.event_driven_enabled'))->toBeFalse()
        ->and(config('ai_proactive.daily_report_enabled'))->toBeFalse()
        ->and(config('ai_proactive.change_intelligence.enabled'))->toBeFalse()
        ->and(config('ai_proactive.change_intelligence.ai_enabled'))->toBeFalse()
        ->and(config('ai_proactive.web_push.enabled'))->toBeFalse();

    // 2. config/ai_proactive.php raw source defaults
    $configText = file_get_contents(base_path('config/ai_proactive.php'));
    expect($configText)
        ->toContain("env('AI_PROACTIVE_ENABLED', false)")
        ->toContain("env('AI_PROACTIVE_ALLOW_IN_PRODUCTION', false)")
        ->toContain("env('AI_PROACTIVE_EVENT_DRIVEN_ENABLED', false)")
        ->toContain("env('AI_PROACTIVE_DAILY_REPORT_ENABLED', false)")
        ->toContain("env('AI_PROACTIVE_CHANGE_INTELLIGENCE_ENABLED', false)")
        ->toContain("env('AI_PROACTIVE_CHANGE_AI_ENABLED', false)")
        ->toContain("env('AI_PROACTIVE_WEB_PUSH_ENABLED', false)");

    // 3. .env.example committed defaults
    $envExample = file_get_contents(base_path('.env.example'));
    expect($envExample)
        ->toContain('AI_PROACTIVE_ENABLED=false')
        ->toContain('AI_PROACTIVE_ALLOW_IN_PRODUCTION=false')
        ->toContain('AI_PROACTIVE_EVENT_DRIVEN_ENABLED=false')
        ->toContain('AI_PROACTIVE_DAILY_REPORT_ENABLED=false')
        ->toContain('AI_PROACTIVE_CHANGE_INTELLIGENCE_ENABLED=false')
        ->toContain('AI_PROACTIVE_CHANGE_AI_ENABLED=false')
        ->toContain('AI_PROACTIVE_WEB_PUSH_ENABLED=false');

    // 4. phpunit.xml overrides
    $phpunitXml = file_get_contents(base_path('phpunit.xml'));
    expect($phpunitXml)
        ->toContain('<env name="AI_PROACTIVE_ENABLED" value="false"/>')
        ->toContain('<env name="AI_PROACTIVE_EVENT_DRIVEN_ENABLED" value="false"/>')
        ->toContain('<env name="AI_PROACTIVE_DAILY_REPORT_ENABLED" value="false"/>')
        ->toContain('<env name="AI_PROACTIVE_CHANGE_INTELLIGENCE_ENABLED" value="false"/>')
        ->toContain('<env name="AI_PROACTIVE_CHANGE_AI_ENABLED" value="false"/>')
        ->toContain('<env name="AI_PROACTIVE_WEB_PUSH_ENABLED" value="false"/>');
});

// ─────────────────────────────────────────────────────────────────────────────
// 8) Observer Non-Blocking Isolation & Alert Cooldown Deduplication
// ─────────────────────────────────────────────────────────────────────────────

it('keeps Eloquent ERP CRUD non-blocking and failure-isolated while enforcing cooldown without suppressing distinct critical events', function () {
    $actor = s6FeatureUser('IsolationActor', ['ai_prompt.view', 'charges.view', 'charges.create']);
    $this->actingAs($actor);

    $cat = ChargeCategory::create([
        'name' => 'Isolation Cat',
        'name_fr' => 'Isolation Cat',
        'name_en' => 'Isolation Cat',
        'name_es' => 'Isolation Cat',
    ]);
    $supplier = Supplier::create([
        'name' => 'Isolation Supplier',
        'payment_delay_days' => 30,
    ]);

    s6EnableStage6(aiEnabled: true, webPushEnabled: true);
    Queue::fake();

    // Bind UnslothClient & WebPushService mocks that MUST NEVER be invoked synchronously during CRUD
    $unslothMock = Mockery::mock(UnslothClient::class);
    $unslothMock->shouldReceive('chatJson')->never();
    $unslothMock->shouldReceive('chat')->never();
    app()->instance(UnslothClient::class, $unslothMock);

    $webPushMock = Mockery::mock(WebPushService::class);
    $webPushMock->shouldReceive('sendToSubscriptionsWithReport')->never();
    $webPushMock->shouldReceive('sendToUsers')->never();
    app()->instance(WebPushService::class, $webPushMock);

    // 1. Normal Charge CRUD executes without synchronous Unsloth or WebPush calls
    $charge = Charge::create([
        'date' => '2026-12-17',
        'charge_category_id' => $cat->id,
        'supplier_id' => $supplier->id,
        'total_price' => 14000,
        'total_weight' => 500,
        'total_weight_invoice' => 500,
        'reception_tracking_number' => ['REC-ISO-1'],
        'allow_invoice' => true,
    ]);
    $charge->update(['total_price' => 14500]);

    expect(Charge::find($charge->id))->not->toBeNull()
        ->and((float) Charge::find($charge->id)->total_price)->toBe(14500.0);

    // 2. Observer capture failure must NEVER abort or roll back the originating ERP CRUD transaction
    $failingCapture = Mockery::mock(AiChangeCaptureService::class);
    $failingCapture->shouldReceive('captureLifecycleEvent')->andThrow(new RuntimeException('Simulated capture outage'));
    $failingCapture->shouldReceive('captureDeleting')->andThrow(new RuntimeException('Simulated deleting hook outage'));
    $failingCapture->shouldReceive('flushBulkBatches')->andReturnNull();
    app()->instance(AiChangeCaptureService::class, $failingCapture);

    $charge->update(['total_price' => 15500]);
    expect((float) Charge::find($charge->id)->total_price)->toBe(15500.0);

    $charge->delete();
    expect(Charge::find($charge->id))->toBeNull()
        ->and(Charge::withTrashed()->find($charge->id)?->deleted_at)->not->toBeNull();

    // Restore real singleton for evaluation cooldown check
    app()->forgetInstance(AiChangeCaptureService::class);

    // 3. Cooldown deduplication: identical repeat critical batch is deduped, distinct record still alerts
    /** @var AiChangeEvaluationService $evalService */
    $evalService = app(AiChangeEvaluationService::class);
    $sameEvent = [[
        'table' => 'charges',
        'model_name' => 'Charge',
        'record_id' => 9101,
        'operation' => 'soft_deleted',
        'before' => ['id' => 9101, 'total_price' => 25000, 'total_weight' => 900],
        'after' => [],
        'dirty_keys' => [],
        'meta' => ['actor_user_id' => $actor->id],
    ]];

    $firstEval = $evalService->processBatch('cooldown-batch-1', $sameEvent);
    $secondEval = $evalService->processBatch('cooldown-batch-2', $sameEvent);

    $distinctEvent = [[
        'table' => 'charges',
        'model_name' => 'Charge',
        'record_id' => 9102,
        'operation' => 'soft_deleted',
        'before' => ['id' => 9102, 'total_price' => 30000, 'total_weight' => 1100],
        'after' => [],
        'dirty_keys' => [],
        'meta' => ['actor_user_id' => $actor->id],
    ]];
    $thirdEval = $evalService->processBatch('cooldown-batch-3', $distinctEvent);

    expect($firstEval)->not->toBeNull()
        ->and($firstEval->final_decision)->toBe(AiChangeEvaluation::FINAL_ALERT)
        ->and($secondEval)->not->toBeNull()
        ->and($secondEval->final_decision)->toBe(AiChangeEvaluation::FINAL_DEDUPED)
        ->and($secondEval->ai_proactive_alert_id)->toBeNull()
        ->and($thirdEval)->not->toBeNull()
        ->and($thirdEval->final_decision)->toBe(AiChangeEvaluation::FINAL_ALERT)
        ->and($thirdEval->ai_proactive_alert_id)->not->toBe($firstEval->ai_proactive_alert_id);
});

// ─────────────────────────────────────────────────────────────────────────────
// 9) Stage 6 Certification Correction — Zero Super Admin / Admin Bypass & Scope Regression Tests
// ─────────────────────────────────────────────────────────────────────────────

it('denies Super Admin and Admin without required module permission or ai_prompt.view with zero alerts and zero protected data disclosure', function () {
    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Pièces RegA',
        'stock_type' => 'spare_parts',
    ]);

    $superAdminNoPerms = s6FeatureUser('SuperAdminNoPerms', [], isSuperAdmin: true);
    $superAdminAiOnly = s6FeatureUser('SuperAdminAiOnly', ['ai_prompt.view'], isSuperAdmin: true);
    $superAdminProactiveOnly = s6FeatureUser('SuperAdminProactiveOnly', ['ai_prompt.view', 'ai.proactive.view'], isSuperAdmin: true);
    $adminNoModule = s6FeatureUser('Admin', ['ai_prompt.view', 'users.manage'], isSuperAdmin: false);
    $adminProactiveNoModule = s6FeatureUser('AdminProactiveOnly', ['ai_prompt.view', 'ai.proactive.view', 'users.manage'], isSuperAdmin: false);

    s6MakeSubscription($superAdminNoPerms, 'sa-noperms');
    s6MakeSubscription($superAdminAiOnly, 'sa-aionly');
    s6MakeSubscription($superAdminProactiveOnly, 'sa-proactive-only');
    s6MakeSubscription($adminNoModule, 'admin-nomod');
    s6MakeSubscription($adminProactiveNoModule, 'admin-proactive-nomod');

    s6EnableStage6(aiEnabled: true, webPushEnabled: true);
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    $spareEval = AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'reg-a-spare-' . Str::random(6),
        'module' => 'spare_parts',
        'table_name' => 'spare_parts',
        'operation' => 'updated',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 11,
        'sanitized_payload' => [
            'scope_context' => ['warehouse_id' => $spareWarehouse->id],
        ],
        'evaluated_at' => now(),
    ]);

    $spareAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:spare_parts',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'spare_parts.view',
        'module_key' => 'spare_parts',
        'fingerprint' => hash('sha256', 'reg-a-spare-' . Str::random(8)),
        'title' => 'CONFIDENTIAL-SPARE-PART-402 stock zeroed',
        'summary' => 'Pump seal #402 dropped to 0 units in Magasin Pièces RegA.',
        'entity_type' => 'SparePart',
        'entity_id' => 402,
        'route_path' => '/spare-parts',
        'metrics' => [
            'module' => 'spare_parts',
            'table_name' => 'spare_parts',
            'operation' => 'updated',
            'record_id' => 402,
            'evaluation_id' => $spareEval->id,
            'evaluation_uuid' => $spareEval->evaluation_uuid,
            'permission_codes' => ['spare_parts.view'],
            'scope_context' => ['warehouse_id' => $spareWarehouse->id],
            'dedup_key' => 'ci:reg-a-spare-402',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);
    $spareEval->update(['ai_proactive_alert_id' => $spareAlert->id]);

    $chargeEval = AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'reg-a-charge-' . Str::random(6),
        'module' => 'charges',
        'table_name' => 'charges',
        'operation' => 'soft_deleted',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 14,
        'sanitized_payload' => [
            'amount' => 78500.00,
        ],
        'evaluated_at' => now(),
    ]);

    $chargeAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-a-charge-' . Str::random(8)),
        'title' => 'CONFIDENTIAL-CHARGE-9901 deleted',
        'summary' => 'Charge #9901 totaling 78500.00 MAD was soft deleted.',
        'entity_type' => 'Charge',
        'entity_id' => 9901,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'charges',
            'operation' => 'soft_deleted',
            'record_id' => 9901,
            'evaluation_id' => $chargeEval->id,
            'evaluation_uuid' => $chargeEval->evaluation_uuid,
            'permission_codes' => ['charges.view'],
            'dedup_key' => 'ci:reg-a-charge-9901',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);
    $chargeEval->update(['ai_proactive_alert_id' => $chargeAlert->id]);

    app(AiChangeUnslothEvaluator::class)->recordFailure('Internal Unsloth diagnostic secret');

    foreach ([$spareAlert, $chargeAlert] as $seededAlert) {
        (new DeliverAiAlertReverbJob($seededAlert->id))->handle(app(AiProactivePermissionGuard::class));
        (new DeliverAiAlertWebPushJob($seededAlert->id))->handle(
            app(AiProactivePermissionGuard::class),
            app(WebPushService::class)
        );
    }

    Event::assertNotDispatched(ModelChanged::class, static fn (ModelChanged $ev): bool => $ev->model === 'AiProactiveAlert');
    expect($pushRecorder->sent)->toHaveCount(0)
        ->and(AiAlertDelivery::whereIn('user_id', [
            $superAdminNoPerms->id,
            $superAdminAiOnly->id,
            $superAdminProactiveOnly->id,
            $adminNoModule->id,
            $adminProactiveNoModule->id,
        ])->count())->toBe(0);

    // 1. SuperAdminNoPerms (is_super_admin: true, permissions: []) -> 403 at segment gate with zero data disclosure
    Sanctum::actingAs($superAdminNoPerms);
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    foreach ([$spareAlert, $chargeAlert] as $targetAlert) {
        $resp = $this->getJson("/api/ai/proactive/alerts/{$targetAlert->alert_uuid}")
            ->assertStatus(403)
            ->assertJson(['permission_denied' => true, 'code' => 'permission_denied']);
        expect($resp->json('alert'))->toBeNull()
            ->and($resp->json('evaluation'))->toBeNull()
            ->and($resp->getContent())
            ->not->toContain('CONFIDENTIAL-SPARE-PART-402')
            ->not->toContain('CONFIDENTIAL-CHARGE-9901')
            ->not->toContain('78500.00');
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/read")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/dismiss")->assertStatus(403);
    }
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403);

    // 2a. SuperAdminAiOnly WITHOUT explicit ai.proactive.view (permissions: ['ai_prompt.view']) -> strict 403 on all proactive endpoints
    Sanctum::actingAs($superAdminAiOnly);
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    foreach ([$spareAlert, $chargeAlert] as $targetAlert) {
        $resp = $this->getJson("/api/ai/proactive/alerts/{$targetAlert->alert_uuid}")
            ->assertStatus(403)
            ->assertJson(['permission_denied' => true, 'code' => 'permission_denied']);
        expect($resp->json('alert'))->toBeNull()
            ->and($resp->json('evaluation'))->toBeNull()
            ->and($resp->getContent())
            ->not->toContain('CONFIDENTIAL-SPARE-PART-402')
            ->not->toContain('CONFIDENTIAL-CHARGE-9901')
            ->not->toContain('78500.00');
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/read")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/dismiss")->assertStatus(403);
    }

    // 2b. SuperAdminProactiveOnly WITH explicit ai.proactive.view (still ZERO module permissions) -> 200 empty list & 403 on module alerts
    Sanctum::actingAs($superAdminProactiveOnly);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts')
        ->assertJsonPath('counts.total', 0);

    foreach ([$spareAlert, $chargeAlert] as $targetAlert) {
        $resp = $this->getJson("/api/ai/proactive/alerts/{$targetAlert->alert_uuid}")
            ->assertStatus(403)
            ->assertJson(['access_denied' => true, 'code' => 'permission_denied']);
        expect($resp->json('alert'))->toBeNull()
            ->and($resp->json('evaluation'))->toBeNull()
            ->and($resp->json('target_route'))->toBeNull()
            ->and($resp->getContent())
            ->not->toContain('CONFIDENTIAL-SPARE-PART-402')
            ->not->toContain('CONFIDENTIAL-CHARGE-9901')
            ->not->toContain('78500.00')
            ->not->toContain('/spare-parts')
            ->not->toContain('/charges/list_charge');
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/read")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/dismiss")->assertStatus(403);
    }

    $superAiObs = $this->getJson('/api/ai/proactive/observability')->assertStatus(200);
    expect($superAiObs->json('recent_evaluations'))->toBe([])
        ->and($superAiObs->json('last_change_evaluation'))->toBeNull()
        ->and($superAiObs->json('circuit_breaker.last_error'))->toBeNull();

    // 3a. AdminNoModule WITHOUT ai.proactive.view -> 403
    Sanctum::actingAs($adminNoModule);
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    $this->getJson('/api/ai/proactive/observability')->assertStatus(403)->assertJsonPath('code', 'permission_denied');

    // 3b. AdminProactiveNoModule WITH explicit ai.proactive.view (still ZERO module perms) -> 200 empty list & 403 on module alerts
    Sanctum::actingAs($adminProactiveNoModule);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts')
        ->assertJsonPath('counts.total', 0);

    foreach ([$spareAlert, $chargeAlert] as $targetAlert) {
        $resp = $this->getJson("/api/ai/proactive/alerts/{$targetAlert->alert_uuid}")
            ->assertStatus(403)
            ->assertJson(['access_denied' => true, 'code' => 'permission_denied']);
        expect($resp->json('alert'))->toBeNull()
            ->and($resp->json('evaluation'))->toBeNull()
            ->and($resp->json('target_route'))->toBeNull()
            ->and($resp->getContent())
            ->not->toContain('CONFIDENTIAL-SPARE-PART-402')
            ->not->toContain('CONFIDENTIAL-CHARGE-9901')
            ->not->toContain('78500.00');
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/read")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$targetAlert->id}/dismiss")->assertStatus(403);
    }

    $adminObs = $this->getJson('/api/ai/proactive/observability')->assertStatus(200);
    expect($adminObs->json('recent_evaluations'))->toBe([])
        ->and($adminObs->json('last_change_evaluation'))->toBeNull();
});

it('denies users with module permission when required record or warehouse scope is missing', function () {
    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Société RegB',
        'stock_type' => 'company',
    ]);
    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Pièces RegB',
        'stock_type' => 'spare_parts',
    ]);

    // Case 1 user: warehouses.view only (missing spare_parts.view)
    $userWarehouseOnly = s6FeatureUser('WarehouseOnlyUser', ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view']);
    s6MakeSubscription($userWarehouseOnly, 'regb-wh-only');

    // Case 2 user: charges.view only (missing warehouses.view)
    $userChargesOnly = s6FeatureUser('ChargesOnlyUser', ['ai_prompt.view', 'ai.proactive.view', 'charges.view']);
    s6MakeSubscription($userChargesOnly, 'regb-chg-only');

    // Case 3 user: warehouse_transfers.view + warehouses.view (missing spare_parts.view)
    $userTransferNoSpare = s6FeatureUser('TransferNoSpareUser', ['ai_prompt.view', 'ai.proactive.view', 'warehouse_transfers.view', 'warehouses.view']);
    s6MakeSubscription($userTransferNoSpare, 'regb-xfer-nospare');

    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    // Case 1 alert: spare_parts chamber alert
    $spareChamberAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:warehouses',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'warehouses.view',
        'module_key' => 'warehouses',
        'fingerprint' => hash('sha256', 'reg-b-case1-' . Str::random(8)),
        'title' => 'REG-B-CASE1 spare chamber alert',
        'summary' => 'Spare parts chamber stock anomaly.',
        'entity_type' => 'WarehouseBalance',
        'entity_id' => 501,
        'route_path' => '/spare-parts',
        'metrics' => [
            'module' => 'warehouses',
            'table_name' => 'warehouse_balances',
            'operation' => 'updated',
            'record_id' => 501,
            'permission_codes' => ['warehouses.view'],
            'scope_context' => ['warehouse_id' => $spareWarehouse->id],
            'dedup_key' => 'ci:reg-b-case1',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    // Case 2 alert: company warehouse-scoped detail_charges alert
    $companyDetailChargeAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-b-case2-' . Str::random(8)),
        'title' => 'REG-B-CASE2 detail charge deleted',
        'summary' => 'Detail charge deleted in company chamber.',
        'entity_type' => 'DetailCharge',
        'entity_id' => 502,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'detail_charges',
            'operation' => 'soft_deleted',
            'record_id' => 502,
            'permission_codes' => ['charges.view'],
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
            'dedup_key' => 'ci:reg-b-case2',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    // Case 3 alert: cross-warehouse transfer between company chamber and spare_parts chamber
    $crossTransferAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:warehouse_transfers',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'warehouse_transfers.view',
        'module_key' => 'warehouse_transfers',
        'fingerprint' => hash('sha256', 'reg-b-case3-' . Str::random(8)),
        'title' => 'REG-B-CASE3 cross-warehouse transfer',
        'summary' => 'Transfer from company chamber to spare parts chamber.',
        'entity_type' => 'DetailWarehouseTransfer',
        'entity_id' => 503,
        'route_path' => '/warehouse-transfers/list',
        'metrics' => [
            'module' => 'warehouse_transfers',
            'table_name' => 'detail_warehouse_transfers',
            'operation' => 'updated',
            'record_id' => 503,
            'permission_codes' => ['warehouse_transfers.view'],
            'scope_context' => [
                'source_warehouse_id' => $companyWarehouse->id,
                'destination_warehouse_id' => $spareWarehouse->id,
            ],
            'dedup_key' => 'ci:reg-b-case3',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    // Dispatch jobs for Case 1, Case 2, Case 3 alerts
    // Note: Case 1 checks $userWarehouseOnly + $userTransferNoSpare; Case 2 checks $userChargesOnly; Case 3 checks $userTransferNoSpare
    // To isolate each user cleanly, assert per-user Event/WebPush exclusion across all three alerts:
    foreach ([$spareChamberAlert, $companyDetailChargeAlert, $crossTransferAlert] as $scopedAlert) {
        (new DeliverAiAlertReverbJob($scopedAlert->id))->handle(app(AiProactivePermissionGuard::class));
        (new DeliverAiAlertWebPushJob($scopedAlert->id))->handle(
            app(AiProactivePermissionGuard::class),
            app(WebPushService::class)
        );
    }

    // $userWarehouseOnly must NOT receive Case 1 (spare_parts) or Case 2 (charges) or Case 3 (warehouse_transfers)
    // $userChargesOnly must NOT receive Case 2 (missing warehouses.view)
    // $userTransferNoSpare must NOT receive Case 3 (missing spare_parts.view) or Case 1 (missing spare_parts.view)
    Event::assertNotDispatched(ModelChanged::class, static fn (ModelChanged $ev): bool => $ev->model === 'AiProactiveAlert');
    expect($pushRecorder->sent)->toHaveCount(0)
        ->and(AiAlertDelivery::count())->toBe(0);

    // Case 1 HTTP checks
    Sanctum::actingAs($userWarehouseOnly);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts');
    $c1Resp = $this->getJson("/api/ai/proactive/alerts/{$spareChamberAlert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson(['access_denied' => true]);
    expect($c1Resp->json('alert'))->toBeNull()
        ->and($c1Resp->getContent())->not->toContain('REG-B-CASE1');

    // Case 2 HTTP checks
    Sanctum::actingAs($userChargesOnly);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts');
    $c2Resp = $this->getJson("/api/ai/proactive/alerts/{$companyDetailChargeAlert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson(['access_denied' => true]);
    expect($c2Resp->json('alert'))->toBeNull()
        ->and($c2Resp->getContent())->not->toContain('REG-B-CASE2');

    // Case 3 HTTP checks
    Sanctum::actingAs($userTransferNoSpare);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts');
    $c3Resp = $this->getJson("/api/ai/proactive/alerts/{$crossTransferAlert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson(['access_denied' => true]);
    expect($c3Resp->json('alert'))->toBeNull()
        ->and($c3Resp->getContent())->not->toContain('REG-B-CASE3');
});

it('immediately denies access and skips delivery retries when permissions or warehouse scope are revoked after dispatch', function () {
    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Société RegC',
        'stock_type' => 'company',
    ]);

    $adminUser = s6FeatureUser('Admin', ['ai_prompt.view', 'ai.proactive.view', 'charges.view', 'warehouses.view'], isSuperAdmin: false);
    $adminSub = s6MakeSubscription($adminUser, 'regc-admin');

    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    $eval = AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'reg-c-batch-' . Str::random(6),
        'module' => 'charges',
        'table_name' => 'detail_charges',
        'operation' => 'soft_deleted',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 9,
        'sanitized_payload' => [
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
        ],
        'evaluated_at' => now(),
    ]);

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-c-alert-' . Str::random(8)),
        'title' => 'REG-C-REVOKED-TITLE charge #601',
        'summary' => 'REG-C-REVOKED-SUMMARY detail charge #601 soft deleted.',
        'entity_type' => 'DetailCharge',
        'entity_id' => 601,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'detail_charges',
            'operation' => 'soft_deleted',
            'record_id' => 601,
            'evaluation_id' => $eval->id,
            'evaluation_uuid' => $eval->evaluation_uuid,
            'permission_codes' => ['charges.view'],
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
            'dedup_key' => 'ci:reg-c-601',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);
    $eval->update(['ai_proactive_alert_id' => $alert->id]);

    // 1. Initial dispatch succeeds while authorized
    (new DeliverAiAlertReverbJob($alert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    Event::assertDispatched(ModelChanged::class, 1);
    expect($pushRecorder->sent)->toHaveCount(1)
        ->and($pushRecorder->sent[0]['endpoint'])->toBe($adminSub->endpoint);

    Sanctum::actingAs($adminUser);
    $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(200)
        ->assertJsonPath('target_route', '/charges/list_charge')
        ->assertJsonPath('alert.target_route', '/charges/list_charge');

    // 2. Revoke charges.view AFTER dispatch on the DB role
    $adminUser->role->update(['permissions' => ['ai_prompt.view', 'ai.proactive.view', 'warehouses.view']]);

    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts')
        ->assertJsonPath('counts.total', 0);

    $revokedResp = $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'permission_denied',
            'access_denied' => true,
        ]);
    expect($revokedResp->json('alert'))->toBeNull()
        ->and($revokedResp->json('evaluation'))->toBeNull()
        ->and($revokedResp->json('deliveries'))->toBeNull()
        ->and($revokedResp->json('target_route'))->toBeNull()
        ->and($revokedResp->getContent())
        ->not->toContain('REG-C-REVOKED-TITLE')
        ->not->toContain('REG-C-REVOKED-SUMMARY')
        ->not->toContain('/charges/list_charge');

    $this->postJson("/api/ai/proactive/alerts/{$alert->id}/read")->assertStatus(403);
    $this->postJson("/api/ai/proactive/alerts/{$alert->id}/dismiss")->assertStatus(403);

    // 3. Un-dispatched / retry delivery job after revocation skips cleanly (also test warehouse scope revocation)
    Event::fake([ModelChanged::class]);
    $pushRecorder->sent = [];

    $retryAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-c-retry-' . Str::random(8)),
        'title' => 'REG-C-RETRY charge #602',
        'summary' => 'Retry alert after permission revocation.',
        'entity_type' => 'DetailCharge',
        'entity_id' => 602,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'detail_charges',
            'operation' => 'soft_deleted',
            'record_id' => 602,
            'permission_codes' => ['charges.view'],
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
            'dedup_key' => 'ci:reg-c-602',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    // Pre-seed a failed delivery row (simulating queued retry) before running delivery jobs
    AiAlertDelivery::create([
        'ai_proactive_alert_id' => $retryAlert->id,
        'user_id' => $adminUser->id,
        'push_subscription_id' => $adminSub->id,
        'channel' => AiAlertDelivery::CHANNEL_WEB_PUSH,
        'status' => AiAlertDelivery::STATUS_FAILED,
        'idempotency_key' => "web_push:{$retryAlert->id}:sub:{$adminSub->id}",
        'attempt_count' => 1,
        'dispatched_at' => now()->subMinute(),
    ]);

    (new DeliverAiAlertReverbJob($retryAlert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($retryAlert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    Event::assertNotDispatched(ModelChanged::class, static fn (ModelChanged $ev): bool => $ev->model === 'AiProactiveAlert');
    expect($pushRecorder->sent)->toHaveCount(0)
        ->and(AiAlertDelivery::where('ai_proactive_alert_id', $retryAlert->id)->where('status', AiAlertDelivery::STATUS_SENT)->count())->toBe(0);

    // 4. Also verify revoking warehouse scope (warehouses.view) while keeping charges.view denies access
    $adminUser->role->update(['permissions' => ['ai_prompt.view', 'ai.proactive.view', 'charges.view']]);
    $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
        ->assertStatus(403)
        ->assertJson(['access_denied' => true]);
    $this->getJson('/api/ai/proactive/alerts')
        ->assertStatus(200)
        ->assertJsonCount(0, 'alerts');
});

it('allows explicitly authorized Super Admin and Admin normal alert access while enforcing actor exclusion', function () {
    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Société RegD',
        'stock_type' => 'company',
    ]);

    $explicitSuperAdmin = s6FeatureUser(
        'SuperAdminExplicit',
        ['ai_prompt.view', 'ai.proactive.view', 'charges.view', 'warehouses.view'],
        isSuperAdmin: true
    );
    $explicitAdmin = s6FeatureUser(
        'Admin',
        ['ai_prompt.view', 'ai.proactive.view', 'charges.view', 'warehouses.view'],
        isSuperAdmin: false
    );

    $superSub = s6MakeSubscription($explicitSuperAdmin, 'regd-sa');
    $adminSub = s6MakeSubscription($explicitAdmin, 'regd-adm');

    s6EnableStage6(aiEnabled: false, webPushEnabled: true);
    Event::fake([ModelChanged::class]);
    $pushRecorder = s6BindMockWebPush();

    $chargesEval = AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'reg-d-charges-' . Str::random(6),
        'module' => 'charges',
        'table_name' => 'detail_charges',
        'operation' => 'updated',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 10,
        'sanitized_payload' => [
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
        ],
        'evaluated_at' => now(),
    ]);

    // Seed an unrelated production evaluation that neither user is authorized to see
    AiChangeEvaluation::create([
        'evaluation_uuid' => (string) Str::uuid(),
        'batch_key' => 'reg-d-prod-' . Str::random(6),
        'module' => 'productions',
        'table_name' => 'productions',
        'operation' => 'soft_deleted',
        'record_count' => 1,
        'deterministic_decision' => AiChangeEvaluation::DETERMINISTIC_MANDATORY_ALERT,
        'ai_invoked' => false,
        'final_decision' => AiChangeEvaluation::FINAL_ALERT,
        'severity' => 'critical',
        'latency_ms' => 10,
        'evaluated_at' => now(),
    ]);

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-d-alert-' . Str::random(8)),
        'title' => 'REG-D warehouse-scoped charge alert #701',
        'summary' => 'Charge line #701 modified in Chambre Société RegD.',
        'entity_type' => 'DetailCharge',
        'entity_id' => 701,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'detail_charges',
            'operation' => 'updated',
            'record_id' => 701,
            'evaluation_id' => $chargesEval->id,
            'evaluation_uuid' => $chargesEval->evaluation_uuid,
            'permission_codes' => ['charges.view'],
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
            'dedup_key' => 'ci:reg-d-701',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);
    $chargesEval->update(['ai_proactive_alert_id' => $alert->id]);

    (new DeliverAiAlertReverbJob($alert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($alert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    Event::assertDispatched(ModelChanged::class, 2);
    foreach ([$explicitSuperAdmin, $explicitAdmin] as $authorizedRecipient) {
        Event::assertDispatched(ModelChanged::class, static function (ModelChanged $ev) use ($authorizedRecipient): bool {
            return $ev->model === 'AiProactiveAlert'
                && in_array('App.Models.User.' . $authorizedRecipient->id, $ev->extraChannels, true);
        });
    }

    $sentEndpoints = collect($pushRecorder->sent)->pluck('endpoint')->all();
    expect($sentEndpoints)->toHaveCount(2)
        ->toContain($superSub->endpoint, $adminSub->endpoint);

    foreach ([$explicitSuperAdmin, $explicitAdmin] as $authorizedUser) {
        Sanctum::actingAs($authorizedUser);

        $this->getJson('/api/ai/proactive/alerts')
            ->assertStatus(200)
            ->assertJsonCount(1, 'alerts')
            ->assertJsonPath('alerts.0.alert_uuid', $alert->alert_uuid);

        $this->getJson("/api/ai/proactive/alerts/{$alert->alert_uuid}")
            ->assertStatus(200)
            ->assertJsonPath('alert.alert_uuid', $alert->alert_uuid)
            ->assertJsonPath('target_route', '/charges/list_charge');

        $obs = $this->getJson('/api/ai/proactive/observability')->assertStatus(200);
        $obsModules = collect($obs->json('recent_evaluations'))->pluck('module')->all();
        expect($obsModules)->toContain('charges')
            ->not->toContain('productions');

        $this->postJson("/api/ai/proactive/alerts/{$alert->id}/read")->assertStatus(200);
        $this->postJson("/api/ai/proactive/alerts/{$alert->id}/dismiss")->assertStatus(200);
    }

    // Actor exclusion: when the SAME explicitly authorized Super Admin is the actor, they receive ZERO Reverb & ZERO WebPush
    Event::fake([ModelChanged::class]);
    $pushRecorder->sent = [];

    $actorAlert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'monitor_key' => 'change_intelligence:charges',
        'category' => AiProactiveAlert::CATEGORY_CHANGE_INTELLIGENCE,
        'severity' => AiProactiveAlert::SEVERITY_CRITICAL,
        'required_permission' => 'charges.view',
        'module_key' => 'charges',
        'fingerprint' => hash('sha256', 'reg-d-actor-' . Str::random(8)),
        'title' => 'REG-D actor exclusion alert #702',
        'summary' => 'Super Admin actor modified detail charge #702.',
        'entity_type' => 'DetailCharge',
        'entity_id' => 702,
        'route_path' => '/charges/list_charge',
        'metrics' => [
            'module' => 'charges',
            'table_name' => 'detail_charges',
            'operation' => 'soft_deleted',
            'record_id' => 702,
            'actor_user_id' => $explicitSuperAdmin->id,
            'permission_codes' => ['charges.view'],
            'scope_context' => ['warehouse_id' => $companyWarehouse->id],
            'dedup_key' => 'ci:reg-d-702',
        ],
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
        'first_detected_at' => now(),
        'last_detected_at' => now(),
    ]);

    (new DeliverAiAlertReverbJob($actorAlert->id))->handle(app(AiProactivePermissionGuard::class));
    (new DeliverAiAlertWebPushJob($actorAlert->id))->handle(
        app(AiProactivePermissionGuard::class),
        app(WebPushService::class)
    );

    Event::assertDispatched(ModelChanged::class, 1);
    Event::assertDispatched(ModelChanged::class, static function (ModelChanged $ev) use ($explicitAdmin): bool {
        return $ev->model === 'AiProactiveAlert'
            && in_array('App.Models.User.' . $explicitAdmin->id, $ev->extraChannels, true);
    });
    Event::assertNotDispatched(ModelChanged::class, static function (ModelChanged $ev) use ($explicitSuperAdmin): bool {
        return $ev->model === 'AiProactiveAlert'
            && in_array('App.Models.User.' . $explicitSuperAdmin->id, $ev->extraChannels, true);
    });

    expect($pushRecorder->sent)->toHaveCount(1)
        ->and($pushRecorder->sent[0]['endpoint'])->toBe($adminSub->endpoint)
        ->and(AiAlertDelivery::where('ai_proactive_alert_id', $actorAlert->id)->where('user_id', $explicitSuperAdmin->id)->count())->toBe(0)
        ->and(AiAlertDelivery::where('ai_proactive_alert_id', $actorAlert->id)->where('user_id', $explicitAdmin->id)->count())->toBe(2);
});
