<?php

namespace App\Services\Stock;

use App\Events\ModelChanged;
use App\Exceptions\OptimisticLockConflictException;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\GuanoType;
use App\Models\PackageType;
use App\Models\StockLotMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Services\WarehouseCacheService;
use App\Services\WarehouseValuationService;
use App\Support\DetailStockRegimeValidator;
use App\Support\TransactionAfterCommit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockLotLedgerService
{
    public function __construct(
        protected ?WarehouseValuationService $valuationService = null
    ) {
        $this->valuationService ??= app(WarehouseValuationService::class);
    }

    /**
     * Record a new stock entry lot + immutable opening ledger movement.
     *
     * @param  array<string, mixed> $payload
     * @param  array<string, mixed> $options
     * @return array{lot: WarehouseBalance, movement: StockLotMovement}
     */
    public function recordEntry(array $payload, ?User $actor = null, array $options = []): array
    {
        $warehouseId = (int) ($payload['warehouse_id'] ?? 0);
        if ($warehouseId <= 0) {
            throw ValidationException::withMessages([
                'warehouse_id' => ['Warehouse is required for a stock entry.'],
            ]);
        }
        $warehouse = $this->resolveMerchandiseWarehouse($warehouseId);

        $rawType = (string) ($payload['stockable_type'] ?? (isset($payload['fish_type_id']) ? 'FishType' : ''));
        $rawStockableId = (int) ($payload['stockable_id'] ?? $payload['fish_type_id'] ?? 0);
        $stockable = $this->resolveStockable($rawType, $rawStockableId);
        $isPackage = $stockable['is_package'];

        $allowLegacyBlankBon = (bool) ($options['allow_legacy_blank_bon'] ?? false);
        $allowLegacyDuplicate = (bool) ($options['allow_legacy_duplicate'] ?? false);

        $rawBon = $payload['entry_bon'] ?? $payload['bon_number'] ?? $payload['reception_tracking_number'] ?? null;
        if (is_array($rawBon)) {
            $rawBon = $rawBon[0] ?? null;
        }
        $entryBon = WarehouseBalance::normalizeBon($rawBon !== null ? (string) $rawBon : null);

        if ($entryBon === null && !$allowLegacyBlankBon) {
            throw ValidationException::withMessages([
                'entry_bon' => ['Entry bon number is required for stock entry.'],
            ]);
        }

        $weight = round((float) ($payload['weight'] ?? $payload['total_weight'] ?? (!$isPackage ? ($payload['quantity'] ?? 0) : 0)), 2);
        $packages = round((float) ($payload['package_count'] ?? $payload['nbr_box'] ?? ($isPackage ? ($payload['quantity'] ?? 0) : 0)), 2);

        if ($isPackage) {
            if ($packages <= 0) {
                throw ValidationException::withMessages([
                    'package_count' => ['Quantity (units/packages) must be greater than zero.'],
                ]);
            }
            $weight = max(0.0, $weight);
        } else {
            if ($weight <= 0) {
                throw ValidationException::withMessages([
                    'weight' => ['Entry weight must be greater than zero.'],
                ]);
            }
            $packages = max(0.0, $packages);
        }

        $movementDate = $this->normalizeDate($payload['movement_date'] ?? $payload['date'] ?? null);
        $movementType = (string) ($payload['movement_type'] ?? StockLotMovement::TYPE_ENTRY);
        if (!in_array($movementType, StockLotMovement::ENTRY_TYPES, true)) {
            $movementType = StockLotMovement::TYPE_ENTRY;
        }

        $unitPrice = round(max(0.0, (float) ($payload['unit_price'] ?? 0)), 2);
        $totalPrice = round(max(0.0, (float) ($payload['total_price'] ?? 0)), 2);
        $primaryQty = $isPackage ? $packages : $weight;

        if ($stockable['type'] === 'FishType' && empty($options['skip_wap_override'])) {
            $wap = FishTypeWap::getWapForFishType($stockable['id'], $warehouse->id, $movementDate);
            if ($wap !== null) {
                $unitPrice = round((float) $wap, 2);
                $totalPrice = round($unitPrice * $weight, 2);
            }
        }
        if ($totalPrice <= 0 && $unitPrice > 0 && $primaryQty > 0) {
            $totalPrice = round($unitPrice * $primaryQty, 2);
        } elseif ($unitPrice <= 0 && $totalPrice > 0 && $primaryQty > 0) {
            $unitPrice = round($totalPrice / $primaryQty, 2);
        }

        $referenceCode = isset($payload['reference_code']) && trim((string) $payload['reference_code']) !== ''
            ? mb_substr(trim((string) $payload['reference_code']), 0, 150)
            : $entryBon;

        $sourceType = isset($payload['source_type']) && trim((string) $payload['source_type']) !== ''
            ? trim((string) $payload['source_type'])
            : 'Manual';
        $sourceId = isset($payload['source_id']) && $payload['source_id'] !== ''
            ? (int) $payload['source_id']
            : null;

        $inputLotLinks = isset($payload['input_lot_links']) && is_array($payload['input_lot_links'])
            ? $payload['input_lot_links']
            : null;
        $metadata = isset($payload['metadata']) && is_array($payload['metadata'])
            ? $payload['metadata']
            : null;

        $result = DB::transaction(function () use (
            $warehouse,
            $stockable,
            $isPackage,
            $entryBon,
            $allowLegacyDuplicate,
            $weight,
            $packages,
            $unitPrice,
            $totalPrice,
            $movementDate,
            $movementType,
            $referenceCode,
            $sourceType,
            $sourceId,
            $inputLotLinks,
            $metadata,
            $payload,
            $actor
        ): array {
            $uniquenessKey = null;
            $resolutionStatus = WarehouseBalance::BON_STATUS_UNRESOLVED_MISSING;

            if ($entryBon !== null) {
                $uniquenessKey = WarehouseBalance::buildBonUniquenessKey(
                    (int) $warehouse->id,
                    $stockable['type'],
                    $stockable['id'],
                    $entryBon
                );
                $resolutionStatus = WarehouseBalance::BON_STATUS_RESOLVED;

                $duplicateExists = $this->lotBonExists(
                    (int) $warehouse->id,
                    $stockable['type'],
                    $stockable['id'],
                    $entryBon,
                    $uniquenessKey
                );

                if ($duplicateExists) {
                    if ($allowLegacyDuplicate) {
                        $uniquenessKey = null;
                        $resolutionStatus = WarehouseBalance::BON_STATUS_LEGACY_DUPLICATE;
                    } else {
                        throw ValidationException::withMessages([
                            'entry_bon' => [
                                sprintf(
                                    'Duplicate entry bon "%s" for %s in warehouse "%s". Each lot must have a unique entry bon per article and warehouse.',
                                    $entryBon,
                                    $stockable['name'],
                                    $warehouse->name
                                ),
                            ],
                        ]);
                    }
                }
            }

            try {
                $lot = WarehouseBalance::withoutEvents(function () use (
                    $warehouse,
                    $stockable,
                    $entryBon,
                    $uniquenessKey,
                    $resolutionStatus,
                    $movementDate,
                    $weight,
                    $totalPrice,
                    $unitPrice,
                    $packages,
                    $payload,
                    $sourceType,
                    $sourceId,
                    $inputLotLinks,
                    $actor
                ): WarehouseBalance {
                    return WarehouseBalance::create([
                        'warehouse_id' => $warehouse->id,
                        'stockable_type' => $stockable['type'],
                        'stockable_id' => $stockable['id'],
                        'reception_tracking_number' => $entryBon,
                        'entry_bon' => $entryBon,
                        'bon_uniqueness_key' => $uniquenessKey,
                        'bon_resolution_status' => $resolutionStatus,
                        'warehouse_operation' => 'stock_in',
                        'date' => $movementDate,
                        'total_weight' => $weight,
                        'remaining_weight' => $weight,
                        'total_price' => $totalPrice,
                        'unit_price' => $unitPrice,
                        'package_count' => $packages,
                        'package_type_id' => isset($payload['package_type_id']) && $payload['package_type_id'] !== ''
                            ? (int) $payload['package_type_id']
                            : ($stockable['is_package'] ? $stockable['id'] : null),
                        'supplier_name' => isset($payload['supplier_name']) && trim((string) $payload['supplier_name']) !== ''
                            ? trim((string) $payload['supplier_name'])
                            : null,
                        'origin_name' => isset($payload['origin_name']) && trim((string) $payload['origin_name']) !== ''
                            ? trim((string) $payload['origin_name'])
                            : null,
                        'fishery_name' => isset($payload['fishery_name']) && trim((string) $payload['fishery_name']) !== ''
                            ? trim((string) $payload['fishery_name'])
                            : null,
                        'client_name' => isset($payload['client_name']) && trim((string) $payload['client_name']) !== ''
                            ? trim((string) $payload['client_name'])
                            : null,
                        'source_type' => $sourceType,
                        'source_id' => $sourceId,
                        'is_finished' => false,
                        'lock_version' => 1,
                        'input_lot_links' => $inputLotLinks,
                        'created_by' => $actor?->id,
                    ]);
                });
            } catch (QueryException $qe) {
                if ($this->isUniqueConstraintViolation($qe) && $entryBon !== null) {
                    throw ValidationException::withMessages([
                        'entry_bon' => [
                            sprintf(
                                'Duplicate entry bon "%s" for %s in warehouse "%s". Each lot must have a unique entry bon per article and warehouse.',
                                $entryBon,
                                $stockable['name'],
                                $warehouse->name
                            ),
                        ],
                    ]);
                }
                throw $qe;
            }

            $movement = StockLotMovement::create([
                'warehouse_balance_id' => $lot->id,
                'warehouse_id' => $warehouse->id,
                'stockable_type' => $stockable['type'],
                'stockable_id' => $stockable['id'],
                'entry_bon' => $entryBon,
                'movement_type' => $movementType,
                'signed_weight' => $weight,
                'signed_packages' => $packages,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'movement_date' => $movementDate,
                'reference_code' => $referenceCode,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'warehouse_balance_operation_id' => null,
                'reversed_movement_id' => null,
                'reversal_reason' => null,
                'actor_id' => $actor?->id,
                'balance_after_weight' => $weight,
                'balance_after_packages' => $packages,
                'metadata' => $metadata,
                'is_backfilled' => false,
            ]);

            $warehouse->recalculateTotalWeight();

            return [
                'lot' => $lot,
                'movement' => $movement,
            ];
        });

        $this->dispatchMovementBroadcast(
            $result['movement'],
            $result['lot'],
            'created',
            $actor
        );

        return [
            'lot' => $result['lot']->fresh(['warehouse', 'stockable', 'packageType']),
            'movement' => $result['movement'],
        ];
    }

    /**
     * Record a stock exit from a user-selected lot (bon). NEVER auto-assigns FIFO.
     * Enforces MySQL SELECT ... FOR UPDATE row lock + optimistic lock_version check
     * + strict negative-stock rejection.
     *
     * @param  array<string, mixed> $payload
     * @param  array<string, mixed> $options
     * @return array{lot: WarehouseBalance, movement: StockLotMovement, operation: WarehouseBalanceOperation}
     */
    public function recordExit(array $payload, ?User $actor = null, array $options = []): array
    {
        $movementType = (string) ($payload['movement_type'] ?? StockLotMovement::TYPE_SALE_EXIT);
        $allowedExitTypes = [
            StockLotMovement::TYPE_SALE_EXIT,
            StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
            StockLotMovement::TYPE_TRANSFER_OUT,
            StockLotMovement::TYPE_ADJUSTMENT,
        ];
        if (!in_array($movementType, $allowedExitTypes, true)) {
            throw ValidationException::withMessages([
                'movement_type' => ['Invalid exit movement type. Allowed: sale_exit, production_consumption, transfer_out, adjustment.'],
            ]);
        }

        // Validate stockable upfront if explicitly supplied (catches invalid fish_type_id immediately)
        $suppliedStockable = null;
        $hasSuppliedType = isset($payload['stockable_type']) && trim((string) $payload['stockable_type']) !== '';
        $hasSuppliedId = isset($payload['stockable_id']) || isset($payload['fish_type_id']);
        if ($hasSuppliedType || $hasSuppliedId) {
            $rawType = $hasSuppliedType ? (string) $payload['stockable_type'] : 'FishType';
            $rawId = (int) ($payload['stockable_id'] ?? $payload['fish_type_id'] ?? 0);
            $suppliedStockable = $this->resolveStockable($rawType, $rawId);
        }

        $suppliedWarehouseId = isset($payload['warehouse_id']) && $payload['warehouse_id'] !== ''
            ? (int) $payload['warehouse_id']
            : null;
        if ($suppliedWarehouseId !== null) {
            $this->resolveMerchandiseWarehouse($suppliedWarehouseId);
        }

        $explicitLotId = isset($payload['warehouse_balance_id']) && $payload['warehouse_balance_id'] !== ''
            ? (int) $payload['warehouse_balance_id']
            : (isset($payload['lot_id']) && $payload['lot_id'] !== ''
                ? (int) $payload['lot_id']
                : (isset($payload['selected_balance_id']) && $payload['selected_balance_id'] !== ''
                    ? (int) $payload['selected_balance_id']
                    : null));

        $rawBon = $payload['entry_bon'] ?? $payload['bon_number'] ?? null;
        $entryBon = $rawBon !== null ? WarehouseBalance::normalizeBon((string) $rawBon) : null;

        if ($explicitLotId === null && $entryBon === null) {
            throw ValidationException::withMessages([
                'warehouse_balance_id' => ['An entry bon (lot) must be explicitly selected for stock exits. Automatic FIFO assignment is disabled.'],
            ]);
        }

        $expectedLockVersion = array_key_exists('expected_lock_version', $payload) && $payload['expected_lock_version'] !== null && $payload['expected_lock_version'] !== ''
            ? (int) $payload['expected_lock_version']
            : null;

        $movementDate = $this->normalizeDate($payload['movement_date'] ?? $payload['date'] ?? null);
        $referenceCode = isset($payload['reference_code']) && trim((string) $payload['reference_code']) !== ''
            ? mb_substr(trim((string) $payload['reference_code']), 0, 150)
            : null;
        $sourceType = isset($payload['source_type']) && trim((string) $payload['source_type']) !== ''
            ? trim((string) $payload['source_type'])
            : 'Manual';
        $sourceId = isset($payload['source_id']) && $payload['source_id'] !== ''
            ? (int) $payload['source_id']
            : null;
        $clientName = isset($payload['client_name']) && trim((string) $payload['client_name']) !== ''
            ? trim((string) $payload['client_name'])
            : null;
        $metadata = isset($payload['metadata']) && is_array($payload['metadata'])
            ? $payload['metadata']
            : null;

        $result = DB::transaction(function () use (
            $explicitLotId,
            $entryBon,
            $suppliedStockable,
            $suppliedWarehouseId,
            $expectedLockVersion,
            $payload,
            $movementType,
            $movementDate,
            $referenceCode,
            $sourceType,
            $sourceId,
            $clientName,
            $metadata,
            $actor
        ): array {
            $resolvedLotId = $explicitLotId ?? $this->resolveUnambiguousLotIdByBon(
                $entryBon,
                $suppliedWarehouseId,
                $suppliedStockable
            );

            /** @var WarehouseBalance|null $lot */
            $lot = WarehouseBalance::query()
                ->whereKey($resolvedLotId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (!$lot) {
                throw ValidationException::withMessages([
                    'warehouse_balance_id' => ["Selected lot #{$resolvedLotId} does not exist or has been archived."],
                ]);
            }

            if ($lot->warehouse_operation !== 'stock_in') {
                throw ValidationException::withMessages([
                    'warehouse_balance_id' => ["Selected balance #{$lot->id} is not an entry (stock_in) lot."],
                ]);
            }

            $warehouse = $this->resolveMerchandiseWarehouse((int) $lot->warehouse_id);

            if ($suppliedWarehouseId !== null && (int) $lot->warehouse_id !== $suppliedWarehouseId) {
                throw ValidationException::withMessages([
                    'warehouse_balance_id' => [
                        "Selected lot #{$lot->id} belongs to warehouse #{$lot->warehouse_id}, not warehouse #{$suppliedWarehouseId}.",
                    ],
                ]);
            }

            $lotCleanType = WarehouseBalance::normalizeStockableType((string) $lot->stockable_type);
            $isPackage = ($lotCleanType === 'PackageType');

            if ($suppliedStockable !== null) {
                if ($suppliedStockable['type'] !== $lotCleanType || (int) $lot->stockable_id !== $suppliedStockable['id']) {
                    throw ValidationException::withMessages([
                        'warehouse_balance_id' => [
                            sprintf(
                                'Selected lot #%d (%s #%d) does not match requested %s #%d.',
                                $lot->id,
                                $lotCleanType,
                                (int) $lot->stockable_id,
                                $suppliedStockable['type'],
                                $suppliedStockable['id']
                            ),
                        ],
                    ]);
                }
            }

            $lotBon = $lot->entry_bon ?: WarehouseBalance::normalizeBon($lot->reception_tracking_number);
            if ($entryBon !== null && $lotBon !== null && mb_strtoupper($entryBon, 'UTF-8') !== mb_strtoupper($lotBon, 'UTF-8')) {
                throw ValidationException::withMessages([
                    'entry_bon' => [
                        "Entry bon \"{$entryBon}\" does not match selected lot #{$lot->id} (bon \"{$lotBon}\").",
                    ],
                ]);
            }

            $bonDisplay = $lotBon ?: "#{$lot->id}";
            $currentVersion = (int) ($lot->lock_version ?? 1);
            if ($expectedLockVersion !== null && $expectedLockVersion !== $currentVersion) {
                throw new OptimisticLockConflictException(
                    (int) $lot->id,
                    $expectedLockVersion,
                    $currentVersion,
                    "Lot #{$lot->id} (bon \"{$bonDisplay}\") was modified concurrently. Please refresh and try again."
                );
            }

            $exitWeight = round((float) ($payload['weight'] ?? (!$isPackage ? ($payload['quantity'] ?? 0) : 0)), 2);
            $exitPackages = round((float) ($payload['package_count'] ?? $payload['nbr_box'] ?? ($isPackage ? ($payload['quantity'] ?? 0) : 0)), 2);

            if ($isPackage) {
                if ($exitPackages <= 0) {
                    throw ValidationException::withMessages([
                        'package_count' => ['Exit quantity (units/packages) must be greater than zero.'],
                    ]);
                }
                $exitWeight = max(0.0, $exitWeight);
            } else {
                if ($exitWeight <= 0) {
                    throw ValidationException::withMessages([
                        'weight' => ['Exit weight must be greater than zero.'],
                    ]);
                }
                $exitPackages = max(0.0, $exitPackages);
            }

            // Ensure ledger baseline exists for any pre-seeded/legacy lot inside the row lock
            $this->ensureLedgerBaselineForLockedLot($lot);

            $pos = $this->computeLockedLotPosition((int) $lot->id);
            $availWeight = $pos['remaining_weight'];
            $availPackages = $pos['remaining_packages'];

            if ($isPackage) {
                if ($availPackages - $exitPackages < -0.001) {
                    throw ValidationException::withMessages([
                        'package_count' => [
                            sprintf(
                                'Insufficient stock on bon "%s": requested %.2f units, remaining %.2f units.',
                                $bonDisplay,
                                $exitPackages,
                                max(0.0, $availPackages)
                            ),
                        ],
                    ]);
                }
            } else {
                if ($availWeight - $exitWeight < -0.001) {
                    throw ValidationException::withMessages([
                        'weight' => [
                            sprintf(
                                'Insufficient stock on bon "%s": requested %.2f kg, remaining %.2f kg.',
                                $bonDisplay,
                                $exitWeight,
                                max(0.0, $availWeight)
                            ),
                        ],
                    ]);
                }
            }

            $newWeight = round(max(0.0, $availWeight - $exitWeight), 2);
            $newPackages = round(max(0.0, $availPackages - $exitPackages), 2);
            $newFinished = $isPackage ? ($newPackages <= 0.001) : ($newWeight <= 0.001);

            $unitPrice = array_key_exists('unit_price', $payload) && $payload['unit_price'] !== null
                ? round(max(0.0, (float) $payload['unit_price']), 2)
                : round((float) ($lot->unit_price ?? 0), 2);
            $primaryExit = $isPackage ? $exitPackages : $exitWeight;
            $totalPrice = array_key_exists('total_price', $payload) && $payload['total_price'] !== null && (float) $payload['total_price'] > 0
                ? round((float) $payload['total_price'], 2)
                : round($unitPrice * $primaryExit, 2);

            // Optimistic lock CAS update on warehouse_balances
            $this->applyOptimisticBalanceUpdate(
                $lot,
                $currentVersion,
                $newWeight,
                $newFinished
            );

            // Keep legacy warehouse_balance_operations synchronized without triggering redundant hooks
            $operation = WarehouseBalanceOperation::withoutEvents(function () use (
                $lot,
                $movementDate,
                $exitWeight,
                $unitPrice,
                $totalPrice,
                $exitPackages,
                $sourceType,
                $sourceId,
                $clientName
            ): WarehouseBalanceOperation {
                return WarehouseBalanceOperation::create([
                    'warehouse_balance_id' => $lot->id,
                    'date' => $movementDate,
                    'weight' => $exitWeight,
                    'unit_price' => $unitPrice,
                    'total_price' => $totalPrice,
                    'package_count' => $exitPackages,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'client_name' => $clientName,
                ]);
            });

            $movement = StockLotMovement::create([
                'warehouse_balance_id' => $lot->id,
                'warehouse_id' => $lot->warehouse_id,
                'stockable_type' => $lotCleanType,
                'stockable_id' => $lot->stockable_id,
                'entry_bon' => $lotBon,
                'movement_type' => $movementType,
                'signed_weight' => -$exitWeight,
                'signed_packages' => -$exitPackages,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'movement_date' => $movementDate,
                'reference_code' => $referenceCode,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'warehouse_balance_operation_id' => $operation->id,
                'reversed_movement_id' => null,
                'reversal_reason' => null,
                'actor_id' => $actor?->id,
                'balance_after_weight' => $newWeight,
                'balance_after_packages' => $newPackages,
                'metadata' => $metadata,
                'is_backfilled' => false,
            ]);

            $warehouse->recalculateTotalWeight();

            return [
                'lot' => $lot,
                'movement' => $movement,
                'operation' => $operation,
            ];
        });

        $this->dispatchMovementBroadcast(
            $result['movement'],
            $result['lot'],
            'updated',
            $actor
        );

        return [
            'lot' => $result['lot']->fresh(['warehouse', 'stockable', 'packageType']),
            'movement' => $result['movement'],
            'operation' => $result['operation'],
        ];
    }

    /**
     * Record a signed positive or negative stock adjustment on an existing lot.
     *
     * @param  array<string, mixed> $payload
     * @return array{lot: WarehouseBalance, movement: StockLotMovement}
     */
    public function recordAdjustment(array $payload, ?User $actor = null): array
    {
        $lotId = (int) ($payload['warehouse_balance_id'] ?? $payload['lot_id'] ?? 0);
        if ($lotId <= 0) {
            throw ValidationException::withMessages([
                'warehouse_balance_id' => ['Lot ID is required for a stock adjustment.'],
            ]);
        }

        $reason = trim((string) ($payload['reason'] ?? $payload['reversal_reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reason is required for every stock adjustment.'],
            ]);
        }

        $expectedLockVersion = array_key_exists('expected_lock_version', $payload) && $payload['expected_lock_version'] !== null && $payload['expected_lock_version'] !== ''
            ? (int) $payload['expected_lock_version']
            : null;

        $movementDate = $this->normalizeDate($payload['movement_date'] ?? $payload['date'] ?? null);
        $referenceCode = isset($payload['reference_code']) && trim((string) $payload['reference_code']) !== ''
            ? mb_substr(trim((string) $payload['reference_code']), 0, 150)
            : mb_substr("ADJ: {$reason}", 0, 150);
        $sourceType = isset($payload['source_type']) && trim((string) $payload['source_type']) !== ''
            ? trim((string) $payload['source_type'])
            : 'Adjustment';
        $sourceId = isset($payload['source_id']) && $payload['source_id'] !== ''
            ? (int) $payload['source_id']
            : null;
        $metadata = isset($payload['metadata']) && is_array($payload['metadata'])
            ? $payload['metadata']
            : null;

        $result = DB::transaction(function () use (
            $lotId,
            $payload,
            $reason,
            $expectedLockVersion,
            $movementDate,
            $referenceCode,
            $sourceType,
            $sourceId,
            $metadata,
            $actor
        ): array {
            /** @var WarehouseBalance|null $lot */
            $lot = WarehouseBalance::query()
                ->whereKey($lotId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (!$lot) {
                throw ValidationException::withMessages([
                    'warehouse_balance_id' => ["Lot #{$lotId} does not exist or has been archived."],
                ]);
            }

            $warehouse = $this->resolveMerchandiseWarehouse((int) $lot->warehouse_id);
            $lotCleanType = WarehouseBalance::normalizeStockableType((string) $lot->stockable_type);
            $isPackage = ($lotCleanType === 'PackageType');
            $lotBon = $lot->entry_bon ?: WarehouseBalance::normalizeBon($lot->reception_tracking_number);
            $bonDisplay = $lotBon ?: "#{$lot->id}";

            $deltaWeight = round((float) ($payload['signed_weight'] ?? $payload['weight_delta'] ?? (!$isPackage ? ($payload['quantity_delta'] ?? 0) : 0)), 2);
            $deltaPackages = round((float) ($payload['signed_packages'] ?? $payload['package_delta'] ?? ($isPackage ? ($payload['quantity_delta'] ?? 0) : 0)), 2);

            if (abs($deltaWeight) < 0.001 && abs($deltaPackages) < 0.001) {
                throw ValidationException::withMessages([
                    'signed_weight' => ['Adjustment delta must be non-zero.'],
                ]);
            }

            $currentVersion = (int) ($lot->lock_version ?? 1);
            if ($expectedLockVersion !== null && $expectedLockVersion !== $currentVersion) {
                throw new OptimisticLockConflictException(
                    (int) $lot->id,
                    $expectedLockVersion,
                    $currentVersion,
                    "Lot #{$lot->id} (bon \"{$bonDisplay}\") was modified concurrently. Please refresh and try again."
                );
            }

            $this->ensureLedgerBaselineForLockedLot($lot);
            $pos = $this->computeLockedLotPosition((int) $lot->id);

            $newWeight = round($pos['remaining_weight'] + $deltaWeight, 2);
            $newPackages = round($pos['remaining_packages'] + $deltaPackages, 2);

            if ($isPackage && $newPackages < -0.001) {
                throw ValidationException::withMessages([
                    'signed_packages' => [
                        sprintf(
                            'Adjustment would make bon "%s" negative: requested %.2f units, remaining %.2f units.',
                            $bonDisplay,
                            $deltaPackages,
                            max(0.0, $pos['remaining_packages'])
                        ),
                    ],
                ]);
            }

            if (!$isPackage && $newWeight < -0.001) {
                throw ValidationException::withMessages([
                    'signed_weight' => [
                        sprintf(
                            'Adjustment would make bon "%s" negative: requested %.2f kg, remaining %.2f kg.',
                            $bonDisplay,
                            $deltaWeight,
                            max(0.0, $pos['remaining_weight'])
                        ),
                    ],
                ]);
            }

            $newWeight = max(0.0, $newWeight);
            $newPackages = max(0.0, $newPackages);
            $newFinished = $isPackage ? ($newPackages <= 0.001) : ($newWeight <= 0.001);

            $unitPrice = round((float) ($lot->unit_price ?? 0), 2);
            $primaryDelta = $isPackage ? $deltaPackages : $deltaWeight;
            $totalPrice = round($unitPrice * abs($primaryDelta), 2);

            $extraBalanceCols = [];
            $legacyOpId = null;

            if ($primaryDelta > 0) {
                if ($isPackage) {
                    $extraBalanceCols['package_count'] = round((float) $lot->package_count + $deltaPackages, 2);
                } else {
                    $extraBalanceCols['total_weight'] = round((float) $lot->total_weight + $deltaWeight, 2);
                    if ($deltaPackages > 0) {
                        $extraBalanceCols['package_count'] = round((float) $lot->package_count + $deltaPackages, 2);
                    }
                }
            } else {
                $op = WarehouseBalanceOperation::withoutEvents(function () use (
                    $lot,
                    $movementDate,
                    $deltaWeight,
                    $deltaPackages,
                    $unitPrice,
                    $totalPrice,
                    $sourceType,
                    $sourceId,
                    $reason
                ): WarehouseBalanceOperation {
                    return WarehouseBalanceOperation::create([
                        'warehouse_balance_id' => $lot->id,
                        'date' => $movementDate,
                        'weight' => abs($deltaWeight),
                        'unit_price' => $unitPrice,
                        'total_price' => $totalPrice,
                        'package_count' => abs($deltaPackages),
                        'source_type' => $sourceType,
                        'source_id' => $sourceId,
                        'client_name' => mb_substr("Adjustment: {$reason}", 0, 255),
                    ]);
                });
                $legacyOpId = $op->id;
            }

            $this->applyOptimisticBalanceUpdate(
                $lot,
                $currentVersion,
                $newWeight,
                $newFinished,
                $extraBalanceCols
            );

            $movement = StockLotMovement::create([
                'warehouse_balance_id' => $lot->id,
                'warehouse_id' => $lot->warehouse_id,
                'stockable_type' => $lotCleanType,
                'stockable_id' => $lot->stockable_id,
                'entry_bon' => $lotBon,
                'movement_type' => StockLotMovement::TYPE_ADJUSTMENT,
                'signed_weight' => $deltaWeight,
                'signed_packages' => $deltaPackages,
                'unit_price' => $unitPrice,
                'total_price' => $totalPrice,
                'movement_date' => $movementDate,
                'reference_code' => $referenceCode,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'warehouse_balance_operation_id' => $legacyOpId,
                'reversed_movement_id' => null,
                'reversal_reason' => $reason,
                'actor_id' => $actor?->id,
                'balance_after_weight' => $newWeight,
                'balance_after_packages' => $newPackages,
                'metadata' => $metadata,
                'is_backfilled' => false,
            ]);

            $warehouse->recalculateTotalWeight();

            return [
                'lot' => $lot,
                'movement' => $movement,
            ];
        });

        $this->dispatchMovementBroadcast(
            $result['movement'],
            $result['lot'],
            'updated',
            $actor
        );

        return [
            'lot' => $result['lot']->fresh(['warehouse', 'stockable', 'packageType']),
            'movement' => $result['movement'],
        ];
    }

    /**
     * Append-only reversal of a previously recorded movement. Never deletes ledger history.
     *
     * @return array{lot: WarehouseBalance, movement: StockLotMovement, reversed_movement: StockLotMovement}
     */
    public function reverseMovement(
        int $movementId,
        string $reason,
        ?User $actor = null,
        ?string $reversalDate = null
    ): array {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => ['A reversal reason is required.'],
            ]);
        }

        $effectiveDate = $this->normalizeDate($reversalDate);

        $result = DB::transaction(function () use ($movementId, $cleanReason, $actor, $effectiveDate): array {
            /** @var StockLotMovement|null $orig */
            $orig = StockLotMovement::query()
                ->whereKey($movementId)
                ->lockForUpdate()
                ->first();

            if (!$orig) {
                throw ValidationException::withMessages([
                    'movement_id' => ["Stock movement #{$movementId} does not exist."],
                ]);
            }

            if ($orig->movement_type === StockLotMovement::TYPE_REVERSAL) {
                throw ValidationException::withMessages([
                    'movement_id' => ["Movement #{$orig->id} is already a reversal and cannot be reversed again."],
                ]);
            }

            $alreadyReversed = StockLotMovement::query()
                ->where('reversed_movement_id', $orig->id)
                ->lockForUpdate()
                ->exists();

            if ($alreadyReversed) {
                throw ValidationException::withMessages([
                    'movement_id' => ["Movement #{$orig->id} has already been reversed."],
                ]);
            }

            /** @var WarehouseBalance|null $lot */
            $lot = WarehouseBalance::withTrashed()
                ->whereKey($orig->warehouse_balance_id)
                ->lockForUpdate()
                ->first();

            if (!$lot) {
                throw ValidationException::withMessages([
                    'movement_id' => ["Parent lot #{$orig->warehouse_balance_id} for movement #{$orig->id} not found."],
                ]);
            }

            $lotCleanType = WarehouseBalance::normalizeStockableType((string) $lot->stockable_type);
            $isPackage = ($lotCleanType === 'PackageType');
            $lotBon = $lot->entry_bon ?: WarehouseBalance::normalizeBon($lot->reception_tracking_number);
            $bonDisplay = $lotBon ?: "#{$lot->id}";

            $pos = $this->computeLockedLotPosition((int) $lot->id);
            $revWeight = round(-(float) $orig->signed_weight, 2);
            $revPackages = round(-(float) $orig->signed_packages, 2);

            $newWeight = round($pos['remaining_weight'] + $revWeight, 2);
            $newPackages = round($pos['remaining_packages'] + $revPackages, 2);

            if ($isPackage && $newPackages < -0.001) {
                throw ValidationException::withMessages([
                    'movement_id' => [
                        sprintf(
                            'Cannot reverse movement #%d on bon "%s": exits have already consumed stock (remaining %.2f units). Reverse exits first.',
                            $orig->id,
                            $bonDisplay,
                            max(0.0, $pos['remaining_packages'])
                        ),
                    ],
                ]);
            }

            if (!$isPackage && $newWeight < -0.001) {
                throw ValidationException::withMessages([
                    'movement_id' => [
                        sprintf(
                            'Cannot reverse movement #%d on bon "%s": exits have already consumed stock (remaining %.2f kg). Reverse exits first.',
                            $orig->id,
                            $bonDisplay,
                            max(0.0, $pos['remaining_weight'])
                        ),
                    ],
                ]);
            }

            $newWeight = max(0.0, $newWeight);
            $newPackages = max(0.0, $newPackages);
            $newFinished = $isPackage ? ($newPackages <= 0.001) : ($newWeight <= 0.001);

            $currentVersion = (int) ($lot->lock_version ?? 1);
            $extraBalanceCols = [];

            // Sync legacy mirrors cleanly
            if ($orig->warehouse_balance_operation_id !== null) {
                WarehouseBalanceOperation::withoutEvents(function () use ($orig): void {
                    WarehouseBalanceOperation::query()
                        ->whereKey($orig->warehouse_balance_operation_id)
                        ->delete();
                });
            } elseif (in_array($orig->movement_type, StockLotMovement::ENTRY_TYPES, true)) {
                $extraBalanceCols['bon_uniqueness_key'] = null;
                $extraBalanceCols['deleted_at'] = now();
            } elseif ($orig->movement_type === StockLotMovement::TYPE_ADJUSTMENT && ((float) $orig->signed_weight > 0 || (float) $orig->signed_packages > 0)) {
                if ($isPackage) {
                    $extraBalanceCols['package_count'] = max(0.0, round((float) $lot->package_count + $revPackages, 2));
                } else {
                    $extraBalanceCols['total_weight'] = max(0.0, round((float) $lot->total_weight + $revWeight, 2));
                }
            }

            $this->applyOptimisticBalanceUpdate(
                $lot,
                $currentVersion,
                $newWeight,
                $newFinished,
                $extraBalanceCols
            );

            $revRef = $orig->reference_code
                ? mb_substr("REV:{$orig->reference_code}", 0, 150)
                : "REV:#{$orig->id}";

            $reversal = StockLotMovement::create([
                'warehouse_balance_id' => $lot->id,
                'warehouse_id' => $lot->warehouse_id,
                'stockable_type' => $lotCleanType,
                'stockable_id' => $lot->stockable_id,
                'entry_bon' => $lotBon,
                'movement_type' => StockLotMovement::TYPE_REVERSAL,
                'signed_weight' => $revWeight,
                'signed_packages' => $revPackages,
                'unit_price' => (float) $orig->unit_price,
                'total_price' => (float) $orig->total_price,
                'movement_date' => $effectiveDate,
                'reference_code' => $revRef,
                'source_type' => $orig->source_type,
                'source_id' => $orig->source_id,
                'warehouse_balance_operation_id' => null,
                'reversed_movement_id' => $orig->id,
                'reversal_reason' => $cleanReason,
                'actor_id' => $actor?->id,
                'balance_after_weight' => $newWeight,
                'balance_after_packages' => $newPackages,
                'metadata' => [
                    'reversed_movement_type' => $orig->movement_type,
                    'original_movement_date' => $orig->movement_date ? substr((string) $orig->movement_date, 0, 10) : null,
                ],
                'is_backfilled' => false,
            ]);

            $warehouse = Warehouse::find($lot->warehouse_id);
            $warehouse?->recalculateTotalWeight();

            return [
                'lot' => $lot,
                'movement' => $reversal,
                'reversed_movement' => $orig,
            ];
        });

        $this->dispatchMovementBroadcast(
            $result['movement'],
            $result['lot'],
            'updated',
            $actor
        );

        return [
            'lot' => WarehouseBalance::withTrashed()->with(['warehouse', 'stockable', 'packageType'])->findOrFail($result['lot']->id),
            'movement' => $result['movement'],
            'reversed_movement' => $result['reversed_movement'],
        ];
    }

    /**
     * Reverse all active (non-reversed) movements belonging to a document source record.
     * Exits are reversed before entries so intra-document transfers/productions unwind cleanly.
     *
     * @return array<int, StockLotMovement>
     */
    public function reverseBySource(
        string $sourceType,
        int $sourceId,
        string $reason,
        ?User $actor = null,
        ?string $reversalDate = null
    ): array {
        $cleanType = trim($sourceType);
        $typeVariants = array_values(array_unique([
            $cleanType,
            ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $cleanType), '\\/'),
            'App\\Models\\' . ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $cleanType), '\\/'),
        ]));

        return DB::transaction(function () use ($typeVariants, $sourceId, $reason, $actor, $reversalDate): array {
            $movements = StockLotMovement::query()
                ->whereIn('source_type', $typeVariants)
                ->where('source_id', $sourceId)
                ->where('movement_type', '!=', StockLotMovement::TYPE_REVERSAL)
                ->whereNotExists(function ($sub): void {
                    $sub->select(DB::raw(1))
                        ->from('stock_lot_movements as rev')
                        ->whereColumn('rev.reversed_movement_id', 'stock_lot_movements.id');
                })
                ->orderByRaw('CASE WHEN signed_weight < 0 OR signed_packages < 0 THEN 0 ELSE 1 END ASC')
                ->orderBy('id', 'desc')
                ->get();

            $createdReversals = [];
            foreach ($movements as $m) {
                $res = $this->reverseMovement((int) $m->id, $reason, $actor, $reversalDate);
                $createdReversals[] = $res['movement'];
            }

            return $createdReversals;
        });
    }

    /**
     * "Stock on any day" ledger computation: single-pass SQL aggregation of all movements
     * dated on or before `as_of_date`, grouped by lot and summarized by fish type.
     *
     * @param  array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getLotsAsOf(array $filters = []): array
    {
        $asOfDate = $this->normalizeDate($filters['as_of_date'] ?? $filters['date'] ?? null);
        $asOfUpper = $this->valuationService->dateUpperBound($asOfDate);
        $today = date('Y-m-d');
        $isHistorical = $asOfDate < $today;

        $warehouseIds = $this->parseWarehouseIdFilter($filters);
        $scope = strtolower(trim((string) ($filters['scope'] ?? 'all')));
        $stockableType = isset($filters['stockable_type']) && trim((string) $filters['stockable_type']) !== ''
            ? WarehouseBalance::normalizeStockableType((string) $filters['stockable_type'])
            : null;
        $stockableId = isset($filters['stockable_id']) && $filters['stockable_id'] !== ''
            ? (int) $filters['stockable_id']
            : (isset($filters['fish_type_id']) && $filters['fish_type_id'] !== '' ? (int) $filters['fish_type_id'] : null);
        $search = trim((string) ($filters['search'] ?? $filters['bon'] ?? $filters['entry_bon'] ?? ''));
        $bonResolutionStatus = isset($filters['bon_resolution_status']) && trim((string) $filters['bon_resolution_status']) !== ''
            ? trim((string) $filters['bon_resolution_status'])
            : null;
        $status = strtolower(trim((string) ($filters['status'] ?? 'all')));
        if (!in_array($status, ['all', 'in_stock', 'partially_out', 'depleted'], true)) {
            $status = 'all';
        }
        $includeZero = array_key_exists('include_zero', $filters)
            ? filter_var($filters['include_zero'], FILTER_VALIDATE_BOOLEAN)
            : ($status === 'depleted');

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(500, max(1, (int) ($filters['per_page'] ?? 50)));

        $merchandiseMeta = $this->valuationService->loadWarehousesMeta();
        $scopedMeta = $this->filterMetaByScope($merchandiseMeta, $scope);
        $allowedWhIds = array_keys($scopedMeta);
        if (!empty($warehouseIds)) {
            $allowedWhIds = array_values(array_intersect($allowedWhIds, $warehouseIds));
        }

        if (empty($allowedWhIds)) {
            return $this->emptyLotsAsOfPayload($asOfDate, $isHistorical, $page, $perPage);
        }

        $aggQuery = DB::table('stock_lot_movements as m')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'm.warehouse_balance_id')
            ->whereIn('m.warehouse_id', $allowedWhIds)
            ->where('m.movement_date', '<=', $asOfUpper)
            ->groupBy('m.warehouse_balance_id')
            ->selectRaw("
                m.warehouse_balance_id,
                MAX(m.warehouse_id) as warehouse_id,
                MAX(m.stockable_type) as stockable_type,
                MAX(m.stockable_id) as stockable_id,
                MAX(COALESCE(wb.entry_bon, wb.reception_tracking_number, m.entry_bon)) as raw_bon,
                MAX(wb.reception_tracking_number) as reception_tracking_number,
                MAX(wb.package_type_id) as package_type_id,
                MAX(wb.bon_resolution_status) as bon_resolution_status,
                MAX(wb.date) as entry_date,
                MAX(wb.unit_price) as unit_price,
                MAX(wb.supplier_name) as supplier_name,
                MAX(wb.client_name) as client_name,
                MAX(wb.origin_name) as origin_name,
                MAX(wb.source_type) as source_type,
                MAX(wb.source_id) as source_id,
                MAX(wb.lock_version) as lock_version,
                MAX(wb.input_lot_links) as input_lot_links,
                COUNT(m.id) as movements_count,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('entry','transfer_in') THEN m.signed_weight
                    WHEN m.movement_type = 'adjustment' AND m.signed_weight > 0 THEN m.signed_weight
                    WHEN m.movement_type = 'reversal' AND m.signed_weight < 0 THEN m.signed_weight
                    ELSE 0 END), 0), 2) as entered_weight,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -m.signed_weight
                    WHEN m.movement_type = 'adjustment' AND m.signed_weight < 0 THEN -m.signed_weight
                    WHEN m.movement_type = 'reversal' AND m.signed_weight > 0 THEN -m.signed_weight
                    ELSE 0 END), 0), 2) as exited_weight,
                ROUND(COALESCE(SUM(m.signed_weight), 0), 2) as remaining_weight,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('entry','transfer_in') THEN m.signed_packages
                    WHEN m.movement_type = 'adjustment' AND m.signed_packages > 0 THEN m.signed_packages
                    WHEN m.movement_type = 'reversal' AND m.signed_packages < 0 THEN m.signed_packages
                    ELSE 0 END), 0), 2) as entered_packages,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -m.signed_packages
                    WHEN m.movement_type = 'adjustment' AND m.signed_packages < 0 THEN -m.signed_packages
                    WHEN m.movement_type = 'reversal' AND m.signed_packages > 0 THEN -m.signed_packages
                    ELSE 0 END), 0), 2) as exited_packages,
                ROUND(COALESCE(SUM(m.signed_packages), 0), 2) as remaining_packages
            ");

        if ($stockableType !== null) {
            $aggQuery->where('m.stockable_type', $stockableType);
        }
        if ($stockableId !== null) {
            $aggQuery->where('m.stockable_id', $stockableId);
        }

        $rows = $aggQuery->get();
        $catalog = $this->valuationService->loadStockableCatalog();
        $searchNeedle = $search !== '' ? mb_strtolower($search) : null;

        $filteredLots = [];
        $byArticleMap = [];

        $totalEnteredQty = 0.0;
        $totalExitedQty = 0.0;
        $totalRemainingQty = 0.0;
        $totalEnteredWeight = 0.0;
        $totalExitedWeight = 0.0;
        $totalRemainingWeight = 0.0;
        $totalEnteredPackages = 0.0;
        $totalExitedPackages = 0.0;
        $totalRemainingPackages = 0.0;
        $activeLotsCount = 0;
        $depletedLotsCount = 0;

        foreach ($rows as $row) {
            $cleanType = WarehouseBalance::normalizeStockableType((string) $row->stockable_type);
            $isPackage = ($cleanType === 'PackageType');
            $unit = $isPackage ? 'units' : 'Kg';

            $enteredWeight = round((float) $row->entered_weight, 2);
            $exitedWeight = round((float) $row->exited_weight, 2);
            $remainingWeight = round((float) $row->remaining_weight, 2);

            $enteredPkgs = round((float) $row->entered_packages, 2);
            $exitedPkgs = round((float) $row->exited_packages, 2);
            $remainingPkgs = round((float) $row->remaining_packages, 2);

            $enteredQty = $isPackage ? $enteredPkgs : $enteredWeight;
            $exitedQty = $isPackage ? $exitedPkgs : $exitedWeight;
            $remainingQty = $isPackage ? $remainingPkgs : $remainingWeight;

            // Skip completely reversed entries that have 0 entered and 0 remaining
            if (abs($enteredQty) < 0.001 && abs($exitedQty) < 0.001 && abs($remainingQty) < 0.001) {
                continue;
            }

            $lotStatus = 'in_stock';
            if ($remainingQty <= 0.001) {
                $lotStatus = 'depleted';
            } elseif ($exitedQty > 0.001) {
                $lotStatus = 'partially_out';
            }

            if ($status === 'in_stock' && $remainingQty <= 0.001) {
                continue;
            }
            if ($status === 'partially_out' && !($remainingQty > 0.001 && $exitedQty > 0.001)) {
                continue;
            }
            if ($status === 'depleted' && $remainingQty > 0.001) {
                continue;
            }
            if ($status === 'all' && !$includeZero && $remainingQty <= 0.001 && $exitedQty <= 0.001) {
                continue;
            }

            $rowResStatus = $row->bon_resolution_status ?: WarehouseBalance::BON_STATUS_RESOLVED;
            if ($bonResolutionStatus !== null && $rowResStatus !== $bonResolutionStatus) {
                continue;
            }

            $whId = (int) $row->warehouse_id;
            $whMeta = $merchandiseMeta[$whId] ?? ['name' => "Warehouse #{$whId}"];
            $artInfo = $this->valuationService->resolveStockableInfo($cleanType, (int) $row->stockable_id, $catalog);
            $entryBon = WarehouseBalance::normalizeBon($row->raw_bon);
            $lotNumber = $entryBon ?? '-';

            if ($searchNeedle !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $lotNumber,
                    $artInfo['name'],
                    $artInfo['name_fr'],
                    $whMeta['name'] ?? '',
                    $row->supplier_name ?? '',
                    $row->client_name ?? '',
                ])));
                if (!str_contains($haystack, $searchNeedle)) {
                    continue;
                }
            }

            if ($remainingQty > 0.001) {
                $activeLotsCount++;
            } else {
                $depletedLotsCount++;
            }

            $totalEnteredQty = round($totalEnteredQty + $enteredQty, 2);
            $totalExitedQty = round($totalExitedQty + $exitedQty, 2);
            $totalRemainingQty = round($totalRemainingQty + $remainingQty, 2);
            $totalEnteredWeight = round($totalEnteredWeight + $enteredWeight, 2);
            $totalExitedWeight = round($totalExitedWeight + $exitedWeight, 2);
            $totalRemainingWeight = round($totalRemainingWeight + $remainingWeight, 2);
            $totalEnteredPackages = round($totalEnteredPackages + $enteredPkgs, 2);
            $totalExitedPackages = round($totalExitedPackages + $exitedPkgs, 2);
            $totalRemainingPackages = round($totalRemainingPackages + $remainingPkgs, 2);

            $artKey = "{$cleanType}:{$row->stockable_id}";
            if (!isset($byArticleMap[$artKey])) {
                $byArticleMap[$artKey] = [
                    'stockable_type' => $cleanType,
                    'stockable_id' => (int) $row->stockable_id,
                    'article_name' => $artInfo['name'],
                    'unit' => $unit,
                    'lots_count' => 0,
                    'entered_qty' => 0.0,
                    'exited_qty' => 0.0,
                    'remaining_qty' => 0.0,
                ];
            }
            $byArticleMap[$artKey]['lots_count']++;
            $byArticleMap[$artKey]['entered_qty'] = round($byArticleMap[$artKey]['entered_qty'] + $enteredQty, 2);
            $byArticleMap[$artKey]['exited_qty'] = round($byArticleMap[$artKey]['exited_qty'] + $exitedQty, 2);
            $byArticleMap[$artKey]['remaining_qty'] = round($byArticleMap[$artKey]['remaining_qty'] + $remainingQty, 2);

            $inputLinks = $row->input_lot_links ? json_decode((string) $row->input_lot_links, true) : null;

            $filteredLots[] = [
                'id' => (int) $row->warehouse_balance_id,
                'warehouse_balance_id' => (int) $row->warehouse_balance_id,
                'warehouse_id' => $whId,
                'warehouse_name' => $whMeta['name'] ?? "Warehouse #{$whId}",
                'stockable_type' => $cleanType,
                'stockable_id' => (int) $row->stockable_id,
                'article_name' => $artInfo['name'],
                'entry_bon' => $entryBon,
                'reception_tracking_number' => $row->reception_tracking_number,
                'lot_number' => $lotNumber,
                'bon_resolution_status' => $rowResStatus,
                'package_type_id' => $row->package_type_id ? (int) $row->package_type_id : null,
                'entry_date' => $row->entry_date ? substr((string) $row->entry_date, 0, 10) : null,
                'unit' => $unit,
                'entered_qty' => $enteredQty,
                'exited_qty' => $exitedQty,
                'remaining_qty' => $remainingQty,
                'entered_weight' => $enteredWeight,
                'exited_weight' => $exitedWeight,
                'remaining_weight' => $remainingWeight,
                'entered_packages' => $enteredPkgs,
                'exited_packages' => $exitedPkgs,
                'remaining_packages' => $remainingPkgs,
                'unit_price' => round((float) ($row->unit_price ?? 0), 2),
                'supplier_name' => $row->supplier_name,
                'client_name' => $row->client_name,
                'origin_name' => $row->origin_name,
                'source_type' => $row->source_type,
                'source_id' => $row->source_id ? (int) $row->source_id : null,
                'status' => $lotStatus,
                'lock_version' => (int) ($row->lock_version ?? 1),
                'movements_count' => (int) $row->movements_count,
                'input_lot_links' => is_array($inputLinks) ? $inputLinks : null,
            ];
        }

        usort($filteredLots, static function (array $a, array $b): int {
            $dCmp = strcmp((string) ($b['entry_date'] ?? ''), (string) ($a['entry_date'] ?? ''));
            return $dCmp !== 0 ? $dCmp : ($b['id'] <=> $a['id']);
        });

        $byFishType = array_values($byArticleMap);
        usort($byFishType, static fn (array $a, array $b): int => $b['remaining_qty'] <=> $a['remaining_qty']);

        $totalLots = count($filteredLots);
        $lastPage = max(1, (int) ceil($totalLots / $perPage));
        $page = min($page, $lastPage);
        $pagedLots = array_slice($filteredLots, ($page - 1) * $perPage, $perPage);

        return [
            'as_of_date' => $asOfDate,
            'is_historical' => $isHistorical,
            'summary' => [
                'lots_count' => $totalLots,
                'active_lots_count' => $activeLotsCount,
                'depleted_lots_count' => $depletedLotsCount,
                'total_entered_qty' => $totalEnteredQty,
                'total_exited_qty' => $totalExitedQty,
                'total_remaining_qty' => $totalRemainingQty,
                'total_entered_weight' => $totalEnteredWeight,
                'total_exited_weight' => $totalExitedWeight,
                'total_remaining_weight' => $totalRemainingWeight,
                'total_entered_packages' => $totalEnteredPackages,
                'total_exited_packages' => $totalExitedPackages,
                'total_remaining_packages' => $totalRemainingPackages,
                'reconciled' => abs($totalRemainingWeight - round($totalEnteredWeight - $totalExitedWeight, 2)) <= 0.01,
            ],
            'by_fish_type' => $byFishType,
            'lots' => [
                'data' => $pagedLots,
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $totalLots,
            ],
        ];
    }

    /**
     * Return selectable open lots (remaining_qty > 0 computed from ledger) for a given fish type / article.
     *
     * @param  array<string, mixed> $filters
     * @return array{stockable_type: string, stockable_id: int, lots: array<int, array<string, mixed>>}
     */
    public function getSelectableLots(array $filters): array
    {
        $rawType = (string) ($filters['stockable_type'] ?? 'FishType');
        $rawId = (int) ($filters['stockable_id'] ?? $filters['fish_type_id'] ?? 0);
        if ($rawId <= 0) {
            throw ValidationException::withMessages([
                'stockable_id' => ['stockable_id (fish type) is required to list selectable lots.'],
            ]);
        }

        $stockable = $this->resolveStockable($rawType, $rawId);
        $cleanType = $stockable['type'];
        $isPackage = $stockable['is_package'];
        $unit = $isPackage ? 'units' : 'Kg';

        $asOfDate = $this->normalizeDate($filters['as_of_date'] ?? $filters['date'] ?? null);
        $asOfUpper = $this->valuationService->dateUpperBound($asOfDate);
        $warehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== ''
            ? (int) $filters['warehouse_id']
            : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $merchandiseMeta = $this->valuationService->loadWarehousesMeta();
        $allowedWhIds = array_keys($merchandiseMeta);
        if ($warehouseId !== null) {
            if (!isset($merchandiseMeta[$warehouseId])) {
                throw ValidationException::withMessages([
                    'warehouse_id' => ["Warehouse #{$warehouseId} is not an active merchandise warehouse."],
                ]);
            }
            $allowedWhIds = [$warehouseId];
        }

        // Optional warehouse_ids filter (array or comma-separated ints)
        $rawWarehouseIds = $filters['warehouse_ids'] ?? null;
        $explicitWhIds = [];
        if (is_string($rawWarehouseIds) && trim($rawWarehouseIds) !== '') {
            $explicitWhIds = array_values(array_unique(array_filter(
                array_map('intval', explode(',', $rawWarehouseIds)),
                static fn (int $id): bool => $id > 0
            )));
        } elseif (is_array($rawWarehouseIds)) {
            $explicitWhIds = array_values(array_unique(array_filter(
                array_map('intval', $rawWarehouseIds),
                static fn (int $id): bool => $id > 0
            )));
        } elseif (is_numeric($rawWarehouseIds) && (int) $rawWarehouseIds > 0) {
            $explicitWhIds = [(int) $rawWarehouseIds];
        }

        if (!empty($explicitWhIds)) {
            $whLookup = array_flip($explicitWhIds);
            $allowedWhIds = array_values(array_filter(
                $allowedWhIds,
                static fn (int $whId): bool => isset($whLookup[$whId])
            ));
        }

        // Optional stock_regimes filter (array or comma-separated regime strings)
        $rawStockRegimes = $filters['stock_regimes'] ?? null;
        $rawRegimeTokens = [];
        if (is_string($rawStockRegimes) && trim($rawStockRegimes) !== '') {
            $rawRegimeTokens = array_values(array_filter(
                array_map(static fn (string $v): string => trim($v), explode(',', $rawStockRegimes)),
                static fn (string $v): bool => $v !== ''
            ));
        } elseif (is_array($rawStockRegimes)) {
            $rawRegimeTokens = array_values(array_filter(
                array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $rawStockRegimes),
                static fn (string $v): bool => $v !== ''
            ));
        }

        if (!empty($rawRegimeTokens)) {
            $normalizedRegimes = DetailStockRegimeValidator::normalizeAllowedRegimes($rawRegimeTokens, true) ?? [];
            if (empty($normalizedRegimes)) {
                $allowedWhIds = [];
            } else {
                $regimeLookup = array_flip($normalizedRegimes);
                $allowedWhIds = array_values(array_filter(
                    $allowedWhIds,
                    static function (int $whId) use ($merchandiseMeta, $regimeLookup): bool {
                        $whMeta = $merchandiseMeta[$whId] ?? null;
                        if (!is_array($whMeta)) {
                            return false;
                        }
                        $whRegime = DetailStockRegimeValidator::resolveWarehouseRegime($whMeta);
                        return isset($regimeLookup[$whRegime]);
                    }
                ));
            }
        }

        if (empty($allowedWhIds)) {
            return [
                'stockable_type' => $cleanType,
                'stockable_id' => $rawId,
                'lots' => [],
            ];
        }

        // Aggregate ledger per lot up to as_of_date
        $ledgerByLot = DB::table('stock_lot_movements')
            ->whereIn('warehouse_id', $allowedWhIds)
            ->where('stockable_type', $cleanType)
            ->where('stockable_id', $rawId)
            ->where('movement_date', '<=', $asOfUpper)
            ->groupBy('warehouse_balance_id')
            ->selectRaw("
                warehouse_balance_id,
                COUNT(id) as mov_cnt,
                ROUND(COALESCE(SUM(CASE
                    WHEN movement_type IN ('entry','transfer_in') THEN signed_weight
                    WHEN movement_type = 'adjustment' AND signed_weight > 0 THEN signed_weight
                    WHEN movement_type = 'reversal' AND signed_weight < 0 THEN signed_weight
                    ELSE 0 END), 0), 2) as entered_weight,
                ROUND(COALESCE(SUM(CASE
                    WHEN movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -signed_weight
                    WHEN movement_type = 'adjustment' AND signed_weight < 0 THEN -signed_weight
                    WHEN movement_type = 'reversal' AND signed_weight > 0 THEN -signed_weight
                    ELSE 0 END), 0), 2) as exited_weight,
                ROUND(COALESCE(SUM(signed_weight), 0), 2) as remaining_weight,
                ROUND(COALESCE(SUM(CASE
                    WHEN movement_type IN ('entry','transfer_in') THEN signed_packages
                    WHEN movement_type = 'adjustment' AND signed_packages > 0 THEN signed_packages
                    WHEN movement_type = 'reversal' AND signed_packages < 0 THEN signed_packages
                    ELSE 0 END), 0), 2) as entered_packages,
                ROUND(COALESCE(SUM(CASE
                    WHEN movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -signed_packages
                    WHEN movement_type = 'adjustment' AND signed_packages < 0 THEN -signed_packages
                    WHEN movement_type = 'reversal' AND signed_packages > 0 THEN -signed_packages
                    ELSE 0 END), 0), 2) as exited_packages,
                ROUND(COALESCE(SUM(signed_packages), 0), 2) as remaining_packages
            ")
            ->get()
            ->keyBy('warehouse_balance_id');

        $typeVariants = [$cleanType, 'App\\Models\\' . $cleanType];
        $balances = DB::table('warehouse_balances')
            ->whereIn('warehouse_id', $allowedWhIds)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $rawId)
            ->where('warehouse_operation', 'stock_in')
            ->where('date', '<=', $asOfUpper)
            ->where(function ($q) use ($ledgerByLot): void {
                $q->whereNull('deleted_at');
                $ledgerIds = $ledgerByLot->keys()->all();
                if (!empty($ledgerIds)) {
                    $q->orWhereIn('id', $ledgerIds);
                }
            })
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get([
                'id', 'warehouse_id', 'stockable_type', 'stockable_id', 'package_type_id',
                'entry_bon', 'reception_tracking_number', 'bon_resolution_status',
                'date', 'total_weight', 'remaining_weight', 'package_count',
                'unit_price', 'supplier_name', 'client_name', 'lock_version',
            ]);

        $searchNeedle = $search !== '' ? mb_strtolower($search) : null;
        $selectable = [];

        foreach ($balances as $b) {
            $led = $ledgerByLot->get($b->id);
            if ($led !== null) {
                $enteredWeight = round((float) $led->entered_weight, 2);
                $exitedWeight = round((float) $led->exited_weight, 2);
                $remainingWeight = round((float) $led->remaining_weight, 2);
                $enteredPkgs = round((float) $led->entered_packages, 2);
                $exitedPkgs = round((float) $led->exited_packages, 2);
                $remainingPkgs = round((float) $led->remaining_packages, 2);
            } else {
                // Un-ledgered pre-seeded balance fallback
                $rawTotalWeight = round((float) $b->total_weight, 2);
                $remainingWeight = round((float) $b->remaining_weight, 2);
                $enteredWeight = $rawTotalWeight > 0 ? $rawTotalWeight : max(0.0, $remainingWeight);
                $exitedWeight = round(max(0.0, $enteredWeight - $remainingWeight), 2);
                $enteredPkgs = round((float) $b->package_count, 2);
                $outPkgs = (float) DB::table('warehouse_balance_operations')
                    ->where('warehouse_balance_id', $b->id)
                    ->whereNull('deleted_at')
                    ->where('date', '<=', $asOfUpper)
                    ->sum('package_count');
                $exitedPkgs = round($outPkgs, 2);
                $remainingPkgs = round(max(0.0, $enteredPkgs - $outPkgs), 2);
            }

            $enteredQty = $isPackage ? $enteredPkgs : $enteredWeight;
            $exitedQty = $isPackage ? $exitedPkgs : $exitedWeight;
            $remainingQty = $isPackage ? $remainingPkgs : $remainingWeight;

            if ($remainingQty <= 0.001) {
                continue;
            }

            $entryBon = WarehouseBalance::normalizeBon($b->entry_bon ?: $b->reception_tracking_number);
            $lotNumber = $entryBon ?? '-';
            $whMeta = $merchandiseMeta[(int) $b->warehouse_id] ?? ['name' => "Warehouse #{$b->warehouse_id}"];
            $whRegime = is_array($whMeta) && array_key_exists('stock_type', $whMeta)
                ? DetailStockRegimeValidator::resolveWarehouseRegime($whMeta)
                : DetailStockRegimeValidator::REGIME_COMPANY;

            if ($searchNeedle !== null) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $lotNumber,
                    $whMeta['name'] ?? '',
                    $b->supplier_name ?? '',
                ])));
                if (!str_contains($haystack, $searchNeedle)) {
                    continue;
                }
            }

            $selectable[] = [
                'id' => (int) $b->id,
                'warehouse_balance_id' => (int) $b->id,
                'warehouse_id' => (int) $b->warehouse_id,
                'warehouse_name' => $whMeta['name'] ?? "Warehouse #{$b->warehouse_id}",
                'stock_regime' => $whRegime,
                'stockable_type' => $cleanType,
                'stockable_id' => $rawId,
                'article_name' => $stockable['name'],
                'entry_bon' => $entryBon,
                'reception_tracking_number' => $b->reception_tracking_number,
                'lot_number' => $lotNumber,
                'bon_resolution_status' => $b->bon_resolution_status ?: WarehouseBalance::BON_STATUS_RESOLVED,
                'package_type_id' => $b->package_type_id ? (int) $b->package_type_id : null,
                'entry_date' => $b->date ? substr((string) $b->date, 0, 10) : null,
                'unit' => $unit,
                'entered_qty' => $enteredQty,
                'exited_qty' => $exitedQty,
                'remaining_qty' => $remainingQty,
                'remaining_weight' => $remainingWeight,
                'remaining_packages' => $remainingPkgs,
                'unit_price' => round((float) ($b->unit_price ?? 0), 2),
                'supplier_name' => $b->supplier_name,
                'client_name' => $b->client_name,
                'lock_version' => (int) ($b->lock_version ?? 1),
            ];
        }

        return [
            'stockable_type' => $cleanType,
            'stockable_id' => $rawId,
            'lots' => $selectable,
        ];
    }

    /**
     * Return full chronological movement ledger for one lot with running balances and reversal status.
     *
     * @return array{lot: array<string, mixed>, movements: array<int, array<string, mixed>>}
     */
    public function getLotMovements(int $lotId, ?string $asOfDate = null): array
    {
        /** @var WarehouseBalance|null $lot */
        $lot = WarehouseBalance::withTrashed()
            ->with(['warehouse', 'stockable', 'packageType', 'creator'])
            ->find($lotId);

        if (!$lot) {
            throw ValidationException::withMessages([
                'lot_id' => ["Lot #{$lotId} does not exist."],
            ]);
        }

        $cleanType = WarehouseBalance::normalizeStockableType((string) $lot->stockable_type);
        $isPackage = ($cleanType === 'PackageType');
        $unit = $isPackage ? 'units' : 'Kg';
        $entryBon = $lot->entry_bon ?: WarehouseBalance::normalizeBon($lot->reception_tracking_number);

        $movQuery = StockLotMovement::query()
            ->with(['actor:id,name', 'reversals:id,reversed_movement_id,movement_date,reversal_reason'])
            ->where('warehouse_balance_id', $lot->id)
            ->orderBy('movement_date', 'asc')
            ->orderBy('id', 'asc');

        $asOfNormalized = $asOfDate !== null && trim($asOfDate) !== ''
            ? $this->normalizeDate($asOfDate)
            : null;
        if ($asOfNormalized !== null) {
            $movQuery->where('movement_date', '<=', $this->valuationService->dateUpperBound($asOfNormalized));
        }

        $rows = $movQuery->get();

        $runningWeight = 0.0;
        $runningPackages = 0.0;
        $enteredWeight = 0.0;
        $exitedWeight = 0.0;
        $enteredPackages = 0.0;
        $exitedPackages = 0.0;

        $formattedMovements = [];
        foreach ($rows as $m) {
            $sw = round((float) $m->signed_weight, 2);
            $sp = round((float) $m->signed_packages, 2);

            $runningWeight = round($runningWeight + $sw, 2);
            $runningPackages = round($runningPackages + $sp, 2);

            if (in_array($m->movement_type, StockLotMovement::ENTRY_TYPES, true)
                || ($m->movement_type === StockLotMovement::TYPE_ADJUSTMENT && $sw > 0)
                || ($m->movement_type === StockLotMovement::TYPE_REVERSAL && $sw < 0)) {
                $enteredWeight = round($enteredWeight + $sw, 2);
            } else {
                $exitedWeight = round($exitedWeight - $sw, 2);
            }

            if (in_array($m->movement_type, StockLotMovement::ENTRY_TYPES, true)
                || ($m->movement_type === StockLotMovement::TYPE_ADJUSTMENT && $sp > 0)
                || ($m->movement_type === StockLotMovement::TYPE_REVERSAL && $sp < 0)) {
                $enteredPackages = round($enteredPackages + $sp, 2);
            } else {
                $exitedPackages = round($exitedPackages - $sp, 2);
            }

            $firstReversal = $m->reversals->first();

            $formattedMovements[] = [
                'id' => (int) $m->id,
                'warehouse_balance_id' => (int) $m->warehouse_balance_id,
                'entry_bon' => $m->entry_bon ?: $entryBon,
                'movement_type' => $m->movement_type,
                'signed_weight' => $sw,
                'signed_packages' => $sp,
                'signed_qty' => $isPackage ? $sp : $sw,
                'unit' => $unit,
                'unit_price' => round((float) $m->unit_price, 2),
                'total_price' => round((float) $m->total_price, 2),
                'movement_date' => $m->movement_date ? substr((string) $m->movement_date, 0, 10) : null,
                'reference_code' => $m->reference_code,
                'source_type' => $m->source_type,
                'source_id' => $m->source_id ? (int) $m->source_id : null,
                'warehouse_balance_operation_id' => $m->warehouse_balance_operation_id ? (int) $m->warehouse_balance_operation_id : null,
                'reversed_movement_id' => $m->reversed_movement_id ? (int) $m->reversed_movement_id : null,
                'reversal_reason' => $m->reversal_reason,
                'is_reversed' => $firstReversal !== null,
                'reversed_by_movement_id' => $firstReversal ? (int) $firstReversal->id : null,
                'actor_id' => $m->actor_id ? (int) $m->actor_id : null,
                'actor_name' => $m->actor?->name,
                'balance_after_weight' => round((float) $m->balance_after_weight, 2),
                'balance_after_packages' => round((float) $m->balance_after_packages, 2),
                'running_weight' => $runningWeight,
                'running_packages' => $runningPackages,
                'running_qty' => $isPackage ? $runningPackages : $runningWeight,
                'metadata' => $m->metadata,
                'is_backfilled' => (bool) $m->is_backfilled,
                'created_at' => $m->created_at?->toIso8601String(),
            ];
        }

        $enteredQty = $isPackage ? $enteredPackages : $enteredWeight;
        $exitedQty = $isPackage ? $exitedPackages : $exitedWeight;
        $remainingQty = $isPackage ? $runningPackages : $runningWeight;

        return [
            'lot' => [
                'id' => (int) $lot->id,
                'warehouse_id' => (int) $lot->warehouse_id,
                'warehouse_name' => $lot->warehouse?->name,
                'stockable_type' => $cleanType,
                'stockable_id' => (int) $lot->stockable_id,
                'article_name' => $lot->article_name,
                'entry_bon' => $entryBon,
                'lot_number' => $entryBon ?? '-',
                'bon_resolution_status' => $lot->bon_resolution_status ?: WarehouseBalance::BON_STATUS_RESOLVED,
                'entry_date' => $lot->date ? substr((string) $lot->date, 0, 10) : null,
                'unit' => $unit,
                'entered_qty' => $enteredQty,
                'exited_qty' => $exitedQty,
                'remaining_qty' => $remainingQty,
                'remaining_weight' => $runningWeight,
                'remaining_packages' => $runningPackages,
                'unit_price' => round((float) ($lot->unit_price ?? 0), 2),
                'supplier_name' => $lot->supplier_name,
                'client_name' => $lot->client_name,
                'lock_version' => (int) ($lot->lock_version ?? 1),
                'input_lot_links' => $lot->input_lot_links,
                'as_of_date' => $asOfNormalized,
            ],
            'movements' => $formattedMovements,
        ];
    }

    /**
     * Daily reconciled stock report for a specific day:
     * opening + entries - exits + adjustments + net_reversals === closing.
     *
     * @param  array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getDailyReport(string $date, array $filters = []): array
    {
        $day = $this->normalizeDate($date);
        $dayUpper = $this->valuationService->dateUpperBound($day);

        $warehouseIds = $this->parseWarehouseIdFilter($filters);
        $scope = strtolower(trim((string) ($filters['scope'] ?? 'all')));
        $stockableType = isset($filters['stockable_type']) && trim((string) $filters['stockable_type']) !== ''
            ? WarehouseBalance::normalizeStockableType((string) $filters['stockable_type'])
            : null;
        $stockableId = isset($filters['stockable_id']) && $filters['stockable_id'] !== ''
            ? (int) $filters['stockable_id']
            : (isset($filters['fish_type_id']) && $filters['fish_type_id'] !== '' ? (int) $filters['fish_type_id'] : null);

        $merchandiseMeta = $this->valuationService->loadWarehousesMeta();
        $scopedMeta = $this->filterMetaByScope($merchandiseMeta, $scope);
        $allowedWhIds = array_keys($scopedMeta);
        if (!empty($warehouseIds)) {
            $allowedWhIds = array_values(array_intersect($allowedWhIds, $warehouseIds));
        }

        if (empty($allowedWhIds)) {
            return [
                'date' => $day,
                'totals' => [
                    'opening_qty' => 0.0,
                    'entries_qty' => 0.0,
                    'exits_qty' => 0.0,
                    'adjustments_qty' => 0.0,
                    'reversals_qty' => 0.0,
                    'closing_qty' => 0.0,
                    'reconciled' => true,
                    'delta' => 0.0,
                ],
                'by_fish_type' => [],
                'lots' => [],
            ];
        }

        $query = DB::table('stock_lot_movements as m')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'm.warehouse_balance_id')
            ->whereIn('m.warehouse_id', $allowedWhIds)
            ->where('m.movement_date', '<=', $dayUpper)
            ->groupBy('m.warehouse_balance_id')
            ->selectRaw("
                m.warehouse_balance_id,
                MAX(m.warehouse_id) as warehouse_id,
                MAX(m.stockable_type) as stockable_type,
                MAX(m.stockable_id) as stockable_id,
                MAX(COALESCE(wb.entry_bon, wb.reception_tracking_number, m.entry_bon)) as raw_bon,
                MAX(wb.date) as entry_date,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date < ? THEN m.signed_weight ELSE 0 END), 0), 2) as opening_weight,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type IN ('entry','transfer_in') THEN m.signed_weight ELSE 0 END), 0), 2) as entries_weight,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -m.signed_weight ELSE 0 END), 0), 2) as exits_weight,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type = 'adjustment' THEN m.signed_weight ELSE 0 END), 0), 2) as adjustments_weight,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type = 'reversal' THEN m.signed_weight ELSE 0 END), 0), 2) as reversals_weight,
                ROUND(COALESCE(SUM(m.signed_weight), 0), 2) as closing_weight,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date < ? THEN m.signed_packages ELSE 0 END), 0), 2) as opening_packages,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type IN ('entry','transfer_in') THEN m.signed_packages ELSE 0 END), 0), 2) as entries_packages,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -m.signed_packages ELSE 0 END), 0), 2) as exits_packages,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type = 'adjustment' THEN m.signed_packages ELSE 0 END), 0), 2) as adjustments_packages,
                ROUND(COALESCE(SUM(CASE WHEN m.movement_date >= ? AND m.movement_date <= ? AND m.movement_type = 'reversal' THEN m.signed_packages ELSE 0 END), 0), 2) as reversals_packages,
                ROUND(COALESCE(SUM(m.signed_packages), 0), 2) as closing_packages
            ", [
                $day,
                $day, $dayUpper,
                $day, $dayUpper,
                $day, $dayUpper,
                $day, $dayUpper,
                $day,
                $day, $dayUpper,
                $day, $dayUpper,
                $day, $dayUpper,
                $day, $dayUpper,
            ]);

        if ($stockableType !== null) {
            $query->where('m.stockable_type', $stockableType);
        }
        if ($stockableId !== null) {
            $query->where('m.stockable_id', $stockableId);
        }

        $rows = $query->get();
        $catalog = $this->valuationService->loadStockableCatalog();

        $totOpening = 0.0;
        $totEntries = 0.0;
        $totExits = 0.0;
        $totAdjustments = 0.0;
        $totReversals = 0.0;
        $totClosing = 0.0;

        $byArticleMap = [];
        $lots = [];

        foreach ($rows as $r) {
            $cleanType = WarehouseBalance::normalizeStockableType((string) $r->stockable_type);
            $isPackage = ($cleanType === 'PackageType');
            $unit = $isPackage ? 'units' : 'Kg';

            $opening = round((float) ($isPackage ? $r->opening_packages : $r->opening_weight), 2);
            $entries = round((float) ($isPackage ? $r->entries_packages : $r->entries_weight), 2);
            $exits = round((float) ($isPackage ? $r->exits_packages : $r->exits_weight), 2);
            $adjustments = round((float) ($isPackage ? $r->adjustments_packages : $r->adjustments_weight), 2);
            $reversals = round((float) ($isPackage ? $r->reversals_packages : $r->reversals_weight), 2);
            $closing = round((float) ($isPackage ? $r->closing_packages : $r->closing_weight), 2);

            if (abs($opening) < 0.001 && abs($entries) < 0.001 && abs($exits) < 0.001
                && abs($adjustments) < 0.001 && abs($reversals) < 0.001 && abs($closing) < 0.001) {
                continue;
            }

            $totOpening = round($totOpening + $opening, 2);
            $totEntries = round($totEntries + $entries, 2);
            $totExits = round($totExits + $exits, 2);
            $totAdjustments = round($totAdjustments + $adjustments, 2);
            $totReversals = round($totReversals + $reversals, 2);
            $totClosing = round($totClosing + $closing, 2);

            $artInfo = $this->valuationService->resolveStockableInfo($cleanType, (int) $r->stockable_id, $catalog);
            $whId = (int) $r->warehouse_id;
            $whName = $merchandiseMeta[$whId]['name'] ?? "Warehouse #{$whId}";
            $entryBon = WarehouseBalance::normalizeBon($r->raw_bon);

            $artKey = "{$cleanType}:{$r->stockable_id}";
            if (!isset($byArticleMap[$artKey])) {
                $byArticleMap[$artKey] = [
                    'stockable_type' => $cleanType,
                    'stockable_id' => (int) $r->stockable_id,
                    'article_name' => $artInfo['name'],
                    'unit' => $unit,
                    'opening_qty' => 0.0,
                    'entries_qty' => 0.0,
                    'exits_qty' => 0.0,
                    'adjustments_qty' => 0.0,
                    'reversals_qty' => 0.0,
                    'closing_qty' => 0.0,
                ];
            }
            $byArticleMap[$artKey]['opening_qty'] = round($byArticleMap[$artKey]['opening_qty'] + $opening, 2);
            $byArticleMap[$artKey]['entries_qty'] = round($byArticleMap[$artKey]['entries_qty'] + $entries, 2);
            $byArticleMap[$artKey]['exits_qty'] = round($byArticleMap[$artKey]['exits_qty'] + $exits, 2);
            $byArticleMap[$artKey]['adjustments_qty'] = round($byArticleMap[$artKey]['adjustments_qty'] + $adjustments, 2);
            $byArticleMap[$artKey]['reversals_qty'] = round($byArticleMap[$artKey]['reversals_qty'] + $reversals, 2);
            $byArticleMap[$artKey]['closing_qty'] = round($byArticleMap[$artKey]['closing_qty'] + $closing, 2);

            $lotExpected = round($opening + $entries - $exits + $adjustments + $reversals, 2);
            $lotDelta = round($closing - $lotExpected, 2);

            $lots[] = [
                'id' => (int) $r->warehouse_balance_id,
                'warehouse_balance_id' => (int) $r->warehouse_balance_id,
                'warehouse_id' => $whId,
                'warehouse_name' => $whName,
                'stockable_type' => $cleanType,
                'stockable_id' => (int) $r->stockable_id,
                'article_name' => $artInfo['name'],
                'entry_bon' => $entryBon,
                'lot_number' => $entryBon ?? '-',
                'entry_date' => $r->entry_date ? substr((string) $r->entry_date, 0, 10) : null,
                'unit' => $unit,
                'opening_qty' => $opening,
                'entries_qty' => $entries,
                'exits_qty' => $exits,
                'adjustments_qty' => $adjustments,
                'reversals_qty' => $reversals,
                'closing_qty' => $closing,
                'reconciled' => abs($lotDelta) <= 0.01,
                'delta' => $lotDelta,
            ];
        }

        $expectedClosing = round($totOpening + $totEntries - $totExits + $totAdjustments + $totReversals, 2);
        $delta = round($totClosing - $expectedClosing, 2);

        return [
            'date' => $day,
            'totals' => [
                'opening_qty' => $totOpening,
                'entries_qty' => $totEntries,
                'exits_qty' => $totExits,
                'adjustments_qty' => $totAdjustments,
                'reversals_qty' => $totReversals,
                'closing_qty' => $totClosing,
                'reconciled' => abs($delta) <= 0.01,
                'delta' => $delta,
            ],
            'by_fish_type' => array_values($byArticleMap),
            'lots' => $lots,
        ];
    }

    /**
     * Global reconciliation summary comparing legacy balance/operation tables against
     * the append-only stock_lot_movements ledger + bon resolution counts.
     *
     * @return array<string, mixed>
     */
    public function getReconciliationSummary(): array
    {
        $legacyBal = DB::table('warehouse_balances as wb')
            ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
            ->whereNull('wb.deleted_at')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->selectRaw("
                COUNT(wb.id) as balances_count,
                ROUND(COALESCE(SUM(wb.total_weight), 0), 2) as total_entered_weight,
                ROUND(COALESCE(SUM(wb.remaining_weight), 0), 2) as total_remaining_weight,
                ROUND(COALESCE(SUM(wb.package_count), 0), 2) as total_entered_packages,
                SUM(CASE WHEN wb.bon_resolution_status = 'resolved' THEN 1 ELSE 0 END) as resolved_count,
                SUM(CASE WHEN wb.bon_resolution_status = 'legacy_duplicate' THEN 1 ELSE 0 END) as legacy_duplicate_count,
                SUM(CASE WHEN wb.bon_resolution_status = 'unresolved_missing' THEN 1 ELSE 0 END) as unresolved_missing_count
            ")
            ->first();

        $legacyOps = DB::table('warehouse_balance_operations as wbo')
            ->join('warehouse_balances as wb', 'wb.id', '=', 'wbo.warehouse_balance_id')
            ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
            ->whereNull('wbo.deleted_at')
            ->whereNull('wb.deleted_at')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->selectRaw('
                COUNT(wbo.id) as ops_count,
                ROUND(COALESCE(SUM(wbo.weight), 0), 2) as total_exited_weight,
                ROUND(COALESCE(SUM(wbo.package_count), 0), 2) as total_exited_packages
            ')
            ->first();

        $ledger = DB::table('stock_lot_movements as m')
            ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->selectRaw("
                COUNT(m.id) as movements_count,
                COUNT(DISTINCT m.warehouse_balance_id) as lots_count,
                SUM(CASE WHEN m.is_backfilled = 1 THEN 1 ELSE 0 END) as backfilled_count,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('entry','transfer_in') THEN m.signed_weight
                    WHEN m.movement_type = 'adjustment' AND m.signed_weight > 0 THEN m.signed_weight
                    WHEN m.movement_type = 'reversal' AND m.signed_weight < 0 THEN m.signed_weight
                    ELSE 0 END), 0), 2) as total_entered_weight,
                ROUND(COALESCE(SUM(CASE
                    WHEN m.movement_type IN ('sale_exit','production_consumption','transfer_out') THEN -m.signed_weight
                    WHEN m.movement_type = 'adjustment' AND m.signed_weight < 0 THEN -m.signed_weight
                    WHEN m.movement_type = 'reversal' AND m.signed_weight > 0 THEN -m.signed_weight
                    ELSE 0 END), 0), 2) as total_exited_weight,
                ROUND(COALESCE(SUM(m.signed_weight), 0), 2) as total_remaining_weight,
                ROUND(COALESCE(SUM(m.signed_packages), 0), 2) as total_remaining_packages
            ")
            ->first();

        $legacyEntered = round((float) ($legacyBal->total_entered_weight ?? 0), 2);
        $legacyExited = round((float) ($legacyOps->total_exited_weight ?? 0), 2);
        $legacyRemaining = round((float) ($legacyBal->total_remaining_weight ?? 0), 2);

        $ledgerEntered = round((float) ($ledger->total_entered_weight ?? 0), 2);
        $ledgerExited = round((float) ($ledger->total_exited_weight ?? 0), 2);
        $ledgerRemaining = round((float) ($ledger->total_remaining_weight ?? 0), 2);

        $deltaEntered = round($ledgerEntered - $legacyEntered, 2);
        $deltaExited = round($ledgerExited - $legacyExited, 2);
        $deltaRemaining = round($ledgerRemaining - $legacyRemaining, 2);

        $dupRows = DB::table('warehouse_balances as wb')
            ->join('warehouses as w', 'w.id', '=', 'wb.warehouse_id')
            ->whereNull('wb.deleted_at')
            ->where('wb.warehouse_operation', 'stock_in')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->where('wb.bon_resolution_status', WarehouseBalance::BON_STATUS_LEGACY_DUPLICATE)
            ->distinct()
            ->get(['wb.warehouse_id', 'wb.stockable_type', 'wb.stockable_id', 'wb.entry_bon', 'wb.reception_tracking_number']);

        $dupGroupKeys = [];
        foreach ($dupRows as $dr) {
            $normBon = WarehouseBalance::normalizeBon($dr->entry_bon ?: $dr->reception_tracking_number);
            if ($normBon !== null) {
                $dupGroupKeys[WarehouseBalance::buildBonUniquenessKey(
                    (int) $dr->warehouse_id,
                    (string) $dr->stockable_type,
                    (int) $dr->stockable_id,
                    $normBon
                )] = true;
            }
        }
        $dupGroups = count($dupGroupKeys);

        $resolvedCount = (int) ($legacyBal->resolved_count ?? 0);
        $legacyDupCount = (int) ($legacyBal->legacy_duplicate_count ?? 0);
        $unresolvedMissingCount = (int) ($legacyBal->unresolved_missing_count ?? 0);

        return [
            'legacy' => [
                'balances_count' => (int) ($legacyBal->balances_count ?? 0),
                'operations_count' => (int) ($legacyOps->ops_count ?? 0),
                'total_entered_weight' => $legacyEntered,
                'total_exited_weight' => $legacyExited,
                'total_remaining_weight' => $legacyRemaining,
            ],
            'ledger' => [
                'movements_count' => (int) ($ledger->movements_count ?? 0),
                'lots_count' => (int) ($ledger->lots_count ?? 0),
                'backfilled_count' => (int) ($ledger->backfilled_count ?? 0),
                'total_entered_weight' => $ledgerEntered,
                'total_exited_weight' => $ledgerExited,
                'total_remaining_weight' => $ledgerRemaining,
                'total_remaining_packages' => round((float) ($ledger->total_remaining_packages ?? 0), 2),
            ],
            'delta' => [
                'entered_weight' => $deltaEntered,
                'exited_weight' => $deltaExited,
                'remaining_weight' => $deltaRemaining,
            ],
            'reconciled' => abs($deltaEntered) <= 0.01
                && abs($deltaExited) <= 0.01
                && abs($deltaRemaining) <= 0.01,
            'bon_resolution' => [
                'resolved_count' => $resolvedCount,
                'legacy_duplicate_count' => $legacyDupCount,
                'legacy_duplicate_groups_count' => $dupGroups,
                'unresolved_missing_count' => $unresolvedMissingCount,
            ],
            'resolved_lots_count' => $resolvedCount,
            'legacy_duplicate_groups_count' => $dupGroups,
            'unresolved_missing_count' => $unresolvedMissingCount,
        ];
    }

    /**
     * Resolve and validate a merchandise warehouse (rejects missing or spare_parts).
     */
    protected function resolveMerchandiseWarehouse(int $warehouseId): Warehouse
    {
        /** @var Warehouse|null $wh */
        $wh = Warehouse::query()->whereKey($warehouseId)->first();
        if (!$wh) {
            throw ValidationException::withMessages([
                'warehouse_id' => ["Warehouse #{$warehouseId} does not exist."],
            ]);
        }
        if ($wh->isSparePartsStock()) {
            throw ValidationException::withMessages([
                'warehouse_id' => ["Warehouse \"{$wh->name}\" is a Spare Parts warehouse and cannot store fish/merchandise lots."],
            ]);
        }

        return $wh;
    }

    /**
     * Validate that the stockable type & ID exist in the database.
     *
     * @return array{type: string, id: int, name: string, is_package: bool}
     */
    protected function resolveStockable(string $rawType, int $stockableId): array
    {
        $cleanType = WarehouseBalance::normalizeStockableType($rawType);
        if (!in_array($cleanType, ['FishType', 'GuanoType', 'PackageType'], true)) {
            throw ValidationException::withMessages([
                'stockable_type' => ["Invalid stockable_type \"{$rawType}\". Allowed: FishType, GuanoType, PackageType."],
            ]);
        }

        if ($stockableId <= 0) {
            throw ValidationException::withMessages([
                'stockable_id' => ["A valid {$cleanType} ID is required."],
            ]);
        }

        $model = match ($cleanType) {
            'FishType' => FishType::query()->whereKey($stockableId)->first(),
            'GuanoType' => GuanoType::query()->whereKey($stockableId)->first(),
            'PackageType' => PackageType::query()->whereKey($stockableId)->first(),
        };

        if (!$model) {
            throw ValidationException::withMessages([
                'stockable_id' => ["Invalid {$cleanType} #{$stockableId}: record does not exist."],
            ]);
        }

        $name = $model->name ?? $model->name_fr ?? $model->name_en ?? $model->name_es ?? "{$cleanType} #{$stockableId}";

        return [
            'type' => $cleanType,
            'id' => (int) $model->getKey(),
            'name' => (string) $name,
            'is_package' => $cleanType === 'PackageType',
        ];
    }

    protected function lotBonExists(
        int $warehouseId,
        string $cleanStockableType,
        int $stockableId,
        string $entryBon,
        string $uniquenessKey
    ): bool {
        if (DB::table('warehouse_balances')
            ->where('bon_uniqueness_key', $uniquenessKey)
            ->whereNull('deleted_at')
            ->exists()) {
            return true;
        }

        $typeVariants = [$cleanStockableType, 'App\\Models\\' . $cleanStockableType];
        $upperBon = mb_strtoupper(trim($entryBon), 'UTF-8');

        $candidates = DB::table('warehouse_balances')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $stockableId)
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at')
            ->where(function ($q) use ($entryBon): void {
                $q->where('entry_bon', $entryBon)
                  ->orWhere('reception_tracking_number', $entryBon);
            })
            ->get(['id', 'entry_bon', 'reception_tracking_number']);

        foreach ($candidates as $cand) {
            $norm = WarehouseBalance::normalizeBon($cand->entry_bon ?: $cand->reception_tracking_number);
            if ($norm !== null && mb_strtoupper($norm, 'UTF-8') === $upperBon) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve an unambiguous lot ID by entry bon + warehouse + stockable (rejecting missing or ambiguous legacy duplicates).
     *
     * @param array{type: string, id: int, name: string, is_package: bool}|null $suppliedStockable
     */
    protected function resolveUnambiguousLotIdByBon(
        string $entryBon,
        ?int $warehouseId,
        ?array $suppliedStockable
    ): int {
        if ($suppliedStockable === null) {
            throw ValidationException::withMessages([
                'stockable_id' => ['Fish type (stockable_id) is required when resolving a lot by entry_bon.'],
            ]);
        }

        $typeVariants = [$suppliedStockable['type'], 'App\\Models\\' . $suppliedStockable['type']];
        $upperBon = mb_strtoupper(trim($entryBon), 'UTF-8');

        $query = DB::table('warehouse_balances')
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $suppliedStockable['id'])
            ->where('warehouse_operation', 'stock_in')
            ->whereNull('deleted_at');

        if ($warehouseId !== null) {
            $query->where('warehouse_id', $warehouseId);
        }

        $rows = $query->get(['id', 'warehouse_id', 'entry_bon', 'reception_tracking_number']);
        $matches = [];
        foreach ($rows as $r) {
            $norm = WarehouseBalance::normalizeBon($r->entry_bon ?: $r->reception_tracking_number);
            if ($norm !== null && mb_strtoupper($norm, 'UTF-8') === $upperBon) {
                $matches[] = (int) $r->id;
            }
        }

        if (count($matches) === 0) {
            throw ValidationException::withMessages([
                'entry_bon' => [
                    sprintf(
                        'No active lot found with entry bon "%s" for %s%s.',
                        $entryBon,
                        $suppliedStockable['name'],
                        $warehouseId !== null ? " in warehouse #{$warehouseId}" : ''
                    ),
                ],
            ]);
        }

        if (count($matches) > 1) {
            throw ValidationException::withMessages([
                'entry_bon' => [
                    sprintf(
                        'Entry bon "%s" is ambiguous and matches %d lots for %s. Please specify warehouse_balance_id explicitly.',
                        $entryBon,
                        count($matches),
                        $suppliedStockable['name']
                    ),
                ],
            ]);
        }

        return $matches[0];
    }

    /**
     * Lazily bootstrap baseline ledger rows for a locked legacy lot that has zero movements yet.
     */
    protected function ensureLedgerBaselineForLockedLot(WarehouseBalance $lot): void
    {
        $hasMovements = StockLotMovement::query()
            ->where('warehouse_balance_id', $lot->id)
            ->exists();

        if ($hasMovements) {
            return;
        }

        $cleanType = WarehouseBalance::normalizeStockableType((string) $lot->stockable_type);
        $entryBon = $lot->entry_bon ?: WarehouseBalance::normalizeBon($lot->reception_tracking_number);
        $entryDate = $lot->date ? substr((string) $lot->date, 0, 10) : date('Y-m-d');

        $ops = DB::table('warehouse_balance_operations')
            ->where('warehouse_balance_id', $lot->id)
            ->whereNull('deleted_at')
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $existingOpsWeight = round((float) $ops->sum('weight'), 2);
        $rawTotalWeight = round((float) $lot->total_weight, 2);
        $initWeight = $rawTotalWeight > 0
            ? $rawTotalWeight
            : round(max(0.0, (float) $lot->remaining_weight) + $existingOpsWeight, 2);
        $initPackages = round((float) $lot->package_count, 2);

        $entryType = str_contains((string) $lot->source_type, 'Transfer')
            ? StockLotMovement::TYPE_TRANSFER_IN
            : StockLotMovement::TYPE_ENTRY;

        StockLotMovement::create([
            'warehouse_balance_id' => $lot->id,
            'warehouse_id' => $lot->warehouse_id,
            'stockable_type' => $cleanType,
            'stockable_id' => $lot->stockable_id,
            'entry_bon' => $entryBon,
            'movement_type' => $entryType,
            'signed_weight' => $initWeight,
            'signed_packages' => $initPackages,
            'unit_price' => round((float) ($lot->unit_price ?? 0), 2),
            'total_price' => round((float) ($lot->total_price ?? 0), 2),
            'movement_date' => $entryDate,
            'reference_code' => $entryBon,
            'source_type' => $lot->source_type ?: 'Legacy',
            'source_id' => $lot->source_id,
            'warehouse_balance_operation_id' => null,
            'reversed_movement_id' => null,
            'reversal_reason' => null,
            'actor_id' => $lot->created_by,
            'balance_after_weight' => $initWeight,
            'balance_after_packages' => $initPackages,
            'metadata' => ['auto_bootstrapped' => true],
            'is_backfilled' => true,
        ]);

        $runningWeight = $initWeight;
        $runningPackages = $initPackages;

        foreach ($ops as $op) {
            $opW = round((float) $op->weight, 2);
            $opP = round((float) $op->package_count, 2);
            $runningWeight = round($runningWeight - $opW, 2);
            $runningPackages = round($runningPackages - $opP, 2);

            StockLotMovement::create([
                'warehouse_balance_id' => $lot->id,
                'warehouse_id' => $lot->warehouse_id,
                'stockable_type' => $cleanType,
                'stockable_id' => $lot->stockable_id,
                'entry_bon' => $entryBon,
                'movement_type' => self::mapLegacyOperationType((string) ($op->source_type ?? '')),
                'signed_weight' => -$opW,
                'signed_packages' => -$opP,
                'unit_price' => round((float) ($op->unit_price ?? 0), 2),
                'total_price' => round((float) ($op->total_price ?? 0), 2),
                'movement_date' => $op->date ? substr((string) $op->date, 0, 10) : $entryDate,
                'reference_code' => $entryBon,
                'source_type' => $op->source_type ?: 'Legacy',
                'source_id' => $op->source_id ? (int) $op->source_id : null,
                'warehouse_balance_operation_id' => (int) $op->id,
                'reversed_movement_id' => null,
                'reversal_reason' => null,
                'actor_id' => null,
                'balance_after_weight' => max(0.0, $runningWeight),
                'balance_after_packages' => max(0.0, $runningPackages),
                'metadata' => ['auto_bootstrapped' => true],
                'is_backfilled' => true,
            ]);
        }
    }

    /**
     * Compute true remaining weight & packages from the ledger for a locked lot.
     *
     * @return array{remaining_weight: float, remaining_packages: float}
     */
    protected function computeLockedLotPosition(int $lotId): array
    {
        $row = DB::table('stock_lot_movements')
            ->where('warehouse_balance_id', $lotId)
            ->selectRaw('ROUND(COALESCE(SUM(signed_weight), 0), 2) as rem_w, ROUND(COALESCE(SUM(signed_packages), 0), 2) as rem_p')
            ->first();

        return [
            'remaining_weight' => round((float) ($row->rem_w ?? 0), 2),
            'remaining_packages' => round((float) ($row->rem_p ?? 0), 2),
        ];
    }

    /**
     * Optimistically update `warehouse_balances` using compare-and-swap on `lock_version`.
     *
     * @param array<string, mixed> $extraCols
     */
    protected function applyOptimisticBalanceUpdate(
        WarehouseBalance $lot,
        int $expectedVersion,
        float $newRemainingWeight,
        bool $newIsFinished,
        array $extraCols = []
    ): void {
        $updates = array_merge($extraCols, [
            'remaining_weight' => round(max(0.0, $newRemainingWeight), 2),
            'is_finished' => $newIsFinished ? 1 : 0,
            'lock_version' => $expectedVersion + 1,
            'updated_at' => now(),
        ]);

        $affected = DB::table('warehouse_balances')
            ->where('id', $lot->id)
            ->where('lock_version', $expectedVersion)
            ->update($updates);

        if ($affected !== 1) {
            $actualVersion = (int) DB::table('warehouse_balances')->where('id', $lot->id)->value('lock_version');
            throw new OptimisticLockConflictException((int) $lot->id, $expectedVersion, $actualVersion);
        }

        $lot->remaining_weight = $updates['remaining_weight'];
        $lot->is_finished = $newIsFinished;
        $lot->lock_version = $expectedVersion + 1;
    }

    public static function mapLegacyOperationType(string $sourceType): string
    {
        if (str_contains($sourceType, 'Shipping') || str_contains($sourceType, 'Sell')) {
            return StockLotMovement::TYPE_SALE_EXIT;
        }
        if (str_contains($sourceType, 'Production')) {
            return StockLotMovement::TYPE_PRODUCTION_CONSUMPTION;
        }
        if (str_contains($sourceType, 'Transfer')) {
            return StockLotMovement::TYPE_TRANSFER_OUT;
        }
        return StockLotMovement::TYPE_ADJUSTMENT;
    }

    protected function normalizeDate(mixed $raw): string
    {
        if ($raw instanceof \DateTimeInterface) {
            return $raw->format('Y-m-d');
        }
        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return date('Y-m-d');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $str, $m)) {
            return $m[0];
        }
        $ts = strtotime($str);
        if ($ts === false) {
            throw ValidationException::withMessages([
                'date' => ["Invalid date format: \"{$str}\"."],
            ]);
        }
        return date('Y-m-d', $ts);
    }

    /**
     * @param  array<string, mixed> $filters
     * @return array<int, int>
     */
    protected function parseWarehouseIdFilter(array $filters): array
    {
        $ids = [];
        if (isset($filters['warehouse_id']) && $filters['warehouse_id'] !== '') {
            $ids[] = (int) $filters['warehouse_id'];
        }
        if (!empty($filters['warehouse_ids'])) {
            $raw = $filters['warehouse_ids'];
            if (is_string($raw)) {
                $raw = explode(',', $raw);
            }
            if (is_array($raw)) {
                foreach ($raw as $v) {
                    $intVal = (int) $v;
                    if ($intVal > 0) {
                        $ids[] = $intVal;
                    }
                }
            }
        }
        return array_values(array_unique(array_filter($ids, static fn (int $v) => $v > 0)));
    }

    /**
     * Filter warehouse metadata map by cold-storage scope ('company' | 'client' | 'packaging' | 'all').
     *
     * @param  array<int, array<string, mixed>> $allMeta
     * @return array<int, array<string, mixed>>
     */
    protected function filterMetaByScope(array $allMeta, string $scope): array
    {
        $norm = strtolower(trim($scope));
        if ($norm === '' || $norm === 'all') {
            return $allMeta;
        }

        $filtered = [];
        foreach ($allMeta as $whId => $meta) {
            $stockType = $meta['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY;
            $whType = (string) ($meta['warehouse_type'] ?? 'FishType');
            $isCarton = !empty($meta['is_carton_source']);
            $isPackaging = ($whType === 'PackageType' || $isCarton);

            if ($norm === 'packaging' && $isPackaging) {
                $filtered[$whId] = $meta;
            } elseif ($norm === 'client' && $stockType === Warehouse::STOCK_TYPE_THIRD_PARTY && !$isPackaging) {
                $filtered[$whId] = $meta;
            } elseif ($norm === 'company' && $stockType === Warehouse::STOCK_TYPE_COMPANY && !$isPackaging) {
                $filtered[$whId] = $meta;
            }
        }

        return $filtered;
    }

    /**
     * @return array<string, mixed>
     */
    protected function emptyLotsAsOfPayload(string $asOfDate, bool $isHistorical, int $page, int $perPage): array
    {
        return [
            'as_of_date' => $asOfDate,
            'is_historical' => $isHistorical,
            'summary' => [
                'lots_count' => 0,
                'active_lots_count' => 0,
                'depleted_lots_count' => 0,
                'total_entered_qty' => 0.0,
                'total_exited_qty' => 0.0,
                'total_remaining_qty' => 0.0,
                'total_entered_weight' => 0.0,
                'total_exited_weight' => 0.0,
                'total_remaining_weight' => 0.0,
                'total_entered_packages' => 0.0,
                'total_exited_packages' => 0.0,
                'total_remaining_packages' => 0.0,
                'reconciled' => true,
            ],
            'by_fish_type' => [],
            'lots' => [
                'data' => [],
                'current_page' => $page,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
            ],
        ];
    }

    protected function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        return $sqlState === '23000' || $driverCode === 1062 || str_contains(strtolower($e->getMessage()), 'unique');
    }

    protected function dispatchMovementBroadcast(
        StockLotMovement $movement,
        WarehouseBalance $lot,
        string $action,
        ?User $actor
    ): void {
        $payload = [
            'id' => (int) $movement->id,
            'warehouse_balance_id' => (int) $lot->id,
            'warehouse_id' => (int) $lot->warehouse_id,
            'stockable_type' => $movement->stockable_type,
            'stockable_id' => (int) $movement->stockable_id,
            'entry_bon' => $movement->entry_bon,
            'movement_type' => $movement->movement_type,
            'signed_weight' => (float) $movement->signed_weight,
            'signed_packages' => (float) $movement->signed_packages,
            'balance_after_weight' => (float) $movement->balance_after_weight,
            'balance_after_packages' => (float) $movement->balance_after_packages,
            'movement_date' => $movement->movement_date ? substr((string) $movement->movement_date, 0, 10) : null,
            'reference_code' => $movement->reference_code,
            'warehouse_touched' => true,
        ];

        $userName = $actor?->name ?: 'System';
        $actorId = $actor?->id;

        TransactionAfterCommit::run($lot->getConnectionName(), function () use ($action, $movement, $userName, $payload, $actorId): void {
            WarehouseCacheService::bumpVersion();
            try {
                broadcast(new ModelChanged(
                    'StockLotMovement',
                    $action,
                    (int) $movement->id,
                    $userName,
                    $payload,
                    $actorId,
                    'warehouses.view',
                    ['warehouses']
                ))->toOthers();
            } catch (\Throwable $e) {
                // Non-blocking if WS broker is unavailable
            }
        });
    }
}
