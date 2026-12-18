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
                if (!Schema::hasColumn('warehouse_balances', 'entry_bon')) {
                    $table->string('entry_bon', 120)
                        ->nullable()
                        ->after('reception_tracking_number')
                        ->comment('Normalized Stage 7 entry bon number for this lot');
                }
                if (!Schema::hasColumn('warehouse_balances', 'bon_uniqueness_key')) {
                    $table->string('bon_uniqueness_key', 255)
                        ->nullable()
                        ->after('entry_bon')
                        ->comment('Unique key warehouse:stockable_type:stockable_id:UPPER(entry_bon); NULL for legacy duplicate/unresolved rows');
                }
                if (!Schema::hasColumn('warehouse_balances', 'bon_resolution_status')) {
                    $table->string('bon_resolution_status', 32)
                        ->default('resolved')
                        ->after('bon_uniqueness_key')
                        ->comment('resolved | legacy_duplicate | unresolved_missing');
                }
                if (!Schema::hasColumn('warehouse_balances', 'lock_version')) {
                    $table->unsignedBigInteger('lock_version')
                        ->default(1)
                        ->after('is_finished')
                        ->comment('Monotonic optimistic concurrency lock version');
                }
                if (!Schema::hasColumn('warehouse_balances', 'input_lot_links')) {
                    $table->json('input_lot_links')
                        ->nullable()
                        ->after('lock_version')
                        ->comment('Optional JSON links to consumed input lots when produced via processing');
                }
                if (!Schema::hasColumn('warehouse_balances', 'created_by')) {
                    $table->unsignedBigInteger('created_by')
                        ->nullable()
                        ->after('input_lot_links')
                        ->comment('Actor user ID who recorded this lot');
                }
            });

            Schema::table('warehouse_balances', function (Blueprint $table) {
                if (!$this->indexExists('warehouse_balances', 'uniq_wb_bon_uniqueness_key')) {
                    $table->unique('bon_uniqueness_key', 'uniq_wb_bon_uniqueness_key');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_stockable_entry_bon')) {
                    $table->index(['stockable_type', 'stockable_id', 'entry_bon'], 'idx_wb_stockable_entry_bon');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_wh_stockable_entry_bon')) {
                    $table->index(['warehouse_id', 'stockable_type', 'stockable_id', 'entry_bon'], 'idx_wb_wh_stockable_entry_bon');
                }
                if (!$this->indexExists('warehouse_balances', 'idx_wb_bon_resolution_status')) {
                    $table->index('bon_resolution_status', 'idx_wb_bon_resolution_status');
                }
            });
        }

        $detailTables = [
            'detail_charges' => 'dc',
            'detail_productions' => 'dp',
            'detail_shippings' => 'ds',
            'detail_warehouse_transfers' => 'dwt',
            'detail_inventories' => 'di',
        ];

        foreach ($detailTables as $tableName => $prefix) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'selected_balance_id')) {
                    $table->unsignedBigInteger('selected_balance_id')
                        ->nullable()
                        ->comment('User-selected source lot (warehouse_balances.id) for exits or linked entry lot');
                }
                if (!Schema::hasColumn($tableName, 'entry_bon')) {
                    $table->string('entry_bon', 120)
                        ->nullable()
                        ->comment('Entry bon number associated with this detail line');
                }
            });

            $idxName = "idx_{$prefix}_selected_balance_id";
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $idxName) {
                if (!$this->indexExists($tableName, $idxName)) {
                    $table->index('selected_balance_id', $idxName);
                }
            });
        }
    }

    public function down(): void
    {
        $detailTables = [
            'detail_charges' => 'dc',
            'detail_productions' => 'dp',
            'detail_shippings' => 'ds',
            'detail_warehouse_transfers' => 'dwt',
            'detail_inventories' => 'di',
        ];

        foreach ($detailTables as $tableName => $prefix) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            $idxName = "idx_{$prefix}_selected_balance_id";
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $idxName) {
                if ($this->indexExists($tableName, $idxName)) {
                    $table->dropIndex($idxName);
                }
            });

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $cols = [];
                if (Schema::hasColumn($tableName, 'entry_bon')) {
                    $cols[] = 'entry_bon';
                }
                if (Schema::hasColumn($tableName, 'selected_balance_id')) {
                    $cols[] = 'selected_balance_id';
                }
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('warehouse_balances')) {
            Schema::table('warehouse_balances', function (Blueprint $table) {
                foreach ([
                    'uniq_wb_bon_uniqueness_key',
                    'idx_wb_stockable_entry_bon',
                    'idx_wb_wh_stockable_entry_bon',
                    'idx_wb_bon_resolution_status',
                ] as $idx) {
                    if ($this->indexExists('warehouse_balances', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });

            Schema::table('warehouse_balances', function (Blueprint $table) {
                $cols = [];
                foreach ([
                    'created_by',
                    'input_lot_links',
                    'lock_version',
                    'bon_resolution_status',
                    'bon_uniqueness_key',
                    'entry_bon',
                ] as $col) {
                    if (Schema::hasColumn('warehouse_balances', $col)) {
                        $cols[] = $col;
                    }
                }
                if (!empty($cols)) {
                    $table->dropColumn($cols);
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
