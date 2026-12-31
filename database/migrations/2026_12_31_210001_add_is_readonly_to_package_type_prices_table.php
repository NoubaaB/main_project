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
        if (Schema::hasTable('package_type_prices') && !Schema::hasColumn('package_type_prices', 'is_readonly')) {
            Schema::table('package_type_prices', function (Blueprint $table) {
                $table->boolean('is_readonly')->default(false)->after('production_unit_price');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('package_type_prices') && Schema::hasColumn('package_type_prices', 'is_readonly')) {
            Schema::table('package_type_prices', function (Blueprint $table) {
                $table->dropColumn('is_readonly');
            });
        }
    }
};
