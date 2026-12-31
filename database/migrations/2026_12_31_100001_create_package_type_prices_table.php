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
        if (!Schema::hasTable('package_type_prices')) {
            Schema::create('package_type_prices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('package_type_id')->constrained('package_types')->cascadeOnDelete();
                $table->date('date_start');
                $table->date('date_end')->nullable()->comment('Null means ongoing from date_start onwards');
                $table->decimal('purchase_unit_price', 12, 4)->nullable();
                $table->decimal('selling_unit_price', 12, 4)->nullable();
                $table->decimal('production_unit_price', 12, 4)->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['package_type_id', 'date_start', 'date_end'], 'pkg_type_prices_lookup_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('package_type_prices');
    }
};
