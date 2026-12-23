<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_lot_movements')) {
            return;
        }

        Schema::create('stock_lot_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_balance_id')
                ->comment('FK to warehouse_balances (the lot row)');
            $table->unsignedBigInteger('warehouse_id')
                ->comment('Denormalized warehouse_id for fast scoped queries');
            $table->string('stockable_type', 64)
                ->comment('Normalized short morph type: FishType, GuanoType, or PackageType');
            $table->unsignedBigInteger('stockable_id')
                ->comment('Polymorphic ID of fish_types / guano_types / package_types');
            $table->string('entry_bon', 120)->nullable()
                ->comment('Entry bon snapshot for the lot');
            $table->string('movement_type', 40)
                ->comment('entry | production_consumption | sale_exit | transfer_out | transfer_in | adjustment | reversal');
            $table->decimal('signed_weight', 14, 2)->default(0)
                ->comment('Signed quantity in KG (+ for in/positive reversal, - for out/negative reversal)');
            $table->decimal('signed_packages', 10, 2)->default(0)
                ->comment('Signed packages/units (+ for in, - for out)');
            $table->decimal('unit_price', 14, 2)->default(0)
                ->comment('Unit price in MAD');
            $table->decimal('total_price', 14, 2)->default(0)
                ->comment('Total monetary amount in MAD');
            $table->date('movement_date')
                ->comment('Business date of the movement for as-of / daily reporting');
            $table->string('reference_code', 150)->nullable()
                ->comment('Document / sale bon / production batch / transfer bon / adjustment reference');
            $table->string('source_type', 100)->nullable()
                ->comment('Source document class basename (e.g. DetailCharge, DetailProduction, DetailShipping, WarehouseTransfer, DetailInventory, Manual)');
            $table->unsignedBigInteger('source_id')->nullable()
                ->comment('Source record ID');
            $table->unsignedBigInteger('warehouse_balance_operation_id')->nullable()
                ->comment('Optional 1:1 link to legacy warehouse_balance_operations row');
            $table->unsignedBigInteger('reversed_movement_id')->nullable()
                ->comment('For reversal rows: references the original stock_lot_movements.id being reversed');
            $table->text('reversal_reason')->nullable()
                ->comment('Mandatory reason for reversal or adjustment');
            $table->unsignedBigInteger('actor_id')->nullable()
                ->comment('User ID who performed this movement');
            $table->decimal('balance_after_weight', 14, 2)->default(0)
                ->comment('Lot remaining weight immediately after this movement');
            $table->decimal('balance_after_packages', 10, 2)->default(0)
                ->comment('Lot remaining packages immediately after this movement');
            $table->json('metadata')->nullable()
                ->comment('Structured audit metadata (partner names, input lot links, etc.)');
            $table->boolean('is_backfilled')->default(false)
                ->comment('True when deterministically backfilled from pre-Stage-7 history');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('warehouse_balance_id', 'fk_slm_warehouse_balance')
                ->references('id')
                ->on('warehouse_balances')
                ->restrictOnDelete();

            $table->index(['warehouse_balance_id', 'movement_date', 'id'], 'idx_slm_lot_date');
            $table->index(['stockable_type', 'stockable_id', 'movement_date', 'id'], 'idx_slm_stockable_date');
            $table->index(['warehouse_id', 'movement_date', 'id'], 'idx_slm_wh_date');
            $table->index(['source_type', 'source_id'], 'idx_slm_source');
            $table->index('warehouse_balance_operation_id', 'idx_slm_op');
            $table->index('reversed_movement_id', 'idx_slm_reversed');
            $table->index('is_backfilled', 'idx_slm_backfilled');

            $table->comment('Append-only lot movement ledger for Stage 7 stock tracking. Never updated or deleted in normal operation.');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_lot_movements');
    }
};
