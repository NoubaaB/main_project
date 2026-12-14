<?php

namespace App\Http\Controllers;

use App\Models\SparePart;
use App\Models\SparePartCategory;
use App\Models\SparePartMovement;
use App\Models\Workforce;
use App\Rules\WarehouseStockScopeRule;
use App\Traits\BroadcastsModelChanges;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SparePartController extends Controller
{
    use BroadcastsModelChanges;

    private const PART_RELATIONS = [
        'category',
        'supplier:id,name',
        'warehouse:id,name',
        'creator:id,name',
    ];

    private const MOVEMENT_RELATIONS = [
        'sparePart:id,reference,name,unit,bin_location,spare_part_category_id',
        'sparePart.category:id,name,name_fr,name_en,name_es,color,icon',
        'supplier:id,name',
        'section:id,name',
        'workforce:id,full_name,matricule',
        'supplierInvoice:id,date,tracking_numbers,total_price,total_ttc',
        'clientInvoice:id,date,tracking_numbers,total_price,total_ttc',
        'creator:id,name',
    ];

    // ══════════════════════════════════════════════
    //  CATEGORIES CRUD
    // ══════════════════════════════════════════════

    public function categoriesIndex(): JsonResponse
    {
        $categories = SparePartCategory::withCount('parts')
            ->orderByRaw('COALESCE(name_fr, name, name_en, name_es)')
            ->get();

        return response()->json(['categories' => $categories]);
    }

    public function categoriesStore(Request $request): JsonResponse
    {
        if ($request->has('code') && trim((string) $request->input('code')) === '') {
            $request->merge(['code' => null]);
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:150',
            'name_fr' => 'nullable|string|max:150',
            'name_en' => 'nullable|string|max:150',
            'name_es' => 'nullable|string|max:150',
            'code' => 'nullable|string|max:40|unique:spare_part_categories,code',
            'icon' => 'nullable|string|max:80',
            'color' => 'nullable|string|max:32',
            'description' => 'nullable|string|max:2000',
        ]);

        $primaryName = $this->resolvePrimaryCategoryName($validated);
        if ($primaryName === '') {
            throw ValidationException::withMessages([
                'name' => ['At least one category name (name, name_fr, name_en, or name_es) is required.'],
            ]);
        }

        $validated = $this->syncCategoryNames($validated, $primaryName);

        $category = $this->withoutObserverBroadcast(['SparePartCategory'], function () use ($validated) {
            return SparePartCategory::create($validated);
        });

        $category->loadCount('parts');
        $this->broadcastChange('SparePartCategory', 'created', $category->id, $category->toArray());

        return response()->json([
            'category' => $category,
            'message' => 'Spare part category created successfully.',
        ], 201);
    }

    public function categoriesUpdate(Request $request, SparePartCategory $category): JsonResponse
    {
        if ($request->has('code') && trim((string) $request->input('code')) === '') {
            $request->merge(['code' => null]);
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:150',
            'name_fr' => 'nullable|string|max:150',
            'name_en' => 'nullable|string|max:150',
            'name_es' => 'nullable|string|max:150',
            'code' => ['nullable', 'string', 'max:40', Rule::unique('spare_part_categories', 'code')->ignore($category->id)],
            'icon' => 'nullable|string|max:80',
            'color' => 'nullable|string|max:32',
            'description' => 'nullable|string|max:2000',
        ]);

        if ($request->hasAny(['name', 'name_fr', 'name_en', 'name_es'])) {
            $primaryName = $this->resolvePrimaryCategoryName($validated, $category);
            if ($primaryName === '') {
                throw ValidationException::withMessages([
                    'name' => ['At least one category name is required.'],
                ]);
            }
            $validated = $this->syncCategoryNames($validated, $primaryName, $category);
        }

        $oldData = $category->toArray();

        $this->withoutObserverBroadcast(['SparePartCategory'], function () use ($category, $validated) {
            $category->update($validated);
        });

        $category->loadCount('parts');
        $this->broadcastChange('SparePartCategory', 'updated', $category->id, $category->toArray(), $oldData);

        return response()->json([
            'category' => $category,
            'message' => 'Spare part category updated successfully.',
        ]);
    }

    public function categoriesDestroy(SparePartCategory $category): JsonResponse
    {
        $id = $category->id;
        $oldData = $category->toArray();

        $this->withoutObserverBroadcast(['SparePartCategory'], function () use ($category) {
            $category->delete();
        });

        $this->broadcastChange('SparePartCategory', 'deleted', $id, [], $oldData);

        return response()->json([
            'message' => 'Spare part category deleted successfully.',
        ]);
    }

    public function categoriesBulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => ['integer', Rule::exists('spare_part_categories', 'id')->whereNull('deleted_at')],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $deleted = $this->withoutObserverBroadcast(['SparePartCategory'], function () use ($ids) {
            return DB::transaction(function () use ($ids) {
                $categories = SparePartCategory::whereIn('id', $ids)->get();
                $oldById = [];
                $deletedIds = [];
                $deletedNames = [];

                foreach ($categories as $category) {
                    $cid = (int) $category->id;
                    $deletedIds[] = $cid;
                    $oldById[$cid] = $category->toArray();
                    $deletedNames[] = $category->name_fr ?: $category->name_en ?: $category->name ?: "#{$cid}";
                }

                if (!empty($deletedIds)) {
                    SparePartCategory::whereIn('id', $deletedIds)->delete();
                }

                return [
                    'ids' => $deletedIds,
                    'old_by_id' => $oldById,
                    'names' => $deletedNames,
                ];
            });
        });

        $deletedIds = $deleted['ids'];
        $count = count($deletedIds);

        if ($count === 1) {
            $singleId = $deletedIds[0];
            $this->broadcastChange('SparePartCategory', 'deleted', $singleId, [], $deleted['old_by_id'][$singleId] ?? []);
        } elseif ($count > 1) {
            foreach ($deletedIds as $cid) {
                $this->broadcastChange('SparePartCategory', 'deleted', $cid, ['_is_bulk_part' => true], $deleted['old_by_id'][$cid] ?? []);
            }

            $names = $deleted['names'];
            $preview = implode(', ', array_slice($names, 0, 3));
            if ($count > 3) {
                $preview .= ' +' . ($count - 3);
            }

            $this->broadcastChange('SparePartCategory', 'deleted', 0, [
                'deleted_ids' => $deletedIds,
                'deleted_count' => $count,
                'code' => "{$count}×",
                'name' => $preview,
            ]);
        }

        return response()->json([
            'deleted_ids' => $deletedIds,
            'deleted_count' => $count,
            'message' => 'Spare part categories deleted successfully.',
        ]);
    }

    // ══════════════════════════════════════════════
    //  SPARE PARTS CATALOG & SUMMARY
    // ══════════════════════════════════════════════

    public function summary(Request $request): JsonResponse
    {
        $summary = $this->buildSummary(
            $request->input('date_start'),
            $request->input('date_end')
        );

        return response()->json(['summary' => $summary]);
    }

    public function nextReference(): JsonResponse
    {
        return response()->json([
            'next_reference' => SparePart::generateNextReference(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = $this->applyInvoiceCounts(SparePart::with(self::PART_RELATIONS));

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('reference', 'like', $like)
                    ->orWhere('oem_reference', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('brand', 'like', $like)
                    ->orWhere('bin_location', 'like', $like)
                    ->orWhere('machine_compatibility', 'like', $like);
            });
        }

        $categoryId = $request->input('category_id', $request->input('spare_part_category_id'));
        if ($categoryId !== null && $categoryId !== '') {
            $query->where('spare_part_category_id', (int) $categoryId);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', (int) $request->input('warehouse_id'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        if ($request->filled('condition')) {
            $query->where('condition', (string) $request->input('condition'));
        }

        if ($request->has('is_active') && $request->input('is_active') !== '' && $request->input('is_active') !== null) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $stockStatus = trim((string) $request->input('stock_status', ''));
        if ($stockStatus === 'out_of_stock') {
            $query->where('current_stock', '<=', 0);
        } elseif ($stockStatus === 'low_stock') {
            $query->where('current_stock', '>', 0)
                ->where('min_stock', '>', 0)
                ->whereColumn('current_stock', '<=', 'min_stock');
        } elseif ($stockStatus === 'in_stock') {
            $query->where('current_stock', '>', 0)
                ->where(function ($q) {
                    $q->where('min_stock', '<=', 0)
                        ->orWhereColumn('current_stock', '>', 'min_stock');
                });
        } elseif ($stockStatus === 'alerts') {
            $query->where(function ($q) {
                $q->where('current_stock', '<=', 0)
                    ->orWhere(function ($q2) {
                        $q2->where('min_stock', '>', 0)
                            ->whereColumn('current_stock', '<=', 'min_stock');
                    });
            });
        }

        $parts = $query->orderByDesc('id')->get();
        $this->attachInvoiceIdsToParts($parts);
        $summary = $this->buildSummary(
            $request->input('date_start'),
            $request->input('date_end')
        );

        return response()->json([
            'spare_parts' => $parts,
            'summary' => $summary,
        ]);
    }

    public function show(SparePart $sparePart): JsonResponse
    {
        $sparePart->load(array_merge(self::PART_RELATIONS, [
            'movements.supplier:id,name',
            'movements.section:id,name',
            'movements.workforce:id,full_name,matricule',
            'movements.creator:id,name',
        ]));
        $this->loadPartInvoiceCounts($sparePart);

        return response()->json(['spare_part' => $sparePart]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($request->has('reference') && trim((string) $request->input('reference')) === '') {
            $request->merge(['reference' => null]);
        }

        $validated = $request->validate([
            'reference' => 'nullable|string|max:60|unique:spare_parts,reference',
            'oem_reference' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'name' => 'required|string|max:255',
            'spare_part_category_id' => 'nullable|exists:spare_part_categories,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_SPARE_PARTS)],
            'bin_location' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:120',
            'machine_compatibility' => 'nullable|string|max:255',
            'unit' => ['nullable', 'string', Rule::in(SparePart::UNITS)],
            'current_stock' => 'nullable|numeric|min:0',
            'min_stock' => 'nullable|numeric|min:0',
            'max_stock' => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'condition' => ['nullable', 'string', Rule::in(SparePart::CONDITIONS)],
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        $openingMovement = null;
        $part = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($validated, &$openingMovement) {
            return DB::transaction(function () use ($validated, &$openingMovement) {
                $initialStock = round((float) ($validated['current_stock'] ?? 0), 2);
                $unitPrice = round((float) ($validated['unit_price'] ?? 0), 2);
                $minStock = round((float) ($validated['min_stock'] ?? 0), 2);
                $maxStock = array_key_exists('max_stock', $validated) && $validated['max_stock'] !== null
                    ? round((float) $validated['max_stock'], 2)
                    : null;

                $reference = !empty($validated['reference'])
                    ? trim((string) $validated['reference'])
                    : SparePart::generateNextReference();

                $part = SparePart::create([
                    'reference' => $reference,
                    'oem_reference' => $validated['oem_reference'] ?? null,
                    'barcode' => $validated['barcode'] ?? null,
                    'name' => trim((string) $validated['name']),
                    'spare_part_category_id' => $validated['spare_part_category_id'] ?? null,
                    'supplier_id' => $validated['supplier_id'] ?? null,
                    'warehouse_id' => $validated['warehouse_id'] ?? null,
                    'bin_location' => $validated['bin_location'] ?? null,
                    'brand' => $validated['brand'] ?? null,
                    'machine_compatibility' => $validated['machine_compatibility'] ?? null,
                    'unit' => $validated['unit'] ?? 'pcs',
                    'current_stock' => $initialStock,
                    'min_stock' => $minStock,
                    'max_stock' => $maxStock,
                    'unit_price' => $unitPrice,
                    'condition' => $validated['condition'] ?? 'new',
                    'is_active' => array_key_exists('is_active', $validated) && $validated['is_active'] !== null
                        ? (bool) $validated['is_active']
                        : true,
                    'notes' => $validated['notes'] ?? null,
                    'created_by' => Auth::id(),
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
                        'created_by' => Auth::id(),
                    ]);
                }

                return $part;
            });
        });

        $part->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($part);
        $this->broadcastChange('SparePart', 'created', $part->id, $part->toArray());

        if ($openingMovement) {
            $openingMovement->load(self::MOVEMENT_RELATIONS);
            $this->broadcastChange('SparePartMovement', 'created', $openingMovement->id, $openingMovement->toArray());
        }

        return response()->json([
            'spare_part' => $part,
            'message' => 'Spare part created successfully.',
        ], 201);
    }

    public function update(Request $request, SparePart $sparePart): JsonResponse
    {
        if ($request->has('reference') && trim((string) $request->input('reference')) === '') {
            $request->merge(['reference' => $sparePart->reference]);
        }

        $validated = $request->validate([
            'reference' => ['sometimes', 'required', 'string', 'max:60', Rule::unique('spare_parts', 'reference')->ignore($sparePart->id)],
            'oem_reference' => 'nullable|string|max:100',
            'barcode' => 'nullable|string|max:100',
            'name' => 'sometimes|required|string|max:255',
            'spare_part_category_id' => 'nullable|exists:spare_part_categories,id',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_SPARE_PARTS)],
            'bin_location' => 'nullable|string|max:100',
            'brand' => 'nullable|string|max:120',
            'machine_compatibility' => 'nullable|string|max:255',
            'unit' => ['nullable', 'string', Rule::in(SparePart::UNITS)],
            'min_stock' => 'nullable|numeric|min:0',
            'max_stock' => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'condition' => ['nullable', 'string', Rule::in(SparePart::CONDITIONS)],
            'is_active' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
        ]);

        // Direct current_stock edits are ignored so stock integrity stays movement-backed.
        unset($validated['current_stock']);

        $oldData = $sparePart->toArray();

        $this->withoutObserverBroadcast(['SparePart'], function () use ($sparePart, $validated) {
            $sparePart->update($validated);
        });

        $sparePart->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($sparePart);
        $this->broadcastChange('SparePart', 'updated', $sparePart->id, $sparePart->toArray(), $oldData);

        return response()->json([
            'spare_part' => $sparePart,
            'message' => 'Spare part updated successfully.',
        ]);
    }

    public function destroy(SparePart $sparePart): JsonResponse
    {
        $id = $sparePart->id;
        $oldData = $sparePart->toArray();

        $movementIds = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($sparePart) {
            return DB::transaction(function () use ($sparePart) {
                $movementIds = $sparePart->movements()->pluck('id')->all();
                if (!empty($movementIds)) {
                    $sparePart->movements()->delete();
                }
                $sparePart->delete();

                return $movementIds;
            });
        });

        $this->broadcastChange('SparePart', 'deleted', $id, [], $oldData);
        foreach ($movementIds as $movementId) {
            $this->broadcastChange('SparePartMovement', 'deleted', (int) $movementId, ['_is_bulk_part' => true]);
        }

        return response()->json([
            'message' => 'Spare part deleted successfully.',
        ]);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => ['integer', Rule::exists('spare_parts', 'id')->whereNull('deleted_at')],
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $deleted = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($ids) {
            return DB::transaction(function () use ($ids) {
                $parts = SparePart::whereIn('id', $ids)->get();
                $oldById = [];
                $deletedIds = [];
                $deletedRefs = [];

                foreach ($parts as $part) {
                    $pid = (int) $part->id;
                    $deletedIds[] = $pid;
                    $oldById[$pid] = $part->toArray();
                    $deletedRefs[] = $part->reference ?: ($part->name ?: "#{$pid}");
                }

                $movementIds = [];
                if (!empty($deletedIds)) {
                    $movementIds = SparePartMovement::whereIn('spare_part_id', $deletedIds)
                        ->pluck('id')
                        ->map(fn ($id) => (int) $id)
                        ->all();

                    if (!empty($movementIds)) {
                        SparePartMovement::whereIn('id', $movementIds)->delete();
                    }

                    SparePart::whereIn('id', $deletedIds)->delete();
                }

                return [
                    'ids' => $deletedIds,
                    'old_by_id' => $oldById,
                    'refs' => $deletedRefs,
                    'movement_ids' => $movementIds,
                ];
            });
        });

        $deletedIds = $deleted['ids'];
        $count = count($deletedIds);

        if ($count === 1) {
            $singleId = $deletedIds[0];
            $this->broadcastChange('SparePart', 'deleted', $singleId, [], $deleted['old_by_id'][$singleId] ?? []);
        } elseif ($count > 1) {
            foreach ($deletedIds as $pid) {
                $this->broadcastChange('SparePart', 'deleted', $pid, ['_is_bulk_part' => true], $deleted['old_by_id'][$pid] ?? []);
            }

            $refs = $deleted['refs'];
            $preview = implode(', ', array_slice($refs, 0, 3));
            if ($count > 3) {
                $preview .= ' +' . ($count - 3);
            }

            $this->broadcastChange('SparePart', 'deleted', 0, [
                'deleted_ids' => $deletedIds,
                'deleted_count' => $count,
                'reference' => "{$count}×",
                'name' => $preview,
            ]);
        }

        foreach ($deleted['movement_ids'] as $movementId) {
            $this->broadcastChange('SparePartMovement', 'deleted', (int) $movementId, ['_is_bulk_part' => true]);
        }

        return response()->json([
            'deleted_ids' => $deletedIds,
            'deleted_count' => $count,
            'message' => 'Spare parts deleted successfully.',
        ]);
    }

    // ══════════════════════════════════════════════
    //  ATOMIC STOCK MOVEMENTS
    // ══════════════════════════════════════════════

    public function stockIn(Request $request, SparePart $sparePart): JsonResponse
    {
        if ($request->has('reference') && trim((string) $request->input('reference')) === '') {
            $request->merge(['reference' => null]);
        }

        $validated = $request->validate([
            'quantity' => 'required|numeric|gt:0',
            'unit_cost' => 'nullable|numeric|min:0',
            'update_unit_price' => 'nullable|boolean',
            'supplier_id' => 'nullable|exists:suppliers,id',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60|unique:spare_part_movements,reference',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);

        $result = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($sparePart, $validated) {
            return DB::transaction(function () use ($sparePart, $validated) {
                $locked = SparePart::where('id', $sparePart->id)->lockForUpdate()->firstOrFail();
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
                    'created_by' => Auth::id(),
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        return $this->finalizeMovementResponse($result, 'Stock-in recorded successfully.');
    }

    public function stockOut(Request $request, SparePart $sparePart): JsonResponse
    {
        if ($request->has('reference') && trim((string) $request->input('reference')) === '') {
            $request->merge(['reference' => null]);
        }

        $validated = $request->validate([
            'quantity' => 'required|numeric|gt:0',
            'workforce_id' => 'nullable|exists:workforces,id',
            'section_id' => 'nullable|exists:sections,id',
            'recipient_name' => 'nullable|string|max:150',
            'machine_name' => 'nullable|string|max:150',
            'work_order_ref' => 'nullable|string|max:100',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60|unique:spare_part_movements,reference',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);

        $result = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($sparePart, $validated) {
            return DB::transaction(function () use ($sparePart, $validated) {
                $locked = SparePart::where('id', $sparePart->id)->lockForUpdate()->firstOrFail();

                $qty = round((float) $validated['quantity'], 2);
                $stockBefore = round((float) $locked->current_stock, 2);

                if ($stockBefore < $qty) {
                    return [
                        'error_response' => response()->json([
                            'message' => "Insufficient stock for {$locked->reference} ({$locked->name}): available {$stockBefore} {$locked->unit}, requested {$qty} {$locked->unit}.",
                            'errors' => [
                                'quantity' => ["Insufficient stock: only {$stockBefore} {$locked->unit} available."],
                            ],
                            'available_stock' => $stockBefore,
                            'requested_quantity' => $qty,
                        ], 422),
                    ];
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
                    'created_by' => Auth::id(),
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        if (isset($result['error_response'])) {
            return $result['error_response'];
        }

        return $this->finalizeMovementResponse($result, 'Stock-out recorded successfully.');
    }

    public function adjust(Request $request, SparePart $sparePart): JsonResponse
    {
        if ($request->has('reference') && trim((string) $request->input('reference')) === '') {
            $request->merge(['reference' => null]);
        }

        $validated = $request->validate([
            'type' => ['nullable', 'string', Rule::in(['return', 'adjustment'])],
            'quantity' => 'nullable|numeric|gt:0',
            'new_stock' => 'nullable|numeric|min:0',
            'direction' => ['nullable', 'string', Rule::in(['increase', 'decrease'])],
            'unit_cost' => 'nullable|numeric|min:0',
            'workforce_id' => 'nullable|exists:workforces,id',
            'section_id' => 'nullable|exists:sections,id',
            'recipient_name' => 'nullable|string|max:150',
            'machine_name' => 'nullable|string|max:150',
            'work_order_ref' => 'nullable|string|max:100',
            'date' => 'nullable|date',
            'reference' => 'nullable|string|max:60|unique:spare_part_movements,reference',
            'reason' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ]);

        $result = $this->withoutObserverBroadcast(['SparePart', 'SparePartMovement'], function () use ($sparePart, $validated) {
            return DB::transaction(function () use ($sparePart, $validated) {
                $locked = SparePart::where('id', $sparePart->id)->lockForUpdate()->firstOrFail();
                $type = $validated['type'] ?? 'adjustment';
                $stockBefore = round((float) $locked->current_stock, 2);

                if ($type === 'return') {
                    if (!isset($validated['quantity']) || (float) $validated['quantity'] <= 0) {
                        return [
                            'error_response' => response()->json([
                                'message' => 'Quantity must be greater than zero for a stock return.',
                                'errors' => ['quantity' => ['Quantity must be greater than zero for a stock return.']],
                            ], 422),
                        ];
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
                        return [
                            'error_response' => response()->json([
                                'message' => 'Either new_stock or quantity is required for an adjustment.',
                                'errors' => ['quantity' => ['Either new_stock or quantity is required for an adjustment.']],
                            ], 422),
                        ];
                    }

                    if ($stockAfter < 0) {
                        return [
                            'error_response' => response()->json([
                                'message' => "Adjustment would result in negative stock ({$stockAfter} {$locked->unit}).",
                                'errors' => ['quantity' => ['Resulting stock cannot be negative.']],
                                'available_stock' => $stockBefore,
                            ], 422),
                        ];
                    }

                    if (abs($delta) < 0.0001) {
                        return [
                            'error_response' => response()->json([
                                'message' => 'Adjusted stock equals current stock (zero delta).',
                                'errors' => ['new_stock' => ['Adjusted stock must differ from current stock.']],
                            ], 422),
                        ];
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
                    'created_by' => Auth::id(),
                ]);

                return [
                    'part' => $locked,
                    'old_part_data' => $oldPartData,
                    'movement' => $movement,
                ];
            });
        });

        if (isset($result['error_response'])) {
            return $result['error_response'];
        }

        $msg = ($result['movement']->type === 'return')
            ? 'Stock return recorded successfully.'
            : 'Stock adjustment recorded successfully.';

        return $this->finalizeMovementResponse($result, $msg);
    }

    public function movementsIndex(Request $request): JsonResponse
    {
        $query = SparePartMovement::with(self::MOVEMENT_RELATIONS)
            ->whereHas('sparePart');

        if ($request->filled('spare_part_id')) {
            $query->where('spare_part_id', (int) $request->input('spare_part_id'));
        }

        if ($request->filled('type')) {
            $query->where('type', (string) $request->input('type'));
        }

        if ($request->filled('section_id')) {
            $query->where('section_id', (int) $request->input('section_id'));
        }

        if ($request->filled('workforce_id')) {
            $query->where('workforce_id', (int) $request->input('workforce_id'));
        }

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        if ($request->filled('date_start') && $request->filled('date_end')) {
            $query->whereBetween('date', [
                Carbon::parse($request->input('date_start'))->toDateString(),
                Carbon::parse($request->input('date_end'))->toDateString(),
            ]);
        } elseif ($request->filled('date_start')) {
            $query->whereDate('date', '>=', Carbon::parse($request->input('date_start'))->toDateString());
        } elseif ($request->filled('date_end')) {
            $query->whereDate('date', '<=', Carbon::parse($request->input('date_end'))->toDateString());
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('reference', 'like', $like)
                    ->orWhere('machine_name', 'like', $like)
                    ->orWhere('recipient_name', 'like', $like)
                    ->orWhere('work_order_ref', 'like', $like)
                    ->orWhere('reason', 'like', $like)
                    ->orWhereHas('sparePart', function ($pq) use ($like) {
                        $pq->where('reference', 'like', $like)
                            ->orWhere('name', 'like', $like)
                            ->orWhere('oem_reference', 'like', $like);
                    });
            });
        }

        $movements = $query->orderByDesc('date')->orderByDesc('id')->get();

        return response()->json(['movements' => $movements]);
    }

    // ══════════════════════════════════════════════
    //  INTERNAL HELPERS
    // ══════════════════════════════════════════════

    private function finalizeMovementResponse(array $result, string $message): JsonResponse
    {
        /** @var SparePart $part */
        $part = $result['part'];
        /** @var SparePartMovement $movement */
        $movement = $result['movement'];
        $oldPartData = $result['old_part_data'];

        $part->load(self::PART_RELATIONS);
        $this->loadPartInvoiceCounts($part);
        $movement->load(self::MOVEMENT_RELATIONS);

        $this->broadcastChange('SparePartMovement', 'created', $movement->id, $movement->toArray());
        $this->broadcastChange('SparePart', 'updated', $part->id, $part->toArray(), $oldPartData);

        $lowStockAlert = in_array($part->stock_status, ['low_stock', 'out_of_stock'], true);

        return response()->json([
            'spare_part' => $part,
            'movement' => $movement,
            'low_stock_alert' => $lowStockAlert,
            'message' => $message,
        ], 201);
    }

    private function buildSummary(?string $dateStart = null, ?string $dateEnd = null): array
    {
        $now = Carbon::now();
        $start = !empty($dateStart)
            ? Carbon::parse($dateStart)->toDateString()
            : $now->copy()->startOfMonth()->toDateString();
        $end = !empty($dateEnd)
            ? Carbon::parse($dateEnd)->toDateString()
            : $now->copy()->endOfMonth()->toDateString();

        $totalSkus = SparePart::count();
        $activeSkus = SparePart::where('is_active', true)->count();
        $totalUnits = round((float) SparePart::sum('current_stock'), 2);
        $totalStockValue = round((float) (DB::table('spare_parts')
            ->whereNull('deleted_at')
            ->selectRaw('COALESCE(SUM(current_stock * unit_price), 0) as total_val')
            ->value('total_val') ?? 0), 2);

        $lowStockCount = SparePart::where('current_stock', '>', 0)
            ->where('min_stock', '>', 0)
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->count();

        $outOfStockCount = SparePart::where('current_stock', '<=', 0)->count();
        $criticalCount = SparePart::where('condition', 'critical')->count();

        $stockInStats = SparePartMovement::where('type', 'stock_in')
            ->whereHas('sparePart')
            ->whereBetween('date', [$start, $end])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_cost), 0) as val')
            ->first();

        $stockOutStats = SparePartMovement::where('type', 'stock_out')
            ->whereHas('sparePart')
            ->whereBetween('date', [$start, $end])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(quantity), 0) as qty, COALESCE(SUM(total_cost), 0) as val')
            ->first();

        $lowStockParts = $this->applyInvoiceCounts(SparePart::with(self::PART_RELATIONS))
            ->where(function ($q) {
                $q->where('current_stock', '<=', 0)
                    ->orWhere(function ($q2) {
                        $q2->where('min_stock', '>', 0)
                            ->whereColumn('current_stock', '<=', 'min_stock');
                    });
            })
            ->orderBy('current_stock')
            ->orderBy('name')
            ->limit(25)
            ->get();
        $this->attachInvoiceIdsToParts($lowStockParts);

        return [
            'total_skus' => (int) $totalSkus,
            'active_skus' => (int) $activeSkus,
            'total_units' => $totalUnits,
            'total_stock_value' => $totalStockValue,
            'low_stock_count' => (int) $lowStockCount,
            'out_of_stock_count' => (int) $outOfStockCount,
            'critical_count' => (int) $criticalCount,
            'period_stock_in_count' => (int) ($stockInStats->cnt ?? 0),
            'period_stock_in_value' => round((float) ($stockInStats->val ?? 0), 2),
            'period_stock_out_count' => (int) ($stockOutStats->cnt ?? 0),
            'period_stock_out_qty' => round((float) ($stockOutStats->qty ?? 0), 2),
            'period_stock_out_value' => round((float) ($stockOutStats->val ?? 0), 2),
            'low_stock_parts' => $lowStockParts,
        ];
    }

    private function invoiceCountDefinitions(): array
    {
        return [
            'invoiceItems as supplier_invoices_count' => fn ($q) => $q->whereNotNull('supplier_invoice_id'),
            'invoiceItems as client_invoices_count' => fn ($q) => $q->whereNotNull('client_invoice_id'),
        ];
    }

    private function applyInvoiceCounts($query)
    {
        if (Schema::hasTable('spare_part_invoice_items')) {
            $query->withCount($this->invoiceCountDefinitions());
        }

        return $query;
    }

    private function loadPartInvoiceCounts(SparePart $part): SparePart
    {
        if (Schema::hasTable('spare_part_invoice_items')) {
            $part->loadCount($this->invoiceCountDefinitions());
        } else {
            $part->setAttribute('supplier_invoices_count', 0);
            $part->setAttribute('client_invoices_count', 0);
        }

        $this->attachInvoiceIdsToParts([$part]);

        return $part;
    }

    /**
     * Batch-attach deduplicated integer `supplier_invoice_ids` and `client_invoice_ids`
     * across direct invoice items and linked stock movements without N+1 queries.
     */
    private function attachInvoiceIdsToParts(iterable $parts): void
    {
        $partCollection = collect($parts)->filter(fn ($part) => $part instanceof SparePart);
        if ($partCollection->isEmpty()) {
            return;
        }

        $partIds = $partCollection
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $supplierIdsByPart = [];
        $clientIdsByPart = [];
        foreach ($partIds as $partId) {
            $supplierIdsByPart[$partId] = [];
            $clientIdsByPart[$partId] = [];
        }

        if (!empty($partIds)) {
            $hasInvoiceItemsTable = Schema::hasTable('spare_part_invoice_items');
            $hasMovementsTable = Schema::hasTable('spare_part_movements');

            $collectRow = function (mixed $rawPartId, mixed $rawSupId, mixed $rawCliId) use (&$supplierIdsByPart, &$clientIdsByPart): void {
                $partId = (int) ($rawPartId ?? 0);
                if ($partId <= 0 || !array_key_exists($partId, $supplierIdsByPart)) {
                    return;
                }

                $supId = (int) ($rawSupId ?? 0);
                if ($supId > 0) {
                    $supplierIdsByPart[$partId][$supId] = true;
                }

                $cliId = (int) ($rawCliId ?? 0);
                if ($cliId > 0) {
                    $clientIdsByPart[$partId][$cliId] = true;
                }
            };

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
                        ->where(function ($q) use ($partIds) {
                            $q->whereIn('spii.spare_part_id', $partIds)
                                ->orWhereIn('spm.spare_part_id', $partIds);
                        })
                        ->selectRaw('COALESCE(spii.spare_part_id, spm.spare_part_id) as resolved_part_id, spii.supplier_invoice_id, spii.client_invoice_id');
                } else {
                    $itemQuery->whereIn('spii.spare_part_id', $partIds)
                        ->selectRaw('spii.spare_part_id as resolved_part_id, spii.supplier_invoice_id, spii.client_invoice_id');
                }

                foreach ($itemQuery->get() as $row) {
                    $collectRow($row->resolved_part_id ?? 0, $row->supplier_invoice_id ?? 0, $row->client_invoice_id ?? 0);
                }
            }

            if ($hasMovementsTable && Schema::hasColumns('spare_part_movements', ['supplier_invoice_id', 'client_invoice_id'])) {
                $movementRows = DB::table('spare_part_movements')
                    ->whereNull('deleted_at')
                    ->whereIn('spare_part_id', $partIds)
                    ->where(function ($q) {
                        $q->whereNotNull('supplier_invoice_id')
                            ->orWhereNotNull('client_invoice_id');
                    })
                    ->select(['spare_part_id', 'supplier_invoice_id', 'client_invoice_id'])
                    ->get();

                foreach ($movementRows as $row) {
                    $collectRow($row->spare_part_id ?? 0, $row->supplier_invoice_id ?? 0, $row->client_invoice_id ?? 0);
                }
            }
        }

        foreach ($partCollection as $part) {
            $partId = (int) $part->id;

            $supIds = array_map('intval', array_keys($supplierIdsByPart[$partId] ?? []));
            sort($supIds, SORT_NUMERIC);

            $cliIds = array_map('intval', array_keys($clientIdsByPart[$partId] ?? []));
            sort($cliIds, SORT_NUMERIC);

            $part->setAttribute('supplier_invoice_ids', array_values($supIds));
            $part->setAttribute('client_invoice_ids', array_values($cliIds));
        }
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

    private function resolvePrimaryCategoryName(array $data, ?SparePartCategory $existing = null): string
    {
        foreach (['name_fr', 'name', 'name_en', 'name_es'] as $field) {
            $val = trim((string) ($data[$field] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        if ($existing) {
            foreach (['name_fr', 'name', 'name_en', 'name_es'] as $field) {
                if (!array_key_exists($field, $data)) {
                    $val = trim((string) ($existing->{$field} ?? ''));
                    if ($val !== '') {
                        return $val;
                    }
                }
            }
        }

        return '';
    }

    private function syncCategoryNames(array $data, string $primaryName, ?SparePartCategory $existing = null): array
    {
        foreach (['name', 'name_fr', 'name_en', 'name_es'] as $field) {
            if (array_key_exists($field, $data)) {
                $val = trim((string) ($data[$field] ?? ''));
                $data[$field] = $val !== '' ? $val : $primaryName;
            } elseif (!$existing || trim((string) ($existing->{$field} ?? '')) === '') {
                $data[$field] = $primaryName;
            } elseif ($field === 'name' && $existing->name === $existing->name_fr && isset($data['name_fr'])) {
                $data['name'] = $data['name_fr'];
            }
        }

        return $data;
    }
}
