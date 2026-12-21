<?php

namespace App\Services\SpareParts;

use App\Events\ModelChanged;
use App\Exceptions\InsufficientSparePartStockException;
use App\Exceptions\SparePartConflictException;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workforce;
use App\Rules\WarehouseStockScopeRule;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use App\Support\TransactionAfterCommit;
use App\Traits\BroadcastsModelChanges;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class SparePartsDomainService
{
    use BroadcastsModelChanges;

    public const PART_RELATIONS = [
        'category',
        'supplier:id,name',
        'warehouse:id,name',
        'creator:id,name',
    ];

    public const MOVEMENT_RELATIONS = [
        'sparePart:id,reference,name,unit,bin_location,spare_part_category_id',
        'sparePart.category:id,name,name_fr,name_en,name_es,color,icon',
        'supplier:id,name',
        'section:id,name',
        'workforce:id,full_name,matricule',
        'supplierInvoice:id,date,tracking_numbers,total_price,total_ttc',
        'clientInvoice:id,date,tracking_numbers,total_price,total_ttc',
        'creator:id,name',
    ];

    public const CATALOG_UPDATE_ALLOWLIST = [
        'reference',
        'oem_reference',
        'barcode',
        'name',
        'spare_part_category_id',
        'supplier_id',
        'warehouse_id',
        'bin_location',
        'brand',
        'machine_compatibility',
        'unit',
        'min_stock',
        'max_stock',
        'unit_price',
        'condition',
        'is_active',
        'notes',
    ];

    /**
     * Compute a deterministic optimistic-concurrency version hash for a SparePart.
     */
    public function computePartVersion(SparePart $part): string
    {
        $payload = [
            'id' => (int) $part->id,
            'updated_at' => $this->formatUtcTimestamp($part->updated_at),
            'current_stock' => $this->formatDecimal($part->current_stock ?? 0),
            'unit_price' => $this->formatDecimal($part->unit_price ?? 0),
            'min_stock' => $this->formatDecimal($part->min_stock ?? 0),
            'max_stock' => $part->max_stock !== null ? $this->formatDecimal($part->max_stock) : null,
            'warehouse_id' => $part->warehouse_id !== null ? (int) $part->warehouse_id : null,
            'name' => (string) ($part->name ?? ''),
            'bin_location' => $part->bin_location !== null ? (string) $part->bin_location : null,
            'condition' => (string) ($part->condition ?? ''),
            'is_active' => (bool) ($part->is_active ?? true),
            'deleted_at' => $this->formatUtcTimestamp($part->deleted_at),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Determine whether a SparePartMovement is linked to a supplier or client invoice
     * either via direct FK columns or via `spare_part_invoice_items`.
     */
    public function isMovementInvoiced(SparePartMovement $movement): bool
    {
        if ($movement->supplier_invoice_id !== null || $movement->client_invoice_id !== null) {
            return true;
        }

        if ((int) $movement->id <= 0 || !Schema::hasTable('spare_part_invoice_items')) {
            return false;
        }

        return DB::table('spare_part_invoice_items')
            ->where('spare_part_movement_id', $movement->id)
            ->where(function ($q) {
                $q->whereNotNull('supplier_invoice_id')
                    ->orWhereNotNull('client_invoice_id');
            })
            ->exists();
    }

    /**
     * Determine whether a SparePartMovement is itself a compensating reversal.
     */
    public function isReversalMovement(SparePartMovement $movement): bool
    {
        return str_starts_with(strtoupper(trim((string) ($movement->work_order_ref ?? ''))), 'REV:');
    }

    /**
     * Compute a deterministic optimistic-concurrency version hash for a SparePartMovement.
     */
    public function computeMovementVersion(SparePartMovement $movement): string
    {
        $payload = [
            'id' => (int) $movement->id,
            'spare_part_id' => (int) $movement->spare_part_id,
            'reference' => (string) ($movement->reference ?? ''),
            'type' => (string) ($movement->type ?? ''),
            'quantity' => $this->formatDecimal($movement->quantity ?? 0),
            'quantity_delta' => $this->formatDecimal($movement->quantity_delta ?? 0),
            'supplier_invoice_id' => $movement->supplier_invoice_id !== null ? (int) $movement->supplier_invoice_id : null,
            'client_invoice_id' => $movement->client_invoice_id !== null ? (int) $movement->client_invoice_id : null,
            'is_invoiced' => $this->isMovementInvoiced($movement),
            'work_order_ref' => $movement->work_order_ref !== null ? (string) $movement->work_order_ref : null,
            'updated_at' => $this->formatUtcTimestamp($movement->updated_at),
            'deleted_at' => $this->formatUtcTimestamp($movement->deleted_at),
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Find potential duplicate spare parts in the active catalog.
     *
     * @return array<int, array{id: int, reference: string, name: string, match_reason: string}>
     */
    public function findCatalogDuplicates(array $input, ?int $ignoreId = null): array
    {
        $reference = trim((string) ($input['reference'] ?? ''));
        $barcode = trim((string) ($input['barcode'] ?? ''));
        $oemReference = trim((string) ($input['oem_reference'] ?? ''));
        $name = trim((string) ($input['name'] ?? ''));
        $categoryId = array_key_exists('spare_part_category_id', $input)
            && $input['spare_part_category_id'] !== null
            && $input['spare_part_category_id'] !== ''
            ? (int) $input['spare_part_category_id']
            : null;
        $warehouseId = array_key_exists('warehouse_id', $input)
            && $input['warehouse_id'] !== null
            && $input['warehouse_id'] !== ''
            ? (int) $input['warehouse_id']
            : null;

        if ($reference === '' && $barcode === '' && $oemReference === '' && $name === '') {
            return [];
        }

        $query = SparePart::query()
            ->select([
                'id',
                'reference',
                'oem_reference',
                'barcode',
                'name',
                'spare_part_category_id',
                'warehouse_id',
            ]);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        $query->where(function ($q) use ($reference, $barcode, $oemReference, $name, $categoryId, $warehouseId) {
            if ($reference !== '') {
                $q->orWhereRaw('LOWER(TRIM(reference)) = ?', [mb_strtolower($reference, 'UTF-8')]);
            }

            if ($barcode !== '') {
                $q->orWhereRaw('barcode IS NOT NULL AND LOWER(TRIM(barcode)) = ?', [mb_strtolower($barcode, 'UTF-8')]);
            }

            if ($oemReference !== '') {
                $q->orWhereRaw('oem_reference IS NOT NULL AND LOWER(TRIM(oem_reference)) = ?', [mb_strtolower($oemReference, 'UTF-8')]);
            }

            if ($name !== '') {
                $q->orWhere(function ($nq) use ($name, $categoryId, $warehouseId) {
                    $nq->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name, 'UTF-8')]);

                    if ($categoryId === null) {
                        $nq->whereNull('spare_part_category_id');
                    } else {
                        $nq->where('spare_part_category_id', $categoryId);
                    }

                    if ($warehouseId === null) {
                        $nq->whereNull('warehouse_id');
                    } else {
                        $nq->where('warehouse_id', $warehouseId);
                    }
                });
            }
        });

        $matches = $query->orderBy('id')->get();
        if ($matches->isEmpty()) {
            return [];
        }

        $refLower = $reference !== '' ? mb_strtolower($reference, 'UTF-8') : null;
        $barcodeLower = $barcode !== '' ? mb_strtolower($barcode, 'UTF-8') : null;
        $oemLower = $oemReference !== '' ? mb_strtolower($oemReference, 'UTF-8') : null;
        $nameLower = $name !== '' ? mb_strtolower($name, 'UTF-8') : null;

        $results = [];
        foreach ($matches as $part) {
            $reason = 'duplicate';

            if ($refLower !== null && mb_strtolower(trim((string) $part->reference), 'UTF-8') === $refLower) {
                $reason = 'reference';
            } elseif ($barcodeLower !== null && mb_strtolower(trim((string) ($part->barcode ?? '')), 'UTF-8') === $barcodeLower) {
                $reason = 'barcode';
            } elseif ($oemLower !== null && mb_strtolower(trim((string) ($part->oem_reference ?? '')), 'UTF-8') === $oemLower) {
                $reason = 'oem_reference';
            } elseif (
                $nameLower !== null
                && mb_strtolower(trim((string) $part->name), 'UTF-8') === $nameLower
                && ($part->spare_part_category_id !== null ? (int) $part->spare_part_category_id : null) === $categoryId
                && ($part->warehouse_id !== null ? (int) $part->warehouse_id : null) === $warehouseId
            ) {
                $reason = 'name_category_warehouse';
            }

            $results[] = [
                'id' => (int) $part->id,
                'reference' => (string) $part->reference,
                'name' => (string) $part->name,
                'match_reason' => $reason,
            ];
        }

        return $results;
    }

    /**
     * Validate that a warehouse ID belongs to the spare_parts operational stock scope.
     *
     * @throws ValidationException
     */
    public function validateWarehouseScope(?int $warehouseId): void
    {
        if ($warehouseId === null) {
            return;
        }

        $rule = new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_SPARE_PARTS);
        $errors = [];

        $rule->validate('warehouse_id', $warehouseId, function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        if (!empty($errors)) {
            throw ValidationException::withMessages([
                'warehouse_id' => $errors,
            ]);
        }
    }

    /**
     * Create a spare part (and optional opening stock_in movement) atomically.
     *
     * @return array{spare_part: SparePart|null, opening_movement: SparePartMovement|null, before: null|array, after: array|null, skipped?: bool, duplicate_match?: array}
     *
     * @throws ValidationException
     */
    public function createPart(array $validated, User $actor, array $options = []): array
    {
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $enforceDuplicateGuard = (bool) ($options['enforce_duplicate_guard'] ?? false);
        $duplicatePolicy = (string) ($options['duplicate_policy'] ?? 'reject');
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        if (array_key_exists('reference', $validated) && trim((string) $validated['reference']) === '') {
            $validated['reference'] = null;
        }

        // Enforce core domain invariants inside the domain service regardless of caller.
        unset($validated['id'], $validated['created_by'], $validated['deleted_at'], $validated['created_at'], $validated['updated_at']);

        $name = trim((string) ($validated['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                'name' => ['The name field is required.'],
            ]);
        }
        $validated['name'] = $name;

        foreach (['spare_part_category_id', 'supplier_id', 'warehouse_id'] as $fkField) {
            if (array_key_exists($fkField, $validated) && $validated[$fkField] === '') {
                $validated[$fkField] = null;
            }
        }

        $this->validatePartForeignKeys($validated);

        $warehouseId = array_key_exists('warehouse_id', $validated) && $validated['warehouse_id'] !== null
            ? (int) $validated['warehouse_id']
            : null;
        $validated['warehouse_id'] = $warehouseId;
        $this->validateWarehouseScope($warehouseId);

        $initialStock = $this->parseNonNegativeDecimal($validated['current_stock'] ?? null, 'current_stock', 0.0);
        $minStock = $this->parseNonNegativeDecimal($validated['min_stock'] ?? null, 'min_stock', 0.0);
        $maxStock = $this->parseNullableNonNegativeDecimal($validated['max_stock'] ?? null, 'max_stock');
        $unitPrice = $this->parseNonNegativeDecimal($validated['unit_price'] ?? null, 'unit_price', 0.0);

        $unit = array_key_exists('unit', $validated) && $validated['unit'] !== null && trim((string) $validated['unit']) !== ''
            ? trim((string) $validated['unit'])
            : 'pcs';
        if (!in_array($unit, SparePart::UNITS, true)) {
            throw ValidationException::withMessages([
                'unit' => ['Invalid unit. Allowed: ' . implode(', ', SparePart::UNITS) . '.'],
            ]);
        }

        $condition = array_key_exists('condition', $validated) && $validated['condition'] !== null && trim((string) $validated['condition']) !== ''
            ? trim((string) $validated['condition'])
            : 'new';
        if (!in_array($condition, SparePart::CONDITIONS, true)) {
            throw ValidationException::withMessages([
                'condition' => ['Invalid condition. Allowed: ' . implode(', ', SparePart::CONDITIONS) . '.'],
            ]);
        }

        $validated['unit'] = $unit;
        $validated['condition'] = $condition;
        $validated['current_stock'] = $initialStock;
        $validated['min_stock'] = $minStock;
        $validated['max_stock'] = $maxStock;
        $validated['unit_price'] = $unitPrice;

        if ($enforceDuplicateGuard) {
            $duplicates = $this->findCatalogDuplicates($validated);
            if (!empty($duplicates)) {
                $first = $duplicates[0];
                if ($duplicatePolicy === 'skip') {
                    $existing = SparePart::with(self::PART_RELATIONS)->find($first['id']);
                    if ($existing) {
                        $this->loadPartInvoiceCounts($existing);
                    }
                    $snapshot = $existing?->toArray();

                    return [
                        'spare_part' => $existing,
                        'opening_movement' => null,
                        'before' => $snapshot,
                        'after' => $snapshot,
                        'skipped' => true,
                        'duplicate_match' => $first,
                    ];
                }

                $errorField = match ($first['match_reason']) {
                    'reference', 'barcode', 'oem_reference' => $first['match_reason'],
                    default => 'name',
                };

                throw ValidationException::withMessages([
                    $errorField => [
                        "Duplicate spare part detected ({$first['match_reason']}): {$first['reference']} ({$first['name']}).",
                    ],
                ]);
            }
        }

        if (!empty($validated['reference'])) {
            $candidateRef = trim((string) $validated['reference']);
            if (SparePart::withTrashed()->where('reference', $candidateRef)->exists()) {
                throw ValidationException::withMessages([
                    'reference' => ['The reference has already been taken.'],
                ]);
            }
        }

        $openingMovement = null;
        $part = self::withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($validated, $actor, $useTransaction, $initialStock, $unitPrice, $minStock, $maxStock, $unit, $condition, &$openingMovement) {
            return $this->runInOptionalTransaction($useTransaction, function () use ($validated, $actor, $initialStock, $unitPrice, $minStock, $maxStock, $unit, $condition, &$openingMovement) {
                $reference = !empty($validated['reference'])
                    ? trim((string) $validated['reference'])
                    : SparePart::generateNextReference();

                $part = SparePart::create([
                    'reference' => $reference,
                    'oem_reference' => $validated['oem_reference'] ?? null,
                    'barcode' => $validated['barcode'] ?? null,
                    'name' => $validated['name'],
                    'spare_part_category_id' => isset($validated['spare_part_category_id']) ? (int) $validated['spare_part_category_id'] : null,
                    'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
                    'warehouse_id' => $validated['warehouse_id'] ?? null,
                    'bin_location' => $validated['bin_location'] ?? null,
                    'brand' => $validated['brand'] ?? null,
                    'machine_compatibility' => $validated['machine_compatibility'] ?? null,
                    'unit' => $unit,
                    'current_stock' => $initialStock,
                    'min_stock' => $minStock,
                    'max_stock' => $maxStock,
                    'unit_price' => $unitPrice,
                    'condition' => $condition,
                    'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                        ? (bool) $validated['is_active']
                        : true,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                if ($initialStock > 0) {
                    $today = now()->toDateString();
                    $openingMovement = SparePartMovement::create([
                        'reference' => SparePartMovement::generateNextReference('stock_in', $today),
                        'spare_part_id' => $part->id,
                        'type' => 'stock_in',
                        'quantity' => $initialStock,
                        'quantity_delta' => $initialStock,
                        'stock_before' => 0.0,
                        'stock_after' => $initialStock,
                        'unit_cost' => $unitPrice,
                        'total_cost' => round($initialStock * $unitPrice, 2),
                        'date' => $today,
                        'supplier_id' => $part->supplier_id,
                        'reason' => 'Initial stock',
                        'created_by' => $actor->id,
                    ]);
                }

                return $part;
            });
        });

        $part->refresh();
        $part->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($part);
        $afterData = $part->toArray();

        if ($openingMovement) {
            $openingMovement->refresh();
            $openingMovement->load(self::MOVEMENT_RELATIONS);
        }

        if (!$suppressBroadcast) {
            $partId = (int) $part->id;
            $openingId = $openingMovement ? (int) $openingMovement->id : null;
            $openingData = $openingMovement ? $openingMovement->toArray() : [];

            TransactionAfterCommit::run(null, function () use ($actor, $partId, $afterData, $openingId, $openingData): void {
                $this->broadcastChangeAsActor($actor, 'SparePart', 'created', $partId, $afterData);
                if ($openingId !== null) {
                    $this->broadcastChangeAsActor(
                        $actor,
                        'SparePartMovement',
                        'created',
                        $openingId,
                        $openingData
                    );
                }
            });
        }

        return [
            'spare_part' => $part,
            'opening_movement' => $openingMovement,
            'before' => null,
            'after' => $afterData,
        ];
    }

    /**
     * Update spare part catalog metadata (never current_stock) with optional optimistic version check.
     *
     * @return array{spare_part: SparePart, before: array, after: array}
     *
     * @throws ValidationException
     * @throws SparePartConflictException
     */
    public function updatePart(SparePart $part, array $input, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $strictAllowlist = (bool) ($options['strict_allowlist'] ?? false);
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        if ($strictAllowlist) {
            $disallowedErrors = [];
            foreach (array_keys($input) as $key) {
                if (!in_array($key, self::CATALOG_UPDATE_ALLOWLIST, true)) {
                    $disallowedErrors[$key] = [
                        $key === 'current_stock'
                            ? "Direct edits to 'current_stock' are prohibited; stock must be changed via atomic movements."
                            : "Field '{$key}' is not allowed in catalog updates.",
                    ];
                }
            }
            if (!empty($disallowedErrors)) {
                throw ValidationException::withMessages($disallowedErrors);
            }
        } else {
            // Strip any non-allowlisted keys (including current_stock, created_by, id, deleted_at)
            // so manual UI forms remain safe and stock integrity stays movement-backed.
            $input = array_intersect_key($input, array_flip(self::CATALOG_UPDATE_ALLOWLIST));
        }

        foreach (['spare_part_category_id', 'supplier_id', 'warehouse_id'] as $fkField) {
            if (array_key_exists($fkField, $input) && $input[$fkField] === '') {
                $input[$fkField] = null;
            }
        }

        $this->validatePartForeignKeys($input);

        if (array_key_exists('warehouse_id', $input)) {
            $warehouseId = $input['warehouse_id'] !== null
                ? (int) $input['warehouse_id']
                : null;
            $input['warehouse_id'] = $warehouseId;
            $this->validateWarehouseScope($warehouseId);
        }

        if (array_key_exists('reference', $input)) {
            $trimmedRef = trim((string) ($input['reference'] ?? ''));
            if ($trimmedRef === '') {
                if ($strictAllowlist) {
                    throw ValidationException::withMessages([
                        'reference' => ['The reference field cannot be blank.'],
                    ]);
                }
                $input['reference'] = $part->reference;
            } else {
                $input['reference'] = $trimmedRef;
                $exists = SparePart::withTrashed()
                    ->where('reference', $trimmedRef)
                    ->where('id', '!=', $part->id)
                    ->exists();
                if ($exists) {
                    throw ValidationException::withMessages([
                        'reference' => ['The reference has already been taken.'],
                    ]);
                }
            }
        }

        if (array_key_exists('name', $input)) {
            $trimmedName = trim((string) ($input['name'] ?? ''));
            if ($trimmedName === '') {
                throw ValidationException::withMessages([
                    'name' => ['The name field is required.'],
                ]);
            }
            $input['name'] = $trimmedName;
        }

        if (array_key_exists('min_stock', $input)) {
            $input['min_stock'] = $this->parseNonNegativeDecimal($input['min_stock'], 'min_stock', 0.0);
        }

        if (array_key_exists('max_stock', $input)) {
            $input['max_stock'] = $this->parseNullableNonNegativeDecimal($input['max_stock'], 'max_stock');
        }

        if (array_key_exists('unit_price', $input)) {
            $input['unit_price'] = $this->parseNonNegativeDecimal($input['unit_price'], 'unit_price', 0.0);
        }

        if (array_key_exists('unit', $input)) {
            $unit = trim((string) ($input['unit'] ?? ''));
            if ($unit === '') {
                if ($strictAllowlist) {
                    throw ValidationException::withMessages([
                        'unit' => ['Invalid unit. Allowed: ' . implode(', ', SparePart::UNITS) . '.'],
                    ]);
                }
                $input['unit'] = $part->unit ?: 'pcs';
            } elseif (!in_array($unit, SparePart::UNITS, true)) {
                throw ValidationException::withMessages([
                    'unit' => ['Invalid unit. Allowed: ' . implode(', ', SparePart::UNITS) . '.'],
                ]);
            } else {
                $input['unit'] = $unit;
            }
        }

        if (array_key_exists('condition', $input)) {
            $condition = trim((string) ($input['condition'] ?? ''));
            if ($condition === '') {
                if ($strictAllowlist) {
                    throw ValidationException::withMessages([
                        'condition' => ['Invalid condition. Allowed: ' . implode(', ', SparePart::CONDITIONS) . '.'],
                    ]);
                }
                $input['condition'] = $part->condition ?: 'new';
            } elseif (!in_array($condition, SparePart::CONDITIONS, true)) {
                throw ValidationException::withMessages([
                    'condition' => ['Invalid condition. Allowed: ' . implode(', ', SparePart::CONDITIONS) . '.'],
                ]);
            } else {
                $input['condition'] = $condition;
            }
        }

        $txResult = self::withoutObserverBroadcast(['SparePart'], function () use ($part, $input, $expectedVersion, $useTransaction) {
            return $this->runInOptionalTransaction($useTransaction, function () use ($part, $input, $expectedVersion) {
                $locked = SparePart::where('id', $part->id)->lockForUpdate()->firstOrFail();

                $effectiveWarehouseId = array_key_exists('warehouse_id', $input)
                    ? $input['warehouse_id']
                    : $locked->warehouse_id;
                $this->validateWarehouseScope($effectiveWarehouseId);

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computePartVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new SparePartConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $oldData = $locked->toArray();
                $locked->update($input);

                return [
                    'part' => $locked,
                    'old_data' => $oldData,
                ];
            });
        });

        /** @var SparePart $updatedPart */
        $updatedPart = $txResult['part'];
        $oldData = $txResult['old_data'];

        $updatedPart->refresh();
        $updatedPart->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($updatedPart);
        $afterData = $updatedPart->toArray();

        if (!$suppressBroadcast) {
            $updatedId = (int) $updatedPart->id;
            TransactionAfterCommit::run(null, function () use ($actor, $updatedId, $afterData, $oldData): void {
                $this->broadcastChangeAsActor(
                    $actor,
                    'SparePart',
                    'updated',
                    $updatedId,
                    $afterData,
                    $oldData
                );
            });
        }

        return [
            'spare_part' => $updatedPart,
            'before' => $oldData,
            'after' => $afterData,
        ];
    }

    /**
     * Record an atomic stock-in movement (BE-YYYY-XXXX).
     *
     * @return array{spare_part: SparePart, movement: SparePartMovement, old_part_data: array, low_stock_alert: bool, before: array, after: array}
     *
     * @throws ValidationException
     * @throws SparePartConflictException
     */
    public function recordStockIn(SparePart $part, array $validated, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        if (!isset($validated['quantity']) || !is_numeric($validated['quantity']) || (float) $validated['quantity'] <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be greater than zero for stock-in.'],
            ]);
        }

        if (array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null && $validated['unit_cost'] !== '') {
            if (!is_numeric($validated['unit_cost']) || (float) $validated['unit_cost'] < 0) {
                throw ValidationException::withMessages([
                    'unit_cost' => ['Unit cost cannot be negative.'],
                ]);
            }
        }

        $this->ensureMovementReferenceUnique($validated['reference'] ?? null);

        $txResult = self::withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($part, $validated, $actor, $expectedVersion, $useTransaction) {
            return $this->runInOptionalTransaction($useTransaction, function () use ($part, $validated, $actor, $expectedVersion) {
                $locked = SparePart::where('id', $part->id)->lockForUpdate()->firstOrFail();
                $this->validateWarehouseScope($locked->warehouse_id);

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computePartVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new SparePartConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $oldPartData = $locked->toArray();

                $qty = round((float) $validated['quantity'], 2);
                $stockBefore = round((float) $locked->current_stock, 2);
                $stockAfter = round($stockBefore + $qty, 2);

                $hasUnitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null;
                $unitCost = $hasUnitCost
                    ? round((float) $validated['unit_cost'], 2)
                    : round((float) $locked->unit_price, 2);
                $totalCost = round($qty * $unitCost, 2);

                $date = !empty($validated['date'])
                    ? Carbon::parse($validated['date'])->toDateString()
                    : now()->toDateString();

                $reference = !empty($validated['reference'])
                    ? trim((string) $validated['reference'])
                    : SparePartMovement::generateNextReference('stock_in', $date);

                $locked->current_stock = $stockAfter;
                if (!empty($validated['update_unit_price']) && $hasUnitCost) {
                    $locked->unit_price = $unitCost;
                }
                $locked->save();

                $movement = SparePartMovement::create([
                    'reference' => $reference,
                    'spare_part_id' => $locked->id,
                    'type' => 'stock_in',
                    'quantity' => $qty,
                    'quantity_delta' => $qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'date' => $date,
                    'supplier_id' => $validated['supplier_id'] ?? $locked->supplier_id,
                    'reason' => $validated['reason'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        return $this->finalizeMovementResult($txResult, $actor, $suppressBroadcast);
    }

    /**
     * Record an atomic stock-out movement (BS-YYYY-XXXX) with insufficient-stock guard.
     *
     * @return array{spare_part: SparePart, movement: SparePartMovement, old_part_data: array, low_stock_alert: bool, before: array, after: array}
     *
     * @throws ValidationException
     * @throws SparePartConflictException
     * @throws InsufficientSparePartStockException
     */
    public function recordStockOut(SparePart $part, array $validated, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        if (!isset($validated['quantity']) || !is_numeric($validated['quantity']) || (float) $validated['quantity'] <= 0) {
            throw ValidationException::withMessages([
                'quantity' => ['Quantity must be greater than zero for stock-out.'],
            ]);
        }

        if (array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null && $validated['unit_cost'] !== '') {
            if (!is_numeric($validated['unit_cost']) || (float) $validated['unit_cost'] < 0) {
                throw ValidationException::withMessages([
                    'unit_cost' => ['Unit cost cannot be negative.'],
                ]);
            }
        }

        $this->ensureMovementReferenceUnique($validated['reference'] ?? null);

        $txResult = self::withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($part, $validated, $actor, $expectedVersion, $useTransaction) {
            return $this->runInOptionalTransaction($useTransaction, function () use ($part, $validated, $actor, $expectedVersion) {
                $locked = SparePart::where('id', $part->id)->lockForUpdate()->firstOrFail();
                $this->validateWarehouseScope($locked->warehouse_id);

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computePartVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new SparePartConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $qty = round((float) $validated['quantity'], 2);
                $stockBefore = round((float) $locked->current_stock, 2);

                if ($stockBefore < $qty) {
                    throw new InsufficientSparePartStockException(
                        $stockBefore,
                        $qty,
                        (string) $locked->reference,
                        (string) $locked->name,
                        (string) ($locked->unit ?: 'pcs')
                    );
                }

                $oldPartData = $locked->toArray();
                $stockAfter = round($stockBefore - $qty, 2);
                $unitCost = round((float) $locked->unit_price, 2);
                $totalCost = round($qty * $unitCost, 2);

                $date = !empty($validated['date'])
                    ? Carbon::parse($validated['date'])->toDateString()
                    : now()->toDateString();

                $reference = !empty($validated['reference'])
                    ? trim((string) $validated['reference'])
                    : SparePartMovement::generateNextReference('stock_out', $date);

                $recipientName = $this->resolveRecipientName(
                    $validated['recipient_name'] ?? null,
                    $validated['workforce_id'] ?? null
                );

                $locked->current_stock = $stockAfter;
                $locked->save();

                $movement = SparePartMovement::create([
                    'reference' => $reference,
                    'spare_part_id' => $locked->id,
                    'type' => 'stock_out',
                    'quantity' => $qty,
                    'quantity_delta' => -$qty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'date' => $date,
                    'section_id' => $validated['section_id'] ?? null,
                    'workforce_id' => $validated['workforce_id'] ?? null,
                    'recipient_name' => $recipientName,
                    'machine_name' => $validated['machine_name'] ?? null,
                    'work_order_ref' => $validated['work_order_ref'] ?? null,
                    'reason' => $validated['reason'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        return $this->finalizeMovementResult($txResult, $actor, $suppressBroadcast);
    }

    /**
     * Record an atomic stock return (BR-YYYY-XXXX) or inventory adjustment (BA-YYYY-XXXX).
     *
     * @return array{spare_part: SparePart, movement: SparePartMovement, old_part_data: array, low_stock_alert: bool, before: array, after: array}
     *
     * @throws ValidationException
     * @throws SparePartConflictException
     */
    public function recordAdjustmentOrReturn(SparePart $part, array $validated, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        $type = (string) ($validated['type'] ?? 'adjustment');
        if (!in_array($type, ['return', 'adjustment'], true)) {
            throw ValidationException::withMessages([
                'type' => ['Movement type must be return or adjustment.'],
            ]);
        }

        if (array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null && $validated['unit_cost'] !== '') {
            if (!is_numeric($validated['unit_cost']) || (float) $validated['unit_cost'] < 0) {
                throw ValidationException::withMessages([
                    'unit_cost' => ['Unit cost cannot be negative.'],
                ]);
            }
        }

        $this->ensureMovementReferenceUnique($validated['reference'] ?? null);

        $txResult = self::withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($part, $validated, $actor, $type, $expectedVersion, $useTransaction) {
            return $this->runInOptionalTransaction($useTransaction, function () use ($part, $validated, $actor, $type, $expectedVersion) {
                $locked = SparePart::where('id', $part->id)->lockForUpdate()->firstOrFail();
                $this->validateWarehouseScope($locked->warehouse_id);

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computePartVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new SparePartConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $stockBefore = round((float) $locked->current_stock, 2);

                if ($type === 'return') {
                    if (!isset($validated['quantity']) || (float) $validated['quantity'] <= 0) {
                        throw ValidationException::withMessages([
                            'quantity' => ['Quantity must be greater than zero for a stock return.'],
                        ]);
                    }
                    $qty = round((float) $validated['quantity'], 2);
                    $delta = $qty;
                    $stockAfter = round($stockBefore + $qty, 2);
                } else {
                    if (array_key_exists('new_stock', $validated) && $validated['new_stock'] !== null) {
                        $stockAfter = round((float) $validated['new_stock'], 2);
                        $delta = round($stockAfter - $stockBefore, 2);
                        $qty = abs($delta);
                    } elseif (isset($validated['quantity']) && (float) $validated['quantity'] > 0) {
                        $qty = round((float) $validated['quantity'], 2);
                        $dir = $validated['direction'] ?? 'increase';
                        $delta = $dir === 'decrease' ? -$qty : $qty;
                        $stockAfter = round($stockBefore + $delta, 2);
                    } else {
                        throw ValidationException::withMessages([
                            'quantity' => ['Either new_stock or quantity is required for an adjustment.'],
                        ]);
                    }

                    if ($stockAfter < 0) {
                        throw ValidationException::withMessages([
                            'quantity' => ['Resulting stock cannot be negative.'],
                        ]);
                    }

                    if (abs($delta) < 0.0001) {
                        throw ValidationException::withMessages([
                            'new_stock' => ['Adjusted stock must differ from current stock.'],
                        ]);
                    }
                }

                $oldPartData = $locked->toArray();
                $unitCost = array_key_exists('unit_cost', $validated) && $validated['unit_cost'] !== null
                    ? round((float) $validated['unit_cost'], 2)
                    : round((float) $locked->unit_price, 2);
                $totalCost = round($qty * $unitCost, 2);

                $date = !empty($validated['date'])
                    ? Carbon::parse($validated['date'])->toDateString()
                    : now()->toDateString();

                $reference = !empty($validated['reference'])
                    ? trim((string) $validated['reference'])
                    : SparePartMovement::generateNextReference($type, $date);

                $recipientName = $this->resolveRecipientName(
                    $validated['recipient_name'] ?? null,
                    $validated['workforce_id'] ?? null
                );

                $locked->current_stock = $stockAfter;
                $locked->save();

                $movement = SparePartMovement::create([
                    'reference' => $reference,
                    'spare_part_id' => $locked->id,
                    'type' => $type,
                    'quantity' => $qty,
                    'quantity_delta' => $delta,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'date' => $date,
                    'section_id' => $validated['section_id'] ?? null,
                    'workforce_id' => $validated['workforce_id'] ?? null,
                    'recipient_name' => $recipientName,
                    'machine_name' => $validated['machine_name'] ?? null,
                    'work_order_ref' => $validated['work_order_ref'] ?? null,
                    'reason' => $validated['reason'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        return $this->finalizeMovementResult($txResult, $actor, $suppressBroadcast);
    }

    /**
     * Record a compensating reversal movement for an un-invoiced SparePartMovement.
     * Never deletes or modifies the original movement record.
     *
     * @return array{spare_part: SparePart, movement: SparePartMovement, reversed_movement: SparePartMovement, old_part_data: array, low_stock_alert: bool, before: array, after: array}
     *
     * @throws ValidationException
     * @throws SparePartConflictException
     * @throws InsufficientSparePartStockException
     */
    public function recordCompensatingReversal(
        SparePartMovement $originalMovement,
        array $input,
        User $actor,
        array $options = []
    ): array {
        $expectedMovementVersion = $options['expected_movement_version'] ?? ($input['expected_movement_version'] ?? null);
        $expectedPartVersion = $options['expected_part_version'] ?? ($input['expected_part_version'] ?? null);
        $suppressBroadcast = (bool) ($options['suppress_broadcast'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        $this->ensureMovementReferenceUnique($input['reference'] ?? null);

        $txResult = self::withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use (
            $originalMovement,
            $input,
            $actor,
            $expectedMovementVersion,
            $expectedPartVersion,
            $useTransaction
        ) {
            return $this->runInOptionalTransaction($useTransaction, function () use (
                $originalMovement,
                $input,
                $actor,
                $expectedMovementVersion,
                $expectedPartVersion
            ) {
                // Lock SparePart first (consistent lock order across all movement operations), then movement.
                $lockedPart = SparePart::where('id', $originalMovement->spare_part_id)->lockForUpdate()->firstOrFail();
                $lockedMovement = SparePartMovement::withTrashed()
                    ->where('id', $originalMovement->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedMovement->deleted_at !== null || (int) $lockedMovement->spare_part_id !== (int) $lockedPart->id) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement #{$lockedMovement->id} ({$lockedMovement->reference}) is deleted or does not belong to spare part #{$lockedPart->id}.",
                        ],
                    ]);
                }

                $this->validateWarehouseScope($lockedPart->warehouse_id);

                if ($expectedMovementVersion !== null && $expectedMovementVersion !== '') {
                    $actualMovementVersion = $this->computeMovementVersion($lockedMovement);
                    if (!hash_equals((string) $expectedMovementVersion, $actualMovementVersion)) {
                        throw new SparePartConflictException(
                            (int) $lockedPart->id,
                            (string) $expectedMovementVersion,
                            $actualMovementVersion,
                            "Spare part movement #{$lockedMovement->id} ({$lockedMovement->reference}) was modified concurrently."
                        );
                    }
                }

                if ($expectedPartVersion !== null && $expectedPartVersion !== '') {
                    $actualPartVersion = $this->computePartVersion($lockedPart);
                    if (!hash_equals((string) $expectedPartVersion, $actualPartVersion)) {
                        throw new SparePartConflictException(
                            (int) $lockedPart->id,
                            (string) $expectedPartVersion,
                            $actualPartVersion
                        );
                    }
                }

                if ($this->isReversalMovement($lockedMovement)) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement {$lockedMovement->reference} is already a compensating reversal and cannot be reversed recursively.",
                        ],
                    ]);
                }

                if ($this->isMovementInvoiced($lockedMovement)) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement {$lockedMovement->reference} is linked to an invoice and cannot be reversed.",
                        ],
                    ]);
                }

                $reversalMarker = 'REV:' . $lockedMovement->reference;
                $alreadyReversed = SparePartMovement::withTrashed()
                    ->where('spare_part_id', $lockedPart->id)
                    ->where('work_order_ref', $reversalMarker)
                    ->lockForUpdate()
                    ->exists();
                if ($alreadyReversed) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement {$lockedMovement->reference} has already been reversed.",
                        ],
                    ]);
                }

                if (
                    !in_array($lockedMovement->type, SparePartMovement::TYPES, true)
                    || (float) $lockedMovement->quantity <= 0
                    || abs(abs((float) $lockedMovement->quantity_delta) - (float) $lockedMovement->quantity) > 0.01
                ) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement {$lockedMovement->reference} has an invalid ledger state and cannot be reversed.",
                        ],
                    ]);
                }

                $origDelta = round((float) $lockedMovement->quantity_delta, 2);
                $inverseDelta = round(-$origDelta, 2);

                if (abs($inverseDelta) < 0.0001) {
                    throw ValidationException::withMessages([
                        'movement_id' => [
                            "Movement {$lockedMovement->reference} has zero stock delta and cannot be reversed.",
                        ],
                    ]);
                }

                $reverseType = $lockedMovement->type === 'stock_out' ? 'return' : 'adjustment';
                $qty = round((float) $lockedMovement->quantity, 2);
                $stockBefore = round((float) $lockedPart->current_stock, 2);

                if ($inverseDelta < 0 && $stockBefore < abs($inverseDelta)) {
                    throw new InsufficientSparePartStockException(
                        $stockBefore,
                        round(abs($inverseDelta), 2),
                        (string) $lockedPart->reference,
                        (string) $lockedPart->name,
                        (string) ($lockedPart->unit ?: 'pcs'),
                        "Cannot reverse movement {$lockedMovement->reference}: insufficient stock ({$stockBefore} {$lockedPart->unit} available, " . round(abs($inverseDelta), 2) . " {$lockedPart->unit} required)."
                    );
                }

                $oldPartData = $lockedPart->toArray();
                $stockAfter = round($stockBefore + $inverseDelta, 2);
                $unitCost = $lockedMovement->unit_cost !== null
                    ? round((float) $lockedMovement->unit_cost, 2)
                    : 0.0;
                $totalCost = $lockedMovement->total_cost !== null
                    ? round((float) $lockedMovement->total_cost, 2)
                    : round($qty * $unitCost, 2);

                $date = !empty($input['date'])
                    ? Carbon::parse($input['date'])->toDateString()
                    : now()->toDateString();

                $reference = !empty($input['reference'])
                    ? trim((string) $input['reference'])
                    : SparePartMovement::generateNextReference($reverseType, $date);

                $lockedPart->current_stock = $stockAfter;
                $lockedPart->save();

                $reversalMovement = SparePartMovement::create([
                    'reference' => $reference,
                    'spare_part_id' => $lockedPart->id,
                    'type' => $reverseType,
                    'quantity' => $qty,
                    'quantity_delta' => $inverseDelta,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'unit_cost' => $unitCost,
                    'total_cost' => $totalCost,
                    'date' => $date,
                    'supplier_id' => $lockedMovement->supplier_id,
                    'section_id' => $lockedMovement->section_id,
                    'workforce_id' => $lockedMovement->workforce_id,
                    'recipient_name' => $lockedMovement->recipient_name,
                    'machine_name' => $lockedMovement->machine_name,
                    'work_order_ref' => $reversalMarker,
                    'reason' => !empty($input['reason'])
                        ? trim((string) $input['reason'])
                        : "Compensating reversal of {$lockedMovement->reference}",
                    'notes' => $input['notes'] ?? null,
                    'created_by' => $actor->id,
                ]);

                return [
                    'part' => $lockedPart,
                    'old_part_data' => $oldPartData,
                    'movement' => $reversalMovement,
                    'reversed_movement' => $lockedMovement,
                ];
            });
        });

        $result = $this->finalizeMovementResult($txResult, $actor, $suppressBroadcast);
        $result['reversed_movement'] = $txResult['reversed_movement'];

        return $result;
    }

    /**
     * Broadcast a single model change + persist notification + audit log using an explicit actor
     * (safe inside queued jobs where Auth::user() is null).
     */
    public function broadcastChangeAsActor(
        User $actor,
        string $model,
        string $action,
        int $recordId,
        array $recordData = [],
        array $oldData = [],
        array $extraChannels = [],
        bool $toOthers = true,
        array $wireMeta = []
    ): void {
        WarehouseCacheService::bumpIfRelevant($model);

        try {
            $userName = trim((string) $actor->name) !== '' ? (string) $actor->name : 'System';
            $userId = (int) $actor->id;

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$model] ?? '';

            $wireData = static::compactBroadcastPayload($model, !empty($wireMeta) ? array_merge($recordData, $wireMeta) : $recordData);

            $pending = broadcast(new ModelChanged(
                $model,
                $action,
                $recordId,
                $userName,
                $wireData,
                $userId,
                $permissionKey,
                $extraChannels
            ));
            if ($toOthers) {
                $pending->toOthers();
            }

            $this->invalidateBootstrapCache();

            if ($permissionKey && empty($recordData['_is_bulk_part'])) {
                $this->createNotifications($model, $action, $recordId, $recordData, $userName, $userId, $permissionKey);
            }

            if ($permissionKey) {
                $this->createAuditLog($model, $action, $recordId, $userName, $userId, $oldData, $recordData);
            }
        } catch (\Throwable $e) {
            Log::warning('[SparePartsDomainService] broadcastChangeAsActor failed: ' . $e->getMessage());
        }
    }

    /**
     * D13 Consolidated Bulk Summary Dispatch:
     * - Writes individual AuditLog entries per item using explicit $actor
     * - Bumps WarehouseCacheService and invalidates auth_bootstrap_data cache
     * - Sends ONE consolidated ModelChanged, ONE Notification per eligible spare_parts.view user
     *   (excluding $actor), and ONE consolidated WebPushService call.
     */
    public function dispatchBulkConsolidatedSummary(
        User $actor,
        string $modelName,
        string $action,
        array $summaryData,
        array $auditRecords = [],
        bool $toOthers = true
    ): void {
        $actorName = trim((string) $actor->name) !== '' ? (string) $actor->name : 'System';
        $actorId = (int) $actor->id;

        foreach ($auditRecords as $record) {
            if (!is_array($record)) {
                continue;
            }

            $itemModel = (string) ($record['model'] ?? $record['auditable_type'] ?? $modelName);
            $itemAction = (string) ($record['action'] ?? $action);
            $itemRecordId = (int) ($record['record_id'] ?? $record['auditable_id'] ?? $record['id'] ?? 0);

            if (array_key_exists('old_values', $record) || array_key_exists('new_values', $record)) {
                try {
                    AuditLog::create([
                        'user_id' => $actorId,
                        'user_name' => $actorName,
                        'auditable_type' => $itemModel,
                        'auditable_id' => $itemRecordId,
                        'action' => $itemAction,
                        'old_values' => $record['old_values'] ?? null,
                        'new_values' => $record['new_values'] ?? null,
                        'created_at' => now(),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('[SparePartsDomainService] Failed to write bulk AuditLog item: ' . $e->getMessage());
                }
            } else {
                $oldData = (array) ($record['old_data'] ?? $record['before'] ?? []);
                $newData = (array) ($record['new_data'] ?? $record['after'] ?? []);
                $this->createAuditLog($itemModel, $itemAction, $itemRecordId, $actorName, $actorId, $oldData, $newData);
            }
        }

        $warehouseTouched = !empty($summaryData['warehouse_touched']);
        WarehouseCacheService::bumpIfRelevant($modelName);
        if ($warehouseTouched) {
            WarehouseCacheService::bumpIfRelevant('WarehouseBalance');
        }

        try {
            $this->invalidateBootstrapCache();

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$modelName] ?? 'spare_parts.view';
            if ($permissionKey === '') {
                $permissionKey = 'spare_parts.view';
            }

            $summaryPayload = array_merge($summaryData, [
                'is_bulk_summary' => true,
                'warehouse_touched' => $warehouseTouched,
            ]);

            $users = User::where('is_active', true)
                ->where('id', '!=', $actorId)
                ->with('role')
                ->get();

            $notifications = [];
            $eligibleUserIds = [];
            $extraChannels = $warehouseTouched ? ['warehouses'] : [];
            $now = now();

            foreach ($users as $recipient) {
                $hasModulePerm = $recipient->hasPermission($permissionKey);
                $hasWarehousePerm = $warehouseTouched && $recipient->hasPermission('warehouses.view');
                if (!$hasModulePerm && !$hasWarehousePerm) {
                    continue;
                }

                $eligibleUserIds[] = (int) $recipient->id;
                $extraChannels[] = 'App.Models.User.' . (int) $recipient->id;

                $notifications[] = [
                    'user_id' => $recipient->id,
                    'type' => $modelName,
                    'action' => $action,
                    'record_id' => 0,
                    'data' => json_encode($summaryPayload),
                    'actor_name' => $actorName,
                    'actor_id' => $actorId,
                    'permission_key' => $hasModulePerm ? $permissionKey : 'warehouses.view',
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($notifications)) {
                Notification::insert($notifications);

                try {
                    $webPush = app(WebPushService::class);
                    $pushPayload = $webPush->buildModelPayload($modelName, $action, 0, $actorName, $summaryPayload);
                    $webPush->sendToUsers($eligibleUserIds, $pushPayload);
                    $webPush->recordDomainPushDispatch($eligibleUserIds, "{$modelName}:{$action}:0");
                } catch (\Throwable $pe) {
                    Log::warning('[SparePartsDomainService] Bulk WebPush dispatch failed: ' . $pe->getMessage());
                }
            }

            $wireSummary = static::compactBroadcastPayload($modelName, $summaryPayload);
            $pending = broadcast(new ModelChanged(
                $modelName,
                $action,
                0,
                $actorName,
                $wireSummary,
                $actorId,
                $permissionKey,
                array_values(array_unique($extraChannels))
            ));
            if ($toOthers) {
                $pending->toOthers();
            }
        } catch (\Throwable $e) {
            Log::warning('[SparePartsDomainService] dispatchBulkConsolidatedSummary failed: ' . $e->getMessage());
        }
    }

    /**
     * Load invoice counts and deduplicated linked invoice IDs on a SparePart instance.
     */
    public function loadPartInvoiceCounts(SparePart $part): SparePart
    {
        if (Schema::hasTable('spare_part_invoice_items')) {
            $part->loadCount([
                'invoiceItems as supplier_invoices_count' => fn ($q) => $q->whereNotNull('supplier_invoice_id'),
                'invoiceItems as client_invoices_count' => fn ($q) => $q->whereNotNull('client_invoice_id'),
            ]);
        } else {
            $part->setAttribute('supplier_invoices_count', 0);
            $part->setAttribute('client_invoices_count', 0);
        }

        $partId = (int) $part->id;
        $supplierIds = [];
        $clientIds = [];

        if ($partId > 0) {
            $hasInvoiceItemsTable = Schema::hasTable('spare_part_invoice_items');
            $hasMovementsTable = Schema::hasTable('spare_part_movements');

            if ($hasInvoiceItemsTable) {
                $itemQuery = DB::table('spare_part_invoice_items as spii')
                    ->where(function ($q) {
                        $q->whereNotNull('spii.supplier_invoice_id')
                            ->orWhereNotNull('spii.client_invoice_id');
                    });

                if ($hasMovementsTable) {
                    $itemQuery->leftJoin('spare_part_movements as spm', function ($join) {
                        $join->on('spm.id', '=', 'spii.spare_part_movement_id')
                            ->whereNull('spm.deleted_at');
                    })
                        ->where(function ($q) use ($partId) {
                            $q->where('spii.spare_part_id', $partId)
                                ->orWhere('spm.spare_part_id', $partId);
                        })
                        ->select(['spii.supplier_invoice_id', 'spii.client_invoice_id']);
                } else {
                    $itemQuery->where('spii.spare_part_id', $partId)
                        ->select(['spii.supplier_invoice_id', 'spii.client_invoice_id']);
                }

                foreach ($itemQuery->get() as $row) {
                    if ((int) ($row->supplier_invoice_id ?? 0) > 0) {
                        $supplierIds[(int) $row->supplier_invoice_id] = true;
                    }
                    if ((int) ($row->client_invoice_id ?? 0) > 0) {
                        $clientIds[(int) $row->client_invoice_id] = true;
                    }
                }
            }

            if ($hasMovementsTable && Schema::hasColumns('spare_part_movements', ['supplier_invoice_id', 'client_invoice_id'])) {
                $movementRows = DB::table('spare_part_movements')
                    ->whereNull('deleted_at')
                    ->where('spare_part_id', $partId)
                    ->where(function ($q) {
                        $q->whereNotNull('supplier_invoice_id')
                            ->orWhereNotNull('client_invoice_id');
                    })
                    ->select(['supplier_invoice_id', 'client_invoice_id'])
                    ->get();

                foreach ($movementRows as $row) {
                    if ((int) ($row->supplier_invoice_id ?? 0) > 0) {
                        $supplierIds[(int) $row->supplier_invoice_id] = true;
                    }
                    if ((int) ($row->client_invoice_id ?? 0) > 0) {
                        $clientIds[(int) $row->client_invoice_id] = true;
                    }
                }
            }
        }

        $supList = array_keys($supplierIds);
        sort($supList, SORT_NUMERIC);
        $cliList = array_keys($clientIds);
        sort($cliList, SORT_NUMERIC);

        $part->setAttribute('supplier_invoice_ids', array_values($supList));
        $part->setAttribute('client_invoice_ids', array_values($cliList));

        return $part;
    }

    /**
     * @param array{part: SparePart, old_part_data: array, movement: SparePartMovement} $txResult
     * @return array{spare_part: SparePart, movement: SparePartMovement, old_part_data: array, low_stock_alert: bool, before: array, after: array}
     */
    private function finalizeMovementResult(array $txResult, User $actor, bool $suppressBroadcast): array
    {
        /** @var SparePart $part */
        $part = $txResult['part'];
        /** @var SparePartMovement $movement */
        $movement = $txResult['movement'];
        $oldPartData = $txResult['old_part_data'];

        $part->refresh();
        $part->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($part);
        $afterPartData = $part->toArray();

        $movement->refresh();
        $movement->load(self::MOVEMENT_RELATIONS);
        $movementData = $movement->toArray();

        if (!$suppressBroadcast) {
            $movementId = (int) $movement->id;
            $partId = (int) $part->id;

            TransactionAfterCommit::run(null, function () use ($actor, $movementId, $movementData, $partId, $afterPartData, $oldPartData): void {
                $this->broadcastChangeAsActor(
                    $actor,
                    'SparePartMovement',
                    'created',
                    $movementId,
                    $movementData
                );
                $this->broadcastChangeAsActor(
                    $actor,
                    'SparePart',
                    'updated',
                    $partId,
                    $afterPartData,
                    $oldPartData
                );
            });
        }

        $lowStockAlert = in_array($part->stock_status, ['low_stock', 'out_of_stock'], true);

        return [
            'spare_part' => $part,
            'movement' => $movement,
            'old_part_data' => $oldPartData,
            'low_stock_alert' => $lowStockAlert,
            'before' => $oldPartData,
            'after' => $afterPartData,
        ];
    }

    private function runInOptionalTransaction(bool $useTransaction, callable $fn): mixed
    {
        return $useTransaction ? DB::transaction($fn) : $fn();
    }

    private function ensureMovementReferenceUnique(mixed $reference): void
    {
        $clean = trim((string) ($reference ?? ''));
        if ($clean === '') {
            return;
        }

        if (SparePartMovement::withTrashed()->where('reference', $clean)->exists()) {
            throw ValidationException::withMessages([
                'reference' => ['The reference has already been taken.'],
            ]);
        }
    }

    /**
     * Validate optional catalog foreign keys for SparePart creation and updates.
     *
     * @param array<string, mixed> $data
     *
     * @throws ValidationException
     */
    private function validatePartForeignKeys(array $data): void
    {
        if (array_key_exists('spare_part_category_id', $data) && $data['spare_part_category_id'] !== null && $data['spare_part_category_id'] !== '') {
            if (!is_numeric($data['spare_part_category_id']) || (int) $data['spare_part_category_id'] <= 0 || !SparePartCategory::query()->whereKey((int) $data['spare_part_category_id'])->exists()) {
                throw ValidationException::withMessages([
                    'spare_part_category_id' => ['The selected spare_part_category_id does not exist.'],
                ]);
            }
        }

        if (array_key_exists('supplier_id', $data) && $data['supplier_id'] !== null && $data['supplier_id'] !== '') {
            if (!is_numeric($data['supplier_id']) || (int) $data['supplier_id'] <= 0 || !Supplier::query()->whereKey((int) $data['supplier_id'])->exists()) {
                throw ValidationException::withMessages([
                    'supplier_id' => ['The selected supplier_id does not exist.'],
                ]);
            }
        }

        if (array_key_exists('warehouse_id', $data) && $data['warehouse_id'] !== null && $data['warehouse_id'] !== '') {
            if (!is_numeric($data['warehouse_id']) || (int) $data['warehouse_id'] <= 0 || !Warehouse::query()->whereKey((int) $data['warehouse_id'])->exists()) {
                throw ValidationException::withMessages([
                    'warehouse_id' => ['The selected warehouse_id does not exist.'],
                ]);
            }
        }
    }

    /**
     * Parse a required/defaulted non-negative decimal field.
     *
     * @throws ValidationException
     */
    private function parseNonNegativeDecimal(mixed $value, string $field, float $default): float
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (!is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([
                $field => ["The {$field} must be a non-negative number."],
            ]);
        }

        return round((float) $value, 2);
    }

    /**
     * Parse an optional nullable non-negative decimal field.
     *
     * @throws ValidationException
     */
    private function parseNullableNonNegativeDecimal(mixed $value, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([
                $field => ["The {$field} must be a non-negative number."],
            ]);
        }

        return round((float) $value, 2);
    }

    private function resolveRecipientName(?string $explicitName, mixed $workforceId): ?string
    {
        $clean = trim((string) ($explicitName ?? ''));
        if ($clean !== '') {
            return $clean;
        }

        if (!empty($workforceId)) {
            $workforce = Workforce::find((int) $workforceId);
            if ($workforce) {
                return $workforce->full_name;
            }
        }

        return null;
    }

    private function formatUtcTimestamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->copy()->utc()->format('Y-m-d H:i:s.u');
        }

        return Carbon::parse((string) $value)->utc()->format('Y-m-d H:i:s.u');
    }

    private function formatDecimal(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }
}
