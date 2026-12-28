<?php

use App\Events\ModelChanged;
use App\Jobs\RunProactiveMonitorJob;
use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiProactiveReport;
use App\Models\AiProactiveRun;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\ClientInvoice;
use App\Models\DetailInventory;
use App\Models\Inventory;
use App\Models\Role;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Proactive\AiProactiveMonitorService;
use App\Services\Ai\Proactive\AiProactiveReportService;
use App\Services\Ai\UnslothClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
    app()->detectEnvironment(static fn () => 'testing');
});

/**
 * Create a test user with an explicit role configuration for proactive tests.
 *
 * @param array<int, string> $permissions
 */
function paCreateUser(
    string $roleName = 'ProactiveTester',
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
 * Seed baseline ERP records that trigger all three read-only proactive monitors:
 * low_spare_parts, overdue_invoices (supplier overdue + client due soon), and inventory_discrepancies.
 *
 * @return array{
 *   category: SparePartCategory,
 *   spareWarehouse: Warehouse,
 *   companyWarehouse: Warehouse,
 *   supplier: Supplier,
 *   client: Client,
 *   sparePart: SparePart,
 *   supplierInvoice: SupplierInvoice,
 *   clientInvoice: ClientInvoice,
 *   inventory: Inventory,
 *   detailInventory: DetailInventory
 * }
 */
function paSeedMonitorFixtures(): array
{
    $category = SparePartCategory::create([
        'name_fr' => 'Roulements Proactive ' . Str::random(4),
        'name_en' => 'Proactive Bearings',
        'name_es' => 'Rodamientos Proactivos',
        'code' => 'PACAT-' . Str::upper(Str::random(5)),
    ]);

    $spareWarehouse = Warehouse::create([
        'name' => 'Magasin Proactive ' . Str::random(4),
        'stock_type' => 'spare_parts',
    ]);

    $companyWarehouse = Warehouse::create([
        'name' => 'Chambre Proactive ' . Str::random(4),
        'stock_type' => 'company',
    ]);

    $supplier = Supplier::create([
        'name' => 'Fournisseur Proactive ' . Str::random(4),
        'payment_delay_days' => 30,
    ]);

    $client = Client::create([
        'name' => 'Client Proactive ' . Str::random(4),
        'payment_delay_days' => 30,
    ]);

    $sparePart = SparePart::create([
        'name' => 'Compresseur Joint 42mm',
        'spare_part_category_id' => $category->id,
        'supplier_id' => $supplier->id,
        'warehouse_id' => $spareWarehouse->id,
        'current_stock' => 2,
        'min_stock' => 10,
        'max_stock' => 30,
        'unit' => 'pcs',
        'unit_price' => 150,
        'is_active' => true,
    ]);

    $supplierInvoice = SupplierInvoice::create([
        'date' => now()->subDays(40)->toDateString(),
        'due_date' => now()->subDays(5)->toDateString(),
        'payment_delay_days' => 30,
        'tracking_numbers' => ['SUP-PA-001'],
        'type_invoice' => 'local',
        'total_price' => 5000,
        'total_ttc' => 6000,
        'total_weight' => 1000,
        'supplier_id' => $supplier->id,
    ]);

    $clientInvoice = ClientInvoice::create([
        'date' => now()->subDays(10)->toDateString(),
        'due_date' => now()->addDays(3)->toDateString(),
        'payment_delay_days' => 13,
        'tracking_numbers' => ['CLI-PA-001'],
        'type_invoice' => 'local',
        'total_price' => 8000,
        'total_ttc' => 9600,
        'total_weight' => 1200,
        'client_id' => $client->id,
    ]);

    $inventory = Inventory::create([
        'date' => now()->toDateString(),
        'inventory_tracking_number' => ['INV-PA-001'],
        'description' => 'Monthly cold room verification',
        'total_weight' => 500,
        'total_price' => 12500,
    ]);

    $detailInventory = DetailInventory::create([
        'inventory_id' => $inventory->id,
        'article_description' => 'Sardine Congelée Lot A',
        'weight' => 400,
        'unit_price' => 25,
        'total_price' => 10000,
        'warehouse_id' => $companyWarehouse->id,
        'warehouse_operation' => 'stock_in',
    ]);

    return compact(
        'category',
        'spareWarehouse',
        'companyWarehouse',
        'supplier',
        'client',
        'sparePart',
        'supplierInvoice',
        'clientInvoice',
        'inventory',
        'detailInventory'
    );
}

/**
 * Snapshot counts and deterministic row hashes across protected ERP business tables.
 *
 * @return array<string, array{count: int, digest: string}>
 */
function paSnapshotErpTables(): array
{
    $tables = [
        'spare_parts',
        'spare_part_movements',
        'supplier_invoices',
        'client_invoices',
        'inventories',
        'detail_inventories',
        'charges',
        'warehouse_balances',
    ];

    $snapshot = [];
    foreach ($tables as $table) {
        $rows = DB::table($table)->orderBy('id')->get()->map(static fn ($r) => (array) $r)->all();
        $snapshot[$table] = [
            'count' => count($rows),
            'digest' => hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]'),
        ];
    }

    return $snapshot;
}

// ─────────────────────────────────────────────────────────────────────────────
// 1) Defaults & Fail-Closed Kill Switches
// ─────────────────────────────────────────────────────────────────────────────

it('enforces fail-closed default flags across ai_proactive and preserves Stage 4B ai_mutations defaults', function () {
    expect(config('ai_proactive.enabled'))->toBeFalse()
        ->and(config('ai_proactive.allow_in_production'))->toBeFalse()
        ->and(config('ai_proactive.event_driven_enabled'))->toBeFalse()
        ->and(config('ai_proactive.daily_report_enabled'))->toBeFalse()
        ->and(config('ai_proactive.daily_report_email_enabled'))->toBeFalse()
        ->and(config('ai_proactive.unsloth_narrative_enabled'))->toBeFalse()
        ->and(config('ai_proactive.proposals.allow_executable_execution'))->toBeFalse()
        ->and(config('ai_mutations.stage'))->toBe('5a_data_entry_enabled')
        ->and(config('ai_mutations.allowed_modules'))->toBe(['spare_parts', 'charges', 'production', 'shippings', 'data_entry', 'trash'])
        ->and(config('ai_mutations.enabled'))->toBeFalse()
        ->and(config('ai_mutations.execution_allowed'))->toBeFalse();

    paSeedMonitorFixtures();
    $admin = paCreateUser('ProactiveAdmin', ['ai_prompt.view', 'ai.proactive.view', 'ai.proactive.run'], isSuperAdmin: true);
    Sanctum::actingAs($admin);

    // 1. Disabled by default -> 403 proactive_disabled and zero alerts/reports created
    $this->postJson('/api/ai/proactive/run', ['monitor_key' => 'all'])
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'proactive_disabled',
        ]);

    $this->postJson('/api/ai/proactive/reports/daily')
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'proactive_disabled',
        ]);

    expect(AiProactiveAlert::count())->toBe(0)
        ->and(AiProactiveReport::count())->toBe(0);

    // 2. Even with enabled=true & daily_report_enabled=true, production with allow_in_production=false is fail-closed
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);
    config()->set('ai_proactive.allow_in_production', false);
    app()->detectEnvironment(static fn () => 'production');

    $this->postJson('/api/ai/proactive/run', ['monitor_key' => 'all'])
        ->assertStatus(403)
        ->assertJson(['code' => 'proactive_disabled']);

    $this->postJson('/api/ai/proactive/reports/daily')
        ->assertStatus(403)
        ->assertJson(['code' => 'proactive_disabled']);

    expect(AiProactiveAlert::count())->toBe(0)
        ->and(AiProactiveReport::count())->toBe(0);

    // Restore testing env and disable flags for CLI check
    app()->detectEnvironment(static fn () => 'testing');
    config()->set('ai_proactive.enabled', false);
    config()->set('ai_proactive.daily_report_enabled', false);

    // 3. Artisan commands return 0 cleanly with zero alert/report side effects when disabled
    $this->artisan('ai:proactive-monitor')->assertExitCode(0);
    $this->artisan('ai:proactive-daily-report')->assertExitCode(0);

    expect(AiProactiveAlert::count())->toBe(0)
        ->and(AiProactiveReport::count())->toBe(0)
        ->and(AiProactiveRun::where('status', 'skipped_disabled')->count())->toBeGreaterThanOrEqual(2);
});

// ─────────────────────────────────────────────────────────────────────────────
// 2) Read-Only Monitors & Non-Mutation Guarantee
// ─────────────────────────────────────────────────────────────────────────────

it('detects all three proactive monitor categories without mutating any ERP business rows', function () {
    $fixtures = paSeedMonitorFixtures();
    $before = paSnapshotErpTables();

    config()->set('ai_proactive.enabled', true);

    /** @var AiProactiveMonitorService $monitorService */
    $monitorService = app(AiProactiveMonitorService::class);
    $run = $monitorService->run('all', AiProactiveRun::TRIGGER_SCHEDULED);

    expect($run->status)->toBe(AiProactiveRun::STATUS_COMPLETED)
        ->and($run->alerts_detected)->toBe(4)
        ->and($run->alerts_created)->toBe(4)
        ->and($run->alerts_deduplicated)->toBe(0);

    $alerts = AiProactiveAlert::query()->orderBy('id')->get();
    expect($alerts)->toHaveCount(4);

    $spAlert = $alerts->firstWhere('entity_type', 'spare_part');
    $supInvAlert = $alerts->firstWhere('entity_type', 'supplier_invoice');
    $cliInvAlert = $alerts->firstWhere('entity_type', 'client_invoice');
    $invAlert = $alerts->firstWhere('entity_type', 'inventory');

    expect($spAlert)->not->toBeNull()
        ->and($spAlert->monitor_key)->toBe('low_spare_parts')
        ->and($spAlert->category)->toBe(AiProactiveAlert::CATEGORY_LOW_SPARE_PARTS)
        ->and($spAlert->entity_id)->toBe($fixtures['sparePart']->id)
        ->and($spAlert->required_permission)->toBe('spare_parts.view')
        ->and($spAlert->severity)->toBe('warning')
        ->and($supInvAlert)->not->toBeNull()
        ->and($supInvAlert->monitor_key)->toBe('overdue_invoices')
        ->and($supInvAlert->category)->toBe(AiProactiveAlert::CATEGORY_OVERDUE_INVOICES)
        ->and($supInvAlert->entity_id)->toBe($fixtures['supplierInvoice']->id)
        ->and($supInvAlert->severity)->toBe(AiProactiveAlert::SEVERITY_CRITICAL)
        ->and($cliInvAlert)->not->toBeNull()
        ->and($cliInvAlert->monitor_key)->toBe('overdue_invoices')
        ->and($cliInvAlert->entity_id)->toBe($fixtures['clientInvoice']->id)
        ->and($cliInvAlert->severity)->toBe('warning')
        ->and($invAlert)->not->toBeNull()
        ->and($invAlert->monitor_key)->toBe('inventory_discrepancies')
        ->and($invAlert->category)->toBe(AiProactiveAlert::CATEGORY_INVENTORY_DISCREPANCIES)
        ->and($invAlert->entity_id)->toBe($fixtures['inventory']->id)
        ->and($invAlert->severity)->toBe(AiProactiveAlert::SEVERITY_CRITICAL);

    $after = paSnapshotErpTables();
    expect($after)->toBe($before);
});

// ─────────────────────────────────────────────────────────────────────────────
// 3) Deduplication, Cooldown, Occurrence Count, Stale Resolution & Per-User States
// ─────────────────────────────────────────────────────────────────────────────

it('deduplicates within cooldown, isolates per-user alert states with AuditLog, and auto-resolves cleared conditions', function () {
    $fixtures = paSeedMonitorFixtures();
    config()->set('ai_proactive.enabled', true);

    /** @var AiProactiveMonitorService $monitorService */
    $monitorService = app(AiProactiveMonitorService::class);

    $run1 = $monitorService->run('low_spare_parts', AiProactiveRun::TRIGGER_SCHEDULED);
    expect($run1->alerts_created)->toBe(1)
        ->and($run1->alerts_deduplicated)->toBe(0);

    // Second run inside cooldown increments occurrence_count & alerts_deduplicated without creating duplicate rows
    $run2 = $monitorService->run('low_spare_parts', AiProactiveRun::TRIGGER_SCHEDULED);
    expect($run2->alerts_created)->toBe(0)
        ->and($run2->alerts_deduplicated)->toBe(1)
        ->and(AiProactiveAlert::where('monitor_key', 'low_spare_parts')->count())->toBe(1);

    $alert = AiProactiveAlert::where('monitor_key', 'low_spare_parts')->firstOrFail();
    expect($alert->occurrence_count)->toBe(2)
        ->and($alert->isInCooldown())->toBeTrue();

    // User A marks read + snoozes + dismisses; User B retains independent unread/active view
    $userA = paCreateUser('StorekeeperA', ['ai_prompt.view', 'ai.proactive.view', 'spare_parts.view']);
    $userB = paCreateUser('StorekeeperB', ['ai_prompt.view', 'ai.proactive.view', 'spare_parts.view']);

    Sanctum::actingAs($userA);

    $readResp = $this->postJson("/api/ai/proactive/alerts/{$alert->id}/read")
        ->assertStatus(200);
    expect($readResp->json('alert.is_read'))->toBeTrue()
        ->and($readResp->json('snackbar.show'))->toBeTrue();

    $snoozeResp = $this->postJson("/api/ai/proactive/alerts/{$alert->id}/dismiss", [
        'snooze_hours' => 4,
        'note' => 'Waiting for delivery truck',
    ])->assertStatus(200);
    expect($snoozeResp->json('alert.is_snoozed'))->toBeTrue()
        ->and($snoozeResp->json('alert.action_note'))->toBe('Waiting for delivery truck')
        ->and($snoozeResp->json('snackbar.show'))->toBeTrue();

    $dismissResp = $this->postJson("/api/ai/proactive/alerts/{$alert->id}/dismiss", [
        'note' => 'Handled manually',
    ])->assertStatus(200);
    expect($dismissResp->json('alert.is_dismissed'))->toBeTrue()
        ->and($dismissResp->json('snackbar.show'))->toBeTrue();

    // User A default list hides dismissed/snoozed alerts
    $listA = $this->getJson('/api/ai/proactive/alerts')->assertStatus(200);
    expect($listA->json('alerts'))->toHaveCount(0)
        ->and($listA->json('counts.total'))->toBe(0);

    // User B still sees the alert as unread & active
    Sanctum::actingAs($userB);
    $listB = $this->getJson('/api/ai/proactive/alerts')->assertStatus(200);
    expect($listB->json('alerts'))->toHaveCount(1)
        ->and($listB->json('counts.total'))->toBe(1)
        ->and($listB->json('counts.unread'))->toBe(1)
        ->and($listB->json("alerts.0.id"))->toBe($alert->id)
        ->and($listB->json("alerts.0.is_read"))->toBeFalse()
        ->and($listB->json("alerts.0.is_dismissed"))->toBeFalse()
        ->and($listB->json("alerts.0.is_snoozed"))->toBeFalse();

    // AuditLog entries exist for read, snoozed, and dismissed actions
    $auditActions = AuditLog::query()
        ->where('auditable_type', AiProactiveAlert::class)
        ->where('auditable_id', $alert->id)
        ->where('user_id', $userA->id)
        ->pluck('action')
        ->all();

    expect($auditActions)->toContain('alert_marked_read', 'alert_snoozed', 'alert_dismissed');

    // Fix low-stock condition -> monitor auto-resolves the stale alert
    $fixtures['sparePart']->update(['current_stock' => 25]);
    $run3 = $monitorService->run('low_spare_parts', AiProactiveRun::TRIGGER_SCHEDULED);

    expect($run3->status)->toBe(AiProactiveRun::STATUS_COMPLETED)
        ->and($run3->summary['resolved'] ?? null)->toBe(1)
        ->and($alert->fresh()->status)->toBe(AiProactiveAlert::STATUS_RESOLVED)
        ->and($alert->fresh()->resolved_at)->not->toBeNull();
});

// ─────────────────────────────────────────────────────────────────────────────
// 4) RBAC Isolation & Private WebSocket Channel Isolation
// ─────────────────────────────────────────────────────────────────────────────

it('enforces strict RBAC isolation across alerts, reports, exports, and private per-user WebSocket channels', function () {
    paSeedMonitorFixtures();
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);

    $noAiUser = paCreateUser('NoAiAccess', ['spare_parts.view', 'inventory.view']);
    $sparePartsOnlyUser = paCreateUser('SparePartsOnly', ['ai_prompt.view', 'ai.proactive.view', 'spare_parts.view']);
    $fullViewer = paCreateUser('FullProactiveViewer', [
        'ai_prompt.view',
        'ai.proactive.view',
        'spare_parts.view',
        'supplier_invoices.view',
        'client_invoices.view',
        'inventory.view',
        'charges.view',
        'production.view',
        'shippings.view',
    ]);

    Event::fake([ModelChanged::class]);

    /** @var AiProactiveMonitorService $monitorService */
    $monitorService = app(AiProactiveMonitorService::class);
    $monitorService->run('all', AiProactiveRun::TRIGGER_SCHEDULED);

    /** @var AiProactiveReportService $reportService */
    $reportService = app(AiProactiveReportService::class);
    $report = $reportService->generateDailySummary(null, now()->toDateString());

    $spAlert = AiProactiveAlert::where('module_key', 'spare_parts')->firstOrFail();
    $invAlert = AiProactiveAlert::where('module_key', 'inventory')->firstOrFail();
    $invoiceAlert = AiProactiveAlert::where('entity_type', 'supplier_invoice')->firstOrFail();
    $invoiceAlert = AiProactiveAlert::where('module_key', 'invoices')->firstOrFail();

    // Verify ModelChanged broadcast isolation: strictly App.Models.User.{id}, NEVER model-changes, NEVER unauthorized users
    Event::assertDispatched(ModelChanged::class);
    $dispatchedEvents = Event::dispatched(ModelChanged::class);

    $alertBroadcastChannels = [];
    $reportBroadcastChannels = [];
    foreach ($dispatchedEvents as [$event]) {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());
        expect($channelNames)->not->toContain('private-model-changes')
            ->and($channelNames)->not->toContain('private-App.Models.User.' . $noAiUser->id);

        if ($event->model === 'AiProactiveAlert') {
            foreach ($channelNames as $cn) {
                $alertBroadcastChannels[] = ['channel' => $cn, 'module' => $event->recordData['module_key'] ?? null];
            }
        }
        if ($event->model === 'AiProactiveReport') {
            foreach ($channelNames as $cn) {
                $reportBroadcastChannels[] = $cn;
            }
        }
    }

    // Spare-parts-only user receives ONLY spare_parts alert broadcasts, never inventory or invoices
    $spUserChannels = array_values(array_filter(
        $alertBroadcastChannels,
        static fn (array $row): bool => $row['channel'] === 'private-App.Models.User.' . $sparePartsOnlyUser->id
    ));
    expect($spUserChannels)->not->toBeEmpty()
        ->and(collect($spUserChannels)->pluck('module')->unique()->all())->toBe(['spare_parts']);

    // Full viewer received alerts across all modules and report broadcast
    $fullUserChannels = array_values(array_filter(
        $alertBroadcastChannels,
        static fn (array $row): bool => $row['channel'] === 'private-App.Models.User.' . $fullViewer->id
    ));
    expect(collect($fullUserChannels)->pluck('module')->unique()->sort()->values()->all())
        ->toBe(['inventory', 'invoices', 'spare_parts'])
        ->and($reportBroadcastChannels)->toContain('private-App.Models.User.' . $fullViewer->id)
        ->and($reportBroadcastChannels)->not->toContain('private-App.Models.User.' . $noAiUser->id);

    // 1. User without ai_prompt.view receives 403 on ALL /api/ai/proactive/* routes
    Sanctum::actingAs($noAiUser);
    $this->getJson('/api/ai/proactive/alerts')->assertStatus(403);
    $this->postJson('/api/ai/proactive/run')->assertStatus(403);
    $this->postJson("/api/ai/proactive/alerts/{$spAlert->id}/read")->assertStatus(403);
    $this->postJson("/api/ai/proactive/alerts/{$spAlert->id}/dismiss")->assertStatus(403);
    $this->postJson("/api/ai/proactive/alerts/{$spAlert->id}/prepare-proposal")->assertStatus(403);
    $this->getJson('/api/ai/proactive/reports')->assertStatus(403);
    $this->postJson('/api/ai/proactive/reports/daily')->assertStatus(403);
    $this->get("/api/ai/proactive/reports/{$report->id}/export?format=json")->assertStatus(403);

    // 2. Spare-parts-only user sees ONLY low_spare_parts alerts & spare_parts report section
    Sanctum::actingAs($sparePartsOnlyUser);
    $spAlertsResp = $this->getJson('/api/ai/proactive/alerts')->assertStatus(200);
    $returnedModules = collect($spAlertsResp->json('alerts'))->pluck('module_key')->unique()->values()->all();
    expect($returnedModules)->toBe(['spare_parts'])
        ->and($spAlertsResp->json('counts.total'))->toBe(1);

    // Blocked from accessing inventory or invoices alerts
    foreach ([$invAlert, $invoiceAlert] as $forbiddenAlert) {
        $this->postJson("/api/ai/proactive/alerts/{$forbiddenAlert->id}/read")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$forbiddenAlert->id}/dismiss")->assertStatus(403);
        $this->postJson("/api/ai/proactive/alerts/{$forbiddenAlert->id}/prepare-proposal")->assertStatus(403);
    }

    // Report list & export strictly contain ONLY spare_parts section
    $reportsResp = $this->getJson('/api/ai/proactive/reports')->assertStatus(200);
    $sectionKeys = array_keys((array) $reportsResp->json('reports.0.sections'));
    expect($sectionKeys)->toBe(['spare_parts'])
        ->and($reportsResp->json('reports.0.authorized_section_count'))->toBe(1);

    $exportJsonResp = $this->get("/api/ai/proactive/reports/{$report->id}/export?format=json")
        ->assertStatus(200);
    $decodedExport = json_decode((string) $exportJsonResp->getContent(), true);
    expect(array_keys((array) ($decodedExport['sections'] ?? [])))->toBe(['spare_parts'])
        ->and($decodedExport['summary_markdown'] ?? '')->toContain('Spare Parts')
        ->and($decodedExport['summary_markdown'] ?? '')->not->toContain('Supplier Invoices')
        ->and($decodedExport['summary_markdown'] ?? '')->not->toContain('Inventory Counts');
});

// ─────────────────────────────────────────────────────────────────────────────
// 5) Event-Driven Throttling
// ─────────────────────────────────────────────────────────────────────────────

it('queues event-driven proactive jobs only when enabled and throttles immediate repeat saves', function () {
    $fixtures = paSeedMonitorFixtures();
    $part = $fixtures['sparePart'];

    Queue::fake();
    Cache::flush();

    // 1. When event_driven_enabled = false, updating SparePart does NOT queue RunProactiveMonitorJob
    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.event_driven_enabled', false);

    $part->update(['notes' => 'Saved while event_driven disabled']);
    Queue::assertNotPushed(RunProactiveMonitorJob::class);

    // 2. When enabled = true & event_driven_enabled = true, first save queues 1 job; repeat save is throttled
    config()->set('ai_proactive.event_driven_enabled', true);
    config()->set('ai_proactive.event_throttle_seconds', 120);
    Cache::flush();

    $part->update(['notes' => 'Saved with event_driven enabled #1']);
    $part->update(['notes' => 'Saved with event_driven enabled #2']);

    Queue::assertPushed(RunProactiveMonitorJob::class, 1);
    Queue::assertPushed(RunProactiveMonitorJob::class, static function (RunProactiveMonitorJob $job): bool {
        return $job->monitorKey === 'low_spare_parts'
            && $job->triggerMode === AiProactiveRun::TRIGGER_EVENT
            && $job->sourceTable === 'spare_parts';
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// 6) Daily Report, Unsloth Fallback, Prepared-Only Email & CSV Export Safety
// ─────────────────────────────────────────────────────────────────────────────

it('generates deterministic daily report when Unsloth is offline, never sends emails, and neutralizes CSV formula cells', function () {
    paSeedMonitorFixtures();
    Mail::fake();

    config()->set('ai_proactive.enabled', true);
    config()->set('ai_proactive.daily_report_enabled', true);
    config()->set('ai_proactive.daily_report_email_enabled', false);
    config()->set('ai_proactive.unsloth_narrative_enabled', true);
    // Simulate offline Unsloth Studio without hitting live LAN endpoint
    config()->set('services.unsloth.url', 'http://127.0.0.1:59999');
    config()->set('services.unsloth.api_url', 'http://127.0.0.1:59999/v1');

    $mockHandler = new MockHandler([
        new ConnectException('Unsloth Studio offline', new GuzzleRequest('POST', 'http://127.0.0.1:59999/v1/chat/completions')),
        new ConnectException('Unsloth Studio offline', new GuzzleRequest('POST', 'http://127.0.0.1:59999/v1/chat/completions')),
    ]);
    $guzzle = new GuzzleClient(['handler' => HandlerStack::create($mockHandler)]);
    app()->instance(UnslothClient::class, new UnslothClient($guzzle, 'http://127.0.0.1:59999', 'http://127.0.0.1:59999/v1'));

    $admin = paCreateUser('ReportAdmin', Role::allPermissionKeys(), isSuperAdmin: true);
    Sanctum::actingAs($admin);

    /** @var AiProactiveReportService $reportService */
    $reportService = app(AiProactiveReportService::class);
    $report = $reportService->generateDailySummary($admin, now()->toDateString());

    Mail::assertNothingSent();

    expect($report->generated_via)->toBe(AiProactiveReport::GENERATED_DETERMINISTIC)
        ->and($report->email_status)->toBe(AiProactiveReport::EMAIL_DISABLED)
        ->and($report->email_payload_preview)->toBeArray()
        ->and($report->email_payload_preview['delivery_enabled'] ?? null)->toBeFalse()
        ->and($report->email_payload_preview['mode'] ?? null)->toBe('prepared_only');

    // Prepared-only mode when email flag is true without sending actual mail
    config()->set('ai_proactive.daily_report_email_enabled', true);
    config()->set('ai_proactive.mail.recipients', []);
    $reportPrepared = $reportService->generateDailySummary($admin, now()->toDateString(), force: true);

    Mail::assertNothingSent();
    expect($reportPrepared->email_status)->toBe(AiProactiveReport::EMAIL_PREPARED)
        ->and($reportPrepared->email_payload_preview['delivery_enabled'] ?? null)->toBeTrue()
        ->and($reportPrepared->email_payload_preview['mode'] ?? null)->toBe('prepared_only')
        ->and($reportPrepared->email_payload_preview['recipient_count'] ?? null)->toBe(0);

    // Export JSON, Markdown, and CSV endpoints
    $jsonResp = $this->get("/api/ai/proactive/reports/{$reportPrepared->id}/export?format=json")->assertStatus(200);
    expect($jsonResp->headers->get('Content-Type'))->toContain('application/json');

    $mdResp = $this->get("/api/ai/proactive/reports/{$reportPrepared->id}/export?format=markdown")->assertStatus(200);
    expect($mdResp->headers->get('Content-Type'))->toContain('text/markdown')
        ->and((string) $mdResp->getContent())->toContain('Jupiter ERP Daily Digest');

    // Verify CSV formula neutralization for =, +, -, @ prefixes
    $sections = $reportPrepared->sections;
    $sections['spare_parts']['metrics']['formula_eq'] = '=CMD|"/C calc"!A0';
    $sections['spare_parts']['metrics']['formula_plus'] = '+1+1';
    $sections['spare_parts']['metrics']['formula_minus'] = '-2+3';
    $sections['spare_parts']['metrics']['formula_at'] = '@SUM(1,1)';
    $reportPrepared->update(['sections' => $sections]);

    $csvResp = $this->get("/api/ai/proactive/reports/{$reportPrepared->id}/export?format=csv")->assertStatus(200);
    $csvContent = (string) $csvResp->getContent();
    expect($csvResp->headers->get('Content-Type'))->toContain('text/csv')
        ->and($csvContent)->toContain('report_date,section,metric,value')
        ->and($csvContent)->toContain("'=CMD")
        ->and($csvContent)->toContain("'+1+1")
        ->and($csvContent)->toContain("'-2+3")
        ->and($csvContent)->toContain("'@SUM(1,1)");
});

// ─────────────────────────────────────────────────────────────────────────────
// 7) Proposal Handoff Into Stage 4A–4C
// ─────────────────────────────────────────────────────────────────────────────

it('bridges proactive alerts into Stage 4A-4C safely without auto-confirming, auto-executing, or unlocking non-pilot modules', function () {
    $fixtures = paSeedMonitorFixtures();
    config()->set('ai_proactive.enabled', true);

    /** @var AiProactiveMonitorService $monitorService */
    $monitorService = app(AiProactiveMonitorService::class);
    $monitorService->run('all', AiProactiveRun::TRIGGER_SCHEDULED);

    $spAlert = AiProactiveAlert::where('module_key', 'spare_parts')->firstOrFail();
    $invAlert = AiProactiveAlert::where('module_key', 'inventory')->firstOrFail();
    $invoiceAlert = AiProactiveAlert::where('entity_type', 'supplier_invoice')->firstOrFail();

    $proposeOnlyUser = paCreateUser('ProactiveProposeOnly', [
        'ai_prompt.view',
        'ai.proactive.view',
        'ai.mutations.propose',
        'spare_parts.view',
        'spare_parts.stock_in',
        'inventory.view',
        'inventory.edit',
    ]);

    $confirmCapableUser = paCreateUser('ProactiveStage4AConfirmer', [
        'ai_prompt.view',
        'ai.proactive.view',
        'ai.mutations.propose',
        'ai.mutations.execute',
        'inventory.view',
        'inventory.edit',
        'charges.view',
        'charges.edit',
        'supplier_invoices.view',
        'supplier_invoices.settlement',
    ]);

    Sanctum::actingAs($proposeOnlyUser);

    // 1. ai_mutations.enabled = false -> 403 mutations_disabled
    config()->set('ai_mutations.enabled', false);
    $this->postJson("/api/ai/proactive/alerts/{$spAlert->id}/prepare-proposal")
        ->assertStatus(403)
        ->assertJson([
            'success' => false,
            'ok' => false,
            'code' => 'mutations_disabled',
        ]);

    // 2. ai_mutations.enabled = true + valid opt-in permissions -> spare_parts stages awaiting_confirmation WITHOUT executing
    config()->set('ai_mutations.enabled', true);
    $movementsBefore = SparePartMovement::count();
    $stockBefore = (float) $fixtures['sparePart']->fresh()->current_stock;

    $spPrepareResp = $this->postJson("/api/ai/proactive/alerts/{$spAlert->id}/prepare-proposal", [
        'quantity' => 15,
        'reason' => 'Replenish from proactive alert',
    ])->assertStatus(201);

    expect($spPrepareResp->json('ok'))->toBeTrue()
        ->and($spPrepareResp->json('proposal.module_key'))->toBe('spare_parts')
        ->and($spPrepareResp->json('proposal.action_name'))->toBe('stock_in')
        ->and($spPrepareResp->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION)
        ->and($spPrepareResp->json('proposal.executable'))->toBeTrue()
        ->and($spPrepareResp->json('snackbar.show'))->toBeTrue()
        ->and(SparePartMovement::count())->toBe($movementsBefore)
        ->and((float) $fixtures['sparePart']->fresh()->current_stock)->toBe($stockBefore);

    // 3. Inventory alert stages non-executable Stage 4A draft; confirm without execute permission returns 403
    $invPrepareResp = $this->postJson("/api/ai/proactive/alerts/{$invAlert->id}/prepare-proposal")
        ->assertStatus(201);

    $invUuid = (string) $invPrepareResp->json('proposal.uuid');
    $invHash = (string) $invPrepareResp->json('proposal.proposal_hash');

    expect($invPrepareResp->json('proposal.module_key'))->toBe('inventory')
        ->and($invPrepareResp->json('proposal.executable'))->toBeFalse()
        ->and($invPrepareResp->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    $this->postJson("/api/ai/mutations/proposals/{$invUuid}/confirm", [
        'proposal_hash' => $invHash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Attempting confirm without execute permission',
    ])->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'code' => 'missing_permissions',
            'executable' => false,
            'executed' => false,
        ]);

    // 4. Even with ai.mutations.execute, non-pilot Stage 4A drafts (inventory & charges) NEVER execute (403 execution_blocked_stage_4a)
    Sanctum::actingAs($confirmCapableUser);
    $invPrepare2 = $this->postJson("/api/ai/proactive/alerts/{$invAlert->id}/prepare-proposal")
        ->assertStatus(201);
    $invUuid2 = (string) $invPrepare2->json('proposal.uuid');
    $invHash2 = (string) $invPrepare2->json('proposal.proposal_hash');

    $this->postJson("/api/ai/mutations/proposals/{$invUuid2}/confirm", [
        'proposal_hash' => $invHash2,
        'acknowledged' => true,
        'acknowledgment_text' => 'Reviewed non-executable inventory reconciliation draft',
    ])->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'executable' => false,
            'executed' => false,
        ]);

    $this->postJson("/api/ai/mutations/proposals/{$invUuid2}/execute", [
        'proposal_hash' => $invHash2,
    ])->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'code' => 'execution_blocked_stage_4a',
            'executable' => false,
            'executed' => false,
        ]);

    // Charges recommendation from overdue invoice also stages non-executable Stage 4A draft
    $chargesPrepare = $this->postJson("/api/ai/proactive/alerts/{$invoiceAlert->id}/prepare-proposal")
        ->assertStatus(201);
    $chargesUuid = (string) $chargesPrepare->json('proposal.uuid');
    $chargesHash = (string) $chargesPrepare->json('proposal.proposal_hash');

    expect($chargesPrepare->json('proposal.module_key'))->toBe('charges')
        ->and($chargesPrepare->json('proposal.executable'))->toBeFalse()
        ->and($chargesPrepare->json('proposal.status'))->toBe(AiMutationProposal::STATUS_AWAITING_CONFIRMATION);

    $this->postJson("/api/ai/mutations/proposals/{$chargesUuid}/confirm", [
        'proposal_hash' => $chargesHash,
        'acknowledged' => true,
        'acknowledgment_text' => 'Reviewed non-executable settlement/charges draft',
    ])->assertStatus(200)
        ->assertJson([
            'ok' => true,
            'executable' => false,
            'executed' => false,
        ]);

    $this->postJson("/api/ai/mutations/proposals/{$chargesUuid}/execute", [
        'proposal_hash' => $chargesHash,
    ])->assertStatus(403)
        ->assertJson([
            'ok' => false,
            'code' => 'execution_blocked_stage_4a',
            'executable' => false,
            'executed' => false,
        ]);

    // 5. Exact 1 GET route under api/ai/mutations/audit remains unchanged (Stage 4A parity)
    $auditRoutes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(static fn ($r) => str_starts_with($r->uri(), 'api/ai/mutations/audit'))
        ->values();

    expect($auditRoutes)->toHaveCount(1)
        ->and($auditRoutes->first()->methods())->toContain('GET')
        ->and($auditRoutes->first()->methods())->not->toContain('PUT', 'PATCH', 'DELETE', 'POST');
});
