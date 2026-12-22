<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('accounting_accounts')) {
            Schema::create('accounting_accounts', function (Blueprint $table) {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('label', 255);
                $table->unsignedTinyInteger('class');
                $table->boolean('is_auxiliary')->default(false);
                $table->string('parent_code', 32)->nullable()->index();
                $table->string('auxiliary_entity_type', 32)->nullable();
                $table->unsignedBigInteger('auxiliary_entity_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(
                    ['auxiliary_entity_type', 'auxiliary_entity_id', 'parent_code'],
                    'uniq_aa_aux_entity'
                );
            });
        }

        if (!Schema::hasTable('accounting_journals')) {
            Schema::create('accounting_journals', function (Blueprint $table) {
                $table->id();
                $table->string('code', 16)->unique();
                $table->string('label', 120);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('accounting_account_mappings')) {
            Schema::create('accounting_account_mappings', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('fiscal_year');
                $table->string('mapping_key', 64);
                $table->string('account_code', 32)->nullable();
                $table->unsignedInteger('version')->default(1);
                $table->boolean('is_confirmed')->default(false);
                $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('confirmed_at')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['fiscal_year', 'mapping_key'], 'uniq_aam_fy_key');
                $table->index(['fiscal_year', 'is_confirmed'], 'idx_aam_fy_confirmed');
            });
        }

        if (!Schema::hasTable('accounting_entry_sequences')) {
            Schema::create('accounting_entry_sequences', function (Blueprint $table) {
                $table->unsignedSmallInteger('fiscal_year')->primary();
                $table->unsignedBigInteger('last_entry_number')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('accounting_entries')) {
            Schema::create('accounting_entries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('journal_id')->constrained('accounting_journals')->restrictOnDelete();
                $table->unsignedSmallInteger('fiscal_year');
                $table->unsignedBigInteger('entry_number');
                $table->unsignedSmallInteger('line_number')->default(1);
                $table->date('entry_date');
                $table->string('general_account_code', 32);
                $table->string('general_account_label', 255);
                $table->string('auxiliary_account_code', 32)->nullable();
                $table->string('auxiliary_account_label', 255)->nullable();
                $table->string('document_ref', 255)->nullable();
                $table->date('document_date')->nullable();
                $table->string('label', 255);
                $table->decimal('debit', 15, 2)->default(0.00);
                $table->decimal('credit', 15, 2)->default(0.00);
                $table->string('lettrage_code', 32)->nullable();
                $table->date('lettrage_date')->nullable();
                $table->decimal('currency_amount', 15, 2)->nullable();
                $table->string('currency_code', 8)->nullable();
                $table->string('source_type', 64)->nullable();
                $table->unsignedBigInteger('source_id')->nullable();
                $table->unsignedBigInteger('reversed_entry_number')->nullable();
                $table->unsignedSmallInteger('reversed_fiscal_year')->nullable();
                $table->text('justification')->nullable();
                $table->enum('status', ['draft', 'validated'])->default('draft');
                $table->timestamp('validated_at')->nullable();
                $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['fiscal_year', 'entry_number', 'line_number'], 'uniq_ae_fy_entry_line');
                $table->index(['fiscal_year', 'status', 'entry_number'], 'idx_ae_fy_status_entry');
                $table->index(['source_type', 'source_id', 'fiscal_year'], 'idx_ae_source');
                $table->index(['journal_id', 'entry_date'], 'idx_ae_journal_date');
                $table->index(['general_account_code', 'fiscal_year'], 'idx_ae_account');
                $table->index(['reversed_fiscal_year', 'reversed_entry_number'], 'idx_ae_reversed');
            });
        }

        if (!Schema::hasTable('accounting_fec_settings')) {
            Schema::create('accounting_fec_settings', function (Blueprint $table) {
                $table->id();
                $table->string('separator', 8)->default(';');
                $table->string('encoding', 32)->default('UTF-8');
                $table->string('decimal_separator', 4)->default(',');
                $table->string('date_format', 16)->default('YYYYMMDD');
                $table->string('filename_pattern', 160)->default('FEC-{ice}-{year}.csv');
                $table->boolean('allow_partial_export')->default(false);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('accounting_fec_exports')) {
            Schema::create('accounting_fec_exports', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('fiscal_year');
                $table->enum('export_mode', ['complete', 'partial'])->default('complete');
                $table->string('filename', 255);
                $table->string('separator', 8);
                $table->string('encoding', 32);
                $table->unsignedInteger('entry_count');
                $table->unsignedInteger('line_count');
                $table->char('file_sha256', 64);
                $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('exported_at')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['fiscal_year', 'exported_at'], 'idx_afe_fy_exported');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_fec_exports');
        Schema::dropIfExists('accounting_fec_settings');
        Schema::dropIfExists('accounting_entries');
        Schema::dropIfExists('accounting_entry_sequences');
        Schema::dropIfExists('accounting_account_mappings');
        Schema::dropIfExists('accounting_journals');
        Schema::dropIfExists('accounting_accounts');
    }
};
