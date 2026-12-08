<?php

namespace App\GraphQL;

use App\Http\Controllers\WarehouseController;
use App\Models\Warehouse;
use App\Models\WarehouseCategory;
use App\Services\WarehouseCacheService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WarehouseResolver
{
    public static function getRootValue(): array
    {
        return [
            // Queries
            'hierarchicalStock' => fn($root, $args, $ctx) => self::resolveHierarchicalStock($root, $args, $ctx),
            'chamberLots' => fn($root, $args, $ctx) => self::resolveChamberLots($root, $args, $ctx),
            'partnerChambersSummary' => fn($root, $args, $ctx) => self::resolvePartnerChambersSummary($root, $args, $ctx),
            'lotArticleOperations' => fn($root, $args, $ctx) => self::resolveLotArticleOperations($root, $args, $ctx),
            'warehouses' => fn($root, $args, $ctx) => self::resolveWarehouses($root, $args, $ctx),
            'warehouse' => fn($root, $args, $ctx) => self::resolveWarehouse($root, $args, $ctx),
            'warehouseCategories' => fn($root, $args, $ctx) => self::resolveWarehouseCategories($root, $args, $ctx),
            'chambersOverview' => fn($root, $args, $ctx) => self::resolveChambersOverview($root, $args, $ctx),
            'speciesOverview' => fn($root, $args, $ctx) => self::resolveSpeciesOverview($root, $args, $ctx),
            'stockParLot' => fn($root, $args, $ctx) => self::resolveStockParLot($root, $args, $ctx),
            'stockMovementsJournal' => fn($root, $args, $ctx) => self::resolveStockMovementsJournal($root, $args, $ctx),
            'warehouseAnalytics' => fn($root, $args, $ctx) => self::resolveWarehouseAnalytics($root, $args, $ctx),
            'traceabilityVouchers' => fn($root, $args, $ctx) => self::resolveTraceabilityVouchers($root, $args, $ctx),
            'traceabilityVoucherArticles' => fn($root, $args, $ctx) => self::resolveTraceabilityVoucherArticles($root, $args, $ctx),
            'traceabilityPedigreeTimeline' => fn($root, $args, $ctx) => self::resolveTraceabilityPedigreeTimeline($root, $args, $ctx),
            'lotTraceability' => fn($root, $args, $ctx) => self::resolveLotTraceability($root, $args, $ctx),

            // Mutations
            'createWarehouse' => fn($root, $args, $ctx) => self::resolveCreateWarehouse($root, $args, $ctx),
            'updateWarehouse' => fn($root, $args, $ctx) => self::resolveUpdateWarehouse($root, $args, $ctx),
            'deleteWarehouse' => fn($root, $args, $ctx) => self::resolveDeleteWarehouse($root, $args, $ctx),
        ];
    }

    public static function resolveHierarchicalStock($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $response = $controller->hierarchicalStock(new Request($args));
        return $response->getData(true);
    }

    public static function resolveChamberLots($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $warehouseId = (int) ($args['warehouse_id'] ?? 0);
        $response = $controller->chamberLots(new Request($args), $warehouseId);
        return $response->getData(true);
    }

    public static function resolvePartnerChambersSummary($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $response = $controller->partnerChambersSummary(new Request($args));
        return $response->getData(true);
    }

    public static function resolveLotArticleOperations($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $balanceId = (int) ($args['balance_id'] ?? 0);
        $response = $controller->lotArticleOperations(new Request($args), $balanceId);
        return $response->getData(true);
    }

    private static function formatWarehouseNode(Warehouse $w): array
    {
        $isSpare = $w->isSparePartsStock();
        $rates = (!$isSpare && $w->relationLoaded('sejourRates'))
            ? $w->sejourRates->map(fn ($r) => [
                'id' => $r->id,
                'warehouse_id' => (int) $r->warehouse_id,
                'start_date' => $r->start_date?->format('Y-m-d'),
                'end_date' => $r->end_date?->format('Y-m-d'),
                'daily_rate_per_kg' => (float) $r->daily_rate_per_kg,
                'service_unit_price' => (float) $r->service_unit_price,
                'weight_unit' => (int) ($r->weight_unit ?: 1000),
                'status' => $r->end_date === null ? 'ongoing' : 'dated',
            ])->values()->all()
            : [];

        return [
            'id' => $w->id,
            'name' => $w->name,
            'description' => $w->description,
            'capacity' => (float) ($w->capacity ?? 0),
            'stock_type' => Warehouse::normalizeStockType($w->stock_type),
            'warehouse_type' => $isSpare ? null : $w->warehouse_type,
            'warehouse_category_id' => $w->warehouse_category_id,
            'client_id' => $isSpare ? null : ($w->client_id ? (int) $w->client_id : null),
            'supplier_id' => $isSpare ? null : ($w->supplier_id ? (int) $w->supplier_id : null),
            'has_sejour' => $isSpare ? false : (bool) $w->has_sejour,
            'operation_service_fee' => $isSpare ? 0.0 : (float) ($w->operation_service_fee ?? 0),
            'allow_production_effect' => $isSpare ? false : (bool) $w->allow_production_effect,
            'total_weight' => $isSpare ? 0.0 : (float) ($w->total_weight ?? 0),
            'category' => $w->category ? [
                'id' => $w->category->id,
                'name' => $w->category->name,
                'description' => $w->category->description,
            ] : null,
            'client' => (!$isSpare && $w->client) ? [
                'id' => $w->client->id,
                'name' => $w->client->name,
            ] : null,
            'supplier' => (!$isSpare && $w->supplier) ? [
                'id' => $w->supplier->id,
                'name' => $w->supplier->name,
            ] : null,
            'sejour_rates' => $rates,
            'sejourRates' => $rates,
            'active_sejour_rate' => $isSpare ? null : $w->active_sejour_rate,
            'created_at' => (string) $w->created_at,
            'updated_at' => (string) $w->updated_at,
        ];
    }

    public static function resolveWarehouses($root, array $args, $context)
    {
        $rawRegime = strtolower(trim((string) ($args['stock_regime'] ?? $args['stock_type'] ?? '')));
        $regime = match (true) {
            $rawRegime === '' || $rawRegime === 'all' => 'all',
            $rawRegime === 'merchandise' => 'merchandise',
            default => Warehouse::normalizeStockType($rawRegime),
        };
        $clientId = !empty($args['client_id']) ? (int) $args['client_id'] : null;
        $supplierId = !empty($args['supplier_id']) ? (int) $args['supplier_id'] : null;

        return WarehouseCacheService::remember('gql_warehouses', [
            'regime' => $regime,
            'client_id' => $clientId,
            'supplier_id' => $supplierId,
        ], function () use ($regime, $clientId, $supplierId) {
            $query = Warehouse::with(['category', 'client:id,name', 'supplier:id,name', 'sejourRates'])
                ->orderBy('name', 'asc');

            if ($regime === 'merchandise') {
                $query->merchandise();
            } elseif ($regime !== 'all') {
                $query->where('stock_type', $regime);
            }
            if ($clientId !== null) {
                $query->where('client_id', $clientId);
            }
            if ($supplierId !== null) {
                $query->where('supplier_id', $supplierId);
            }

            return $query->get()->map(fn (Warehouse $w) => self::formatWarehouseNode($w))->all();
        });
    }

    public static function resolveWarehouse($root, array $args, $context)
    {
        $w = Warehouse::with(['category', 'client:id,name', 'supplier:id,name', 'sejourRates'])->find($args['id'] ?? null);
        if (!$w) return null;
        return self::formatWarehouseNode($w);
    }

    public static function resolveWarehouseCategories($root, array $args, $context)
    {
        return WarehouseCacheService::remember('gql_warehouse_categories', [], function () {
            return WarehouseCategory::all()->map(function ($cat) {
                return [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'description' => $cat->description,
                ];
            })->all();
        });
    }

    public static function resolveChambersOverview($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->chambersOverview(new Request($args));
        $data = $resp->getData(true);
        $chambers = $data['chambers'] ?? [];
        foreach ($chambers as &$ch) {
            $ch['lots_count'] = $ch['active_lots'] ?? 0;
            $ch['total_value'] = $ch['valuation'] ?? 0;
        }
        return $chambers;
    }

    public static function resolveSpeciesOverview($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->speciesOverview(new Request($args));
        $data = $resp->getData(true);
        $species = $data['species'] ?? [];
        foreach ($species as &$sp) {
            $sp['species_name'] = $sp['article_name'] ?? '';
            $sp['total_value'] = $sp['total_valuation'] ?? 0;
        }
        return $species;
    }

    public static function resolveStockParLot($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->stockParLot(new Request($args));
        $data = $resp->getData(true);

        return [
            'lots' => $data['lots'] ?? [],
            'summary' => $data['summary'] ?? null,
            'pagination' => $data['pagination'] ?? null,
            'balances' => [],
            'total_weight' => (float) ($data['summary']['total_remaining_weight'] ?? 0),
            'total_boxes' => (float) ($data['summary']['total_initial_boxes'] ?? 0),
            'total_value' => (float) ($data['summary']['total_valuation'] ?? 0),
            'total_count' => (int) ($data['pagination']['total'] ?? 0),
        ];
    }

    public static function resolveStockMovementsJournal($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->stockMovementsJournal(new Request($args));
        $data = $resp->getData(true);

        return [
            'totals' => $data['totals'] ?? [
                'total_count' => 0,
                'total_in_weight' => 0,
                'total_out_weight' => 0,
                'net_weight' => 0,
                'total_in_boxes' => 0,
                'total_out_boxes' => 0,
            ],
            'pagination' => $data['pagination'] ?? null,
            'movements' => $data['movements'] ?? [],
        ];
    }

    public static function resolveWarehouseAnalytics($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->analytics(new Request($args));
        $data = $resp->getData(true);

        // Normalize aging buckets for easy GraphQL querying
        if (isset($data['aging']['buckets'])) {
            $buckets = $data['aging']['buckets'];
            foreach ($buckets as $bKey => &$bucket) {
                $bucket['lots_count'] = $bucket['lots'] ?? 0;
            }
            unset($bucket);

            $data['aging']['buckets'] = $buckets;
            $data['aging']['fresh'] = $buckets['fresh'] ?? null;
            $data['aging']['optimal'] = $buckets['optimal'] ?? null;
            $data['aging']['warning'] = $buckets['warning'] ?? null;
            $data['aging']['alert'] = $buckets['alert'] ?? null;
            $data['aging']['critical'] = $buckets['alert'] ?? null;
        }

        return $data;
    }

    public static function resolveTraceabilityVouchers($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->searchTraceabilityVouchers(new Request($args));
        $data = $resp->getData(true);
        return $data['vouchers'] ?? [];
    }

    public static function resolveTraceabilityVoucherArticles($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->traceabilityVoucherArticles(new Request($args));
        $data = $resp->getData(true);
        return $data['articles'] ?? [];
    }

    public static function resolveTraceabilityPedigreeTimeline($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $resp = $controller->traceabilityPedigreeTimeline(new Request($args));
        return $resp->getData(true);
    }

    public static function resolveLotTraceability($root, array $args, $context)
    {
        $controller = app(WarehouseController::class);
        $lotNum = $args['lot_number'] ?? '';
        $resp = $controller->lotTraceability(new Request(), $lotNum);
        return $resp->getData(true);
    }

    // Mutations
    public static function resolveCreateWarehouse($root, array $args, $context)
    {
        if (isset($args['stock_type']) && trim((string) $args['stock_type']) !== '') {
            if (!Warehouse::isKnownStockTypeInput((string) $args['stock_type'])) {
                throw ValidationException::withMessages([
                    'stock_type' => ['Invalid stock_type. Expected company, third_party, or spare_parts.'],
                ]);
            }
            $stockType = Warehouse::normalizeStockType((string) $args['stock_type']);
        } else {
            $stockType = (!empty($args['client_id']) || !empty($args['supplier_id']))
                ? Warehouse::STOCK_TYPE_THIRD_PARTY
                : Warehouse::STOCK_TYPE_COMPANY;
        }

        $payload = Warehouse::normalizePayloadForStockType([
            'name' => $args['name'],
            'description' => $args['description'] ?? null,
            'warehouse_category_id' => $args['warehouse_category_id'] ?? null,
            'warehouse_type' => $args['warehouse_type'] ?? 'FishType',
            'stock_type' => $stockType,
            'client_id' => $args['client_id'] ?? null,
            'supplier_id' => $args['supplier_id'] ?? null,
            'has_sejour' => (bool) ($args['has_sejour'] ?? false),
            'operation_service_fee' => $args['operation_service_fee'] ?? 0,
        ], $stockType);

        $w = Warehouse::create($payload);
        return self::resolveWarehouse($root, ['id' => $w->id], $context);
    }

    public static function resolveUpdateWarehouse($root, array $args, $context)
    {
        $w = Warehouse::findOrFail($args['id']);

        if (isset($args['stock_type']) && trim((string) $args['stock_type']) !== '') {
            if (!Warehouse::isKnownStockTypeInput((string) $args['stock_type'])) {
                throw ValidationException::withMessages([
                    'stock_type' => ['Invalid stock_type. Expected company, third_party, or spare_parts.'],
                ]);
            }
            $targetStockType = Warehouse::normalizeStockType((string) $args['stock_type']);
        } elseif ((!empty($args['client_id']) || !empty($args['supplier_id'])) && $w->isCompanyStock()) {
            $targetStockType = Warehouse::STOCK_TYPE_THIRD_PARTY;
        } else {
            $targetStockType = Warehouse::normalizeStockType($w->stock_type);
        }

        $w->validateStockTypeTransition($targetStockType);

        $payload = [
            'name' => $args['name'] ?? $w->name,
            'description' => array_key_exists('description', $args) ? $args['description'] : $w->description,
            'warehouse_category_id' => array_key_exists('warehouse_category_id', $args) ? $args['warehouse_category_id'] : $w->warehouse_category_id,
            'warehouse_type' => $args['warehouse_type'] ?? $w->warehouse_type,
            'stock_type' => $targetStockType,
            'client_id' => array_key_exists('client_id', $args) ? $args['client_id'] : $w->client_id,
            'supplier_id' => array_key_exists('supplier_id', $args) ? $args['supplier_id'] : $w->supplier_id,
            'has_sejour' => isset($args['has_sejour']) ? (bool) $args['has_sejour'] : (bool) $w->has_sejour,
            'operation_service_fee' => $args['operation_service_fee'] ?? $w->operation_service_fee,
        ];

        $payload = Warehouse::normalizePayloadForStockType($payload, $targetStockType, $w);
        $w->update($payload);
        return self::resolveWarehouse($root, ['id' => $w->id], $context);
    }

    public static function resolveDeleteWarehouse($root, array $args, $context)
    {
        $w = Warehouse::findOrFail($args['id']);
        return (bool) $w->delete();
    }
}
