<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_exports', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid', 36)->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('conversation_id')->nullable()->index();
            $table->unsignedBigInteger('ai_message_id')->nullable()->index();
            $table->string('title', 255);
            $table->string('filename_base', 160);
            $table->json('tables_referenced');
            $table->unsignedInteger('row_count')->default(0);
            $table->json('columns');
            $table->string('csv_path', 500)->nullable();
            $table->string('xlsx_path', 500)->nullable();
            $table->unsignedBigInteger('csv_size_bytes')->nullable();
            $table->unsignedBigInteger('xlsx_size_bytes')->nullable();
            $table->boolean('truncated')->default(false);
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_exports');
    }
};
