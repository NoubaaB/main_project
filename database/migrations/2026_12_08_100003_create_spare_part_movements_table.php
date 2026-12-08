<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('spare_part_movements')) {
            Schema::create('spare_part_movements', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 60)->unique();
                $table->foreignId('spare_part_id')
                    ->constrained('spare_parts')
                    ->cascadeOnDelete();
                $table->string('type', 24);
                $table->decimal('quantity', 12, 2);
                $table->decimal('quantity_delta', 12, 2);
                $table->decimal('stock_before', 12, 2);
                $table->decimal('stock_after', 12, 2);
                $table->decimal('unit_cost', 15, 2)->default(0);
                $table->decimal('total_cost', 15, 2)->default(0);
                $table->date('date');
                $table->foreignId('supplier_id')
                    ->nullable()
                    ->constrained('suppliers')
                    ->nullOnDelete();
                $table->foreignId('section_id')
                    ->nullable()
                    ->constrained('sections')
                    ->nullOnDelete();
                $table->foreignId('workforce_id')
                    ->nullable()
                    ->constrained('workforces')
                    ->nullOnDelete();
                $table->string('recipient_name', 150)->nullable();
                $table->string('machine_name', 150)->nullable();
                $table->string('work_order_ref', 100)->nullable();
                $table->string('reason', 255)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['spare_part_id', 'date'], 'idx_spm_part_date');
                $table->index(['type', 'date'], 'idx_spm_type_date');
                $table->index('section_id', 'idx_spm_section');
                $table->index('workforce_id', 'idx_spm_workforce');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('spare_part_movements');
    }
};
