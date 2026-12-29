<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const TABLES = [
        'detail_charge_categories',
        'detail_production_categories',
        'detail_shipping_categories',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'allowed_stock_regimes')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->json('allowed_stock_regimes')
                        ->nullable()
                        ->after('warehouse_operation')
                        ->comment('JSON array of allowed stock regimes (company, third_party, packaging); null/empty allows all merchandise regimes');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'allowed_stock_regimes')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('allowed_stock_regimes');
                });
            }
        }
    }
};
