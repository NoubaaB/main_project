<?php

namespace App\Services;

use App\Models\FishTypeWap;
use App\Models\SejourRate;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class WarehouseValuationService
{
    public const VALID_VALUATION_MODES = ['auto', 'ongoing', 'dated', 'historical'];

    /**
     * Parse and normalize reference date ('today' / empty => current Y-m-d).
     *
     * @return array{date: string, is_historical: bool}
     */
    public function normalizeReferenceDate(?string $rawDate): array
    {
        $today = Carbon::now()->format('Y-m-d');
        $trimmed = trim((string) $rawDate);

        if ($trimmed === '' || strtolower($trimmed) === 'today') {
            return ['date' => $today, 'is_historical' => false];
        }

        try {
            $parsed = Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable $e) {
            $parsed = $today;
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
        if (in_array($rawRegime, ['company', 'third_party', 'client', 'partner'], true)) {
            $stockRegime = $rawRegime === 'company' ? 'company' : 'third_party';
        } elseif (in_array($rawStockType, ['company', 'third_party', 'client', 'partner'], true)) {
            $stockRegime = $rawStockType === 'company' ? 'company' : 'third_party';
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
        if (!$warehouse->has_sejour) {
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
        $rate = $this->getActiveSejourRate($ratesByWarehouse, $warehouse, $refDateStr);
        $hasSejour = (bool) $warehouse->has_sejour;

        if (!$hasSejour || !$rate) {
            return [
                'has_sejour' => $hasSejour,
                'operation_service_fee' => (float) ($warehouse->operation_service_fee ?? 0),
                'sejour_status' => 'none',
                'sejour_daily_rate' => 0.0,
                'sejour_service_fee' => (float) ($warehouse->operation_service_fee ?? 0),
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
     * Evaluate both Article-Type Valuation and Séjour accrual for one WarehouseBalance lot.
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
        $isCompanyStock = $stockType === 'company';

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

        if ($isFishType && $valuationMode !== 'historical') {
            $matchedRule = FishTypeWap::resolveRuleFromCollection(
                $wapRules,
                (int) $balance->stockable_id,
                (int) $warehouse->id,
                $refDateStr,
                $valuationMode,
                $isCompanyStock // global rules (warehouse_id IS NULL) apply to Company Stock only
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

        // Dwell days & Séjour computation (exact StorageInvoiceController formula)
        $refCarbon = Carbon::parse($refDateStr)->startOfDay();
        $entryCarbon = $balance->date ? Carbon::parse($balance->date)->startOfDay() : $refCarbon->copy();

        $storageAgeDays = $entryCarbon->gt($refCarbon)
            ? 0
            : max(0, (int) $entryCarbon->diffInDays($refCarbon));

        $sejourMeta = $chamberSejourMeta ?? $this->evaluateChamberSejourMeta($warehouse, $ratesByWarehouse, $refDateStr);
        $hasActiveSejour = $sejourMeta['has_sejour'] && $sejourMeta['sejour_status'] !== 'none';

        if ($entryCarbon->gt($refCarbon)) {
            $sejourDays = 0;
        } else {
            $sejourDays = max(1, (int) $entryCarbon->diffInDays($refCarbon) + 1);
        }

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
