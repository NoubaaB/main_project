<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Warehouse extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name', 'description', 'warehouse_category_id',
        'warehouse_type', 'stock_type', 'client_id', 'supplier_id',
        'has_sejour', 'operation_service_fee',
        'is_allow_price', 'allow_production_effect',
        'total_weight',
    ];

    protected $casts = [
        'warehouse_category_id' => 'integer',
        'client_id' => 'integer',
        'supplier_id' => 'integer',
        'has_sejour' => 'boolean',
        'is_allow_price' => 'boolean',
        'allow_production_effect' => 'boolean',
        'operation_service_fee' => 'decimal:2',
        'total_weight' => 'decimal:2',
    ];

    protected $appends = ['active_sejour_rate'];

    protected static function booted(): void
    {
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
        if (!$this->has_sejour || !$this->relationLoaded('sejourRates')) {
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

    public static function normalizeStockType(?string $stockType): string
    {
        $val = strtolower(trim((string) $stockType));
        if (in_array($val, ['third_party', 'client', 'partner'], true)) {
            return 'third_party';
        }
        return 'company';
    }

    public function setStockTypeAttribute(?string $value): void
    {
        $this->attributes['stock_type'] = static::normalizeStockType($value);
    }

    public function isCompanyStock(): bool
    {
        return ($this->stock_type ?? 'company') === 'company';
    }

    public function isThirdPartyStock(): bool
    {
        return ($this->stock_type ?? 'company') === 'third_party';
    }

    public function scopeCompany($query)
    {
        return $query->where('stock_type', 'company');
    }

    public function scopeThirdParty($query)
    {
        return $query->where('stock_type', 'third_party');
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
