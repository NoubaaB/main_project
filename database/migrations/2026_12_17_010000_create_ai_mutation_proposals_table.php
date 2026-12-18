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
        Schema::create('ai_mutation_proposals', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('user_id');
            $table->string('actor_role', 100)->nullable();
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('ai_message_id')->nullable();
            $table->char('agent_run_id', 36)->nullable();
            $table->string('module_key', 80);
            $table->string('action_name', 80);
            $table->string('operation_type', 32);
            $table->string('domain_service', 160);
            $table->string('risk_level', 16)->default('medium');
            $table->boolean('is_bulk')->default(false);
            $table->string('atomicity_mode', 24)->default('all_or_nothing');
            $table->string('duplicate_policy', 16)->default('reject');
            $table->string('status', 32)->default('draft');
            $table->boolean('executable')->default(false);
            $table->unsignedInteger('target_count')->default(0);
            $table->json('target_identifiers')->nullable();
            $table->json('target_versions')->nullable();
            $table->json('normalized_payload');
            $table->json('preview_summary')->nullable();
            $table->char('proposal_hash', 64);
            $table->json('required_permissions');
            $table->boolean('requires_challenge')->default(false);
            $table->string('challenge_phrase', 64)->nullable();
            $table->char('challenge_phrase_hash', 64)->nullable();
            $table->string('acknowledgment_text', 255)->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamp('validated_at')->nullable();
            $table->timestamp('previewed_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at'], 'ai_mut_prop_user_status_idx');
            $table->index('proposal_hash', 'ai_mut_prop_hash_idx');
            $table->index('expires_at', 'ai_mut_prop_expires_idx');
            $table->index('agent_run_id', 'ai_mut_prop_run_idx');
            $table->unique(['user_id', 'idempotency_key'], 'ai_mut_prop_user_idem_uq');

            $table->foreign('user_id', 'ai_mut_prop_user_id_fk')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
            $table->foreign('conversation_id', 'ai_mut_prop_conversation_id_fk')
                ->references('id')
                ->on('ai_conversations')
                ->nullOnDelete();
            $table->foreign('ai_message_id', 'ai_mut_prop_ai_message_id_fk')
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
        Schema::dropIfExists('ai_mutation_proposals');
    }
};
