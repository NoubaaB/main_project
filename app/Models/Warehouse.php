<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Warehouse extends Model
{
    use HasFactory, SoftDeletes;

    public const STOCK_TYPE_COMPANY = 'company';
    public const STOCK_TYPE_THIRD_PARTY = 'third_party';
    public const STOCK_TYPE_SPARE_PARTS = 'spare_parts';

    public const STOCK_TYPES = [
        self::STOCK_TYPE_COMPANY,
        self::STOCK_TYPE_THIRD_PARTY,
        self::STOCK_TYPE_SPARE_PARTS,
    ];

    public const MERCHANDISE_STOCK_TYPES = [
        self::STOCK_TYPE_COMPANY,
        self::STOCK_TYPE_THIRD_PARTY,
    ];

    protected $fillable = [
        'name', 'description', 'warehouse_category_id',
        'warehouse_type', 'stock_type', 'client_id', 'supplier_id',
        'has_sejour', 'operation_service_fee',
        'is_allow_price', 'allow_production_effect',
        'total_weight', 'is_carton_source',
    ];

    protected $casts = [
        'warehouse_category_id' => 'integer',
        'client_id' => 'integer',
        'supplier_id' => 'integer',
        'has_sejour' => 'boolean',
        'is_allow_price' => 'boolean',
        'allow_production_effect' => 'boolean',
        'is_carton_source' => 'boolean',
        'operation_service_fee' => 'decimal:2',
        'total_weight' => 'decimal:2',
    ];

    protected $appends = ['active_sejour_rate'];

    protected static function booted(): void
    {
        static::saving(function (self $warehouse) {
            $warehouse->stock_type = static::normalizeStockType($warehouse->stock_type);
            if ($warehouse->isSparePartsStock()) {
                $warehouse->client_id = null;
                $warehouse->supplier_id = null;
                $warehouse->warehouse_type = null;
                $warehouse->has_sejour = false;
                $warehouse->operation_service_fee = 0;
                $warehouse->allow_production_effect = false;
                $warehouse->is_carton_source = false;
            } elseif ($warehouse->warehouse_type === null || trim((string) $warehouse->warehouse_type) === '') {
                $warehouse->warehouse_type = 'FishType';
            }
        });

        $invalidate = function () {
            FishTypeWap::clearWarehouseStockTypesCache();
            \App\Services\WarehouseCacheService::bumpVersion();
        };

        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public function getActiveSejourRateAttribute(): ?array
    {
        if (!$this->has_sejour || $this->isSparePartsStock() || !$this->relationLoaded('sejourRates')) {
            return null;
        }

        $today = now()->format('Y-m-d');
        $rate = $this->sejourRates
            ->sortByDesc('id')
            ->sortByDesc(fn ($r) => $r->start_date ? $r->start_date->format('Y-m-d') : '')
            ->first(function ($r) use ($today) {
                $start = $r->start_date ? $r->start_date->format('Y-m-d') : '';
                if ($start === '' || $start > $today) {
                    return false;
                }
                if ($r->end_date !== null && $r->end_date->format('Y-m-d') < $today) {
                    return false;
                }
                return true;
            });

        if (!$rate) {
            return null;
        }

        return [
            'id' => (int) $rate->id,
            'warehouse_id' => (int) $rate->warehouse_id,
            'start_date' => $rate->start_date?->format('Y-m-d'),
            'end_date' => $rate->end_date?->format('Y-m-d'),
            'daily_rate_per_kg' => (float) $rate->daily_rate_per_kg,
            'service_unit_price' => (float) $rate->service_unit_price,
            'weight_unit' => (int) ($rate->weight_unit ?: 1000),
            'status' => $rate->end_date === null ? 'ongoing' : 'dated',
        ];
    }

    public static function isKnownStockTypeInput(?string $stockType): bool
    {
        $val = strtolower(trim((string) $stockType));
        return in_array($val, [
            'company',
            'third_party', 'client', 'partner',
            'spare_parts', 'spare_part', 'spare', 'mro',
        ], true);
    }

    public static function normalizeStockType(?string $stockType): string
    {
        $val = strtolower(trim((string) $stockType));
        if (in_array($val, ['third_party', 'client', 'partner'], true)) {
            return self::STOCK_TYPE_THIRD_PARTY;
        }
        if (in_array($val, ['spare_parts', 'spare_part', 'spare', 'mro'], true)) {
            return self::STOCK_TYPE_SPARE_PARTS;
        }
        return self::STOCK_TYPE_COMPANY;
    }

    public function setStockTypeAttribute(?string $value): void
    {
        $this->attributes['stock_type'] = static::normalizeStockType($value);
    }

    public function isCompanyStock(): bool
    {
        return static::normalizeStockType($this->stock_type) === self::STOCK_TYPE_COMPANY;
    }

    public function isThirdPartyStock(): bool
    {
        return static::normalizeStockType($this->stock_type) === self::STOCK_TYPE_THIRD_PARTY;
    }

    public function isSparePartsStock(): bool
    {
        return static::normalizeStockType($this->stock_type) === self::STOCK_TYPE_SPARE_PARTS;
    }

    public function isMerchandiseStock(): bool
    {
        return in_array(static::normalizeStockType($this->stock_type), self::MERCHANDISE_STOCK_TYPES, true);
    }

    public function scopeCompany($query)
    {
        return $query->where('stock_type', self::STOCK_TYPE_COMPANY);
    }

    public function scopeThirdParty($query)
    {
        return $query->where('stock_type', self::STOCK_TYPE_THIRD_PARTY);
    }

    public function scopeSpareParts($query)
    {
        return $query->where('stock_type', self::STOCK_TYPE_SPARE_PARTS);
    }

    public function scopeMerchandise($query)
    {
        return $query->whereIn('stock_type', self::MERCHANDISE_STOCK_TYPES);
    }

    public function linkedSpareParts()
    {
        return $this->hasMany(SparePart::class, 'warehouse_id');
    }

    /**
     * Normalize write payload fields according to the target stock_type.
     */
    public static function normalizePayloadForStockType(array $data, string $stockType, ?self $existing = null): array
    {
        $stockType = static::normalizeStockType($stockType);
        $data['stock_type'] = $stockType;

        if ($stockType === self::STOCK_TYPE_SPARE_PARTS) {
            $data['client_id'] = null;
            $data['supplier_id'] = null;
            $data['warehouse_type'] = null;
            $data['has_sejour'] = false;
            $data['operation_service_fee'] = 0;
            $data['allow_production_effect'] = false;
            $data['is_carton_source'] = false;
        } elseif ($stockType === self::STOCK_TYPE_COMPANY) {
            $data['client_id'] = null;
            $data['supplier_id'] = null;
            if (!array_key_exists('warehouse_type', $data) || $data['warehouse_type'] === null || trim((string) $data['warehouse_type']) === '') {
                $data['warehouse_type'] = $existing?->warehouse_type ?: 'FishType';
            }
        } elseif (!array_key_exists('warehouse_type', $data) || $data['warehouse_type'] === null || trim((string) $data['warehouse_type']) === '') {
            $data['warehouse_type'] = $existing?->warehouse_type ?: 'FishType';
        }

        return $data;
    }

    /**
     * Guard against unsafe conversions between merchandise and spare_parts warehouses.
     *
     * @throws ValidationException
     */
    public function validateStockTypeTransition(string $targetStockType): void
    {
        $targetStockType = static::normalizeStockType($targetStockType);
        $currentIsSpare = $this->isSparePartsStock();
        $targetIsSpare = $targetStockType === self::STOCK_TYPE_SPARE_PARTS;

        if (!$currentIsSpare && $targetIsSpare) {
            $conflicts = [];
            $tables = [
                'detail_charges' => 'detail_charges',
                'detail_productions' => 'detail_productions',
                'detail_shippings' => 'detail_shippings',
                'detail_inventories' => 'detail_inventories',
                'warehouse_balances' => 'warehouse_balances',
                'sejour_rates' => 'sejour_rates',
                'storage_invoices' => 'storage_invoices',
            ];

            foreach ($tables as $table => $label) {
                if (DB::table($table)->where('warehouse_id', $this->id)->whereNull('deleted_at')->exists()) {
                    $conflicts[] = $label;
                }
            }

            if (DB::table('detail_warehouse_transfers')
                ->where(function ($q) {
                    $q->where('source_warehouse_id', $this->id)
                      ->orWhere('destination_warehouse_id', $this->id);
                })
                ->whereNull('deleted_at')
                ->exists()) {
                $conflicts[] = 'detail_warehouse_transfers';
            }

            if (!empty($conflicts)) {
                throw ValidationException::withMessages([
                    'stock_type' => [
                        __('Cannot convert warehouse ":name" to Spare Parts because it has existing merchandise/storage records (:records).', [
                            'name' => $this->name,
                            'records' => implode(', ', $conflicts),
                        ]),
                    ],
                ]);
            }
        } elseif ($currentIsSpare && !$targetIsSpare) {
            if (DB::table('spare_parts')->where('warehouse_id', $this->id)->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages([
                    'stock_type' => [
                        __('Cannot convert Spare Parts warehouse ":name" to Merchandise because it has linked spare parts SKUs.', [
                            'name' => $this->name,
                        ]),
                    ],
                ]);
            }
        }
    }

    public function category()
    {
        return $this->belongsTo(WarehouseCategory::class, 'warehouse_category_id');
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function balances()
    {
        return $this->hasMany(WarehouseBalance::class);
    }

    public function sejourRates()
    {
        return $this->hasMany(SejourRate::class);
    }

    /**
     * Resolve a unique chamber name, disambiguating with a numeric suffix only when exact name collides.
     */
    public static function resolveUniqueName(string $baseName, ?int $ignoreId = null): string
    {
        $clean = trim($baseName) ?: 'Chambre';
        $exists = fn (string $candidate) => static::withTrashed()
            ->where('name', $candidate)
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();

        if (!$exists($clean)) {
            return $clean;
        }

        $suffix = 2;
        while ($exists("{$clean} ({$suffix})")) {
            $suffix++;
        }

        return "{$clean} ({$suffix})";
    }

    /**
     * Shared validation rules for partner chamber creation/sync payloads.
     */
    public static function partnerChamberValidationRules(): array
    {
        return [
            'create_chamber' => 'nullable|boolean',
            'chamber_name' => 'nullable|string|max:255',
            'chamber_category_id' => 'nullable|exists:warehouse_categories,id',
            'chamber_has_sejour' => 'nullable|boolean',
            'chamber_type' => 'nullable|string|in:FishType,GuanoType,PackageType',
            'chambers' => 'nullable|array',
            'chambers.*.id' => 'nullable|integer|exists:warehouses,id',
            'chambers.*.name' => 'required_with:chambers|string|max:255',
            'chambers.*.warehouse_category_id' => 'nullable|exists:warehouse_categories,id',
            'chambers.*.has_sejour' => 'nullable|boolean',
            'chambers.*.warehouse_type' => 'nullable|string|in:FishType,GuanoType,PackageType',
            'chambers.*.description' => 'nullable|string',
        ];
    }

    /**
     * Create or sync linked partner storage chambers from ClientController / SupplierController payloads.
     *
     * @param  Model         $partner
     * @param  'client'|'supplier' $partnerRole
     * @param  array         $input
     * @param  callable|null $broadcaster fn(string $model, string $action, int $id, array $newData, array $oldData)
     * @return array{created_warehouse: ?Warehouse, synced_warehouses: array<int, Warehouse>}
     */
    public static function syncPartnerChambers(Model $partner, string $partnerRole, array $input, ?callable $broadcaster = null): array
    {
        $fkCol = $partnerRole === 'client' ? 'client_id' : 'supplier_id';
        $otherFkCol = $partnerRole === 'client' ? 'supplier_id' : 'client_id';
        $relations = ['category', 'client:id,name', 'supplier:id,name', 'sejourRates'];

        $createdWarehouse = null;
        $syncedWarehouses = [];

        $createChamber = filter_var($input['create_chamber'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($createChamber) {
            $desiredName = trim((string) ($input['chamber_name'] ?? ''));
            if ($desiredName === '') {
                $desiredName = (string) $partner->name;
            }
            $hasSejour = array_key_exists('chamber_has_sejour', $input) && $input['chamber_has_sejour'] !== null
                ? filter_var($input['chamber_has_sejour'], FILTER_VALIDATE_BOOLEAN)
                : true;

            $createdWarehouse = static::create([
                'name' => static::resolveUniqueName($desiredName),
                'warehouse_category_id' => $input['chamber_category_id'] ?? null,
                'warehouse_type' => $input['chamber_type'] ?? 'FishType',
                'stock_type' => 'third_party',
                $fkCol => $partner->id,
                $otherFkCol => null,
                'has_sejour' => $hasSejour,
            ]);
            $createdWarehouse->load($relations);
            if ($broadcaster) {
                $broadcaster('Warehouse', 'created', $createdWarehouse->id, $createdWarehouse->toArray(), []);
            }
            $syncedWarehouses[] = $createdWarehouse;
        }

        if (!empty($input['chambers']) && is_array($input['chambers'])) {
            foreach ($input['chambers'] as $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                if (!empty($entry['id'])) {
                    $wh = static::findOrFail((int) $entry['id']);
                    if ($wh->isSparePartsStock()) {
                        throw ValidationException::withMessages([
                            'chambers' => [
                                __('Warehouse ":name" (#:id) is a Spare Parts warehouse and cannot be linked or converted to a partner storage chamber.', [
                                    'name' => $wh->name,
                                    'id' => $wh->id,
                                ]),
                            ],
                        ]);
                    }
                    if ($wh->{$fkCol} !== null && (int) $wh->{$fkCol} !== (int) $partner->id) {
                        throw ValidationException::withMessages([
                            'chambers' => ['Chamber #' . $wh->id . ' is already linked to another partner.'],
                        ]);
                    }
                    $oldWhData = $wh->toArray();

                    $newName = trim((string) ($entry['name'] ?? $wh->name));
                    if ($newName !== '' && $newName !== $wh->name) {
                        $collision = static::withTrashed()
                            ->where('name', $newName)
                            ->where('id', '!=', $wh->id)
                            ->exists();
                        if ($collision) {
                            throw ValidationException::withMessages([
                                'chambers' => ["Warehouse name \"{$newName}\" is already taken."],
                            ]);
                        }
                    }

                    $updatePayload = [
                        'name' => $newName !== '' ? $newName : $wh->name,
                        'stock_type' => 'third_party',
                        $fkCol => $partner->id,
                    ];
                    if (array_key_exists('warehouse_category_id', $entry)) {
                        $updatePayload['warehouse_category_id'] = $entry['warehouse_category_id'];
                    }
                    if (array_key_exists('has_sejour', $entry) && $entry['has_sejour'] !== null) {
                        $updatePayload['has_sejour'] = filter_var($entry['has_sejour'], FILTER_VALIDATE_BOOLEAN);
                    }
                    if (!empty($entry['warehouse_type'])) {
                        $updatePayload['warehouse_type'] = $entry['warehouse_type'];
                    }
                    if (array_key_exists('description', $entry)) {
                        $updatePayload['description'] = $entry['description'];
                    }

                    $wh->update($updatePayload);
                    $wh->load($relations);
                    if ($broadcaster) {
                        $broadcaster('Warehouse', 'updated', $wh->id, $wh->toArray(), $oldWhData);
                    }
                    $syncedWarehouses[] = $wh;
                } else {
                    $desiredName = trim((string) ($entry['name'] ?? ''));
                    if ($desiredName === '') {
                        $desiredName = (string) $partner->name;
                    }
                    $hasSejour = array_key_exists('has_sejour', $entry) && $entry['has_sejour'] !== null
                        ? filter_var($entry['has_sejour'], FILTER_VALIDATE_BOOLEAN)
                        : true;

                    $wh = static::create([
                        'name' => static::resolveUniqueName($desiredName),
                        'description' => $entry['description'] ?? null,
                        'warehouse_category_id' => $entry['warehouse_category_id'] ?? ($input['chamber_category_id'] ?? null),
                        'warehouse_type' => $entry['warehouse_type'] ?? 'FishType',
                        'stock_type' => 'third_party',
                        $fkCol => $partner->id,
                        $otherFkCol => null,
                        'has_sejour' => $hasSejour,
                    ]);
                    $wh->load($relations);
                    if ($broadcaster) {
                        $broadcaster('Warehouse', 'created', $wh->id, $wh->toArray(), []);
                    }
                    if ($createdWarehouse === null) {
                        $createdWarehouse = $wh;
                    }
                    $syncedWarehouses[] = $wh;
                }
            }
        }

        return [
            'created_warehouse' => $createdWarehouse,
            'synced_warehouses' => $syncedWarehouses,
        ];
    }

    /**
     * Recalculate total_weight from all non-finished balances.
     */
    public function recalculateTotalWeight(): void
    {
        if ($this->isSparePartsStock()) {
            $this->total_weight = 0;
            $this->saveQuietly();
            \App\Services\WarehouseCacheService::bumpVersion();
            return;
        }

        $this->total_weight = round(
            $this->balances()
                ->where('is_finished', false)
                ->where('remaining_weight', '>', 0)
                ->sum('remaining_weight'),
            2
        );
        $this->saveQuietly(); // saveQuietly to avoid infinite loops
        \App\Services\WarehouseCacheService::bumpVersion();
    }
}
