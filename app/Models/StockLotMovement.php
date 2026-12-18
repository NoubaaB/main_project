<?php

namespace App\Models;

use App\Services\WarehouseCacheService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class StockLotMovement extends Model
{
    public const TYPE_ENTRY = 'entry';
    public const TYPE_PRODUCTION_CONSUMPTION = 'production_consumption';
    public const TYPE_SALE_EXIT = 'sale_exit';
    public const TYPE_TRANSFER_OUT = 'transfer_out';
    public const TYPE_TRANSFER_IN = 'transfer_in';
    public const TYPE_ADJUSTMENT = 'adjustment';
    public const TYPE_REVERSAL = 'reversal';

    public const TYPES = [
        self::TYPE_ENTRY,
        self::TYPE_PRODUCTION_CONSUMPTION,
        self::TYPE_SALE_EXIT,
        self::TYPE_TRANSFER_OUT,
        self::TYPE_TRANSFER_IN,
        self::TYPE_ADJUSTMENT,
        self::TYPE_REVERSAL,
    ];

    public const EXIT_TYPES = [
        self::TYPE_PRODUCTION_CONSUMPTION,
        self::TYPE_SALE_EXIT,
        self::TYPE_TRANSFER_OUT,
    ];

    public const ENTRY_TYPES = [
        self::TYPE_ENTRY,
        self::TYPE_TRANSFER_IN,
    ];

    protected $table = 'stock_lot_movements';

    public $timestamps = false;

    private static int $immutabilityBypassDepth = 0;

    protected $fillable = [
        'warehouse_balance_id',
        'warehouse_id',
        'stockable_type',
        'stockable_id',
        'entry_bon',
        'movement_type',
        'signed_weight',
        'signed_packages',
        'unit_price',
        'total_price',
        'movement_date',
        'reference_code',
        'source_type',
        'source_id',
        'warehouse_balance_operation_id',
        'reversed_movement_id',
        'reversal_reason',
        'actor_id',
        'balance_after_weight',
        'balance_after_packages',
        'metadata',
        'is_backfilled',
        'created_at',
    ];

    protected $casts = [
        'warehouse_balance_id' => 'integer',
        'warehouse_id' => 'integer',
        'stockable_id' => 'integer',
        'signed_weight' => 'decimal:2',
        'signed_packages' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
        'movement_date' => 'date:Y-m-d',
        'source_id' => 'integer',
        'warehouse_balance_operation_id' => 'integer',
        'reversed_movement_id' => 'integer',
        'actor_id' => 'integer',
        'balance_after_weight' => 'decimal:2',
        'balance_after_packages' => 'decimal:2',
        'metadata' => 'array',
        'is_backfilled' => 'boolean',
        'created_at' => 'datetime',
    ];

    /**
     * Escape hatch reserved strictly for `stock:backfill-lot-ledger --rollback`.
     */
    public static function withoutImmutabilityGuard(callable $callback): mixed
    {
        self::$immutabilityBypassDepth++;
        try {
            return $callback();
        } finally {
            self::$immutabilityBypassDepth = max(0, self::$immutabilityBypassDepth - 1);
        }
    }

    public static function isImmutabilityGuardBypassed(): bool
    {
        return self::$immutabilityBypassDepth > 0;
    }

    protected static function booted(): void
    {
        static::creating(function (self $movement): void {
            if ($movement->created_at === null) {
                $movement->created_at = now();
            }
            if ($movement->stockable_type !== null && $movement->stockable_type !== '') {
                $movement->stockable_type = WarehouseBalance::normalizeStockableType($movement->stockable_type);
            }
        });

        static::created(function (): void {
            WarehouseCacheService::bumpVersion();
        });

        static::updating(function (): void {
            if (!self::isImmutabilityGuardBypassed()) {
                throw new LogicException(
                    'StockLotMovement records are append-only and immutable. Record a reversal movement instead of updating.'
                );
            }
        });

        static::deleting(function (): void {
            if (!self::isImmutabilityGuardBypassed()) {
                throw new LogicException(
                    'StockLotMovement records are append-only and cannot be deleted. Record a reversal movement instead.'
                );
            }
        });
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(WarehouseBalance::class, 'warehouse_balance_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function reversedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_movement_id');
    }

    public function reversals(): HasMany
    {
        return $this->hasMany(self::class, 'reversed_movement_id');
    }

    public function legacyOperation(): BelongsTo
    {
        return $this->belongsTo(WarehouseBalanceOperation::class, 'warehouse_balance_operation_id');
    }
}
