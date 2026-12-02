<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('warehouse_balances')) {
            Schema::table('warehouse_balances', function (Blueprint $table) {
                if (!$this->indexExists('warehouse_balances', 'idx_wb_op_del_rem_date')) {
                    $table->index(['warehouse_operation', 'deleted_at', 'remaining_weight', 'date'], 'idx_wb_op_del_rem_date');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_wh_op_del_rem_date')) {
                    $table->index(['warehouse_id', 'warehouse_operation', 'deleted_at', 'remaining_weight', 'date'], 'idx_wb_wh_op_del_rem_date');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_op_del_date_wh')) {
                    $table->index(['warehouse_operation', 'deleted_at', 'date', 'warehouse_id'], 'idx_wb_op_del_date_wh');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_op_del_track')) {
                    $table->index(['warehouse_operation', 'deleted_at', 'reception_tracking_number'], 'idx_wb_op_del_track');
                }
            });
        }

        if (Schema::hasTable('warehouse_balance_operations')) {
            Schema::table('warehouse_balance_operations', function (Blueprint $table) {
                if (!$this->indexExists('warehouse_balance_operations', 'idx_wbo_del_date_bal')) {
                    $table->index(['deleted_at', 'date', 'warehouse_balance_id'], 'idx_wbo_del_date_bal');
                }
                if (!$this->indexExists('warehouse_balance_operations', 'idx_wbo_bal_del_src')) {
                    $table->index(['warehouse_balance_id', 'deleted_at', 'source_type'], 'idx_wbo_bal_del_src');
                }
                if (!$this->indexExists('warehouse_balance_operations', 'idx_wbo_src_del')) {
                    $table->index(['source_type', 'source_id', 'deleted_at'], 'idx_wbo_src_del');
                }
            });
        }

        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                if (!$this->indexExists('warehouses', 'idx_wh_del_stock_id')) {
                    $table->index(['deleted_at', 'stock_type', 'id'], 'idx_wh_del_stock_id');
                }
            });
        }

        if (Schema::hasTable('sejour_rates')) {
            Schema::table('sejour_rates', function (Blueprint $table) {
                if (!$this->indexExists('sejour_rates', 'idx_sr_del_wh_start')) {
                    $table->index(['deleted_at', 'warehouse_id', 'start_date'], 'idx_sr_del_wh_start');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('warehouse_balances')) {
            Schema::table('warehouse_balances', function (Blueprint $table) {
                foreach ([
                    'idx_wb_op_del_rem_date',
                    'idx_wb_wh_op_del_rem_date',
                    'idx_wb_op_del_date_wh',
                    'idx_wb_op_del_track',
                ] as $idx) {
                    if ($this->indexExists('warehouse_balances', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });
        }

        if (Schema::hasTable('warehouse_balance_operations')) {
            Schema::table('warehouse_balance_operations', function (Blueprint $table) {
                foreach ([
                    'idx_wbo_del_date_bal',
                    'idx_wbo_bal_del_src',
                    'idx_wbo_src_del',
                ] as $idx) {
                    if ($this->indexExists('warehouse_balance_operations', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });
        }

        if (Schema::hasTable('warehouses')) {
            Schema::table('warehouses', function (Blueprint $table) {
                if ($this->indexExists('warehouses', 'idx_wh_del_stock_id')) {
                    $table->dropIndex('idx_wh_del_stock_id');
                }
            });
        }

        if (Schema::hasTable('sejour_rates')) {
            Schema::table('sejour_rates', function (Blueprint $table) {
                if ($this->indexExists('sejour_rates', 'idx_sr_del_wh_start')) {
                    $table->dropIndex('idx_sr_del_wh_start');
                }
            });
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
