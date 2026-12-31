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
        if (!Schema::hasTable('fish_type_prices')) {
            Schema::create('fish_type_prices', function (Blueprint $table) {
                $table->id();
                $table->foreignId('fish_type_id')->constrained('fish_types')->cascadeOnDelete();
                $table->string('module', 20)->comment('charge | production | shipping');
                $table->json('category_ids')->nullable()->comment('Null means all categories of that module; sorted unique int[] otherwise');
                $table->date('date_start');
                $table->date('date_end')->nullable()->comment('Null means ongoing from date_start onwards');
                $table->decimal('unit_price', 12, 4);
                $table->boolean('is_readonly')->default(false);
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['fish_type_id', 'module', 'date_start', 'date_end'], 'fish_type_prices_lookup_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fish_type_prices');
    }
};
