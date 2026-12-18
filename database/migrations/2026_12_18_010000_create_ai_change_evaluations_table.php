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
        Schema::create('ai_change_evaluations', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('evaluation_uuid');
            $table->string('batch_key', 128);
            $table->string('correlation_id', 64)->nullable();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('module', 64);
            $table->string('table_name', 80);
            $table->string('operation', 32);
            $table->unsignedInteger('record_count')->default(1);
            $table->string('deterministic_decision', 32);
            $table->boolean('ai_invoked')->default(false);
            $table->string('ai_model', 120)->nullable();
            $table->json('ai_verdict')->nullable();
            $table->string('ai_error', 500)->nullable();
            $table->string('final_decision', 32);
            $table->string('severity', 16)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->json('sanitized_payload')->nullable();
            $table->foreignId('ai_proactive_alert_id')->nullable()->constrained('ai_proactive_alerts')->nullOnDelete();
            $table->timestamp('evaluated_at')->nullable();
            $table->timestamps();

            $table->unique('evaluation_uuid', 'ai_change_eval_uuid_uq');
            $table->index('batch_key', 'ai_change_eval_batch_idx');
            $table->index('correlation_id', 'ai_change_eval_corr_idx');
            $table->index('module', 'ai_change_eval_module_idx');
            $table->index('table_name', 'ai_change_eval_table_idx');
            $table->index('evaluated_at', 'ai_change_eval_at_idx');
            $table->index(['table_name', 'operation', 'evaluated_at'], 'ai_change_eval_tbl_op_at_idx');
            $table->index(['module', 'final_decision', 'evaluated_at'], 'ai_change_eval_mod_dec_at_idx');
            $table->index(['final_decision', 'evaluated_at'], 'ai_change_eval_dec_at_idx');
            $table->index(['actor_user_id', 'evaluated_at'], 'ai_change_eval_actor_at_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_change_evaluations');
    }
};
