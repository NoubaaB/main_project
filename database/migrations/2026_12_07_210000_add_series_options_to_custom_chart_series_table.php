<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('custom_chart_series', 'series_options')) {
            Schema::table('custom_chart_series', function (Blueprint $table) {
                $table->json('series_options')->nullable()->after('filters')
                    ->comment('Per-series ApexCharts visual styling and axis options JSON');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('custom_chart_series', 'series_options')) {
            Schema::table('custom_chart_series', function (Blueprint $table) {
                $table->dropColumn('series_options');
            });
        }
    }
};
