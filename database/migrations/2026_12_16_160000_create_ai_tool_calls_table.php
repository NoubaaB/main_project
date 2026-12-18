<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ai_tool_calls', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('agent_run_id');
            $table->string('tool_call_id', 100)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->char('call_signature', 64)->nullable();
            // Nullable only to permit deliberate anonymization while retaining historical audit logs.
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('actor_role', 100)->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('ai_message_id')->nullable();
            $table->string('tool_name', 100);
            $table->unsignedTinyInteger('round_number')->default(1);
            $table->string('status', 32)->default('pending');
            $table->boolean('permission_granted')->default(false);
            $table->json('required_permissions')->nullable();
            $table->json('arguments')->nullable();
            $table->json('result_summary')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('model_id', 150)->nullable();
            $table->boolean('incognito')->default(false);
            $table->timestamps();

            // Non-overlapping indexes declared before foreign keys so InnoDB reuses leftmost prefixes.
            $table->unique(['agent_run_id', 'tool_call_id'], 'ai_tool_calls_run_call_unique');
            $table->unique(['agent_run_id', 'idempotency_key'], 'ai_tool_calls_run_idempotency_unique');
            $table->index(['agent_run_id', 'call_signature'], 'ai_tool_calls_run_signature_idx');
            $table->index(['user_id', 'created_at'], 'ai_tool_calls_user_created_idx');
            $table->index(['conversation_id', 'created_at'], 'ai_tool_calls_conv_created_idx');
            $table->index('ai_message_id', 'ai_tool_calls_message_idx');
            $table->index(['tool_name', 'status', 'created_at'], 'ai_tool_calls_tool_status_created_idx');
            $table->index(['status', 'created_at'], 'ai_tool_calls_status_created_idx');

            $table->foreign('user_id', 'ai_tool_calls_user_id_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('conversation_id', 'ai_tool_calls_conversation_id_fk')
                ->references('id')
                ->on('ai_conversations')
                ->nullOnDelete();
            $table->foreign('ai_message_id', 'ai_tool_calls_ai_message_id_fk')
                ->references('id')
                ->on('ai_messages')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_tool_calls');
    }
};
