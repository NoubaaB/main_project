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
        Schema::create('ai_proactive_alerts', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('alert_uuid');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->string('monitor_key', 64);
            $table->string('category', 64);
            $table->string('severity', 24);
            $table->string('required_permission', 128);
            $table->string('module_key', 64);
            $table->string('fingerprint', 64);
            $table->string('title', 255);
            $table->text('summary');
            $table->string('title_i18n_key', 128)->nullable();
            $table->string('summary_i18n_key', 128)->nullable();
            $table->json('i18n_params')->nullable();
            $table->string('entity_type', 64)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('route_path', 255)->nullable();
            $table->json('metrics')->nullable();
            $table->json('recommended_action')->nullable();
            $table->unsignedBigInteger('proposal_id')->nullable();
            $table->string('status', 32)->default('active');
            $table->unsignedInteger('occurrence_count')->default(1);
            $table->timestamp('first_detected_at')->nullable();
            $table->timestamp('last_detected_at')->nullable();
            $table->timestamp('cooldown_until')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique('alert_uuid', 'ai_proactive_alerts_uuid_uq');
            $table->index('monitor_key', 'ai_proactive_alerts_monitor_idx');
            $table->index('category', 'ai_proactive_alerts_category_idx');
            $table->index('severity', 'ai_proactive_alerts_severity_idx');
            $table->index('required_permission', 'ai_proactive_alerts_perm_idx');
            $table->index('module_key', 'ai_proactive_alerts_module_idx');
            $table->index('fingerprint', 'ai_proactive_alerts_fingerprint_idx');
            $table->index('status', 'ai_proactive_alerts_status_idx');
            $table->index('cooldown_until', 'ai_proactive_alerts_cooldown_idx');
            $table->index(['fingerprint', 'status'], 'ai_proactive_alerts_fp_status_idx');
            $table->index(['entity_type', 'entity_id'], 'ai_proactive_alerts_entity_idx');

            $table->foreign('run_id', 'ai_proactive_alerts_run_id_fk')
                ->references('id')
                ->on('ai_proactive_runs')
                ->nullOnDelete();
            $table->foreign('proposal_id', 'ai_proactive_alerts_proposal_id_fk')
                ->references('id')
                ->on('ai_mutation_proposals')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_proactive_alerts');
    }
};
