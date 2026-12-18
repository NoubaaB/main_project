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
        Schema::create('ai_data_entry_batches', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('proposal_id')->nullable();
            $table->string('target_table', 100);
            $table->string('module', 64);
            $table->string('operation_type', 32)->default('insert');
            $table->string('source_type', 32)->default('manual');
            $table->boolean('is_synthetic')->default(false);
            $table->string('synthetic_label', 120)->nullable();
            $table->string('duplicate_policy', 16)->default('reject');
            $table->string('status', 32)->default('staged');

            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('invalid_rows')->default(0);
            $table->unsignedInteger('total_chunks')->default(0);
            $table->unsignedInteger('processed_chunks')->default(0);
            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('rolled_back_count')->default(0);

            $table->string('canonical_hash', 64)->nullable();
            $table->string('storage_path', 255)->nullable();
            $table->json('preview_sample_json')->nullable();
            $table->json('validation_summary_json')->nullable();
            $table->json('warnings_json')->nullable();
            $table->json('compensation_log_json')->nullable();
            $table->text('error_summary')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at'], 'ai_de_batch_user_status_idx');
            $table->index(['target_table', 'status'], 'ai_de_batch_table_status_idx');
            $table->index('proposal_id', 'ai_de_batch_proposal_idx');
            $table->index('canonical_hash', 'ai_de_batch_hash_idx');

            $table->foreign('user_id', 'ai_de_batch_user_id_fk')
                ->references('id')
                ->on('users')
                ->nullOnDelete();

            $table->foreign('proposal_id', 'ai_de_batch_proposal_id_fk')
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
        Schema::dropIfExists('ai_data_entry_batches');
    }
};
