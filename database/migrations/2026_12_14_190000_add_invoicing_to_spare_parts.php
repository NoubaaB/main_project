<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('spare_part_movements')) {
            Schema::table('spare_part_movements', function (Blueprint $table) {
                if (!Schema::hasColumn('spare_part_movements', 'supplier_invoice_id')) {
                    $table->foreignId('supplier_invoice_id')
                        ->nullable()
                        ->constrained('supplier_invoices')
                        ->nullOnDelete();
                    $table->index('supplier_invoice_id', 'idx_spm_supplier_invoice');
                }

                if (!Schema::hasColumn('spare_part_movements', 'client_invoice_id')) {
                    $table->foreignId('client_invoice_id')
                        ->nullable()
                        ->constrained('client_invoices')
                        ->nullOnDelete();
                    $table->index('client_invoice_id', 'idx_spm_client_invoice');
                }
            });
        }

        if (!Schema::hasTable('spare_part_invoice_items')) {
            Schema::create('spare_part_invoice_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('supplier_invoice_id')
                    ->nullable()
                    ->constrained('supplier_invoices')
                    ->cascadeOnDelete();
                $table->foreignId('client_invoice_id')
                    ->nullable()
                    ->constrained('client_invoices')
                    ->cascadeOnDelete();
                $table->foreignId('spare_part_id')
                    ->nullable()
                    ->constrained('spare_parts')
                    ->nullOnDelete();
                $table->foreignId('spare_part_movement_id')
                    ->nullable()
                    ->constrained('spare_part_movements')
                    ->nullOnDelete();
                $table->date('date');
                $table->string('reference', 80)->nullable();
                $table->string('part_reference', 80)->nullable();
                $table->string('designation', 255);
                $table->string('unit', 24)->default('pcs');
                $table->decimal('quantity', 12, 2)->default(1);
                $table->decimal('unit_price', 14, 2)->default(0);
                $table->decimal('total_price', 14, 2)->default(0);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index('supplier_invoice_id', 'idx_spii_supplier_invoice');
                $table->index('client_invoice_id', 'idx_spii_client_invoice');
                $table->index('spare_part_id', 'idx_spii_spare_part');
                $table->index('spare_part_movement_id', 'idx_spii_movement');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('spare_part_invoice_items');

        if (Schema::hasTable('spare_part_movements')) {
            Schema::table('spare_part_movements', function (Blueprint $table) {
                if (Schema::hasColumn('spare_part_movements', 'supplier_invoice_id')) {
                    $table->dropForeign(['supplier_invoice_id']);
                    $table->dropIndex('idx_spm_supplier_invoice');
                    $table->dropColumn('supplier_invoice_id');
                }

                if (Schema::hasColumn('spare_part_movements', 'client_invoice_id')) {
                    $table->dropForeign(['client_invoice_id']);
                    $table->dropIndex('idx_spm_client_invoice');
                    $table->dropColumn('client_invoice_id');
                }
            });
        }
    }
};
