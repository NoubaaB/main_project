<?php

use App\Models\AiAttachment;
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

function createAttachmentMigrationContext(): array
{
    $role = Role::create([
        'name' => 'Attachment Role ' . Str::random(8),
        'is_super_admin' => false,
        'permissions' => ['ai_prompt.view'],
    ]);

    $user = User::factory()->create([
        'role_id' => $role->id,
        'is_active' => true,
    ]);

    $conversation = AiConversation::create([
        'user_id' => $user->id,
        'title' => 'Multimodal Attachment Thread',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'medium',
    ]);

    $message = AiMessage::create([
        'conversation_id' => $conversation->id,
        'user_id' => $user->id,
        'role' => 'user',
        'content' => 'Analyze attached file.',
        'model_id' => 'lmstudio-community/Qwen3.8-27B-GGUF',
        'thinking_mode' => 'medium',
    ]);

    return compact('user', 'role', 'conversation', 'message');
}

it('creates ai_attachments table with expected columns, indexes, and foreign keys', function () {
    expect(Schema::hasTable('ai_attachments'))->toBeTrue();

    $expectedColumns = [
        'id',
        'uuid',
        'user_id',
        'conversation_id',
        'ai_message_id',
        'kind',
        'original_name',
        'mime_type',
        'extension',
        'size_bytes',
        'sha256',
        'storage_disk',
        'storage_path',
        'width',
        'height',
        'page_count',
        'status',
        'parsed_summary',
        'extracted_text',
        'incognito',
        'expires_at',
        'deleted_at',
        'created_at',
        'updated_at',
    ];

    expect(Schema::hasColumns('ai_attachments', $expectedColumns))->toBeTrue();

    $indexNames = collect(Schema::getIndexes('ai_attachments'))->pluck('name')->all();
    expect($indexNames)->toContain(
        'ai_attachments_uuid_unique',
        'ai_attachments_user_created_idx',
        'ai_attachments_conv_created_idx',
        'ai_attachments_message_idx',
        'ai_attachments_user_kind_status_idx',
        'ai_attachments_expires_idx',
    );

    $fksByColumn = collect(Schema::getForeignKeys('ai_attachments'))
        ->keyBy(fn (array $fk) => $fk['columns'][0] ?? '');

    expect($fksByColumn->keys()->all())->toContain('user_id', 'conversation_id', 'ai_message_id')
        ->and($fksByColumn['user_id']['foreign_table'])->toBe('users')
        ->and($fksByColumn['user_id']['on_delete'])->toBe('cascade')
        ->and($fksByColumn['conversation_id']['foreign_table'])->toBe('ai_conversations')
        ->and($fksByColumn['conversation_id']['on_delete'])->toBe('set null')
        ->and($fksByColumn['ai_message_id']['foreign_table'])->toBe('ai_messages')
        ->and($fksByColumn['ai_message_id']['on_delete'])->toBe('set null');
});

it('enforces unique uuid and cascades/nullifies foreign keys cleanly', function () {
    $ctx = createAttachmentMigrationContext();
    $uuid = (string) Str::uuid();

    $attachment = AiAttachment::create([
        'uuid' => $uuid,
        'user_id' => $ctx['user']->id,
        'conversation_id' => $ctx['conversation']->id,
        'ai_message_id' => $ctx['message']->id,
        'kind' => AiAttachment::KIND_SPREADSHEET,
        'original_name' => 'reconcile.xlsx',
        'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'extension' => 'xlsx',
        'size_bytes' => 2048,
        'sha256' => hash('sha256', 'sample-bytes'),
        'storage_path' => "ai_attachments/{$ctx['user']->id}/{$uuid}.xlsx",
        'parsed_summary' => ['sheets' => [['name' => 'Sheet1', 'row_count' => 10]]],
    ]);

    expect($attachment->storage_disk)->toBe('local')
        ->and($attachment->status)->toBe('ready')
        ->and($attachment->incognito)->toBeFalse();

    expect(fn () => AiAttachment::create([
        'uuid' => $uuid,
        'user_id' => $ctx['user']->id,
        'kind' => AiAttachment::KIND_IMAGE,
        'original_name' => 'dup.png',
        'mime_type' => 'image/png',
        'extension' => 'png',
        'size_bytes' => 100,
        'sha256' => hash('sha256', 'dup'),
        'storage_path' => 'dup.png',
    ]))->toThrow(QueryException::class);

    $ctx['message']->forceDelete();
    expect(DB::table('ai_attachments')->find($attachment->id)->ai_message_id)->toBeNull();

    $ctx['conversation']->forceDelete();
    expect(DB::table('ai_attachments')->find($attachment->id)->conversation_id)->toBeNull();

    $ctx['user']->forceDelete();
    expect(DB::table('ai_attachments')->find($attachment->id))->toBeNull();
});

it('rolls back and re-applies cleanly via down() and up()', function () {
    $migration = require database_path('migrations/2026_12_16_200000_create_ai_attachments_table.php');

    expect(Schema::hasTable('ai_attachments'))->toBeTrue();

    $migration->down();
    expect(Schema::hasTable('ai_attachments'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('ai_attachments'))->toBeTrue()
        ->and(Schema::hasColumns('ai_attachments', ['id', 'uuid', 'user_id', 'kind', 'parsed_summary', 'extracted_text']))->toBeTrue();
});
