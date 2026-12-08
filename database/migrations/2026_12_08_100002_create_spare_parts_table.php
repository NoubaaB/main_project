<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('spare_parts')) {
            Schema::create('spare_parts', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 60)->unique();
                $table->string('oem_reference', 100)->nullable()->index();
                $table->string('barcode', 100)->nullable()->index();
                $table->string('name', 255);
                $table->foreignId('spare_part_category_id')
                    ->nullable()
                    ->constrained('spare_part_categories')
                    ->nullOnDelete();
                $table->foreignId('supplier_id')
                    ->nullable()
                    ->constrained('suppliers')
                    ->nullOnDelete();
                $table->foreignId('warehouse_id')
                    ->nullable()
                    ->constrained('warehouses')
                    ->nullOnDelete();
                $table->string('bin_location', 100)->nullable()->index();
                $table->string('brand', 120)->nullable();
                $table->string('machine_compatibility', 255)->nullable();
                $table->string('unit', 20)->default('pcs');
                $table->decimal('current_stock', 12, 2)->default(0);
                $table->decimal('min_stock', 12, 2)->default(0);
                $table->decimal('max_stock', 12, 2)->nullable();
                $table->decimal('unit_price', 15, 2)->default(0);
                $table->string('condition', 32)->default('new');
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->index('spare_part_category_id', 'idx_sp_category');
                $table->index('supplier_id', 'idx_sp_supplier');
                $table->index('warehouse_id', 'idx_sp_warehouse');
                $table->index(['is_active', 'current_stock', 'min_stock'], 'idx_sp_active_stock');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('spare_parts');
    }
};
