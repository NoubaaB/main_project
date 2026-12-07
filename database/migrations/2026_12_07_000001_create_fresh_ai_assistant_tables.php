<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            // Idempotent drop of new AI tables and legacy AI tables
            Schema::dropIfExists('ai_trigger_logs');
            Schema::dropIfExists('ai_triggers');
            Schema::dropIfExists('ai_messages');
            Schema::dropIfExists('ai_conversations');
            Schema::dropIfExists('ai_query_messages');
            Schema::dropIfExists('chat_messages');
            Schema::dropIfExists('chat_conversations');
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 255)->default('New Conversation');
            $table->string('model_id', 150)->nullable();
            $table->string('thinking_mode', 20)->default('medium');
            $table->timestamp('last_message_at')->nullable()->index();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['user_id', 'last_message_at'], 'ai_conversations_user_last_msg_idx');
            $table->index(['user_id', 'deleted_at'], 'ai_conversations_user_deleted_idx');
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('ai_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('reply_to_id')->nullable()->index();
            $table->string('role', 32); // user | assistant | system
            $table->longText('content');
            $table->longText('reasoning')->nullable();
            $table->integer('thinking_ms')->nullable();
            $table->string('model_id', 150)->nullable();
            $table->string('thinking_mode', 20)->nullable();
            $table->string('feedback', 20)->nullable(); // like | dislike | null
            $table->json('sql_queries')->nullable();
            $table->json('ui_components')->nullable();
            $table->json('action_payload')->nullable();
            $table->json('trigger_payload')->nullable();
            $table->json('excel_meta')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['conversation_id', 'created_at'], 'ai_messages_conv_created_idx');
            $table->index(['user_id', 'created_at'], 'ai_messages_user_created_idx');
        });

        Schema::create('ai_triggers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->text('natural_prompt')->nullable();
            $table->string('target_table', 100);
            $table->string('model_name', 100)->nullable();
            $table->string('metric_type', 32)->default('sum');
            $table->string('metric_column', 100)->default('*');
            $table->string('scope', 32)->default('daily');
            $table->string('date_column', 100)->nullable()->default('date');
            $table->string('operator', 16)->default('>=');
            $table->decimal('threshold', 18, 4);
            $table->json('filters')->nullable();
            $table->text('sql_preview')->nullable();
            $table->string('route_path', 255)->nullable();
            $table->string('permission_key', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('cooldown_minutes')->default(60);
            $table->decimal('last_value', 18, 4)->nullable();
            $table->timestamp('last_evaluated_at')->nullable();
            $table->timestamp('last_triggered_at')->nullable();
            $table->string('last_fired_period_key', 64)->nullable();
            $table->unsignedInteger('trigger_count')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'target_table'], 'ai_triggers_active_table_idx');
            $table->index(['user_id', 'is_active'], 'ai_triggers_user_active_idx');
        });

        Schema::create('ai_trigger_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_trigger_id')->constrained('ai_triggers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('measured_value', 18, 4);
            $table->decimal('threshold', 18, 4);
            $table->boolean('matched');
            $table->unsignedBigInteger('notification_id')->nullable()->index();
            $table->text('message');
            $table->timestamp('triggered_at');
            $table->timestamps();

            $table->index(['ai_trigger_id', 'triggered_at'], 'ai_trigger_logs_trigger_time_idx');
        });

        // Sync legacy default AI model values cleanly to LM Studio default
        $defaultModel = 'qwen/qwen4-35b-a3b';
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'default_ai_model')) {
            DB::table('users')
                ->where('default_ai_model', 'gemini-4-carbon')
                ->update(['default_ai_model' => $defaultModel]);
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `users` MODIFY COLUMN `default_ai_model` VARCHAR(100) NULL DEFAULT '{$defaultModel}'");
            }
        }
        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'default_ai_model')) {
            DB::table('roles')
                ->where('default_ai_model', 'gemini-4-carbon')
                ->update(['default_ai_model' => $defaultModel]);
            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `roles` MODIFY COLUMN `default_ai_model` VARCHAR(100) NULL DEFAULT '{$defaultModel}'");
            }
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();
        try {
            Schema::dropIfExists('ai_trigger_logs');
            Schema::dropIfExists('ai_triggers');
            Schema::dropIfExists('ai_messages');
            Schema::dropIfExists('ai_conversations');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
