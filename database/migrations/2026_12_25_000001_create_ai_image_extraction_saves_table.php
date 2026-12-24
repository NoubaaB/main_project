<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_image_extraction_saves')) {
            return;
        }

        Schema::create('ai_image_extraction_saves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('draft_uuid', 64);
            $table->unsignedBigInteger('ai_message_id')->nullable();
            $table->string('module', 64);
            $table->string('status', 24)->default('processing');
            $table->unsignedBigInteger('primary_record_id')->nullable();
            $table->json('saved_records')->nullable();
            $table->json('action_payload')->nullable();
            $table->timestamp('saved_at')->nullable();
            $table->timestamps();

            $table->foreign('ai_message_id', 'ai_img_ext_saves_msg_fk')
                ->references('id')
                ->on('ai_messages')
                ->nullOnDelete();

            $table->unique('draft_uuid', 'ai_img_ext_saves_draft_uuid_unique');
            $table->unique('ai_message_id', 'ai_img_ext_saves_ai_message_id_unique');
            $table->index(['user_id', 'status'], 'ai_img_ext_saves_user_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_image_extraction_saves');
    }
};
