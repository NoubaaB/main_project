<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                if (!Schema::hasColumn('warehouses', 'client_id')) {
                    $table->foreignId('client_id')
                        ->nullable()
                        ->after('stock_type')
                        ->constrained('clients')
                        ->nullOnDelete()
                        ->comment('Optional FK to clients for client-owned / third-party stock chambers');
                }
                if (!Schema::hasColumn('warehouses', 'supplier_id')) {
                    $table->foreignId('supplier_id')
                        ->nullable()
                        ->after('client_id')
                        ->constrained('suppliers')
                        ->nullOnDelete()
                        ->comment('Optional FK to suppliers for supplier-linked / partner stock chambers');
                }
            });

            Schema::table('warehouses', function (Blueprint $table) {
                if (!$this->indexExists('warehouses', 'wh_client_id_idx')) {
                    $table->index('client_id', 'wh_client_id_idx');
                }
                if (!$this->indexExists('warehouses', 'wh_supplier_id_idx')) {
                    $table->index('supplier_id', 'wh_supplier_id_idx');
                }
                if (!$this->indexExists('warehouses', 'wh_stock_partner_idx')) {
                    $table->index(['stock_type', 'client_id', 'supplier_id'], 'wh_stock_partner_idx');
                }
            });
        }

        if (Schema::hasTable('fish_type_waps') && Schema::hasColumn('fish_type_waps', 'warehouse_id')) {
            $driver = DB::getDriverName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->dropWarehouseForeignKeysOnMySql('fish_type_waps', 'warehouse_id');
                DB::statement('ALTER TABLE `fish_type_waps` MODIFY COLUMN `warehouse_id` BIGINT UNSIGNED NULL');
                Schema::table('fish_type_waps', function (Blueprint $table) {
                    $table->foreign('warehouse_id', 'fish_type_waps_warehouse_id_foreign')
                        ->references('id')
                        ->on('warehouses')
                        ->nullOnDelete();
                });
            } elseif ($driver === 'sqlite') {
                Schema::table('fish_type_waps', function (Blueprint $table) {
                    $table->unsignedBigInteger('warehouse_id')->nullable()->change();
                });
            } else {
                Schema::table('fish_type_waps', function (Blueprint $table) {
                    $table->unsignedBigInteger('warehouse_id')->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fish_type_waps') && Schema::hasColumn('fish_type_waps', 'warehouse_id')) {
            $driver = DB::getDriverName();

            // Remove global (warehouse_id IS NULL) rows before restoring NOT NULL
            DB::table('fish_type_waps')->whereNull('warehouse_id')->delete();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $this->dropWarehouseForeignKeysOnMySql('fish_type_waps', 'warehouse_id');
                DB::statement('ALTER TABLE `fish_type_waps` MODIFY COLUMN `warehouse_id` BIGINT UNSIGNED NOT NULL');
                Schema::table('fish_type_waps', function (Blueprint $table) {
                    $table->foreign('warehouse_id', 'fish_type_waps_warehouse_id_foreign')
                        ->references('id')
                        ->on('warehouses')
                        ->nullOnDelete();
                });
            } else {
                Schema::table('fish_type_waps', function (Blueprint $table) {
                    $table->unsignedBigInteger('warehouse_id')->nullable(false)->change();
                });
            }
        }

        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                foreach (['wh_stock_partner_idx', 'wh_client_id_idx', 'wh_supplier_id_idx'] as $idx) {
                    if ($this->indexExists('warehouses', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });

            if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                $this->dropWarehouseForeignKeysOnMySql('warehouses', 'client_id');
                $this->dropWarehouseForeignKeysOnMySql('warehouses', 'supplier_id');
            } else {
                Schema::table('warehouses', function (Blueprint $table) {
                    if (Schema::hasColumn('warehouses', 'client_id')) {
                        try {
                            $table->dropForeign(['client_id']);
                        } catch (\Throwable $e) {
                        }
                    }
                    if (Schema::hasColumn('warehouses', 'supplier_id')) {
                        try {
                            $table->dropForeign(['supplier_id']);
                        } catch (\Throwable $e) {
                        }
                    }
                });
            }

            Schema::table('warehouses', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('warehouses', 'supplier_id')) {
                    $cols[] = 'supplier_id';
                }
                if (Schema::hasColumn('warehouses', 'client_id')) {
                    $cols[] = 'client_id';
                }
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }

    private function dropWarehouseForeignKeysOnMySql(string $table, string $column): void
    {
        $constraints = DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$table, $column]
        );

        foreach ($constraints as $row) {
            $name = $row->CONSTRAINT_NAME ?? null;
            if ($name) {
                DB::statement("ALTER TABLE `{$table}` DROP FOREIGN KEY `{$name}`");
            }
        }
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $result = DB::select(
                'SELECT COUNT(1) AS cnt FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
                [$table, $indexName]
            );
            return !empty($result) && (int) $result[0]->cnt > 0;
        }

        if ($driver === 'sqlite') {
            $indexes = DB::select("PRAGMA index_list(\"{$table}\")");
            foreach ($indexes as $idx) {
                if (($idx->name ?? '') === $indexName) {
                    return true;
                }
            }
        }

        return false;
    }
};
