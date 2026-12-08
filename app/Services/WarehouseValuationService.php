<?php

namespace App\Services;

use App\Models\FishTypeWap;
use App\Models\SejourRate;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WarehouseValuationService
{
    public const VALID_VALUATION_MODES = ['auto', 'ongoing', 'dated', 'historical'];

    /**
     * In-process request/worker caches cleared automatically on any WarehouseCacheService::bumpVersion().
     *
     * @var array<string, array>
     */
    protected static array $stockableCatalogCache = [];
    protected static ?array $warehousesMetaCache = null;

    public static function clearStaticCaches(): void
    {
        static::$stockableCatalogCache = [];
        static::$warehousesMetaCache = null;
    }

    /**
     * Parse and normalize reference date ('today' / empty => current Y-m-d).
     *
     * @return array{date: string, is_historical: bool}
     */
    public function normalizeReferenceDate(?string $rawDate): array
    {
        $today = date('Y-m-d');
        $trimmed = trim((string) $rawDate);

        if ($trimmed === '' || strcasecmp($trimmed, 'today') === 0) {
            return ['date' => $today, 'is_historical' => false];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed)) {
            $parsed = $trimmed;
        } else {
            try {
                $parsed = Carbon::parse($trimmed)->format('Y-m-d');
            } catch (\Throwable $e) {
                $parsed = $today;
            }
        }

        return [
            'date' => $parsed,
            'is_historical' => $parsed !== $today,
        ];
    }

    public function normalizeValuationMode(?string $mode): string
    {
        $normalized = strtolower(trim((string) $mode));
        return in_array($normalized, self::VALID_VALUATION_MODES, true) ? $normalized : 'auto';
    }

    /**
     * Return a sargable upper bound for DATE column comparisons across MySQL (DATE) and SQLite (TEXT with 00:00:00).
     */
    public function dateUpperBound(string $dateYmd): string
    {
        $clean = substr(trim($dateYmd), 0, 10);
        return DB::connection()->getDriverName() === 'sqlite'
            ? ($clean . ' 23:59:59')
            : $clean;
    }

    /**
     * Extract uniform warehouse dashboard/stock filter params from REST or GraphQL request.
     */
    public function parseFilterParams(Request $request): array
    {
        $dateInfo = $this->normalizeReferenceDate($request->input('date'));
        $valuationMode = $this->normalizeValuationMode($request->input('valuation_mode', 'auto'));

        $whIds = $request->input('warehouse_ids', []);
        if (is_string($whIds)) {
            $whIds = array_filter(explode(',', $whIds));
        }
        $whIds = array_values(array_filter(array_map('intval', (array) $whIds)));

        $rawStockType = strtolower(trim((string) $request->input('stock_type', '')));
        $rawRegime = strtolower(trim((string) ($request->input('stock_regime') ?? $request->input('ownership_type') ?? '')));
        $rawArticle = strtolower(trim((string) ($request->input('article_type') ?? '')));

        $stockRegime = 'all';
        $regimeAliases = [
            'company', 'third_party', 'client', 'partner',
            'spare_parts', 'spare_part', 'spare', 'mro', 'merchandise',
        ];
        if (in_array($rawRegime, $regimeAliases, true)) {
            $stockRegime = $rawRegime === 'merchandise' ? 'all' : Warehouse::normalizeStockType($rawRegime);
        } elseif (in_array($rawStockType, $regimeAliases, true)) {
            $stockRegime = $rawStockType === 'merchandise' ? 'all' : Warehouse::normalizeStockType($rawStockType);
        }

        $articleTypes = [];
        $rawStockableTypes = $request->input('stockable_types', $request->input('stockable_type', []));
        if (is_string($rawStockableTypes)) {
            $rawStockableTypes = array_filter(explode(',', $rawStockableTypes));
        }
        foreach ((array) $rawStockableTypes as $st) {
            $mapped = $this->mapArticleTypeToken((string) $st);
            if ($mapped) {
                $articleTypes[] = $mapped;
            }
        }
        if ($rawArticle !== '' && $rawArticle !== 'all') {
            $mapped = $this->mapArticleTypeToken($rawArticle);
            if ($mapped) {
                $articleTypes[] = $mapped;
            }
        } elseif (in_array($rawStockType, ['fish', 'fishtype', 'guano', 'guanotype', 'emballage', 'package', 'packagetype'], true)) {
            $mapped = $this->mapArticleTypeToken($rawStockType);
            if ($mapped) {
                $articleTypes[] = $mapped;
            }
        }
        $articleTypes = array_values(array_unique($articleTypes));

        $clientId = $request->filled('client_id') ? (int) $request->input('client_id') : null;
        $supplierId = $request->filled('supplier_id') ? (int) $request->input('supplier_id') : null;
        $search = trim((string) $request->input('search', ''));

        return [
            'date' => $dateInfo['date'],
            'is_historical' => $dateInfo['is_historical'],
            'valuation_mode' => $valuationMode,
            'warehouse_ids' => $whIds,
            'stock_regime' => $stockRegime,
            'article_types' => $articleTypes,
            'client_id' => $clientId,
            'supplier_id' => $supplierId,
            'search' => $search,
        ];
    }

    public function mapArticleTypeToken(string $token): ?string
    {
        return match (strtolower(trim($token))) {
            'fish', 'fishtype' => 'FishType',
            'guano', 'guanotype' => 'GuanoType',
            'emballage', 'package', 'packagetype', 'packaging' => 'PackageType',
            default => null,
        };
    }

    /**
     * Filter a Warehouse collection using parsed stock_regime, warehouse_ids, client_id, supplier_id.
     */
    public function filterWarehouses(Collection $warehouses, array $filters): Collection
    {
        return $warehouses->filter(function (Warehouse $wh) use ($filters) {
            if (!$wh->isMerchandiseStock()) {
                return false;
            }

            if (!empty($filters['warehouse_ids']) && !in_array((int) $wh->id, $filters['warehouse_ids'], true)) {
                return false;
            }

            $whStockType = Warehouse::normalizeStockType($wh->stock_type);
            if (($filters['stock_regime'] ?? 'all') !== 'all' && $whStockType !== $filters['stock_regime']) {
                return false;
            }

            if (!empty($filters['client_id']) && (int) $wh->client_id !== (int) $filters['client_id']) {
                return false;
            }

            if (!empty($filters['supplier_id']) && (int) $wh->supplier_id !== (int) $filters['supplier_id']) {
                return false;
            }

            return true;
        });
    }

    /**
     * Load lightweight metadata for all non-deleted warehouses in a single SQL query.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadWarehousesMeta(): array
    {
        if (static::$warehousesMetaCache !== null) {
            return static::$warehousesMetaCache;
        }

        $rows = DB::table('warehouses as w')
            ->leftJoin('warehouse_categories as wc', 'wc.id', '=', 'w.warehouse_category_id')
            ->leftJoin('clients as c', 'c.id', '=', 'w.client_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'w.supplier_id')
            ->whereNull('w.deleted_at')
            ->whereIn('w.stock_type', Warehouse::MERCHANDISE_STOCK_TYPES)
            ->select([
                'w.id',
                'w.name',
                'w.warehouse_category_id',
                'w.warehouse_type',
                'w.stock_type',
                'w.client_id',
                'w.supplier_id',
                'w.has_sejour',
                'w.operation_service_fee',
                'w.allow_production_effect',
                'w.total_weight',
                'w.is_carton_source',
                'wc.name as category_name',
                'c.name as client_name',
                's.name as supplier_name',
            ])
            ->orderBy('w.name', 'asc')
            ->get();

        $meta = [];
        foreach ($rows as $w) {
            $id = (int) $w->id;
            $stockType = Warehouse::normalizeStockType($w->stock_type);
            $clientId = $w->client_id ? (int) $w->client_id : null;
            $supplierId = $w->supplier_id ? (int) $w->supplier_id : null;
            $clientName = $w->client_name ?: null;
            $supplierName = $w->supplier_name ?: null;
            $partnerName = $clientName ?? $supplierName;
            $partnerType = $clientName !== null ? 'client' : ($supplierName !== null ? 'supplier' : null);

            $meta[$id] = [
                'id' => $id,
                'name' => $w->name,
                'category_id' => $w->warehouse_category_id ? (int) $w->warehouse_category_id : null,
                'category_name' => $w->category_name ?: null,
                'warehouse_type' => $w->warehouse_type ?: 'FishType',
                'stock_type' => $stockType,
                'stock_regime' => $stockType,
                'is_company_stock' => $stockType === 'company',
                'client_id' => $clientId,
                'supplier_id' => $supplierId,
                'client_name' => $clientName,
                'supplier_name' => $supplierName,
                'partner_name' => $partnerName,
                'partner_type' => $partnerType,
                'client' => $clientId ? ['id' => $clientId, 'name' => $clientName] : null,
                'supplier' => $supplierId ? ['id' => $supplierId, 'name' => $supplierName] : null,
                'has_sejour' => (bool) $w->has_sejour,
                'operation_service_fee' => (float) ($w->operation_service_fee ?? 0),
                'allow_production_effect' => (bool) $w->allow_production_effect,
                'is_carton_source' => (bool) $w->is_carton_source
                    || strcasecmp((string) ($w->warehouse_type ?? ''), 'PackageType') === 0,
                'total_weight' => (float) ($w->total_weight ?? 0),
                'capacity' => 0.0,
            ];
        }

        static::$warehousesMetaCache = $meta;
        return $meta;
    }

    /**
     * Filter lightweight warehouse metadata array using parsed filters.
     *
     * @param  array<int, array<string, mixed>> $warehousesMeta
     * @return array<int, array<string, mixed>>
     */
    public function filterWarehouseMeta(array $warehousesMeta, array $filters): array
    {
        $whIds = $filters['warehouse_ids'] ?? [];
        $whIdLookup = !empty($whIds) ? array_flip($whIds) : null;
        $regime = $filters['stock_regime'] ?? 'all';
        $clientId = $filters['client_id'] ?? null;
        $supplierId = $filters['supplier_id'] ?? null;

        $filtered = [];
        foreach ($warehousesMeta as $id => $wh) {
            if (!in_array($wh['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY, Warehouse::MERCHANDISE_STOCK_TYPES, true)) {
                continue;
            }
            if ($whIdLookup !== null && !isset($whIdLookup[$id])) {
                continue;
            }
            if ($regime !== 'all' && $wh['stock_type'] !== $regime) {
                continue;
            }
            if (!empty($clientId) && (int) ($wh['client_id'] ?? 0) !== (int) $clientId) {
                continue;
            }
            if (!empty($supplierId) && (int) ($wh['supplier_id'] ?? 0) !== (int) $supplierId) {
                continue;
            }
            $filtered[$id] = $wh;
        }

        return $filtered;
    }

    /**
     * Load slim stockable lookup tables (FishType, FishFamily, FishProcessType, GuanoType, PackageType)
     * without Eloquent hydration overhead.
     */
    public function loadStockableCatalog(?string $locale = null): array
    {
        $locale = $locale ?: app()->getLocale();
        if (isset(static::$stockableCatalogCache[$locale])) {
            return static::$stockableCatalogCache[$locale];
        }

        $pickLocalized = static function (object $row, string $loc, array $extraKeys = []): ?string {
            $locCol = 'name_' . $loc;
            foreach (array_merge([$locCol, 'name_fr', 'name_en', 'name_es', 'name_in_invoice'], $extraKeys) as $col) {
                if (isset($row->{$col}) && $row->{$col} !== null && $row->{$col} !== '') {
                    return (string) $row->{$col};
                }
            }
            return null;
        };

        $families = [];
        foreach (DB::table('fish_families')->whereNull('deleted_at')->get(['id', 'name_fr', 'name_en', 'name_es']) as $fam) {
            $families[(int) $fam->id] = [
                'id' => (int) $fam->id,
                'name' => $pickLocalized($fam, $locale),
                'name_fr' => $fam->name_fr ?: $pickLocalized($fam, $locale),
                'color' => '#00897B',
            ];
        }

        $processes = [];
        foreach (DB::table('fish_process_types')->whereNull('deleted_at')->get(['id', 'name']) as $proc) {
            $processes[(int) $proc->id] = $proc->name;
        }

        $fish = [];
        foreach (DB::table('fish_types')->whereNull('deleted_at')->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'process', 'fish_family_id', 'fish_process_type_id']) as $f) {
            $fid = (int) $f->id;
            $fam = $f->fish_family_id ? ($families[(int) $f->fish_family_id] ?? null) : null;
            $procName = $f->process ?: ($f->fish_process_type_id ? ($processes[(int) $f->fish_process_type_id] ?? null) : null);
            $fish[$fid] = [
                'id' => $fid,
                'name' => $pickLocalized($f, $locale) ?? ("Fish #{$fid}"),
                'name_fr' => $f->name_fr ?: ($pickLocalized($f, $locale) ?? ("Fish #{$fid}")),
                'family_name' => $fam['name'] ?? null,
                'family_name_fr' => $fam['name_fr'] ?? null,
                'family_color' => $fam['color'] ?? '#00897B',
                'process' => $procName,
            ];
        }

        $guano = [];
        foreach (DB::table('guano_types')->whereNull('deleted_at')->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice']) as $g) {
            $gid = (int) $g->id;
            $guano[$gid] = [
                'id' => $gid,
                'name' => $pickLocalized($g, $locale) ?? ("Guano #{$gid}"),
                'name_fr' => $g->name_fr ?: ($pickLocalized($g, $locale) ?? ("Guano #{$gid}")),
            ];
        }

        $packages = [];
        foreach (DB::table('package_types')->whereNull('deleted_at')->get(['id', 'name_fr', 'name_en', 'name_es', 'name_in_invoice', 'size']) as $p) {
            $pid = (int) $p->id;
            $sizeFallback = $p->size ? [(string) $p->size] : [];
            $resolvedName = $pickLocalized($p, $locale);
            if ($resolvedName === null && !empty($sizeFallback)) {
                $resolvedName = $sizeFallback[0];
            }
            $packages[$pid] = [
                'id' => $pid,
                'name' => $resolvedName ?? ("Caisse {$pid}"),
                'name_fr' => $p->name_fr ?: ($resolvedName ?? ("Caisse {$pid}")),
                'size' => (float) ($p->size ?? 20.0),
            ];
        }

        $catalog = [
            'fish' => $fish,
            'guano' => $guano,
            'package' => $packages,
            'families' => $families,
            'processes' => $processes,
        ];

        static::$stockableCatalogCache[$locale] = $catalog;
        return $catalog;
    }

    /**
     * Resolve stockable display metadata from preloaded catalog without touching Eloquent.
     *
     * @return array{clean_type: string, name: string, name_fr: string, family_name: string, family_name_fr: string, family_color: string, process: string}
     */
    public function resolveStockableInfo(string $stockableType, int $stockableId, array $catalog): array
    {
        if (str_contains($stockableType, 'FishType')) {
            $f = $catalog['fish'][$stockableId] ?? null;
            return [
                'clean_type' => 'FishType',
                'name' => $f['name'] ?? ("Article #{$stockableId}"),
                'name_fr' => $f['name_fr'] ?? ($f['name'] ?? ("Article #{$stockableId}")),
                'family_name' => $f['family_name'] ?? '-',
                'family_name_fr' => $f['family_name_fr'] ?? 'Pelagique',
                'family_color' => $f['family_color'] ?? '#00897B',
                'process' => $f['process'] ?? '-',
            ];
        }

        if (str_contains($stockableType, 'GuanoType')) {
            $g = $catalog['guano'][$stockableId] ?? null;
            return [
                'clean_type' => 'GuanoType',
                'name' => $g['name'] ?? ("Article #{$stockableId}"),
                'name_fr' => $g['name_fr'] ?? ($g['name'] ?? ("Article #{$stockableId}")),
                'family_name' => '-',
                'family_name_fr' => 'Pelagique',
                'family_color' => '#00897B',
                'process' => '-',
            ];
        }

        if (str_contains($stockableType, 'PackageType')) {
            $p = $catalog['package'][$stockableId] ?? null;
            return [
                'clean_type' => 'PackageType',
                'name' => $p['name'] ?? ("Article #{$stockableId}"),
                'name_fr' => $p['name_fr'] ?? ($p['name'] ?? ("Article #{$stockableId}")),
                'family_name' => '-',
                'family_name_fr' => 'Pelagique',
                'family_color' => '#00897B',
                'process' => '-',
            ];
        }

        return [
            'clean_type' => class_basename($stockableType) ?: 'Other',
            'name' => "Article #{$stockableId}",
            'name_fr' => "Article #{$stockableId}",
            'family_name' => '-',
            'family_name_fr' => 'Pelagique',
            'family_color' => '#00897B',
            'process' => '-',
        ];
    }

    /**
     * Prepare an O(1) valuation context for a reference date & valuation mode:
     * - Hoists UTC strtotime($refDateStr) integer timestamp (eliminates Carbon churn inside loops)
     * - Pre-indexes active WAP rules by [fish_type_id][warehouse_id] & [fish_type_id] global
     * - Pre-evaluates active SejourRate metadata per warehouse_id
     */
    public function prepareValuationContext(string $refDateStr, string $valuationMode = 'auto', ?array $warehousesMeta = null): array
    {
        $mode = $this->normalizeValuationMode($valuationMode);
        $warehousesMeta ??= $this->loadWarehousesMeta();
        $refTs = strtotime($refDateStr . ' 00:00:00 UTC') ?: strtotime(date('Y-m-d') . ' 00:00:00 UTC');

        // 1. Pre-evaluate Séjour metadata per warehouse
        $ratesByWh = [];
        $rateRows = DB::table('sejour_rates')
            ->whereNull('deleted_at')
            ->orderBy('start_date', 'desc')
            ->orderBy('id', 'desc')
            ->get(['warehouse_id', 'start_date', 'end_date', 'daily_rate_per_kg', 'service_unit_price', 'weight_unit']);

        foreach ($rateRows as $r) {
            $start = $r->start_date ? substr((string) $r->start_date, 0, 10) : '';
            if ($start === '' || $start > $refDateStr) {
                continue;
            }
            $end = $r->end_date !== null ? substr((string) $r->end_date, 0, 10) : null;
            if ($end !== null && $end < $refDateStr) {
                continue;
            }
            $whId = (int) $r->warehouse_id;
            // Ordered by start_date DESC, id DESC -> keep first active match per warehouse
            if (!isset($ratesByWh[$whId])) {
                $ratesByWh[$whId] = [
                    'start' => $start,
                    'end' => $end,
                    'daily_rate_per_kg' => (float) $r->daily_rate_per_kg,
                    'service_unit_price' => (float) $r->service_unit_price,
                    'weight_unit' => (int) ($r->weight_unit ?: 1000),
                ];
            }
        }

        $sejourMetaByWh = [];
        foreach ($warehousesMeta as $whId => $wh) {
            $isSpare = ($wh['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY) === Warehouse::STOCK_TYPE_SPARE_PARTS;
            $hasSejour = !$isSpare && (bool) $wh['has_sejour'];
            $opFee = $isSpare ? 0.0 : (float) ($wh['operation_service_fee'] ?? 0);
            $activeRate = $hasSejour ? ($ratesByWh[$whId] ?? null) : null;

            if (!$hasSejour || !$activeRate) {
                $sejourMetaByWh[$whId] = [
                    'has_sejour' => $hasSejour,
                    'operation_service_fee' => $opFee,
                    'sejour_status' => 'none',
                    'sejour_daily_rate' => 0.0,
                    'sejour_service_fee' => $opFee,
                    'sejour_weight_unit' => 1000,
                    'sejour_rate_start' => null,
                    'sejour_rate_end' => null,
                ];
            } else {
                $sejourMetaByWh[$whId] = [
                    'has_sejour' => true,
                    'operation_service_fee' => $opFee,
                    'sejour_status' => $activeRate['end'] === null ? 'ongoing' : 'dated',
                    'sejour_daily_rate' => $activeRate['daily_rate_per_kg'],
                    'sejour_service_fee' => $activeRate['service_unit_price'],
                    'sejour_weight_unit' => $activeRate['weight_unit'],
                    'sejour_rate_start' => $activeRate['start'],
                    'sejour_rate_end' => $activeRate['end'],
                ];
            }
        }

        // 2. Pre-index O(1) WAP lookup tables respecting 4-tier precedence
        $chamberDated = [];
        $chamberOngoing = [];
        $globalDated = [];
        $globalOngoing = [];

        if ($mode !== 'historical') {
            $wapRows = DB::table('fish_type_waps')
                ->whereNull('deleted_at')
                ->orderBy('date_start', 'desc')
                ->orderBy('id', 'desc')
                ->get(['fish_type_id', 'warehouse_id', 'date_start', 'date_end', 'wap']);

            foreach ($wapRows as $r) {
                $start = $r->date_start ? substr((string) $r->date_start, 0, 10) : '';
                if ($start === '' || $start > $refDateStr) {
                    continue;
                }
                $end = $r->date_end !== null ? substr((string) $r->date_end, 0, 10) : null;
                if ($end !== null && $end < $refDateStr) {
                    continue;
                }

                $fishId = (int) $r->fish_type_id;
                $payload = [
                    'wap' => (float) $r->wap,
                    'wap_source' => $end === null ? 'ongoing' : 'dated',
                    'wap_scope' => $r->warehouse_id === null ? 'global' : 'chamber',
                    'wap_date_start' => $start,
                    'wap_date_end' => $end,
                ];

                if ($r->warehouse_id !== null) {
                    $whId = (int) $r->warehouse_id;
                    if ($end !== null) {
                        if (!isset($chamberDated[$fishId][$whId])) {
                            $chamberDated[$fishId][$whId] = $payload;
                        }
                    } else {
                        if (!isset($chamberOngoing[$fishId][$whId])) {
                            $chamberOngoing[$fishId][$whId] = $payload;
                        }
                    }
                } else {
                    if ($end !== null) {
                        if (!isset($globalDated[$fishId])) {
                            $globalDated[$fishId] = $payload;
                        }
                    } else {
                        if (!isset($globalOngoing[$fishId])) {
                            $globalOngoing[$fishId] = $payload;
                        }
                    }
                }
            }
        }

        $chamberBest = [];
        $globalBest = [];
        if ($mode === 'ongoing') {
            $chamberBest = $chamberOngoing;
            $globalBest = $globalOngoing;
        } elseif ($mode === 'dated') {
            $chamberBest = $chamberDated;
            $globalBest = $globalDated;
        } elseif ($mode === 'auto') {
            $chamberBest = $chamberDated;
            foreach ($chamberOngoing as $fishId => $whMap) {
                foreach ($whMap as $whId => $payload) {
                    if (!isset($chamberBest[$fishId][$whId])) {
                        $chamberBest[$fishId][$whId] = $payload;
                    }
                }
            }
            $globalBest = $globalDated + $globalOngoing;
        }

        return [
            'ref_date' => $refDateStr,
            'ref_ts' => $refTs,
            'valuation_mode' => $mode,
            'warehouses_meta' => $warehousesMeta,
            'sejour_meta_by_wh' => $sejourMetaByWh,
            'chamber_wap' => $chamberBest,
            'global_wap' => $globalBest,
            'date_ts_cache' => [],
        ];
    }

    /**
     * Evaluate one slim DB::table warehouse_balance row using a prepared O(1) context.
     */
    public function evaluateRowWithContext(object $row, array $whMeta, array &$context): array
    {
        $stockType = Warehouse::normalizeStockType($whMeta['stock_type'] ?? Warehouse::STOCK_TYPE_COMPANY);
        $isCompanyStock = $stockType === Warehouse::STOCK_TYPE_COMPANY;
        $isMerchandiseStock = in_array($stockType, Warehouse::MERCHANDISE_STOCK_TYPES, true);

        $remWeight = (float) $row->remaining_weight;
        $initWeight = (float) $row->total_weight;
        $rawUnitPrice = (float) ($row->unit_price ?? 0);
        $rawTotalPrice = (float) ($row->total_price ?? 0);

        if ($rawUnitPrice > 0) {
            $histUnitPrice = $rawUnitPrice;
            $histTotalPrice = round($rawUnitPrice * $remWeight, 2);
        } elseif ($rawTotalPrice > 0 && $initWeight > 0) {
            $histUnitPrice = round($rawTotalPrice / $initWeight, 4);
            $histTotalPrice = round(($rawTotalPrice / $initWeight) * $remWeight, 2);
        } else {
            $histUnitPrice = 0.0;
            $histTotalPrice = 0.0;
        }

        $matchedRule = null;
        if ($isMerchandiseStock && $context['valuation_mode'] !== 'historical' && str_contains((string) $row->stockable_type, 'FishType')) {
            $fishId = (int) $row->stockable_id;
            $whId = (int) $whMeta['id'];
            $matchedRule = $context['chamber_wap'][$fishId][$whId]
                ?? ($isCompanyStock ? ($context['global_wap'][$fishId] ?? null) : null);
        }

        if ($matchedRule !== null) {
            $configuredWap = $matchedRule['wap'];
            $effectiveUnitPrice = $configuredWap;
            $effectiveTotalPrice = round($configuredWap * $remWeight, 2);
            $wapSource = $matchedRule['wap_source'];
            $wapScope = $matchedRule['wap_scope'];
            $wapDateStart = $matchedRule['wap_date_start'];
            $wapDateEnd = $matchedRule['wap_date_end'];
            $isWapConfigured = true;
        } else {
            $configuredWap = null;
            $effectiveUnitPrice = round($histUnitPrice, 2);
            $effectiveTotalPrice = $histTotalPrice;
            $wapSource = 'historical';
            $wapScope = 'historical';
            $wapDateStart = null;
            $wapDateEnd = null;
            $isWapConfigured = false;
        }

        $rawDate = $row->date ? substr((string) $row->date, 0, 10) : '';
        if ($rawDate === '') {
            $entryTs = $context['ref_ts'];
        } else {
            if (!isset($context['date_ts_cache'][$rawDate])) {
                $context['date_ts_cache'][$rawDate] = strtotime($rawDate . ' 00:00:00 UTC') ?: $context['ref_ts'];
            }
            $entryTs = $context['date_ts_cache'][$rawDate];
        }

        if ($entryTs > $context['ref_ts']) {
            $storageAgeDays = 0;
            $sejourDays = 0;
        } else {
            $diffDays = max(0, (int) (($context['ref_ts'] - $entryTs) / 86400));
            $storageAgeDays = $diffDays;
            $sejourDays = max(1, $diffDays + 1);
        }

        $sejourMeta = $context['sejour_meta_by_wh'][(int) $whMeta['id']] ?? [
            'has_sejour' => false,
            'operation_service_fee' => 0.0,
            'sejour_status' => 'none',
            'sejour_daily_rate' => 0.0,
            'sejour_service_fee' => 0.0,
            'sejour_weight_unit' => 1000,
            'sejour_rate_start' => null,
            'sejour_rate_end' => null,
        ];

        $hasActiveSejour = $isMerchandiseStock && $sejourMeta['has_sejour'] && $sejourMeta['sejour_status'] !== 'none';
        if ($hasActiveSejour && $sejourDays > 0 && $remWeight > 0) {
            $sejourAmount = round($remWeight * $sejourDays * $sejourMeta['sejour_daily_rate'], 2);
            $sejourManipulationFee = round($remWeight * $sejourMeta['sejour_service_fee'], 2);
            $appliedSejourDays = $sejourDays;
        } else {
            $sejourAmount = 0.0;
            $sejourManipulationFee = 0.0;
            $appliedSejourDays = 0;
        }

        return [
            'stock_type' => $stockType,
            'stock_regime' => $stockType,
            'is_company_stock' => $isCompanyStock,
            'is_merchandise_stock' => $isMerchandiseStock,
            'historical_unit_price' => round($histUnitPrice, 2),
            'historical_total_price' => $histTotalPrice,
            'historical_valuation' => $histTotalPrice,
            'valuation_delta' => round($effectiveTotalPrice - $histTotalPrice, 2),
            'unit_price' => $effectiveUnitPrice,
            'total_price' => $effectiveTotalPrice,
            'configured_wap' => $configuredWap,
            'wap_source' => $wapSource,
            'wap_scope' => $wapScope,
            'wap_date_start' => $wapDateStart,
            'wap_date_end' => $wapDateEnd,
            'is_wap_configured' => $isWapConfigured,
            'storage_age_days' => $storageAgeDays,
            'sejour_days' => $appliedSejourDays,
            'has_sejour' => $sejourMeta['has_sejour'],
            'sejour_status' => $sejourMeta['sejour_status'],
            'sejour_daily_rate' => $sejourMeta['sejour_daily_rate'],
            'sejour_service_fee' => $sejourMeta['sejour_service_fee'],
            'sejour_weight_unit' => $sejourMeta['sejour_weight_unit'],
            'sejour_amount' => $sejourAmount,
            'sejour_manipulation_fee' => $sejourManipulationFee,
        ];
    }

    /**
     * Preload all active FishTypeWap rules ordered by date_start DESC, id DESC.
     */
    public function loadWapRules(): Collection
    {
        return FishTypeWap::orderBy('date_start', 'desc')
            ->orderBy('id', 'desc')
            ->get();
    }

    /**
     * Preload all SejourRate rows grouped by warehouse_id ordered by start_date DESC, id DESC.
     */
    public function loadSejourRatesByWarehouse(): Collection
    {
        return SejourRate::whereNull('deleted_at')
            ->orderBy('start_date', 'desc')
            ->orderBy('id', 'desc')
            ->get()
            ->groupBy('warehouse_id');
    }

    /**
     * Find active SejourRate for a warehouse on the given reference date.
     */
    public function getActiveSejourRate(Collection $ratesByWarehouse, Warehouse $warehouse, string $refDateStr): ?SejourRate
    {
        if (!$warehouse->has_sejour || $warehouse->isSparePartsStock()) {
            return null;
        }

        $rates = $ratesByWarehouse->get($warehouse->id);
        if (!$rates || $rates->isEmpty()) {
            return null;
        }

        return $rates->first(function (SejourRate $rate) use ($refDateStr) {
            $start = $rate->start_date ? $rate->start_date->format('Y-m-d') : '';
            if ($start === '' || $start > $refDateStr) {
                return false;
            }
            if ($rate->end_date !== null) {
                $end = $rate->end_date->format('Y-m-d');
                if ($end < $refDateStr) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * Build chamber-level séjour rate metadata.
     */
    public function evaluateChamberSejourMeta(Warehouse $warehouse, Collection $ratesByWarehouse, string $refDateStr): array
    {
        $isSpare = $warehouse->isSparePartsStock();
        $rate = $isSpare ? null : $this->getActiveSejourRate($ratesByWarehouse, $warehouse, $refDateStr);
        $hasSejour = !$isSpare && (bool) $warehouse->has_sejour;

        if (!$hasSejour || !$rate) {
            return [
                'has_sejour' => $hasSejour,
                'operation_service_fee' => $isSpare ? 0.0 : (float) ($warehouse->operation_service_fee ?? 0),
                'sejour_status' => 'none',
                'sejour_daily_rate' => 0.0,
                'sejour_service_fee' => $isSpare ? 0.0 : (float) ($warehouse->operation_service_fee ?? 0),
                'sejour_weight_unit' => 1000,
                'sejour_rate_start' => null,
                'sejour_rate_end' => null,
            ];
        }

        return [
            'has_sejour' => true,
            'operation_service_fee' => (float) ($warehouse->operation_service_fee ?? 0),
            'sejour_status' => $rate->end_date === null ? 'ongoing' : 'dated',
            'sejour_daily_rate' => (float) $rate->daily_rate_per_kg,
            'sejour_service_fee' => (float) $rate->service_unit_price,
            'sejour_weight_unit' => (int) ($rate->weight_unit ?: 1000),
            'sejour_rate_start' => $rate->start_date ? $rate->start_date->format('Y-m-d') : null,
            'sejour_rate_end' => $rate->end_date ? $rate->end_date->format('Y-m-d') : null,
        ];
    }

    /**
     * Build uniform partner identity fields for a Warehouse.
     */
    public function buildPartnerFields(Warehouse $warehouse): array
    {
        $clientName = $warehouse->client?->name;
        $supplierName = $warehouse->supplier?->name;
        $partnerName = $clientName ?? $supplierName;
        $partnerType = $clientName !== null ? 'client' : ($supplierName !== null ? 'supplier' : null);

        return [
            'client_id' => $warehouse->client_id ? (int) $warehouse->client_id : null,
            'supplier_id' => $warehouse->supplier_id ? (int) $warehouse->supplier_id : null,
            'client_name' => $clientName,
            'supplier_name' => $supplierName,
            'partner_name' => $partnerName,
            'partner_type' => $partnerType,
            'client' => $warehouse->client ? ['id' => (int) $warehouse->client->id, 'name' => $warehouse->client->name] : null,
            'supplier' => $warehouse->supplier ? ['id' => (int) $warehouse->supplier->id, 'name' => $warehouse->supplier->name] : null,
        ];
    }

    /**
     * Evaluate both Article-Type Valuation and Séjour accrual for one WarehouseBalance Eloquent model.
     */
    public function evaluateBalance(
        WarehouseBalance $balance,
        Warehouse $warehouse,
        string $refDateStr,
        string $valuationMode,
        Collection $wapRules,
        Collection $ratesByWarehouse,
        ?array $chamberSejourMeta = null
    ): array {
        $stockType = Warehouse::normalizeStockType($warehouse->stock_type);
        $isCompanyStock = $stockType === Warehouse::STOCK_TYPE_COMPANY;
        $isMerchandiseStock = in_array($stockType, Warehouse::MERCHANDISE_STOCK_TYPES, true);

        $remWeight = (float) $balance->remaining_weight;
        $initWeight = (float) $balance->total_weight;
        $rawUnitPrice = (float) ($balance->unit_price ?? 0);
        $rawTotalPrice = (float) ($balance->total_price ?? 0);

        if ($rawUnitPrice > 0) {
            $histUnitPrice = $rawUnitPrice;
            $histTotalPrice = round($rawUnitPrice * $remWeight, 2);
        } elseif ($rawTotalPrice > 0 && $initWeight > 0) {
            $histUnitPrice = round($rawTotalPrice / $initWeight, 4);
            $histTotalPrice = round(($rawTotalPrice / $initWeight) * $remWeight, 2);
        } else {
            $histUnitPrice = 0.0;
            $histTotalPrice = 0.0;
        }

        $isFishType = str_contains((string) $balance->stockable_type, 'FishType');
        $matchedRule = null;

        if ($isMerchandiseStock && $isFishType && $valuationMode !== 'historical') {
            $matchedRule = FishTypeWap::resolveRuleFromCollection(
                $wapRules,
                (int) $balance->stockable_id,
                (int) $warehouse->id,
                $refDateStr,
                $valuationMode,
                $isCompanyStock
            );
        }

        if ($matchedRule) {
            $configuredWap = (float) $matchedRule->wap;
            $effectiveUnitPrice = $configuredWap;
            $effectiveTotalPrice = round($configuredWap * $remWeight, 2);
            $wapSource = $matchedRule->date_end === null ? 'ongoing' : 'dated';
            $wapScope = $matchedRule->warehouse_id === null ? 'global' : 'chamber';
            $wapDateStart = $matchedRule->date_start ? $matchedRule->date_start->format('Y-m-d') : null;
            $wapDateEnd = $matchedRule->date_end ? $matchedRule->date_end->format('Y-m-d') : null;
            $isWapConfigured = true;
        } else {
            $configuredWap = null;
            $effectiveUnitPrice = round($histUnitPrice, 2);
            $effectiveTotalPrice = $histTotalPrice;
            $wapSource = 'historical';
            $wapScope = 'historical';
            $wapDateStart = null;
            $wapDateEnd = null;
            $isWapConfigured = false;
        }

        // Hoisted UTC strtotime math instead of per-row Carbon::parse()
        $refTs = strtotime($refDateStr . ' 00:00:00 UTC') ?: strtotime(date('Y-m-d') . ' 00:00:00 UTC');
        $balDateStr = $balance->date instanceof Carbon
            ? $balance->date->format('Y-m-d')
            : ($balance->date ? substr((string) $balance->date, 0, 10) : $refDateStr);
        $entryTs = strtotime($balDateStr . ' 00:00:00 UTC') ?: $refTs;

        if ($entryTs > $refTs) {
            $storageAgeDays = 0;
            $sejourDays = 0;
        } else {
            $diffDays = max(0, (int) (($refTs - $entryTs) / 86400));
            $storageAgeDays = $diffDays;
            $sejourDays = max(1, $diffDays + 1);
        }

        $sejourMeta = $chamberSejourMeta ?? $this->evaluateChamberSejourMeta($warehouse, $ratesByWarehouse, $refDateStr);
        $hasActiveSejour = $isMerchandiseStock && $sejourMeta['has_sejour'] && $sejourMeta['sejour_status'] !== 'none';

        if ($hasActiveSejour && $sejourDays > 0 && $remWeight > 0) {
            $sejourAmount = round($remWeight * $sejourDays * $sejourMeta['sejour_daily_rate'], 2);
            $sejourManipulationFee = round($remWeight * $sejourMeta['sejour_service_fee'], 2);
            $appliedSejourDays = $sejourDays;
        } else {
            $sejourAmount = 0.0;
            $sejourManipulationFee = 0.0;
            $appliedSejourDays = 0;
        }

        return [
            'stock_type' => $stockType,
            'stock_regime' => $stockType,
            'is_company_stock' => $isCompanyStock,
            'is_merchandise_stock' => $isMerchandiseStock,
            'historical_unit_price' => round($histUnitPrice, 2),
            'historical_total_price' => $histTotalPrice,
            'historical_valuation' => $histTotalPrice,
            'valuation_delta' => round($effectiveTotalPrice - $histTotalPrice, 2),
            'unit_price' => $effectiveUnitPrice,
            'total_price' => $effectiveTotalPrice,
            'configured_wap' => $configuredWap,
            'wap_source' => $wapSource,
            'wap_scope' => $wapScope,
            'wap_date_start' => $wapDateStart,
            'wap_date_end' => $wapDateEnd,
            'is_wap_configured' => $isWapConfigured,
            'storage_age_days' => $storageAgeDays,
            'sejour_days' => $appliedSejourDays,
            'has_sejour' => $sejourMeta['has_sejour'],
            'sejour_status' => $sejourMeta['sejour_status'],
            'sejour_daily_rate' => $sejourMeta['sejour_daily_rate'],
            'sejour_service_fee' => $sejourMeta['sejour_service_fee'],
            'sejour_weight_unit' => $sejourMeta['sejour_weight_unit'],
            'sejour_amount' => $sejourAmount,
            'sejour_manipulation_fee' => $sejourManipulationFee,
        ];
    }
}
