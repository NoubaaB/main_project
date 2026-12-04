<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rapport_a_nouveaus')) {
            Schema::create('rapport_a_nouveaus', function (Blueprint $table) {
                $table->id();
                $table->string('partner_type', 20); // 'supplier' | 'client'
                $table->unsignedBigInteger('partner_id');
                $table->integer('year');
                $table->string('mode', 20)->default('automatic'); // 'automatic' | 'manual'
                $table->decimal('auto_amount', 15, 2)->default(0);
                $table->decimal('manual_amount', 15, 2)->nullable();
                $table->decimal('effective_amount', 15, 2)->default(0);
                $table->string('label', 120)->nullable();
                $table->string('color', 32)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('configured_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('configured_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['partner_type', 'year'], 'ran_type_year_idx');
                $table->index(['partner_type', 'partner_id'], 'ran_type_partner_idx');
                $table->unique(['partner_type', 'partner_id', 'year'], 'ran_type_partner_year_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rapport_a_nouveaus');
    }
};
