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
        Schema::create('ai_mutation_audit_logs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->string('audit_ref', 40)->unique();
            $table->unsignedBigInteger('proposal_id')->nullable();
            $table->char('proposal_uuid', 36)->nullable();
            $table->char('proposal_hash', 64)->nullable();
            $table->char('agent_run_id', 36)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->string('event_type', 60);
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_name', 120)->nullable();
            $table->string('actor_role', 100)->nullable();
            $table->char('permission_fingerprint', 64)->nullable();
            $table->json('permissions_checked')->nullable();
            $table->boolean('permission_granted')->default(false);
            $table->string('module_key', 80)->nullable();
            $table->string('action_name', 80)->nullable();
            $table->string('domain_service', 160)->nullable();
            $table->string('target_type', 120)->nullable();
            $table->string('target_id', 80)->nullable();
            $table->unsignedInteger('target_count')->default(0);
            $table->json('before_snapshot')->nullable();
            $table->json('after_snapshot')->nullable();
            $table->string('result_status', 40)->default('ok');
            $table->json('result_summary')->nullable();
            $table->text('error_message')->nullable();
            $table->string('client_ip', 45)->nullable();
            $table->char('user_agent_hash', 64)->nullable();
            $table->timestamp('retention_until')->useCurrent();
            $table->char('prev_hash', 64)->nullable();
            $table->char('entry_hash', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_type', 'created_at'], 'ai_mut_audit_event_idx');
            $table->index(['actor_user_id', 'created_at'], 'ai_mut_audit_actor_idx');
            $table->index('proposal_uuid', 'ai_mut_audit_prop_uuid_idx');
            $table->index('agent_run_id', 'ai_mut_audit_run_idx');

            $table->foreign('proposal_id', 'ai_mut_audit_proposal_id_fk')
                ->references('id')
                ->on('ai_mutation_proposals')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_mutation_audit_logs');
    }
};
