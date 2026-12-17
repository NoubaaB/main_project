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
        Schema::create('ai_data_entry_chunks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('batch_id');
            $table->unsignedInteger('chunk_index');
            $table->unsignedInteger('start_row')->default(0);
            $table->unsignedInteger('end_row')->default(0);
            $table->unsignedInteger('row_count')->default(0);
            $table->string('status', 32)->default('pending');
            $table->string('checksum', 64);

            $table->unsignedBigInteger('payload_offset')->nullable();
            $table->unsignedInteger('payload_length')->nullable();
            $table->string('chunk_payload_path', 255)->nullable();

            $table->json('inserted_ids_json')->nullable();
            $table->json('before_snapshots_json')->nullable();

            $table->unsignedInteger('inserted_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->json('row_errors_json')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'chunk_index'], 'ai_de_chunks_batch_idx_uq');
            $table->index(['batch_id', 'status'], 'ai_de_chunks_batch_status_idx');

            $table->foreign('batch_id', 'ai_de_chunks_batch_id_fk')
                ->references('id')
                ->on('ai_data_entry_batches')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_data_entry_chunks');
    }
};
