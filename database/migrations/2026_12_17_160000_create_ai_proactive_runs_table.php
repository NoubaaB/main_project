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
        Schema::create('ai_proactive_runs', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('run_uuid');
            $table->string('monitor_key', 64);
            $table->string('trigger_mode', 32);
            $table->unsignedBigInteger('triggered_by_user_id')->nullable();
            $table->string('source_table', 64)->nullable();
            $table->string('status', 32);
            $table->unsignedInteger('alerts_detected')->default(0);
            $table->unsignedInteger('alerts_created')->default(0);
            $table->unsignedInteger('alerts_deduplicated')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();
            $table->json('summary')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique('run_uuid', 'ai_proactive_runs_uuid_uq');
            $table->index('monitor_key', 'ai_proactive_runs_monitor_idx');
            $table->index('status', 'ai_proactive_runs_status_idx');

            $table->foreign('triggered_by_user_id', 'ai_proactive_runs_triggered_by_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_proactive_runs');
    }
};
