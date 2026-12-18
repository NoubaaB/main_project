<?php

use App\Models\AiMutationProposal;
use App\Models\AiProactiveAlert;
use App\Models\AiProactiveAlertState;
use App\Models\AiProactiveReport;
use App\Models\AiProactiveRun;
use App\Models\Role;
use App\Models\User;
use App\Observers\ModelChangeObserver;
use App\Services\Ai\Agent\AiPermissionGuard;
use App\Services\Ai\AiCrudExecutorService;
use App\Services\Ai\ErpSchemaInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    ModelChangeObserver::resetMutes();
});

afterEach(function () {
    ModelChangeObserver::resetMutes();
});

/**
 * Helper to create a test user with a role for proactive migration tests.
 *
 * @param array<int, string> $permissions
 */
function paMigCreateUser(
    string $roleName = 'ProactiveMigUser',
    array $permissions = ['ai_prompt.view'],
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

it('verifies all four proactive tables, columns, indexes, foreign keys, and clean up/down rollback', function () {
    expect(Schema::hasTable('ai_proactive_runs'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_alerts'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_alert_states'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_reports'))->toBeTrue();

    $runsColumns = [
        'id', 'run_uuid', 'monitor_key', 'trigger_mode', 'triggered_by_user_id',
        'source_table', 'status', 'alerts_detected', 'alerts_created',
        'alerts_deduplicated', 'duration_ms', 'summary', 'error_message',
        'started_at', 'finished_at', 'created_at', 'updated_at',
    ];
    expect(Schema::hasColumns('ai_proactive_runs', $runsColumns))->toBeTrue();

    $alertsColumns = [
        'id', 'alert_uuid', 'run_id', 'monitor_key', 'category', 'severity',
        'required_permission', 'module_key', 'fingerprint', 'title', 'summary',
        'title_i18n_key', 'summary_i18n_key', 'i18n_params', 'entity_type',
        'entity_id', 'route_path', 'metrics', 'recommended_action', 'proposal_id',
        'status', 'occurrence_count', 'first_detected_at', 'last_detected_at',
        'cooldown_until', 'resolved_at', 'created_at', 'updated_at',
    ];
    expect(Schema::hasColumns('ai_proactive_alerts', $alertsColumns))->toBeTrue();

    $statesColumns = [
        'id', 'alert_id', 'user_id', 'read_at', 'dismissed_at',
        'snoozed_until', 'action_taken_at', 'action_note', 'created_at', 'updated_at',
    ];
    expect(Schema::hasColumns('ai_proactive_alert_states', $statesColumns))->toBeTrue();

    $reportsColumns = [
        'id', 'report_uuid', 'run_id', 'report_type', 'report_date',
        'period_start', 'period_end', 'generated_by_user_id', 'required_permissions',
        'title', 'summary_markdown', 'sections', 'metrics', 'email_status',
        'email_payload_preview', 'generated_via', 'created_at', 'updated_at',
    ];
    expect(Schema::hasColumns('ai_proactive_reports', $reportsColumns))->toBeTrue();

    $runsIndexes = collect(Schema::getIndexes('ai_proactive_runs'))->pluck('name')->all();
    expect($runsIndexes)->toContain(
        'ai_proactive_runs_uuid_uq',
        'ai_proactive_runs_monitor_idx',
        'ai_proactive_runs_status_idx'
    );

    $alertsIndexes = collect(Schema::getIndexes('ai_proactive_alerts'))->pluck('name')->all();
    expect($alertsIndexes)->toContain(
        'ai_proactive_alerts_uuid_uq',
        'ai_proactive_alerts_monitor_idx',
        'ai_proactive_alerts_category_idx',
        'ai_proactive_alerts_severity_idx',
        'ai_proactive_alerts_perm_idx',
        'ai_proactive_alerts_module_idx',
        'ai_proactive_alerts_fingerprint_idx',
        'ai_proactive_alerts_status_idx',
        'ai_proactive_alerts_cooldown_idx',
        'ai_proactive_alerts_fp_status_idx',
        'ai_proactive_alerts_entity_idx'
    );

    $statesIndexes = collect(Schema::getIndexes('ai_proactive_alert_states'))->pluck('name')->all();
    expect($statesIndexes)->toContain('ai_proactive_alert_states_alert_user_uq');

    $reportsIndexes = collect(Schema::getIndexes('ai_proactive_reports'))->pluck('name')->all();
    expect($reportsIndexes)->toContain(
        'ai_proactive_reports_uuid_uq',
        'ai_proactive_reports_type_idx',
        'ai_proactive_reports_date_idx',
        'ai_proactive_reports_type_date_uq'
    );

    $runsFks = collect(Schema::getForeignKeys('ai_proactive_runs'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($runsFks->keys()->all())->toContain('triggered_by_user_id')
        ->and($runsFks['triggered_by_user_id']['foreign_table'])->toBe('users')
        ->and($runsFks['triggered_by_user_id']['on_delete'])->toBe('set null');

    $alertsFks = collect(Schema::getForeignKeys('ai_proactive_alerts'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($alertsFks->keys()->all())->toContain('run_id', 'proposal_id')
        ->and($alertsFks['run_id']['foreign_table'])->toBe('ai_proactive_runs')
        ->and($alertsFks['run_id']['on_delete'])->toBe('set null')
        ->and($alertsFks['proposal_id']['foreign_table'])->toBe('ai_mutation_proposals')
        ->and($alertsFks['proposal_id']['on_delete'])->toBe('set null');

    $statesFks = collect(Schema::getForeignKeys('ai_proactive_alert_states'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($statesFks->keys()->all())->toContain('alert_id', 'user_id')
        ->and($statesFks['alert_id']['foreign_table'])->toBe('ai_proactive_alerts')
        ->and($statesFks['alert_id']['on_delete'])->toBe('cascade')
        ->and($statesFks['user_id']['foreign_table'])->toBe('users')
        ->and($statesFks['user_id']['on_delete'])->toBe('cascade');

    $reportsFks = collect(Schema::getForeignKeys('ai_proactive_reports'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');
    expect($reportsFks->keys()->all())->toContain('run_id', 'generated_by_user_id')
        ->and($reportsFks['run_id']['foreign_table'])->toBe('ai_proactive_runs')
        ->and($reportsFks['run_id']['on_delete'])->toBe('set null')
        ->and($reportsFks['generated_by_user_id']['foreign_table'])->toBe('users')
        ->and($reportsFks['generated_by_user_id']['on_delete'])->toBe('set null');

    // Verify reversible down() and up() inside the isolated test DB
    $runsMig = require base_path('database/migrations/2026_12_17_160000_create_ai_proactive_runs_table.php');
    $alertsMig = require base_path('database/migrations/2026_12_17_160001_create_ai_proactive_alerts_table.php');
    $statesMig = require base_path('database/migrations/2026_12_17_160002_create_ai_proactive_alert_states_table.php');
    $reportsMig = require base_path('database/migrations/2026_12_17_160003_create_ai_proactive_reports_table.php');

    $reportsMig->down();
    $statesMig->down();
    $alertsMig->down();
    $runsMig->down();

    expect(Schema::hasTable('ai_proactive_reports'))->toBeFalse()
        ->and(Schema::hasTable('ai_proactive_alert_states'))->toBeFalse()
        ->and(Schema::hasTable('ai_proactive_alerts'))->toBeFalse()
        ->and(Schema::hasTable('ai_proactive_runs'))->toBeFalse();

    $runsMig->up();
    $alertsMig->up();
    $statesMig->up();
    $reportsMig->up();

    expect(Schema::hasTable('ai_proactive_runs'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_alerts'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_alert_states'))->toBeTrue()
        ->and(Schema::hasTable('ai_proactive_reports'))->toBeTrue()
        ->and(Schema::hasColumns('ai_proactive_runs', $runsColumns))->toBeTrue()
        ->and(Schema::hasColumns('ai_proactive_alerts', $alertsColumns))->toBeTrue()
        ->and(Schema::hasColumns('ai_proactive_alert_states', $statesColumns))->toBeTrue()
        ->and(Schema::hasColumns('ai_proactive_reports', $reportsColumns))->toBeTrue();
});

it('excludes all four ai_proactive_* tables from ErpSchemaInspector, AiCrudExecutorService, and AiPermissionGuard', function () {
    $proactiveTables = [
        'ai_proactive_runs',
        'ai_proactive_alerts',
        'ai_proactive_alert_states',
        'ai_proactive_reports',
    ];

    /** @var ErpSchemaInspector $inspector */
    $inspector = app(ErpSchemaInspector::class);
    $systemBlocked = (new ReflectionClass(ErpSchemaInspector::class))->getConstant('SYSTEM_BLOCKED_TABLES');
    $forbiddenTables = (new ReflectionClass(AiCrudExecutorService::class))->getConstant('FORBIDDEN_TABLES');
    /** @var AiPermissionGuard $aiPermGuard */
    $aiPermGuard = app(AiPermissionGuard::class);
    $superAdmin = paMigCreateUser('SuperProactiveBlocker', ['ai_prompt.view'], isSuperAdmin: true);

    expect($systemBlocked)->toBeArray()->toContain(...$proactiveTables)
        ->and($forbiddenTables)->toBeArray()->toContain(...$proactiveTables);

    foreach ($proactiveTables as $table) {
        expect($inspector->isBlockedTable($table))->toBeTrue()
            ->and($aiPermGuard->canQueryTable($superAdmin, $table))->toBeFalse();
    }
});

it('enforces cascade deletes for ai_proactive_alert_states and nullOnDelete for proposal_id, run_id, and user references', function () {
    Schema::enableForeignKeyConstraints();

    $userA = paMigCreateUser('CascadeUserA', ['ai_prompt.view', 'spare_parts.view']);
    $userB = paMigCreateUser('CascadeUserB', ['ai_prompt.view', 'spare_parts.view']);

    $runA = AiProactiveRun::create([
        'run_uuid' => (string) Str::uuid(),
        'monitor_key' => 'low_spare_parts',
        'trigger_mode' => AiProactiveRun::TRIGGER_MANUAL,
        'triggered_by_user_id' => $userA->id,
        'status' => AiProactiveRun::STATUS_COMPLETED,
    ]);

    $runB = AiProactiveRun::create([
        'run_uuid' => (string) Str::uuid(),
        'monitor_key' => 'low_spare_parts',
        'trigger_mode' => AiProactiveRun::TRIGGER_MANUAL,
        'triggered_by_user_id' => $userB->id,
        'status' => AiProactiveRun::STATUS_COMPLETED,
    ]);

    $proposal = AiMutationProposal::create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $userB->id,
        'module_key' => 'spare_parts',
        'action_name' => 'stock_in',
        'operation_type' => 'create',
        'domain_service' => 'App\\Services\\SpareParts\\SparePartsDomainService',
        'status' => AiMutationProposal::STATUS_DRAFT,
        'executable' => false,
        'target_count' => 1,
        'target_identifiers' => [['table' => 'spare_parts', 'id' => 1]],
        'normalized_payload' => ['spare_part_id' => 1, 'quantity' => 5],
        'proposal_hash' => hash('sha256', (string) Str::uuid()),
        'required_permissions' => ['spare_parts.stock_in'],
    ]);

    $alert = AiProactiveAlert::create([
        'alert_uuid' => (string) Str::uuid(),
        'run_id' => $runA->id,
        'monitor_key' => 'low_spare_parts',
        'category' => AiProactiveAlert::CATEGORY_LOW_SPARE_PARTS,
        'severity' => 'warning',
        'required_permission' => 'spare_parts.view',
        'module_key' => 'spare_parts',
        'fingerprint' => hash('sha256', 'low_spare_parts:spare_part:999'),
        'title' => 'Low part test',
        'summary' => 'Low part test summary',
        'entity_type' => 'spare_part',
        'entity_id' => 999,
        'proposal_id' => $proposal->id,
        'status' => AiProactiveAlert::STATUS_ACTIVE,
        'occurrence_count' => 1,
    ]);

    $stateA = AiProactiveAlertState::create([
        'alert_id' => $alert->id,
        'user_id' => $userA->id,
        'read_at' => now(),
    ]);

    $stateB = AiProactiveAlertState::create([
        'alert_id' => $alert->id,
        'user_id' => $userB->id,
        'read_at' => now(),
    ]);

    $report = AiProactiveReport::create([
        'report_uuid' => (string) Str::uuid(),
        'run_id' => $runA->id,
        'report_type' => AiProactiveReport::TYPE_DAILY_SUMMARY,
        'report_date' => now()->toDateString(),
        'generated_by_user_id' => $userA->id,
        'title' => 'Daily Report Cascade Test',
        'summary_markdown' => '# Test',
        'sections' => [],
        'metrics' => [],
    ]);

    // 1. Deleting proposal sets alert.proposal_id to null
    $proposal->delete();
    expect($alert->fresh())->not->toBeNull()
        ->and($alert->fresh()->proposal_id)->toBeNull();

    // 2. Deleting run sets alert.run_id and report.run_id to null
    $runA->delete();
    expect($alert->fresh()->run_id)->toBeNull()
        ->and($report->fresh()->run_id)->toBeNull();

    // 3. Force-deleting userA cascades userA's alert_state, leaves userB's state, and sets report.generated_by_user_id to null
    $userA->forceDelete();
    expect(AiProactiveAlertState::find($stateA->id))->toBeNull()
        ->and(AiProactiveAlertState::find($stateB->id))->not->toBeNull()
        ->and($report->fresh()->generated_by_user_id)->toBeNull();

    // 4. Deleting alert cascades remaining alert_states (stateB)
    $alert->delete();
    expect(AiProactiveAlertState::find($stateB->id))->toBeNull();

    // 5. Force-deleting userB sets runB.triggered_by_user_id to null
    $userB->forceDelete();
    expect($runB->fresh())->not->toBeNull()
        ->and($runB->fresh()->triggered_by_user_id)->toBeNull();
});
