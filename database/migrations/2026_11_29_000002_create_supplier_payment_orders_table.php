<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supplier_payment_orders')) {
            Schema::create('supplier_payment_orders', function (Blueprint $table) {
                $table->id();
                $table->string('order_number', 50)->unique();
                $table->date('date');
                $table->date('execution_date')->nullable();
                $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
                $table->string('payment_method', 40)->default('virement_bancaire');
                $table->string('currency', 10)->default('MAD');
                $table->decimal('total_amount', 15, 2)->default(0);
                $table->string('amount_in_words', 500)->nullable();
                $table->string('charge_bearer', 10)->default('SHA');
                $table->string('city', 120)->nullable();

                // Payer (Donneur d'ordre) bank details snapshot
                $table->string('payer_company_name', 150)->nullable();
                $table->string('payer_bank_name', 120)->nullable();
                $table->string('payer_bank_agency', 120)->nullable();
                $table->string('payer_rib', 60)->nullable();
                $table->string('payer_iban', 60)->nullable();
                $table->string('payer_swift', 30)->nullable();

                // Beneficiary (Supplier) bank details snapshot
                $table->string('beneficiary_name', 150);
                $table->string('beneficiary_ice', 60)->nullable();
                $table->string('beneficiary_address', 255)->nullable();
                $table->string('beneficiary_bank_name', 120)->nullable();
                $table->string('beneficiary_bank_agency', 120)->nullable();
                $table->string('beneficiary_rib', 60)->nullable();
                $table->string('beneficiary_iban', 60)->nullable();
                $table->string('beneficiary_swift', 30)->nullable();

                $table->text('motif')->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 30)->default('issued');
                $table->integer('print_counter')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('approved_by', 150)->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->index('date', 'idx_spo_date');
                $table->index('status', 'idx_spo_status');
                $table->index('supplier_id', 'idx_spo_supplier');
            });
        }

        if (!Schema::hasTable('supplier_payment_order_invoices')) {
            Schema::create('supplier_payment_order_invoices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('supplier_payment_order_id');
                $table->unsignedBigInteger('supplier_invoice_id');
                $table->decimal('allocated_amount', 15, 2)->default(0);
                $table->string('invoice_reference', 255)->nullable();
                $table->date('invoice_date')->nullable();
                $table->date('invoice_due_date')->nullable();
                $table->decimal('invoice_total_ttc', 15, 2)->default(0);
                $table->timestamps();

                $table->foreign('supplier_payment_order_id', 'spo_inv_order_fk')
                    ->references('id')
                    ->on('supplier_payment_orders')
                    ->cascadeOnDelete();
                $table->foreign('supplier_invoice_id', 'spo_inv_invoice_fk')
                    ->references('id')
                    ->on('supplier_invoices')
                    ->cascadeOnDelete();
                $table->unique(
                    ['supplier_payment_order_id', 'supplier_invoice_id'],
                    'spo_inv_order_invoice_unique'
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_order_invoices');
        Schema::dropIfExists('supplier_payment_orders');
    }
};
