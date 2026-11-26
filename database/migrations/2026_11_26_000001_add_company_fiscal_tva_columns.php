<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('charges')) {
            Schema::table('charges', function (Blueprint $table) {
                if (!Schema::hasColumn('charges', 'tva_rate')) {
                    $table->decimal('tva_rate', 5, 2)->default(0.00)->after('total_price');
                }
                if (!Schema::hasColumn('charges', 'tva_amount')) {
                    $table->decimal('tva_amount', 15, 2)->default(0.00)->after('tva_rate');
                }
                if (!Schema::hasColumn('charges', 'total_ttc')) {
                    $table->decimal('total_ttc', 15, 2)->nullable()->after('tva_amount');
                }
            });
        }

        if (Schema::hasTable('shippings')) {
            Schema::table('shippings', function (Blueprint $table) {
                if (!Schema::hasColumn('shippings', 'tva_rate')) {
                    $table->decimal('tva_rate', 5, 2)->default(0.00)->after('total_price');
                }
                if (!Schema::hasColumn('shippings', 'tva_amount')) {
                    $table->decimal('tva_amount', 15, 2)->default(0.00)->after('tva_rate');
                }
                if (!Schema::hasColumn('shippings', 'total_ttc')) {
                    $table->decimal('total_ttc', 15, 2)->nullable()->after('tva_amount');
                }
            });
        }

        if (Schema::hasTable('client_invoices')) {
            Schema::table('client_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('client_invoices', 'tax_percentage')) {
                    $table->decimal('tax_percentage', 5, 2)->default(0.00)->after('total_price');
                }
                if (!Schema::hasColumn('client_invoices', 'tva_amount')) {
                    $table->decimal('tva_amount', 15, 2)->default(0.00)->after('tax_percentage');
                }
                if (!Schema::hasColumn('client_invoices', 'subtotal_ht')) {
                    $table->decimal('subtotal_ht', 15, 2)->nullable()->after('tva_amount');
                }
                if (!Schema::hasColumn('client_invoices', 'total_ttc')) {
                    $table->decimal('total_ttc', 15, 2)->nullable()->after('subtotal_ht');
                }
            });
        }

        if (Schema::hasTable('supplier_invoices')) {
            Schema::table('supplier_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('supplier_invoices', 'tax_percentage')) {
                    $table->decimal('tax_percentage', 5, 2)->default(0.00)->after('total_price');
                }
                if (!Schema::hasColumn('supplier_invoices', 'tva_amount')) {
                    $table->decimal('tva_amount', 15, 2)->default(0.00)->after('tax_percentage');
                }
                if (!Schema::hasColumn('supplier_invoices', 'subtotal_ht')) {
                    $table->decimal('subtotal_ht', 15, 2)->nullable()->after('tva_amount');
                }
                if (!Schema::hasColumn('supplier_invoices', 'total_ttc')) {
                    $table->decimal('total_ttc', 15, 2)->nullable()->after('subtotal_ht');
                }
            });
        }

        if (Schema::hasTable('storage_invoices')) {
            Schema::table('storage_invoices', function (Blueprint $table) {
                if (!Schema::hasColumn('storage_invoices', 'total_ht')) {
                    $table->decimal('total_ht', 15, 2)->nullable()->after('sejour_amount');
                }
                if (!Schema::hasColumn('storage_invoices', 'tva_rate')) {
                    $table->decimal('tva_rate', 5, 2)->default(0.00)->after('total_ht');
                }
                if (!Schema::hasColumn('storage_invoices', 'tva_amount')) {
                    $table->decimal('tva_amount', 15, 2)->default(0.00)->after('tva_rate');
                }
            });
        }

        // Seed company_city & company_origin = 'Dakhla' ONLY if both are empty/missing and rc/adress indicates Dakhla
        if (Schema::hasTable('company_settings')) {
            $settings = DB::table('company_settings')->pluck('value', 'key');
            $hasCity = !empty(trim((string) ($settings['company_city'] ?? '')));
            $hasOrigin = !empty(trim((string) ($settings['company_origin'] ?? '')));

            if (!$hasCity && !$hasOrigin) {
                $rc = strtoupper((string) ($settings['rc'] ?? ''));
                $adress = strtoupper((string) ($settings['adress'] ?? ($settings['company_address'] ?? '')));
                if (str_contains($rc, 'DAKHLA') || str_contains($adress, 'DAKHLA')) {
                    $now = now();
                    foreach (['company_city' => 'Dakhla', 'company_origin' => 'Dakhla'] as $key => $val) {
                        $exists = DB::table('company_settings')->where('key', $key)->exists();
                        if ($exists) {
                            DB::table('company_settings')->where('key', $key)->update([
                                'value' => $val,
                                'updated_at' => $now,
                            ]);
                        } else {
                            DB::table('company_settings')->insert([
                                'key' => $key,
                                'value' => $val,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }
        }
    }

    public function down(): void
    {
        $dropMap = [
            'charges' => ['tva_rate', 'tva_amount', 'total_ttc'],
            'shippings' => ['tva_rate', 'tva_amount', 'total_ttc'],
            'client_invoices' => ['tax_percentage', 'tva_amount', 'subtotal_ht', 'total_ttc'],
            'supplier_invoices' => ['tax_percentage', 'tva_amount', 'subtotal_ht', 'total_ttc'],
            'storage_invoices' => ['total_ht', 'tva_rate', 'tva_amount'],
        ];

        foreach ($dropMap as $tableName => $cols) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $cols) {
                $existing = array_values(array_filter($cols, fn ($c) => Schema::hasColumn($tableName, $c)));
                if (!empty($existing)) {
                    $table->dropColumn($existing);
                }
            });
        }
    }
};
