<?php

namespace App\Console\Commands;

use App\Models\StockLotMovement;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Services\Stock\StockLotLedgerService;
use App\Services\WarehouseCacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillStockLotLedgerCommand extends Command
{
    protected $signature = 'stock:backfill-lot-ledger
        {--dry-run : Analyze and emit report without mutating the database}
        {--chunk=1000 : Batch size for bulk inserts/updates}
        {--report-path= : Optional file path to write JSON unresolved-bon & reconciliation report}
        {--rollback : Roll back backfilled ledger rows and reset backfill columns on warehouse_balances}';

    protected $description = 'Deterministically backfill Stage 7 lot tracking fields and append-only stock_lot_movements from existing warehouse_balances & warehouse_balance_operations (idempotent, never fabricates missing bons).';

    public function handle(StockLotLedgerService $ledgerService): int
    {
        if ($this->option('rollback')) {
            return $this->handleRollback($ledgerService);
        }

        $dryRun = (bool) $this->option('dry-run');
        $chunkSize = max(100, min(5000, (int) $this->option('chunk')));
        $reportPath = $this->option('report-path');

        $this->info($dryRun
            ? '[DRY-RUN] Analyzing warehouse_balances & warehouse_balance_operations for Stage 7 backfill...'
            : 'Executing deterministic Stage 7 stock lot ledger backfill...');

        // 1. Load active merchandise warehouse IDs
        $merchandiseWhIds = DB::table('warehouses')
            ->whereIn('stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        if (empty($merchandiseWhIds)) {
            $this->warn('No merchandise warehouses found.');
            return self::SUCCESS;
        }

        // 2. Scan all active stock_in balances in merchandise warehouses to classify bons deterministically
        $balances = DB::table('warehouse_balances')
            ->whereNull('deleted_at')
            ->where('warehouse_operation', 'stock_in')
            ->whereIn('warehouse_id', $merchandiseWhIds)
            ->orderBy('id', 'asc')
            ->get([
                'id',
                'warehouse_id',
                'stockable_type',
                'stockable_id',
                'reception_tracking_number',
                'entry_bon',
                'bon_uniqueness_key',
                'bon_resolution_status',
                'date',
                'total_weight',
                'remaining_weight',
                'package_count',
                'unit_price',
                'total_price',
                'source_type',
                'source_id',
                'created_by',
                'created_at',
            ]);

        // Group by canonical (warehouse_id, clean_type, stockable_id, UPPER(normalized_bon)) to detect duplicates
        $keyCounts = [];
        $parsedById = [];
        $unresolvedMissingSamples = [];
        $duplicateGroupSamples = [];

        foreach ($balances as $b) {
            $cleanType = WarehouseBalance::normalizeStockableType((string) $b->stockable_type);
            $normBon = WarehouseBalance::normalizeBon($b->entry_bon ?: $b->reception_tracking_number);
            $key = $normBon !== null
                ? WarehouseBalance::buildBonUniquenessKey((int) $b->warehouse_id, $cleanType, (int) $b->stockable_id, $normBon)
                : null;

            $parsedById[(int) $b->id] = [
                'row' => $b,
                'clean_type' => $cleanType,
                'entry_bon' => $normBon,
                'key' => $key,
            ];

            if ($key !== null) {
                $keyCounts[$key] = ($keyCounts[$key] ?? 0) + 1;
            }
        }

        // Pre-fetch existing backfilled entry balance IDs and operation IDs for strict idempotency
        $existingEntryLotIds = DB::table('stock_lot_movements')
            ->whereIn('movement_type', StockLotMovement::ENTRY_TYPES)
            ->pluck('warehouse_balance_id')
            ->mapWithKeys(static fn ($id) => [(int) $id => true])
            ->all();

        $existingOpIds = DB::table('stock_lot_movements')
            ->whereNotNull('warehouse_balance_operation_id')
            ->pluck('warehouse_balance_operation_id')
            ->mapWithKeys(static fn ($id) => [(int) $id => true])
            ->all();

        $resolvedCount = 0;
        $legacyDuplicateCount = 0;
        $unresolvedMissingCount = 0;
        $lotUpdatesNeeded = 0;
        $entriesToInsert = [];
        $lotUpdates = [];
        $nowStr = now()->toDateTimeString();

        $dupGroupsRecorded = [];

        foreach ($parsedById as $lotId => $info) {
            $b = $info['row'];
            $cleanType = $info['clean_type'];
            $entryBon = $info['entry_bon'];
            $key = $info['key'];

            if ($entryBon === null) {
                $status = WarehouseBalance::BON_STATUS_UNRESOLVED_MISSING;
                $finalKey = null;
                $unresolvedMissingCount++;
                if (count($unresolvedMissingSamples) < 100) {
                    $unresolvedMissingSamples[] = [
                        'warehouse_balance_id' => $lotId,
                        'warehouse_id' => (int) $b->warehouse_id,
                        'stockable_type' => $cleanType,
                        'stockable_id' => (int) $b->stockable_id,
                        'date' => substr((string) $b->date, 0, 10),
                        'total_weight' => round((float) $b->total_weight, 2),
                        'remaining_weight' => round((float) $b->remaining_weight, 2),
                        'source_type' => $b->source_type,
                        'source_id' => $b->source_id ? (int) $b->source_id : null,
                    ];
                }
            } elseif (($keyCounts[$key] ?? 0) > 1) {
                $status = WarehouseBalance::BON_STATUS_LEGACY_DUPLICATE;
                $finalKey = null;
                $legacyDuplicateCount++;
                if (!isset($dupGroupsRecorded[$key]) && count($duplicateGroupSamples) < 100) {
                    $dupGroupsRecorded[$key] = true;
                    $duplicateGroupSamples[] = [
                        'key' => $key,
                        'warehouse_id' => (int) $b->warehouse_id,
                        'stockable_type' => $cleanType,
                        'stockable_id' => (int) $b->stockable_id,
                        'entry_bon' => $entryBon,
                        'duplicate_rows_count' => $keyCounts[$key],
                    ];
                }
            } else {
                $status = WarehouseBalance::BON_STATUS_RESOLVED;
                $finalKey = $key;
                $resolvedCount++;
            }

            if ($b->entry_bon !== $entryBon
                || $b->bon_uniqueness_key !== $finalKey
                || $b->bon_resolution_status !== $status) {
                $lotUpdatesNeeded++;
                $lotUpdates[] = [
                    'id' => $lotId,
                    'entry_bon' => $entryBon,
                    'bon_uniqueness_key' => $finalKey,
                    'bon_resolution_status' => $status,
                ];
            }

            if (!isset($existingEntryLotIds[$lotId])) {
                $entryType = str_contains((string) $b->source_type, 'Transfer')
                    ? StockLotMovement::TYPE_TRANSFER_IN
                    : StockLotMovement::TYPE_ENTRY;
                $initWeight = round((float) $b->total_weight, 2);
                $initPkgs = round((float) $b->package_count, 2);

                $entriesToInsert[] = [
                    'warehouse_balance_id' => $lotId,
                    'warehouse_id' => (int) $b->warehouse_id,
                    'stockable_type' => $cleanType,
                    'stockable_id' => (int) $b->stockable_id,
                    'entry_bon' => $entryBon,
                    'movement_type' => $entryType,
                    'signed_weight' => $initWeight,
                    'signed_packages' => $initPkgs,
                    'unit_price' => round((float) ($b->unit_price ?? 0), 2),
                    'total_price' => round((float) ($b->total_price ?? 0), 2),
                    'movement_date' => substr((string) $b->date, 0, 10),
                    'reference_code' => $entryBon,
                    'source_type' => $b->source_type ?: 'Legacy',
                    'source_id' => $b->source_id ? (int) $b->source_id : null,
                    'warehouse_balance_operation_id' => null,
                    'reversed_movement_id' => null,
                    'reversal_reason' => null,
                    'actor_id' => $b->created_by ? (int) $b->created_by : null,
                    'balance_after_weight' => $initWeight,
                    'balance_after_packages' => $initPkgs,
                    'metadata' => null,
                    'is_backfilled' => true,
                    'created_at' => $b->created_at ?: $nowStr,
                ];
            }
        }

        // 3. Scan active warehouse_balance_operations for active merchandise balances
        $runningWeightByLot = [];
        $runningPkgsByLot = [];
        foreach ($parsedById as $lotId => $info) {
            $runningWeightByLot[$lotId] = round((float) $info['row']->total_weight, 2);
            $runningPkgsByLot[$lotId] = round((float) $info['row']->package_count, 2);
        }

        $opsPlanned = 0;
        $opsInserted = 0;
        $opsScanned = 0;
        $entriesInserted = 0;
        $lotsUpdated = 0;

        if (!$dryRun) {
            foreach (array_chunk($lotUpdates, 500) as $batch) {
                DB::transaction(function () use ($batch, &$lotsUpdated): void {
                    $ids = [];
                    $bonCases = [];
                    $keyCases = [];
                    $statusCases = [];
                    $bonBindings = [];
                    $keyBindings = [];
                    $statusBindings = [];

                    foreach ($batch as $u) {
                        $id = (int) $u['id'];
                        $ids[] = $id;
                        $bonCases[] = 'WHEN ? THEN ?';
                        $bonBindings[] = $id;
                        $bonBindings[] = $u['entry_bon'];
                        $keyCases[] = 'WHEN ? THEN ?';
                        $keyBindings[] = $id;
                        $keyBindings[] = $u['bon_uniqueness_key'];
                        $statusCases[] = 'WHEN ? THEN ?';
                        $statusBindings[] = $id;
                        $statusBindings[] = $u['bon_resolution_status'];
                    }

                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $sql = 'UPDATE warehouse_balances SET '
                        . 'entry_bon = CASE id ' . implode(' ', $bonCases) . ' END, '
                        . 'bon_uniqueness_key = CASE id ' . implode(' ', $keyCases) . ' END, '
                        . 'bon_resolution_status = CASE id ' . implode(' ', $statusCases) . ' END '
                        . "WHERE id IN ({$placeholders})";

                    DB::update($sql, array_merge($bonBindings, $keyBindings, $statusBindings, $ids));
                    $lotsUpdated += count($batch);
                });
            }

            foreach (array_chunk($entriesToInsert, $chunkSize) as $batch) {
                DB::transaction(function () use ($batch, &$entriesInserted): void {
                    DB::table('stock_lot_movements')->insert($batch);
                    $entriesInserted += count($batch);
                });
            }
        }

        $opsRows = DB::table('warehouse_balance_operations as wbo')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
            ->whereNull('wbo.deleted_at')
            ->whereNull('wb.deleted_at')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereIn('wb.warehouse_id', $merchandiseWhIds)
            ->orderBy('wbo.warehouse_balance_id', 'asc')
            ->orderBy('wbo.date', 'asc')
            ->orderBy('wbo.id', 'asc')
            ->get([
                'wbo.id',
                'wbo.warehouse_balance_id',
                'wbo.date',
                'wbo.weight',
                'wbo.package_count',
                'wbo.unit_price',
                'wbo.total_price',
                'wbo.source_type',
                'wbo.source_id',
                'wbo.client_name',
                'wbo.created_at',
            ]);

        $chunkBuffer = [];
        foreach ($opsRows as $op) {
            $opsScanned++;
            $lotId = (int) $op->warehouse_balance_id;
            if (!isset($parsedById[$lotId])) {
                continue;
            }

            $opW = round((float) $op->weight, 2);
            $opP = round((float) $op->package_count, 2);
            $runningWeightByLot[$lotId] = round(($runningWeightByLot[$lotId] ?? 0.0) - $opW, 2);
            $runningPkgsByLot[$lotId] = round(($runningPkgsByLot[$lotId] ?? 0.0) - $opP, 2);

            if (isset($existingOpIds[(int) $op->id])) {
                continue;
            }

            $info = $parsedById[$lotId];
            $b = $info['row'];
            $movType = StockLotLedgerService::mapLegacyOperationType((string) ($op->source_type ?? ''));

            $opsPlanned++;
            if (!$dryRun) {
                $chunkBuffer[] = [
                    'warehouse_balance_id' => $lotId,
                    'warehouse_id' => (int) $b->warehouse_id,
                    'stockable_type' => $info['clean_type'],
                    'stockable_id' => (int) $b->stockable_id,
                    'entry_bon' => $info['entry_bon'],
                    'movement_type' => $movType,
                    'signed_weight' => -$opW,
                    'signed_packages' => -$opP,
                    'unit_price' => round((float) ($op->unit_price ?? 0), 2),
                    'total_price' => round((float) ($op->total_price ?? 0), 2),
                    'movement_date' => substr((string) $op->date, 0, 10),
                    'reference_code' => $info['entry_bon'],
                    'source_type' => $op->source_type ?: 'Legacy',
                    'source_id' => $op->source_id ? (int) $op->source_id : null,
                    'warehouse_balance_operation_id' => (int) $op->id,
                    'reversed_movement_id' => null,
                    'reversal_reason' => null,
                    'actor_id' => null,
                    'balance_after_weight' => max(0.0, $runningWeightByLot[$lotId]),
                    'balance_after_packages' => max(0.0, $runningPkgsByLot[$lotId]),
                    'metadata' => $op->client_name ? json_encode(['client_name' => $op->client_name], JSON_UNESCAPED_UNICODE) : null,
                    'is_backfilled' => true,
                    'created_at' => $op->created_at ?: $nowStr,
                ];

                if (count($chunkBuffer) >= $chunkSize) {
                    $toInsert = $chunkBuffer;
                    $chunkBuffer = [];
                    DB::transaction(function () use ($toInsert, &$opsInserted): void {
                        DB::table('stock_lot_movements')->insert($toInsert);
                        $opsInserted += count($toInsert);
                    });
                }
            }
        }
        unset($opsRows);

        if (!$dryRun && !empty($chunkBuffer)) {
            DB::transaction(function () use ($chunkBuffer, &$opsInserted): void {
                DB::table('stock_lot_movements')->insert($chunkBuffer);
                $opsInserted += count($chunkBuffer);
            });
        }

        if (!$dryRun) {
            WarehouseCacheService::bumpVersion();
        }

        $reconciliation = $ledgerService->getReconciliationSummary();

        $report = [
            'mode' => $dryRun ? 'dry_run' : 'executed',
            'timestamp' => now()->toIso8601String(),
            'scanned' => [
                'balances' => count($parsedById),
                'operations' => $opsScanned,
            ],
            'classification' => [
                'resolved' => $resolvedCount,
                'legacy_duplicate_rows' => $legacyDuplicateCount,
                'legacy_duplicate_groups' => count(array_filter($keyCounts, static fn (int $c) => $c > 1)),
                'unresolved_missing' => $unresolvedMissingCount,
            ],
            'planned_or_applied' => [
                'lot_updates_needed' => $lotUpdatesNeeded,
                'lot_updates_applied' => $lotsUpdated,
                'entry_movements_planned' => count($entriesToInsert),
                'entry_movements_inserted' => $entriesInserted,
                'exit_movements_planned' => $opsPlanned,
                'exit_movements_inserted' => $opsInserted,
            ],
            'reconciliation' => $reconciliation,
            'unresolved_missing_samples' => $unresolvedMissingSamples,
            'legacy_duplicate_group_samples' => $duplicateGroupSamples,
        ];

        $this->line(json_encode([
            'mode' => $report['mode'],
            'scanned' => $report['scanned'],
            'classification' => $report['classification'],
            'planned_or_applied' => $report['planned_or_applied'],
            'reconciliation' => $report['reconciliation'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if (is_string($reportPath) && trim($reportPath) !== '') {
            $dir = dirname($reportPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $this->info("Full unresolved-bon & reconciliation report written to: {$reportPath}");
        }

        if (!$dryRun && !$reconciliation['reconciled']) {
            $this->error('Reconciliation mismatch detected! Delta: ' . json_encode($reconciliation['delta']));
            return self::FAILURE;
        }

        $this->info($dryRun ? '[DRY-RUN] Analysis complete.' : 'Backfill completed and 100% reconciled (delta = 0.00).');
        return self::SUCCESS;
    }

    protected function handleRollback(StockLotLedgerService $ledgerService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $backfilledCount = (int) DB::table('stock_lot_movements')->where('is_backfilled', true)->count();

        if ($dryRun) {
            $this->info("[DRY-RUN ROLLBACK] Would delete {$backfilledCount} backfilled stock_lot_movements rows and reset backfill columns on warehouse_balances.");
            return self::SUCCESS;
        }

        $deleted = StockLotMovement::withoutImmutabilityGuard(function (): int {
            return DB::transaction(function (): int {
                $count = DB::table('stock_lot_movements')
                    ->where('is_backfilled', true)
                    ->delete();

                DB::table('warehouse_balances')
                    ->whereNotExists(function ($sub): void {
                        $sub->select(DB::raw(1))
                            ->from('stock_lot_movements as m')
                            ->whereColumn('m.warehouse_balance_id', 'warehouse_balances.id')
                            ->where('m.is_backfilled', false);
                    })
                    ->update([
                        'entry_bon' => null,
                        'bon_uniqueness_key' => null,
                        'bon_resolution_status' => WarehouseBalance::BON_STATUS_RESOLVED,
                    ]);

                return $count;
            });
        });

        WarehouseCacheService::bumpVersion();
        $this->info("Rollback complete: deleted {$deleted} backfilled ledger rows and reset backfill metadata.");
        $this->line(json_encode($ledgerService->getReconciliationSummary(), JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
