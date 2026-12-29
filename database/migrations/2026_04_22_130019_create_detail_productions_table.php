<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Individual line items within a production.
        Schema::create('detail_productions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_id')->constrained()->cascadeOnDelete()->comment('FK to productions - parent production');
            $table->foreignId('detail_production_category_id')->constrained('detail_production_categories')->cascadeOnDelete()->comment('FK to detail_production_categories');
            $table->text('article_description')->nullable()->comment('Free-text article description');
            $table->string('stockable_type')->nullable()->comment('Polymorphic type: FishType, GuanoType, or PackageType');
            $table->unsignedBigInteger('stockable_id')->nullable()->comment('Polymorphic ID');
            $table->decimal('weight', 14, 2)->nullable()->comment('Weight in KG');
            $table->decimal('unit_price', 14, 2)->nullable()->comment('Price per KG in MAD');
            $table->decimal('total_price', 14, 2)->nullable()->comment('Total line price in MAD');
            $table->decimal('secondary_packaging_cost', 12, 2)->default(0.00)->comment('Secondary packaging cost calculated for this detail production line');
            $table->json('secondary_packaging_details')->nullable()->comment('JSON breakdown of secondary packaging quantities and unit costs');
            $table->foreignId('package_type_id')->nullable()->constrained('package_types')->nullOnDelete()->comment('FK to package_types');
            $table->decimal('nbr_box', 10, 2)->nullable()->comment('Number of boxes/packages');
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete()->comment('FK to warehouses');
            $table->enum('warehouse_operation', ['stock_in', 'stock_out'])->nullable()->comment('stock_in or stock_out direction');
            $table->foreignId('truck_id')->nullable()->constrained('trucks')->nullOnDelete()->comment('FK to trucks');
            $table->unsignedBigInteger('selected_balance_id')->nullable()->comment('User-selected source lot (warehouse_balances.id) for exits or linked entry lot');
            $table->string('entry_bon', 120)->nullable()->comment('Entry bon number associated with this detail line');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['stockable_type', 'stockable_id'], 'idx_detail_productions_stockable');
            $table->index('selected_balance_id', 'idx_dp_selected_balance_id');
            $table->comment('Line items in a production. Polymorphic stockable. BelongsTo productions, detail_production_categories, package_types, warehouses, trucks.');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detail_productions');
    }
};
