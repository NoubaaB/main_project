<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Shippings represent fish sales/dispatches (outgoing goods) to clients.
        Schema::create('shippings', function (Blueprint $table) {
            $table->id();
            $table->date('date')->comment('Date the sale was recorded');
            $table->decimal('total_price', 14, 2)->default(0)->comment('Sum of all line item prices in MAD');
            $table->decimal('tva_rate', 5, 2)->default(0.00);
            $table->decimal('tva_amount', 15, 2)->default(0.00);
            $table->decimal('total_ttc', 15, 2)->nullable();
            $table->decimal('total_weight', 14, 2)->default(0)->comment('Sum of all line item weights in KG');
            $table->foreignId('shipping_category_id')->constrained('shipping_categories')->cascadeOnDelete()->comment('FK to shipping_categories');
            $table->json('shipping_tracking_number')->nullable()->comment('JSON array of shipping tracking numbers');
            $table->json('tracking_onp_numbers')->nullable()->comment('JSON array of ONP tracking numbers');
            $table->text('description')->nullable()->comment('Additional notes');
            $table->foreignId('fishery_id')->nullable()->constrained('fisheries')->nullOnDelete()->comment('FK to fisheries');
            $table->foreignId('ship_id')->nullable()->constrained('ships')->nullOnDelete()->comment('FK to ships');
            $table->foreignId('origin_id')->nullable()->constrained('origins')->nullOnDelete()->comment('FK to origins');
            $table->string('direction')->nullable()->comment('Sale direction: local or export');
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete()->comment('FK to clients - the single client for this shipping');
            $table->boolean('allow_invoice')->default(true)->comment('Whether this shipping can be included in client invoices');
            $table->foreignId('invoice_id')->nullable()->constrained('client_invoices')->nullOnDelete()->comment('FK to client_invoices - null if not yet invoiced');
            $table->timestamps();
            $table->softDeletes();

            $table->index('date', 'idx_shippings_date');
            $table->comment('Fish sale transactions. BelongsTo shipping_categories, fisheries, ships, origins, clients, client_invoices. BelongsToMany trucks (shipping_truck). Has many detail_shippings.');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shippings');
    }
};
