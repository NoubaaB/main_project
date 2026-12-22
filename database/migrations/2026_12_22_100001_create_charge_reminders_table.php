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
        Schema::create('charge_reminders', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('charge_id')->nullable();
            $table->enum('metric', ['total_weight', 'total_price', 'total_ttc']);
            $table->string('operator', 8)->default('>=');
            $table->decimal('threshold_value', 16, 2);
            $table->enum('status', ['active', 'triggered', 'cancelled'])->default('active');
            $table->unsignedBigInteger('triggered_charge_id')->nullable();
            $table->decimal('triggered_value', 16, 2)->nullable();
            $table->timestamp('triggered_at')->nullable();
            $table->timestamp('last_notified_at')->nullable();
            $table->string('suppressed_reason', 255)->nullable();
            $table->string('created_via', 32)->default('ai_chat');
            $table->text('natural_prompt')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'charge_id'], 'idx_charge_reminders_status_charge');
            $table->index(['status', 'user_id'], 'idx_charge_reminders_status_user');
            $table->index(['user_id', 'status', 'id'], 'idx_charge_reminders_user_status_id');

            $table->foreign('user_id', 'charge_reminders_user_id_fk')
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();
            $table->foreign('charge_id', 'charge_reminders_charge_id_fk')
                ->references('id')
                ->on('charges')
                ->nullOnDelete();
            $table->foreign('triggered_charge_id', 'charge_reminders_triggered_charge_id_fk')
                ->references('id')
                ->on('charges')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('charge_reminders');
    }
};
