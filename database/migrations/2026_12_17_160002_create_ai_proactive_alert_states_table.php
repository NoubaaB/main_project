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
        Schema::create('ai_proactive_alert_states', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('alert_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamp('action_taken_at')->nullable();
            $table->string('action_note', 255)->nullable();
            $table->timestamps();

            $table->unique(['alert_id', 'user_id'], 'ai_proactive_alert_states_alert_user_uq');

            $table->foreign('alert_id', 'ai_proactive_alert_states_alert_id_fk')
                ->references('id')
                ->on('ai_proactive_alerts')
                ->cascadeOnDelete();
            $table->foreign('user_id', 'ai_proactive_alert_states_user_id_fk')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_proactive_alert_states');
    }
};
