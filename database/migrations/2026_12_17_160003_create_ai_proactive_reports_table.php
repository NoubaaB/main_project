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
        Schema::create('ai_proactive_reports', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('report_uuid');
            $table->unsignedBigInteger('run_id')->nullable();
            $table->string('report_type', 48);
            $table->date('report_date');
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->unsignedBigInteger('generated_by_user_id')->nullable();
            $table->json('required_permissions')->nullable();
            $table->string('title', 255);
            $table->longText('summary_markdown');
            $table->json('sections')->nullable();
            $table->json('metrics')->nullable();
            $table->string('email_status', 32)->default('disabled');
            $table->json('email_payload_preview')->nullable();
            $table->string('generated_via', 32)->default('deterministic');
            $table->timestamps();

            $table->unique('report_uuid', 'ai_proactive_reports_uuid_uq');
            $table->index('report_type', 'ai_proactive_reports_type_idx');
            $table->index('report_date', 'ai_proactive_reports_date_idx');
            $table->unique(['report_type', 'report_date'], 'ai_proactive_reports_type_date_uq');

            $table->foreign('run_id', 'ai_proactive_reports_run_id_fk')
                ->references('id')
                ->on('ai_proactive_runs')
                ->nullOnDelete();
            $table->foreign('generated_by_user_id', 'ai_proactive_reports_user_id_fk')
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
        Schema::dropIfExists('ai_proactive_reports');
    }
};
