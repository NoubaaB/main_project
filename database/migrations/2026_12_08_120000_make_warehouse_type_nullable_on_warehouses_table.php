<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouses') && Schema::hasColumn('warehouses', 'warehouse_type')) {
            $driver = DB::getDriverName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `warehouses` MODIFY COLUMN `warehouse_type` VARCHAR(255) NULL DEFAULT 'FishType' COMMENT 'Type of goods stored: FishType, GuanoType, PackageType, or NULL for spare_parts'");
            } else {
                Schema::table('warehouses', function (Blueprint $table) {
                    $table->string('warehouse_type')->nullable()->default('FishType')->change();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('warehouses') && Schema::hasColumn('warehouses', 'warehouse_type')) {
            DB::table('warehouses')->whereNull('warehouse_type')->update(['warehouse_type' => 'FishType']);

            $driver = DB::getDriverName();
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `warehouses` MODIFY COLUMN `warehouse_type` VARCHAR(255) NOT NULL DEFAULT 'FishType' COMMENT 'Type of goods stored: FishType, GuanoType, or PackageType'");
            } else {
                Schema::table('warehouses', function (Blueprint $table) {
                    $table->string('warehouse_type')->nullable(false)->default('FishType')->change();
                });
            }
        }
    }
};
