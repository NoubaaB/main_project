<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['suppliers', 'clients'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'bank_name')) {
                    $table->string('bank_name', 120)->nullable()->after('ice');
                }
                if (!Schema::hasColumn($tableName, 'bank_agency')) {
                    $table->string('bank_agency', 120)->nullable()->after('bank_name');
                }
                if (!Schema::hasColumn($tableName, 'bank_account_holder')) {
                    $table->string('bank_account_holder', 150)->nullable()->after('bank_agency');
                }
                if (!Schema::hasColumn($tableName, 'rib')) {
                    $table->string('rib', 60)->nullable()->after('bank_account_holder');
                }
                if (!Schema::hasColumn($tableName, 'iban')) {
                    $table->string('iban', 60)->nullable()->after('rib');
                }
                if (!Schema::hasColumn($tableName, 'swift_code')) {
                    $table->string('swift_code', 30)->nullable()->after('iban');
                }
                if (!Schema::hasColumn($tableName, 'payment_delay_days')) {
                    $table->unsignedInteger('payment_delay_days')->nullable()->after('swift_code');
                }
            });
        }

        foreach (['supplier_invoices', 'client_invoices'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'due_date')) {
                    $table->date('due_date')->nullable()->after('date');
                }
                if (!Schema::hasColumn($tableName, 'payment_delay_days')) {
                    $table->unsignedInteger('payment_delay_days')->nullable()->after('due_date');
                }
            });
        }
    }

    public function down(): void
    {
        $partnerCols = [
            'bank_name',
            'bank_agency',
            'bank_account_holder',
            'rib',
            'iban',
            'swift_code',
            'payment_delay_days',
        ];

        foreach (['suppliers', 'clients'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $partnerCols) {
                $existing = array_values(array_filter($partnerCols, fn ($c) => Schema::hasColumn($tableName, $c)));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });
        }

        $invoiceCols = ['due_date', 'payment_delay_days'];

        foreach (['supplier_invoices', 'client_invoices'] as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $invoiceCols) {
                $existing = array_values(array_filter($invoiceCols, fn ($c) => Schema::hasColumn($tableName, $c)));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });
        }
    }
};
