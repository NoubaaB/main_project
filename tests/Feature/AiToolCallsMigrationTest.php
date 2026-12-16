<?php

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Create a user with an attached role, conversation, and message for audit-log tests.
 *
 * @return array{user: User, role: Role, conversation: AiConversation, message: AiMessage}
 */
function createAuditContext(): array
{
    $role = Role::create([
        'name' => 'Audit Role ' . Str::random(8),
        'is_super_admin' => false,
        'permissions' => ['view_charge'],
    ]);

    $user = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);

    $conversation = AiConversation::create([
        'user_id' => $user->id,
        'title' => 'Tool Call Audit Thread',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'medium',
    ]);

    $message = AiMessage::create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'role' => 'assistant',
        'content' => 'Running requested ERP query...',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'medium',
    ]);

    return compact('user', 'role', 'conversation', 'message');
}

it('creates ai_tool_calls table with all expected columns, indexes, and foreign keys', function () {
    expect(Schema::hasTable('ai_tool_calls'))->toBeTrue();

    $expectedColumns = [
        'id',
        'agent_run_id',
        'tool_call_id',
        'idempotency_key',
        'call_signature',
        'user_id',
        'actor_role',
        'conversation_id',
        'ai_message_id',
        'tool_name',
        'round_number',
        'status',
        'permission_granted',
        'required_permissions',
        'arguments',
        'result_summary',
        'error_message',
        'row_count',
        'started_at',
        'finished_at',
        'duration_ms',
        'model_id',
        'incognito',
        'created_at',
        'updated_at',
    ];

    expect(Schema::hasColumns('ai_tool_calls', $expectedColumns))->toBeTrue();

    $indexNames = collect(Schema::getIndexes('ai_tool_calls'))->pluck('name')->all();
    expect($indexNames)->toContain(
        'ai_tool_calls_run_call_unique',
        'ai_tool_calls_run_idempotency_unique',
        'ai_tool_calls_run_signature_idx',
        'ai_tool_calls_user_created_idx',
        'ai_tool_calls_conv_created_idx',
        'ai_tool_calls_message_idx',
        'ai_tool_calls_tool_status_created_idx',
        'ai_tool_calls_status_created_idx',
    );

    $fksByColumn = collect(Schema::getForeignKeys('ai_tool_calls'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');

    expect($fksByColumn->keys()->all())->toContain('user_id', 'conversation_id', 'ai_message_id')
        ->and($fksByColumn['user_id']['foreign_table'])->toBe('users')
        ->and($fksByColumn['user_id']['foreign_columns'])->toBe(['id'])
        ->and($fksByColumn['user_id']['on_delete'])->toBe('restrict')
        ->and($fksByColumn['conversation_id']['foreign_table'])->toBe('ai_conversations')
        ->and($fksByColumn['conversation_id']['foreign_columns'])->toBe(['id'])
        ->and($fksByColumn['conversation_id']['on_delete'])->toBe('set null')
        ->and($fksByColumn['ai_message_id']['foreign_table'])->toBe('ai_messages')
        ->and($fksByColumn['ai_message_id']['foreign_columns'])->toBe(['id'])
        ->and($fksByColumn['ai_message_id']['on_delete'])->toBe('set null');
});

it('applies expected column defaults on insert', function () {
    $ctx = createAuditContext();
    $runId = (string) Str::uuid();

    $id = DB::table('ai_tool_calls')->insertGetId([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_defaults_1',
        'user_id' => $ctx['user']->id,
        'conversation_id' => $ctx['conversation']->id,
        'ai_message_id' => $ctx['message']->id,
        'tool_name' => 'erp_query',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $row = DB::table('ai_tool_calls')->find($id);

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe('pending')
        ->and((bool) $row->permission_granted)->toBeFalse()
        ->and((int) $row->round_number)->toBe(1)
        ->and((bool) $row->incognito)->toBeFalse()
        ->and($row->started_at)->toBeNull()
        ->and($row->finished_at)->toBeNull()
        ->and($row->duration_ms)->toBeNull();
});

it('supports full lifecycle transition from pending to running to success', function () {
    $ctx = createAuditContext();
    $runId = (string) Str::uuid();
    $createdAt = now();

    $id = DB::table('ai_tool_calls')->insertGetId([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_lifecycle_1',
        'call_signature' => hash('sha256', 'erp_query:{"table":"charges"}'),
        'user_id' => $ctx['user']->id,
        'actor_role' => $ctx['role']->name,
        'conversation_id' => $ctx['conversation']->id,
        'ai_message_id' => $ctx['message']->id,
        'tool_name' => 'erp_query',
        'round_number' => 1,
        'permission_granted' => true,
        'required_permissions' => json_encode(['view_charge']),
        'arguments' => json_encode(['table' => 'charges']),
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);

    $pending = DB::table('ai_tool_calls')->find($id);
    expect($pending->status)->toBe('pending')
        ->and($pending->started_at)->toBeNull()
        ->and($pending->finished_at)->toBeNull()
        ->and($pending->duration_ms)->toBeNull();

    $startedAt = now();
    DB::table('ai_tool_calls')->where('id', $id)->update([
        'status' => 'running',
        'started_at' => $startedAt,
        'updated_at' => $startedAt,
    ]);

    $running = DB::table('ai_tool_calls')->find($id);
    expect($running->status)->toBe('running')
        ->and($running->started_at)->not->toBeNull()
        ->and($running->finished_at)->toBeNull();

    $finishedAt = now()->addMilliseconds(145);
    DB::table('ai_tool_calls')->where('id', $id)->update([
        'status' => 'success',
        'result_summary' => json_encode(['summary' => 'Fetched 12 charges']),
        'row_count' => 12,
        'finished_at' => $finishedAt,
        'duration_ms' => 145,
        'updated_at' => $finishedAt,
    ]);

    $success = DB::table('ai_tool_calls')->find($id);
    expect($success->status)->toBe('success')
        ->and($success->started_at)->not->toBeNull()
        ->and($success->finished_at)->not->toBeNull()
        ->and((int) $success->duration_ms)->toBe(145)
        ->and((int) $success->row_count)->toBe(12);
});

it('correlates parallel tool calls under one agent_run_id and supports incognito runs', function () {
    $ctx = createAuditContext();
    $parallelRunId = (string) Str::uuid();
    $now = now();

    DB::table('ai_tool_calls')->insert([
        [
            'agent_run_id' => $parallelRunId,
            'tool_call_id' => 'call_parallel_a',
            'user_id' => $ctx['user']->id,
            'conversation_id' => $ctx['conversation']->id,
            'ai_message_id' => $ctx['message']->id,
            'tool_name' => 'erp_query',
            'round_number' => 1,
            'status' => 'success',
            'incognito' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ],
        [
            'agent_run_id' => $parallelRunId,
            'tool_call_id' => 'call_parallel_b',
            'user_id' => $ctx['user']->id,
            'conversation_id' => $ctx['conversation']->id,
            'ai_message_id' => $ctx['message']->id,
            'tool_name' => 'erp_schema',
            'round_number' => 1,
            'status' => 'success',
            'incognito' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ],
    ]);

    $parallelCalls = DB::table('ai_tool_calls')
        ->where('agent_run_id', $parallelRunId)
        ->orderBy('tool_call_id')
        ->get();

    expect($parallelCalls)->toHaveCount(2)
        ->and($parallelCalls->pluck('tool_call_id')->all())->toBe(['call_parallel_a', 'call_parallel_b']);

    $incognitoRunId = (string) Str::uuid();
    $incognitoId = DB::table('ai_tool_calls')->insertGetId([
        'agent_run_id' => $incognitoRunId,
        'tool_call_id' => 'call_incognito_1',
        'user_id' => $ctx['user']->id,
        'conversation_id' => null,
        'ai_message_id' => null,
        'tool_name' => 'erp_query',
        'incognito' => true,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $incognitoRow = DB::table('ai_tool_calls')->find($incognitoId);
    expect($incognitoRow->conversation_id)->toBeNull()
        ->and($incognitoRow->ai_message_id)->toBeNull()
        ->and((bool) $incognitoRow->incognito)->toBeTrue();
});

it('enforces unique (agent_run_id, tool_call_id) while allowing duplicate_blocked with a distinct tool_call_id', function () {
    $ctx = createAuditContext();
    $runId = (string) Str::uuid();
    $signature = hash('sha256', 'identical_call_signature');
    $now = now();

    DB::table('ai_tool_calls')->insert([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_unique_1',
        'call_signature' => $signature,
        'user_id' => $ctx['user']->id,
        'tool_name' => 'erp_query',
        'status' => 'success',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(fn () => DB::table('ai_tool_calls')->insert([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_unique_1',
        'call_signature' => $signature,
        'user_id' => $ctx['user']->id,
        'tool_name' => 'erp_query',
        'status' => 'pending',
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);

    $blockedId = DB::table('ai_tool_calls')->insertGetId([
        'agent_run_id' => $runId,
        'tool_call_id' => 'call_unique_2',
        'call_signature' => $signature,
        'user_id' => $ctx['user']->id,
        'tool_name' => 'erp_query',
        'status' => 'duplicate_blocked',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $blockedRow = DB::table('ai_tool_calls')->find($blockedId);
    expect($blockedRow->status)->toBe('duplicate_blocked')
        ->and($blockedRow->call_signature)->toBe($signature);

    // Non-unique (agent_run_id, call_signature) index permits multiple auditable rows with same signature
    expect(DB::table('ai_tool_calls')
        ->where('agent_run_id', $runId)
        ->where('call_signature', $signature)
        ->count())->toBe(2);

    // Separate idempotency_key mechanism enforces uniqueness for internal calls without provider tool_call_id
    DB::table('ai_tool_calls')->insert([
        'agent_run_id' => $runId,
        'tool_call_id' => null,
        'idempotency_key' => 'internal_idem_1',
        'call_signature' => $signature,
        'user_id' => $ctx['user']->id,
        'tool_name' => 'erp_query',
        'status' => 'running',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    expect(fn () => DB::table('ai_tool_calls')->insert([
        'agent_run_id' => $runId,
        'tool_call_id' => null,
        'idempotency_key' => 'internal_idem_1',
        'call_signature' => $signature,
        'user_id' => $ctx['user']->id,
        'tool_name' => 'erp_query',
        'status' => 'pending',
        'created_at' => $now,
        'updated_at' => $now,
    ]))->toThrow(QueryException::class);
});

it('preserves audit history across user soft-delete, restrict hard-delete, explicit anonymization, and conversation/message hard-delete', function () {
    $ctx = createAuditContext();
    $now = now();

    $callId = DB::table('ai_tool_calls')->insertGetId([
        'agent_run_id' => (string) Str::uuid(),
        'tool_call_id' => 'call_audit_1',
        'user_id' => $ctx['user']->id,
        'actor_role' => $ctx['role']->name,
        'conversation_id' => $ctx['conversation']->id,
        'ai_message_id' => $ctx['message']->id,
        'tool_name' => 'create_charge',
        'status' => 'success',
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    // Soft-deleting the user keeps the audit row and user_id intact.
    $ctx['user']->delete();
    $afterSoftDelete = DB::table('ai_tool_calls')->find($callId);
    expect($afterSoftDelete)->not->toBeNull()
        ->and((int) $afterSoftDelete->user_id)->toBe($ctx['user']->id);

    // Hard-deleting a referenced user must fail via ON DELETE RESTRICT.
    expect(fn () => $ctx['user']->forceDelete())->toThrow(QueryException::class);
    expect(DB::table('ai_tool_calls')->find($callId))->not->toBeNull();

    // Hard-deleting ai_messages sets ai_message_id to NULL while preserving the audit row.
    $ctx['message']->forceDelete();
    $afterMsgDelete = DB::table('ai_tool_calls')->find($callId);
    expect($afterMsgDelete)->not->toBeNull()
        ->and($afterMsgDelete->ai_message_id)->toBeNull()
        ->and((int) $afterMsgDelete->conversation_id)->toBe($ctx['conversation']->id);

    // Hard-deleting ai_conversations sets conversation_id to NULL while preserving the audit row.
    $ctx['conversation']->forceDelete();
    $afterConvDelete = DB::table('ai_tool_calls')->find($callId);
    expect($afterConvDelete)->not->toBeNull()
        ->and($afterConvDelete->conversation_id)->toBeNull();

    // Explicit anonymization clears user_id while retaining actor_role, tool_name, status, and timestamps,
    // which then permits hard-deleting the user row.
    DB::table('ai_tool_calls')->where('id', $callId)->update([
        'user_id' => null,
    ]);

    $ctx['user']->forceDelete();

    $anonymized = DB::table('ai_tool_calls')->find($callId);
    expect($anonymized)->not->toBeNull()
        ->and($anonymized->user_id)->toBeNull()
        ->and($anonymized->actor_role)->toBe($ctx['role']->name)
        ->and($anonymized->tool_name)->toBe('create_charge')
        ->and($anonymized->status)->toBe('success')
        ->and($anonymized->created_at)->not->toBeNull()
        ->and($anonymized->updated_at)->not->toBeNull();
});

it('rolls back and re-applies cleanly via down() and up()', function () {
    $migration = require database_path('migrations/2026_12_16_160000_create_ai_tool_calls_table.php');

    expect(Schema::hasTable('ai_tool_calls'))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable('ai_tool_calls'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('ai_tool_calls'))->toBeTrue()
        ->and(Schema::hasColumns('ai_tool_calls', [
            'id',
            'agent_run_id',
            'tool_call_id',
            'idempotency_key',
            'call_signature',
            'user_id',
            'actor_role',
            'conversation_id',
            'ai_message_id',
            'tool_name',
            'round_number',
            'status',
            'permission_granted',
            'required_permissions',
            'arguments',
            'result_summary',
            'error_message',
            'row_count',
            'started_at',
            'finished_at',
            'duration_ms',
            'model_id',
            'incognito',
            'created_at',
            'updated_at',
        ]))->toBeTrue();
});
