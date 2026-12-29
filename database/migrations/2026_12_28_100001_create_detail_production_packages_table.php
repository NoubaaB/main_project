<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('production_categories') && !Schema::hasColumn('production_categories', 'enable_detail_package')) {
            Schema::table('production_categories', function (Blueprint $table) {
                $table->boolean('enable_detail_package')
                    ->default(false)
                    ->after('enable_quality_control')
                    ->comment('Show Detail Package (packaging consumption) section on production forms');
            });
        }

        if (Schema::hasTable('productions') && !Schema::hasColumn('productions', 'total_packaging_consumed')) {
            Schema::table('productions', function (Blueprint $table) {
                $table->decimal('total_packaging_consumed', 12, 2)
                    ->default(0)
                    ->after('total_secondary_packaging_cost')
                    ->comment('Total calculated packaging units consumed for this production');
            });
        }

        if (!Schema::hasTable('detail_production_packages')) {
            Schema::create('detail_production_packages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('production_id')
                    ->constrained('productions')
                    ->cascadeOnDelete();
                $table->foreignId('package_type_id')
                    ->constrained('package_types')
                    ->cascadeOnDelete();
                $table->decimal('nbr_box', 12, 2)->default(0);
                $table->decimal('multiplier', 10, 4)->default(1.0000);
                $table->decimal('consumed_quantity', 12, 2)->default(0);
                $table->foreignId('warehouse_id')
                    ->nullable()
                    ->constrained('warehouses')
                    ->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['production_id', 'package_type_id'], 'idx_detail_prod_pkg_prod_pkg');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('detail_production_packages');

        if (Schema::hasTable('productions') && Schema::hasColumn('productions', 'total_packaging_consumed')) {
            Schema::table('productions', function (Blueprint $table) {
                $table->dropColumn('total_packaging_consumed');
            });
        }

        if (Schema::hasTable('production_categories') && Schema::hasColumn('production_categories', 'enable_detail_package')) {
            Schema::table('production_categories', function (Blueprint $table) {
                $table->dropColumn('enable_detail_package');
            });
        }
    }
};
