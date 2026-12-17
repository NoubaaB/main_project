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
        Schema::create('ai_attachments', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('ai_message_id')->nullable();
            $table->string('kind', 24); // image | spreadsheet | pdf | document
            $table->string('original_name', 255);
            $table->string('mime_type', 120);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('storage_disk', 32)->default('local');
            $table->string('storage_path', 500);
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('page_count')->nullable();
            $table->string('status', 24)->default('ready'); // pending | processing | ready | failed
            $table->json('parsed_summary')->nullable();
            $table->longText('extracted_text')->nullable();
            $table->boolean('incognito')->default(false);
            $table->timestamp('expires_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            // Non-overlapping indexes declared before foreign keys so InnoDB reuses leftmost prefixes.
            $table->unique('uuid', 'ai_attachments_uuid_unique');
            $table->index(['user_id', 'created_at'], 'ai_attachments_user_created_idx');
            $table->index(['conversation_id', 'created_at'], 'ai_attachments_conv_created_idx');
            $table->index('ai_message_id', 'ai_attachments_message_idx');
            $table->index(['user_id', 'kind', 'status'], 'ai_attachments_user_kind_status_idx');
            $table->index('expires_at', 'ai_attachments_expires_idx');

            $table->foreign('user_id', 'ai_attachments_user_id_fk')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
            $table->foreign('conversation_id', 'ai_attachments_conversation_id_fk')
                ->references('id')
                ->on('ai_conversations')
                ->nullOnDelete();
            $table->foreign('ai_message_id', 'ai_attachments_ai_message_id_fk')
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
        Schema::dropIfExists('ai_attachments');
    }
};
