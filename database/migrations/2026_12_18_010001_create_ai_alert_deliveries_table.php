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
        Schema::create('ai_alert_deliveries', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->foreignId('ai_proactive_alert_id')->constrained('ai_proactive_alerts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('push_subscription_id')->nullable()->constrained('push_subscriptions')->nullOnDelete();
            $table->string('channel', 24);
            $table->string('status', 24);
            $table->string('idempotency_key', 128);
            $table->unsignedSmallInteger('attempt_count')->default(0);
            $table->string('skip_reason', 120)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->unique('idempotency_key', 'ai_alert_deliv_idemp_uq');
            $table->index(['user_id', 'channel', 'status'], 'ai_alert_deliv_usr_chn_sts_idx');
            $table->index(['ai_proactive_alert_id', 'channel'], 'ai_alert_deliv_alt_chn_idx');
            $table->index(['channel', 'status', 'created_at'], 'ai_alert_deliv_chn_sts_crt_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_alert_deliveries');
    }
};
