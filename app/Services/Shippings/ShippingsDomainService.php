<?php

namespace App\Services\Shippings;

use App\Events\ModelChanged;
use App\Exceptions\ShippingConflictException;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\DetailShipping;
use App\Models\DetailShippingCategory;
use App\Models\Fishery;
use App\Models\FishType;
use App\Models\GuanoType;
use App\Models\Notification;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Ship;
use App\Models\Shipping;
use App\Models\ShippingCategory;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\MoroccanTaxService;
use App\Services\PlafondService;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use App\Support\DetailStockRegimeValidator;
use App\Support\FishProcessTypeFilterHelper;
use App\Support\TransactionAfterCommit;
use App\Traits\BroadcastsModelChanges;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ShippingsDomainService
{
    use BroadcastsModelChanges;

    public const SHIPPING_RELATIONS = [
        'shippingCategory',
        'client',
        'trucks',
        'fishery',
        'ship',
        'origin',
        'clientInvoice',
        'detailShippings.detailShippingCategory',
        'detailShippings.stockable',
        'detailShippings.warehouse',
        'detailShippings.packageType',
        'detailShippings.truck',
    ];

    public const HEADER_ALLOWLIST = [
        'date',
        'shipping_category_id',
        'shipping_tracking_number',
        'tracking_onp_numbers',
        'description',
        'fishery_id',
        'ship_id',
        'origin_id',
        'direction',
        'client_id',
        'tva_rate',
        'truck_ids',
        'currency',
        'total_price',
        'total_weight',
        'tva_amount',
        'total_ttc',
        'details',
    ];

    public const DETAIL_ALLOWLIST = [
        'detail_shipping_category_id',
        'article_description',
        'stockable_type',
        'stockable_id',
        'weight',
        'unit_price',
        'total_price',
        'package_type_id',
        'nbr_box',
        'warehouse_id',
        'warehouse_operation',
        'truck_id',
        'selected_balance_id',
    ];

    public function __construct(
        private ?MoroccanTaxService $taxService = null,
        private ?PlafondService $plafondService = null
    ) {
        $this->taxService ??= app(MoroccanTaxService::class);
        $this->plafondService ??= app(PlafondService::class);
    }

    /**
     * Compute a deterministic SHA-256 optimistic-concurrency version hash for a Shipping.
     */
    public function computeShippingVersion(Shipping $shipping): string
    {
        $truckIds = $shipping->trucks()
            ->pluck('trucks.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        sort($truckIds, SORT_NUMERIC);

        $activeDetails = $shipping->detailShippings()
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get([
                'id',
                'detail_shipping_category_id',
                'stockable_type',
                'stockable_id',
                'weight',
                'unit_price',
                'total_price',
                'nbr_box',
                'package_type_id',
                'warehouse_id',
                'warehouse_operation',
                'truck_id',
                'updated_at',
            ]);

        $detailSnapshot = $activeDetails->map(function (DetailShipping $ds): array {
            return [
                'id' => (int) $ds->id,
                'detail_shipping_category_id' => (int) $ds->detail_shipping_category_id,
                'stockable_type' => $ds->stockable_type !== null ? (string) $ds->stockable_type : null,
                'stockable_id' => $ds->stockable_id !== null ? (int) $ds->stockable_id : null,
                'weight' => $this->formatDecimal($ds->weight ?? 0),
                'unit_price' => $this->formatDecimal($ds->unit_price ?? 0),
                'total_price' => $this->formatDecimal($ds->total_price ?? 0),
                'nbr_box' => $this->formatDecimal($ds->nbr_box ?? 0),
                'package_type_id' => $ds->package_type_id !== null ? (int) $ds->package_type_id : null,
                'warehouse_id' => $ds->warehouse_id !== null ? (int) $ds->warehouse_id : null,
                'warehouse_operation' => $ds->warehouse_operation !== null ? (string) $ds->warehouse_operation : null,
                'truck_id' => $ds->truck_id !== null ? (int) $ds->truck_id : null,
                'updated_at' => $this->formatUtcTimestamp($ds->updated_at),
            ];
        })->values()->all();

        $payload = [
            'id' => (int) $shipping->id,
            'updated_at' => $this->formatUtcTimestamp($shipping->updated_at),
            'deleted_at' => $this->formatUtcTimestamp($shipping->deleted_at),
            'date' => $shipping->date ? Carbon::parse($shipping->date)->toDateString() : null,
            'shipping_category_id' => (int) $shipping->shipping_category_id,
            'client_id' => $shipping->client_id !== null ? (int) $shipping->client_id : null,
            'direction' => $shipping->direction !== null ? (string) $shipping->direction : null,
            'fishery_id' => $shipping->fishery_id !== null ? (int) $shipping->fishery_id : null,
            'ship_id' => $shipping->ship_id !== null ? (int) $shipping->ship_id : null,
            'origin_id' => $shipping->origin_id !== null ? (int) $shipping->origin_id : null,
            'total_weight' => $this->formatDecimal($shipping->total_weight ?? 0),
            'total_price' => $this->formatDecimal($shipping->total_price ?? 0),
            'tva_rate' => $this->formatDecimal($shipping->tva_rate ?? 0),
            'tva_amount' => $this->formatDecimal($shipping->tva_amount ?? 0),
            'total_ttc' => $this->formatDecimal($shipping->total_ttc ?? 0),
            'allow_invoice' => (bool) $shipping->allow_invoice,
            'invoice_id' => $shipping->invoice_id !== null ? (int) $shipping->invoice_id : null,
            'truck_ids' => array_values($truckIds),
            'detail_count' => count($detailSnapshot),
            'detail_shippings' => $detailSnapshot,
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Assert that a Shipping is mutable (not soft-deleted and not linked to a ClientInvoice).
     *
     * @throws ValidationException
     */
    public function assertShippingMutable(Shipping $shipping): void
    {
        if ($shipping->deleted_at !== null) {
            throw ValidationException::withMessages([
                'shipping_id' => ["Shipping #{$shipping->id} has been cancelled/deleted and cannot be modified."],
            ]);
        }

        if ($shipping->invoice_id !== null) {
            throw ValidationException::withMessages([
                'shipping_id' => ["Shipping #{$shipping->id} is linked to client invoice #{$shipping->invoice_id} and is locked."],
            ]);
        }
    }

    /**
     * Assert that the client fiscal year for the given date is open.
     *
     * @throws ValidationException
     */
    public function assertFiscalYearOpen(string $date): void
    {
        try {
            $year = (int) Carbon::parse($date)->year;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'date' => ['The date must be a valid date.'],
            ]);
        }

        if (Schema::hasTable('client_fiscal_year_closings')) {
            $isClosed = ClientFiscalYearClosing::query()
                ->where('year', $year)
                ->where('is_closed', true)
                ->whereNull('deleted_at')
                ->exists();

            if ($isClosed) {
                throw ValidationException::withMessages([
                    'date' => ["Client fiscal year {$year} is closed and cannot accept shipping mutations."],
                ]);
            }
        }
    }

    /**
     * Check for duplicate tracking numbers within `shipping_category_id` across active Shippings.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateTrackingConflicts(array $input, ?int $ignoreShippingId = null): array
    {
        $categoryId = isset($input['shipping_category_id']) && is_numeric($input['shipping_category_id'])
            ? (int) $input['shipping_category_id']
            : null;

        if ($categoryId === null || $categoryId <= 0) {
            return [];
        }

        $shippingNumbers = $this->normalizeTrackingList($input['shipping_tracking_number'] ?? null);
        $onpNumbers = $this->normalizeTrackingList($input['tracking_onp_numbers'] ?? null);

        if (empty($shippingNumbers) && empty($onpNumbers)) {
            return [];
        }

        $query = Shipping::query()
            ->whereNull('deleted_at')
            ->where('shipping_category_id', $categoryId);

        if ($ignoreShippingId !== null) {
            $query->whereKeyNot($ignoreShippingId);
        }

        $query->where(function ($outer) use ($shippingNumbers, $onpNumbers): void {
            foreach ($shippingNumbers as $num) {
                $outer->orWhereJsonContains('shipping_tracking_number', $num);
            }
            foreach ($onpNumbers as $num) {
                $outer->orWhereJsonContains('tracking_onp_numbers', $num);
            }
        });

        $matches = $query->orderBy('id')->get([
            'id',
            'date',
            'client_id',
            'shipping_category_id',
            'shipping_tracking_number',
            'tracking_onp_numbers',
        ]);

        if ($matches->isEmpty()) {
            return [];
        }

        $conflicts = [];
        $seen = [];

        foreach ($matches as $match) {
            $matchShipping = $this->normalizeTrackingList($match->shipping_tracking_number);
            foreach ($shippingNumbers as $num) {
                if (in_array($num, $matchShipping, true)) {
                    $key = "{$match->id}:shipping:{$num}";
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $conflicts[] = [
                            'shipping_id' => (int) $match->id,
                            'field' => 'shipping_tracking_number',
                            'tracking_number' => $num,
                            'date' => $match->date?->format('Y-m-d'),
                            'client_id' => $match->client_id !== null ? (int) $match->client_id : null,
                        ];
                    }
                }
            }

            $matchOnp = $this->normalizeTrackingList($match->tracking_onp_numbers);
            foreach ($onpNumbers as $num) {
                if (in_array($num, $matchOnp, true)) {
                    $key = "{$match->id}:onp:{$num}";
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $conflicts[] = [
                            'shipping_id' => (int) $match->id,
                            'field' => 'tracking_onp_numbers',
                            'tracking_number' => $num,
                            'date' => $match->date?->format('Y-m-d'),
                            'client_id' => $match->client_id !== null ? (int) $match->client_id : null,
                        ];
                    }
                }
            }
        }

        return $conflicts;
    }

    /**
     * Validate, normalize, and server-side recompute all shipping header/line totals,
     * Moroccan TVA (`MoroccanTaxService`), client/carrier references, merchandise warehouse
     * scope, and `selected_balance_id` lot traceability & open `stock_out` remaining weight.
     * NEVER trusts client-supplied line/header totals, TVA amounts, or invoice flags.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalizeAndComputeShipping(
        array $input,
        ?int $ignoreShippingId = null,
        bool $allowClientTvaOverride = true
    ): array {
        $guardrails = $this->shippingGuardrails();
        $requiredCurrency = strtoupper((string) ($guardrails['currency'] ?? 'MAD'));

        if (array_key_exists('currency', $input) && $input['currency'] !== null && trim((string) $input['currency']) !== '') {
            $currency = strtoupper(trim((string) $input['currency']));
            if ($currency !== $requiredCurrency) {
                throw ValidationException::withMessages([
                    'currency' => ["Unsupported currency '{$currency}'. Shippings strictly require '{$requiredCurrency}'."],
                ]);
            }
        }

        $maxLines = max(1, (int) ($guardrails['max_line_items'] ?? 50));
        $maxUnitPrice = (float) ($guardrails['max_unit_price_mad'] ?? 100000);
        $maxWeight = (float) ($guardrails['max_weight_kg'] ?? 500000);
        $maxBoxes = (int) ($guardrails['max_boxes'] ?? 50000);
        $maxSingleShippingMad = (float) ($guardrails['max_single_shipping_mad'] ?? 5000000);

        $validator = Validator::make($input, [
            'date' => 'required|date|before_or_equal:today',
            'shipping_category_id' => 'required|integer|min:1',
            'shipping_tracking_number' => 'nullable|array',
            'shipping_tracking_number.*' => 'nullable|string|max:120',
            'tracking_onp_numbers' => 'nullable|array',
            'tracking_onp_numbers.*' => 'nullable|string|max:120',
            'description' => 'nullable|string|max:1000',
            'fishery_id' => 'nullable|integer|min:1',
            'ship_id' => 'nullable|integer|min:1',
            'origin_id' => 'nullable|integer|min:1',
            'direction' => ['nullable', 'string', Rule::in(['local', 'export'])],
            'client_id' => 'nullable|integer|min:1',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'integer|min:1',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'tva_amount' => 'nullable|numeric|min:0',
            'total_ttc' => 'nullable|numeric|min:0',
            'details' => ['required', 'array', 'min:1', "max:{$maxLines}"],
            'details.*.detail_shipping_category_id' => 'required|integer|min:1',
            'details.*.article_description' => 'nullable|string|max:1000',
            'details.*.stockable_type' => 'nullable|string|max:120',
            'details.*.stockable_id' => 'nullable|integer|min:1',
            'details.*.weight' => ['nullable', 'numeric', 'min:0', "max:{$maxWeight}"],
            'details.*.unit_price' => ['nullable', 'numeric', 'min:0', "max:{$maxUnitPrice}"],
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.package_type_id' => 'nullable|integer|min:1',
            'details.*.nbr_box' => ['nullable', 'numeric', 'min:0', "max:{$maxBoxes}"],
            'details.*.warehouse_id' => ['nullable', 'integer', 'min:1', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => ['nullable', 'string', Rule::in(['stock_in', 'stock_out'])],
            'details.*.truck_id' => 'nullable|integer|min:1',
            'details.*.selected_balance_id' => 'nullable|integer|min:1',
        ]);

        $validated = $validator->validate();
        $this->validateHeaderForeignKeys($validated);

        $grandfatheredPairs = $ignoreShippingId !== null
            ? DetailStockRegimeValidator::buildGrandfatheredPairs(
                DetailShipping::query()
                    ->where('shipping_id', $ignoreShippingId)
                    ->whereNull('deleted_at')
                    ->get(['detail_shipping_category_id', 'warehouse_id']),
                'detail_shipping_category_id'
            )
            : [];
        DetailStockRegimeValidator::validateDetails(
            $validated['details'],
            DetailShippingCategory::class,
            'detail_shipping_category_id',
            $grandfatheredPairs
        );

        $date = Carbon::parse((string) $validated['date'])->toDateString();
        $shippingTracking = $this->normalizeTrackingList($validated['shipping_tracking_number'] ?? null);
        $onpTracking = $this->normalizeTrackingList($validated['tracking_onp_numbers'] ?? null);
        $truckIds = array_values(array_unique(array_map('intval', (array) ($validated['truck_ids'] ?? []))));
        $direction = isset($validated['direction']) && trim((string) $validated['direction']) !== ''
            ? strtolower(trim((string) $validated['direction']))
            : 'local';

        $warnings = [];
        $overriddenFields = [];
        $normalizedDetails = [];
        $totalWeight = 0.0;
        $totalPrice = 0.0;
        $stockOutRequests = [];
        $intraBalanceWeightAccumulated = [];
        $intraBalancePkgAccumulated = [];
        $intraWarehouseWeightAccumulated = [];
        $intraWarehousePkgAccumulated = [];

        $ignoredDetailIds = [];
        if ($ignoreShippingId !== null) {
            $ignoredDetailIds = DetailShipping::query()
                ->where('shipping_id', $ignoreShippingId)
                ->whereNull('deleted_at')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        }

        foreach (array_values($validated['details']) as $idx => $rawDetail) {
            $this->validateDetailForeignKeys($rawDetail, "details.{$idx}");
            $stockableType = $this->normalizeMorphType($rawDetail['stockable_type'] ?? null);
            $stockableId = isset($rawDetail['stockable_id']) ? (int) $rawDetail['stockable_id'] : null;

            if ($stockableId !== null && $stockableType === null) {
                throw ValidationException::withMessages([
                    "details.{$idx}.stockable_type" => ['stockable_type is required when stockable_id is provided.'],
                ]);
            }

            if ($stockableType !== null && $stockableId !== null) {
                $this->resolveStockableOrFail($stockableType, $stockableId, "details.{$idx}");
            }

            $weight = isset($rawDetail['weight']) && $rawDetail['weight'] !== ''
                ? round((float) $rawDetail['weight'], 2)
                : 0.0;
            $unitPrice = isset($rawDetail['unit_price']) && $rawDetail['unit_price'] !== ''
                ? round((float) $rawDetail['unit_price'], 2)
                : 0.0;
            $nbrBox = isset($rawDetail['nbr_box']) && $rawDetail['nbr_box'] !== ''
                ? round((float) $rawDetail['nbr_box'], 2)
                : 0.0;

            if ($weight > 0 && $unitPrice > 0) {
                $computedLineTotal = round($weight * $unitPrice, 2);
            } elseif ($nbrBox > 0 && $unitPrice > 0 && $weight <= 0) {
                $computedLineTotal = round($nbrBox * $unitPrice, 2);
            } else {
                $computedLineTotal = 0.0;
            }

            $lineNo = $idx + 1;
            if (array_key_exists('total_price', $rawDetail) && $rawDetail['total_price'] !== null && $rawDetail['total_price'] !== '') {
                $clientLineTotal = round((float) $rawDetail['total_price'], 2);
                if (abs($clientLineTotal - $computedLineTotal) > 0.01) {
                    $warnings[] = "Line {$lineNo} client total_price ({$clientLineTotal} MAD) ignored; server recomputed {$computedLineTotal} MAD.";
                    $overriddenFields[] = "details.{$idx}.total_price";
                }
            }

            $warehouseId = isset($rawDetail['warehouse_id']) ? (int) $rawDetail['warehouse_id'] : null;
            $warehouseOp = isset($rawDetail['warehouse_operation']) && trim((string) $rawDetail['warehouse_operation']) !== ''
                ? trim((string) $rawDetail['warehouse_operation'])
                : null;
            $packageTypeId = isset($rawDetail['package_type_id']) ? (int) $rawDetail['package_type_id'] : null;
            $selectedBalanceId = isset($rawDetail['selected_balance_id']) && $rawDetail['selected_balance_id'] !== ''
                ? (int) $rawDetail['selected_balance_id']
                : null;

            if ($selectedBalanceId !== null) {
                if ($warehouseOp !== 'stock_out') {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ['selected_balance_id is only valid when warehouse_operation is stock_out.'],
                    ]);
                }

                /** @var WarehouseBalance|null $balance */
                $balance = WarehouseBalance::query()
                    ->whereNull('deleted_at')
                    ->with('warehouse')
                    ->find($selectedBalanceId);

                if (!$balance) {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected warehouse balance (#{$selectedBalanceId}) does not exist or has been archived."],
                    ]);
                }

                if (!$balance->warehouse || $balance->warehouse->deleted_at !== null || !$balance->warehouse->isMerchandiseStock()) {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected balance #{$selectedBalanceId} does not belong to an active merchandise warehouse."],
                    ]);
                }

                if ($balance->warehouse_operation !== 'stock_in') {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected balance #{$selectedBalanceId} is not an incoming (stock_in) lot balance."],
                    ]);
                }

                if ($warehouseId !== null && (int) $balance->warehouse_id !== $warehouseId) {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected balance #{$selectedBalanceId} belongs to warehouse #{$balance->warehouse_id}, not warehouse #{$warehouseId}."],
                    ]);
                }

                $balanceMorphShort = $this->normalizeMorphShort($balance->stockable_type);
                if ($stockableType !== null && $stockableId !== null) {
                    if ($balanceMorphShort !== $stockableType || (int) $balance->stockable_id !== $stockableId) {
                        throw ValidationException::withMessages([
                            "details.{$idx}.selected_balance_id" => ["Selected balance #{$selectedBalanceId} does not match {$stockableType} #{$stockableId}."],
                        ]);
                    }
                }

                $creditedWeight = 0.0;
                $creditedPkgs = 0.0;
                if (!empty($ignoredDetailIds)) {
                    $creditedQuery = WarehouseBalanceOperation::query()
                        ->whereNull('deleted_at')
                        ->where('warehouse_balance_id', $balance->id)
                        ->where('source_type', 'DetailShipping')
                        ->whereIn('source_id', $ignoredDetailIds);

                    $creditedWeight = (float) (clone $creditedQuery)->sum('weight');
                    $creditedPkgs = (float) (clone $creditedQuery)->sum('package_count');
                }

                if ($balance->is_finished && $creditedWeight <= 0 && $creditedPkgs <= 0) {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected balance #{$selectedBalanceId} is already finished and has no remaining stock."],
                    ]);
                }

                $effectiveWhId = $warehouseId ?? (int) $balance->warehouse_id;
                $effectiveType = $stockableType ?? $balanceMorphShort;
                $effectiveId = $stockableId ?? (int) $balance->stockable_id;

                if ($weight > 0) {
                    $availWeight = round(max(0.0, (float) $balance->remaining_weight) + $creditedWeight, 2);
                    $balKey = (string) $balance->id;
                    $priorBalWeight = $intraBalanceWeightAccumulated[$balKey] ?? 0.0;
                    $cumBalWeight = round($priorBalWeight + $weight, 2);

                    if ($cumBalWeight > $availWeight + 0.009) {
                        $remainingForLine = max(0.0, round($availWeight - $priorBalWeight, 2));
                        throw ValidationException::withMessages([
                            "details.{$idx}.weight" => [
                                sprintf(
                                    'Insufficient stock in selected balance #%d (warehouse #%d): requested %.2f kg, available %.2f kg.',
                                    $balance->id,
                                    $effectiveWhId,
                                    $weight,
                                    $remainingForLine
                                ),
                            ],
                        ]);
                    }

                    $intraBalanceWeightAccumulated[$balKey] = $cumBalWeight;
                    $whKey = "{$effectiveWhId}:{$effectiveType}:{$effectiveId}";
                    $intraWarehouseWeightAccumulated[$whKey] = round(($intraWarehouseWeightAccumulated[$whKey] ?? 0.0) + $weight, 2);

                    $whAvailable = $this->getAvailableStockOutWeight($effectiveWhId, $effectiveType, $effectiveId, $ignoreShippingId);
                    $stockOutRequests[] = [
                        'line_index' => $idx,
                        'selected_balance_id' => (int) $balance->id,
                        'warehouse_id' => $effectiveWhId,
                        'stockable_type' => $effectiveType,
                        'stockable_id' => $effectiveId,
                        'lot_number' => $balance->lot_number !== '-' ? $balance->lot_number : null,
                        'weight' => $weight,
                        'nbr_box' => $nbrBox,
                        'available_before' => $availWeight,
                        'warehouse_available_before' => $whAvailable,
                    ];
                } elseif ($nbrBox > 0 && $effectiveType === 'PackageType') {
                    $outPkgs = (float) $balance->operations()->whereNull('deleted_at')->sum('package_count');
                    $availBoxes = round(max(0.0, (float) ($balance->package_count ?? 0) - $outPkgs) + $creditedPkgs, 2);
                    $balKey = (string) $balance->id;
                    $priorBalBoxes = $intraBalancePkgAccumulated[$balKey] ?? 0.0;
                    $cumBalBoxes = round($priorBalBoxes + $nbrBox, 2);

                    if ($cumBalBoxes > $availBoxes + 0.009) {
                        $remainingBoxes = max(0.0, round($availBoxes - $priorBalBoxes, 2));
                        throw ValidationException::withMessages([
                            "details.{$idx}.nbr_box" => [
                                sprintf(
                                    'Insufficient package stock in selected balance #%d: requested %.2f box(es), available %.2f.',
                                    $balance->id,
                                    $nbrBox,
                                    $remainingBoxes
                                ),
                            ],
                        ]);
                    }

                    $intraBalancePkgAccumulated[$balKey] = $cumBalBoxes;
                    $whPkgKey = "pkg:{$effectiveWhId}:{$effectiveId}";
                    $intraWarehousePkgAccumulated[$whPkgKey] = round(($intraWarehousePkgAccumulated[$whPkgKey] ?? 0.0) + $nbrBox, 2);
                }
            } elseif ($warehouseOp === 'stock_out' && $warehouseId !== null && $stockableType !== null && $stockableId !== null) {
                if ($weight > 0) {
                    $availableWeight = $this->getAvailableStockOutWeight(
                        $warehouseId,
                        $stockableType,
                        $stockableId,
                        $ignoreShippingId
                    );
                    $whKey = "{$warehouseId}:{$stockableType}:{$stockableId}";
                    $priorRequested = $intraWarehouseWeightAccumulated[$whKey] ?? 0.0;
                    $cumulativeRequested = round($priorRequested + $weight, 2);

                    if ($cumulativeRequested > $availableWeight + 0.009) {
                        $remainingForLine = max(0.0, round($availableWeight - $priorRequested, 2));
                        throw ValidationException::withMessages([
                            "details.{$idx}.weight" => [
                                sprintf(
                                    'Insufficient stock in warehouse #%d for %s #%d: requested %.2f kg, available %.2f kg.',
                                    $warehouseId,
                                    $stockableType,
                                    $stockableId,
                                    $weight,
                                    $remainingForLine
                                ),
                            ],
                        ]);
                    }

                    $intraWarehouseWeightAccumulated[$whKey] = $cumulativeRequested;
                    $stockOutRequests[] = [
                        'line_index' => $idx,
                        'selected_balance_id' => null,
                        'warehouse_id' => $warehouseId,
                        'stockable_type' => $stockableType,
                        'stockable_id' => $stockableId,
                        'lot_number' => null,
                        'weight' => $weight,
                        'nbr_box' => $nbrBox,
                        'available_before' => $availableWeight,
                        'warehouse_available_before' => $availableWeight,
                    ];
                } elseif ($nbrBox > 0 && $stockableType === 'PackageType') {
                    $availableBoxes = $this->getAvailableStockOutPackages(
                        $warehouseId,
                        $stockableId,
                        $ignoreShippingId
                    );
                    $whPkgKey = "pkg:{$warehouseId}:{$stockableId}";
                    $priorBoxes = $intraWarehousePkgAccumulated[$whPkgKey] ?? 0.0;
                    $cumulativeBoxes = round($priorBoxes + $nbrBox, 2);

                    if ($cumulativeBoxes > $availableBoxes + 0.009) {
                        $remainingBoxes = max(0.0, round($availableBoxes - $priorBoxes, 2));
                        throw ValidationException::withMessages([
                            "details.{$idx}.nbr_box" => [
                                sprintf(
                                    'Insufficient package stock in warehouse #%d for PackageType #%d: requested %.2f box(es), available %.2f.',
                                    $warehouseId,
                                    $stockableId,
                                    $nbrBox,
                                    $remainingBoxes
                                ),
                            ],
                        ]);
                    }

                    $intraWarehousePkgAccumulated[$whPkgKey] = $cumulativeBoxes;
                }
            }

            $normalizedDetails[] = [
                'detail_shipping_category_id' => (int) $rawDetail['detail_shipping_category_id'],
                'article_description' => isset($rawDetail['article_description']) && trim((string) $rawDetail['article_description']) !== ''
                    ? trim((string) $rawDetail['article_description'])
                    : null,
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableType !== null ? $stockableId : null,
                'weight' => $weight,
                'unit_price' => $unitPrice,
                'total_price' => $computedLineTotal,
                'package_type_id' => $packageTypeId,
                'nbr_box' => $nbrBox,
                'warehouse_id' => $warehouseId,
                'warehouse_operation' => $warehouseOp,
                'truck_id' => isset($rawDetail['truck_id']) ? (int) $rawDetail['truck_id'] : null,
                'selected_balance_id' => $selectedBalanceId,
            ];

            $totalWeight = round($totalWeight + $weight, 2);
            $totalPrice = round($totalPrice + $computedLineTotal, 2);
        }

        if ($totalWeight > $maxWeight) {
            throw ValidationException::withMessages([
                'details' => ["Total shipping weight ({$totalWeight} kg) exceeds the maximum allowed ({$maxWeight} kg)."],
            ]);
        }

        $explicitTvaRate = null;
        if (
            $allowClientTvaOverride
            && array_key_exists('tva_rate', $validated)
            && $validated['tva_rate'] !== null
            && $validated['tva_rate'] !== ''
        ) {
            $explicitTvaRate = round((float) $validated['tva_rate'], 2);
        }

        $tax = $this->taxService->calculateTaxForAmount($totalPrice, 'shipping', $direction, $explicitTvaRate);
        $computedTvaRate = round((float) $tax['tva_rate'], 2);
        $computedTvaAmount = round((float) $tax['tva_amount'], 2);
        $computedTotalTtc = round((float) $tax['total_ttc'], 2);

        if ($computedTotalTtc > $maxSingleShippingMad) {
            throw ValidationException::withMessages([
                'details' => ["Recomputed total TTC ({$computedTotalTtc} MAD) exceeds max_single_shipping_mad ({$maxSingleShippingMad} MAD)."],
            ]);
        }

        $clientHeaderComparisons = [
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'tva_amount' => $computedTvaAmount,
            'total_ttc' => $computedTotalTtc,
        ];

        foreach ($clientHeaderComparisons as $field => $serverVal) {
            if (array_key_exists($field, $input) && $input[$field] !== null && $input[$field] !== '' && is_numeric($input[$field])) {
                $clientVal = round((float) $input[$field], 2);
                if (abs($clientVal - $serverVal) > 0.01) {
                    $warnings[] = "Client-supplied {$field} ({$clientVal}) ignored; server recomputed {$serverVal}.";
                    $overriddenFields[] = $field;
                }
            }
        }

        if (
            !$allowClientTvaOverride
            && array_key_exists('tva_rate', $input)
            && $input['tva_rate'] !== null
            && $input['tva_rate'] !== ''
            && is_numeric($input['tva_rate'])
        ) {
            $clientRate = round((float) $input['tva_rate'], 2);
            if (abs($clientRate - $computedTvaRate) > 0.01) {
                $warnings[] = "Client-supplied tva_rate ({$clientRate}%) overridden by server fiscal regime ({$computedTvaRate}%).";
                $overriddenFields[] = 'tva_rate';
            }
        }

        $header = [
            'date' => $date,
            'shipping_category_id' => (int) $validated['shipping_category_id'],
            'shipping_tracking_number' => !empty($shippingTracking) ? $shippingTracking : null,
            'tracking_onp_numbers' => !empty($onpTracking) ? $onpTracking : null,
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'fishery_id' => isset($validated['fishery_id']) ? (int) $validated['fishery_id'] : null,
            'ship_id' => isset($validated['ship_id']) ? (int) $validated['ship_id'] : null,
            'origin_id' => isset($validated['origin_id']) ? (int) $validated['origin_id'] : null,
            'direction' => $direction,
            'client_id' => isset($validated['client_id']) ? (int) $validated['client_id'] : null,
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'tva_rate' => $computedTvaRate,
            'tva_amount' => $computedTvaAmount,
            'total_ttc' => $computedTotalTtc,
        ];

        return [
            'currency' => $requiredCurrency,
            'header' => $header,
            'truck_ids' => $truckIds,
            'details' => $normalizedDetails,
            'totals' => [
                'total_weight' => $totalWeight,
                'total_price' => $totalPrice,
                'tva_rate' => $computedTvaRate,
                'tva_amount' => $computedTvaAmount,
                'total_ttc' => $computedTotalTtc,
            ],
            'tax' => $tax,
            'stock_out_requests' => $stockOutRequests,
            'warnings' => $warnings,
            'overridden_fields' => array_values(array_unique($overriddenFields)),
            'client_totals_overridden' => !empty($overriddenFields),
        ];
    }

    /**
     * Create a new draft Shipping (`allow_invoice = false, invoice_id = null`), its DetailShipping rows,
     * `shipping_truck` pivot, and primary + secondary packaging FIFO warehouse operations atomically.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createDraftShipping(array $payload, User $actor, array $options = []): array
    {
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);
        $extraClientAmount = round((float) ($options['extra_client_amount'] ?? 0.0), 2);

        if (array_key_exists('allow_invoice', $payload) || array_key_exists('invoice_id', $payload)) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['Direct setting of allow_invoice or invoice_id is prohibited when creating a draft shipping.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeShipping($payload, null, $allowClientTvaOverride);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearOpen($header['date']);

        $conflicts = $this->findDuplicateTrackingConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' detected in existing shipping #{$first['shipping_id']}.",
                ],
            ]);
        }

        $this->assertClientPlafond(
            $header['client_id'] ?? null,
            $header['date'],
            round((float) $totals['total_price'] + $extraClientAmount, 2)
        );

        $warehouseTouched = $this->hasWarehouseOperations($normalized['details']);

        /** @var Shipping $shipping */
        $shipping = self::withoutObserverBroadcast(
            ['Shipping', 'DetailShipping', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($useTransaction, $header, $totals, $normalized): Shipping {
                return $this->runInOptionalTransaction($useTransaction, function () use ($header, $totals, $normalized): Shipping {
                    $shipping = Shipping::create([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'total_weight' => $totals['total_weight'],
                        'shipping_category_id' => $header['shipping_category_id'],
                        'shipping_tracking_number' => $header['shipping_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'description' => $header['description'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'direction' => $header['direction'],
                        'client_id' => $header['client_id'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ]);

                    $shipping->forceFill([
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    if (!empty($normalized['truck_ids'])) {
                        $shipping->trucks()->sync($normalized['truck_ids']);
                    }

                    $shipping->load(['client', 'origin', 'fishery']);

                    foreach ($normalized['details'] as $detail) {
                        $detailAttributes = $detail;
                        unset($detailAttributes['selected_balance_id']);
                        $ds = $shipping->detailShippings()->create($detailAttributes);
                        $this->processWarehouseOperation($ds, $shipping, $detail);
                    }

                    $shipping->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    return $shipping;
                });
            }
        );

        $shipping->refresh();
        $this->loadShippingRelations($shipping);
        $afterData = $shipping->toArray();
        $version = $this->computeShippingVersion($shipping);

        if (!$skipBroadcast) {
            $shippingId = (int) $shipping->id;
            TransactionAfterCommit::run(null, function () use ($actor, $shippingId, $afterData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Shipping', 'created', $shippingId, $afterData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $shippingId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Shipping', 'created', (int) $shipping->id, [], $afterData);
        }

        return [
            'shipping' => $shipping,
            'before' => null,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Update an un-invoiced draft Shipping, reversing old primary + secondary packaging warehouse ops
     * and re-applying new lines atomically. Keeps `allow_invoice = false`.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ShippingConflictException
     */
    public function updateDraftShipping(Shipping $shipping, array $payload, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);

        if (array_key_exists('allow_invoice', $payload) || array_key_exists('invoice_id', $payload)) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['allow_invoice and invoice_id cannot be modified via update_draft_shipping; use submit_draft_shipping instead.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeShipping($payload, (int) $shipping->id, $allowClientTvaOverride);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearOpen($header['date']);

        $txResult = self::withoutObserverBroadcast(
            ['Shipping', 'DetailShipping', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($shipping, $expectedVersion, $useTransaction, $header, $totals, $normalized): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($shipping, $expectedVersion, $header, $totals, $normalized): array {
                    /** @var Shipping $locked */
                    $locked = Shipping::withTrashed()->where('id', $shipping->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeShippingVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ShippingConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertShippingMutable($locked);

                    if ($locked->date) {
                        $this->assertFiscalYearOpen($locked->date->toDateString());
                    }

                    $conflicts = $this->findDuplicateTrackingConflicts($header, (int) $locked->id);
                    if (!empty($conflicts)) {
                        $first = $conflicts[0];
                        throw ValidationException::withMessages([
                            $first['field'] => [
                                "Duplicate tracking number '{$first['tracking_number']}' conflicts with shipping #{$first['shipping_id']}.",
                            ],
                        ]);
                    }

                    $clientDelta = (float) $totals['total_price'];
                    if (!empty($header['client_id'])) {
                        $client = Client::query()->whereNull('deleted_at')->find((int) $header['client_id']);
                        if ($client && $client->enable_plafond && $client->block_on_plafond) {
                            $clientDelta = $this->computeClientPlafondDelta($locked, $client, $header['date'], (float) $totals['total_price']);
                        }
                    }

                    $this->assertClientPlafond(
                        $header['client_id'] ?? null,
                        $header['date'],
                        $clientDelta
                    );

                    $this->loadShippingRelations($locked);
                    $oldData = $locked->toArray();
                    $hadWarehouseOps = $this->shippingHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked);
                    $locked->detailShippings()->delete();

                    // Re-verify stock_out availability after reversing old operations under transaction lock
                    $this->assertStockOutAvailabilityAfterReversal($normalized['details']);

                    $locked->update([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'total_weight' => $totals['total_weight'],
                        'shipping_category_id' => $header['shipping_category_id'],
                        'shipping_tracking_number' => $header['shipping_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'description' => $header['description'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'direction' => $header['direction'],
                        'client_id' => $header['client_id'],
                        'allow_invoice' => false,
                    ]);

                    $locked->forceFill([
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    $locked->trucks()->sync($normalized['truck_ids']);
                    $locked->load(['client', 'origin', 'fishery']);

                    foreach ($normalized['details'] as $detail) {
                        $detailAttributes = $detail;
                        unset($detailAttributes['selected_balance_id']);
                        $ds = $locked->detailShippings()->create($detailAttributes);
                        $this->processWarehouseOperation($ds, $locked, $detail);
                    }

                    $locked->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    return [
                        'shipping' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $hadWarehouseOps || $this->hasWarehouseOperations($normalized['details']),
                    ];
                });
            }
        );

        /** @var Shipping $updated */
        $updated = $txResult['shipping'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        $updated->refresh();
        $this->loadShippingRelations($updated);
        $afterData = $updated->toArray();
        $version = $this->computeShippingVersion($updated);

        if (!$skipBroadcast) {
            $shippingId = (int) $updated->id;
            TransactionAfterCommit::run(null, function () use ($actor, $shippingId, $afterData, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Shipping', 'updated', $shippingId, $afterData, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $shippingId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Shipping', 'updated', (int) $updated->id, $oldData, $afterData);
        }

        return [
            'shipping' => $updated,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Submit a draft Shipping (`allow_invoice = false -> true`) so it becomes eligible for
     * future manual ClientInvoice grouping. ZERO ClientInvoices or payments are created.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ShippingConflictException
     */
    public function submitDraftShipping(Shipping $shipping, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        $txResult = self::withoutObserverBroadcast(['Shipping'], function () use ($shipping, $expectedVersion, $useTransaction): array {
            return $this->runInOptionalTransaction($useTransaction, function () use ($shipping, $expectedVersion): array {
                /** @var Shipping $locked */
                $locked = Shipping::withTrashed()->where('id', $shipping->id)->lockForUpdate()->firstOrFail();

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computeShippingVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new ShippingConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $this->assertShippingMutable($locked);

                if ((bool) $locked->allow_invoice) {
                    throw ValidationException::withMessages([
                        'shipping_id' => ["Shipping #{$locked->id} is already submitted for invoicing."],
                    ]);
                }

                $activeDetails = $locked->detailShippings()->whereNull('deleted_at')->get();
                if ($activeDetails->isEmpty()) {
                    throw ValidationException::withMessages([
                        'shipping_id' => ["Shipping #{$locked->id} has no active detail lines and cannot be submitted."],
                    ]);
                }

                $dateStr = $locked->date ? $locked->date->toDateString() : now()->toDateString();
                $this->assertFiscalYearOpen($dateStr);

                $this->loadShippingRelations($locked);
                $oldData = $locked->toArray();
                $previousTotalPrice = (float) ($locked->total_price ?? 0);

                $sumWeight = round((float) $activeDetails->sum('weight'), 2);
                $sumPrice = round((float) $activeDetails->sum(function (DetailShipping $ds): float {
                    $w = (float) ($ds->weight ?? 0);
                    $up = (float) ($ds->unit_price ?? 0);
                    $nbr = (float) ($ds->nbr_box ?? 0);
                    if ($w > 0 && $up > 0) {
                        return round($w * $up, 2);
                    }
                    if ($nbr > 0 && $up > 0 && $w <= 0) {
                        return round($nbr * $up, 2);
                    }
                    return 0.0;
                }), 2);

                $tax = $this->taxService->calculateTaxForAmount(
                    $sumPrice,
                    'shipping',
                    $locked->direction ?: 'local',
                    $locked->tva_rate !== null ? (float) $locked->tva_rate : null
                );

                $delta = max(0.0, round($sumPrice - $previousTotalPrice, 2));
                $this->assertClientPlafond(
                    $locked->client_id !== null ? (int) $locked->client_id : null,
                    $dateStr,
                    $delta
                );

                $locked->forceFill([
                    'total_weight' => $sumWeight,
                    'total_price' => $sumPrice,
                    'tva_rate' => round((float) $tax['tva_rate'], 2),
                    'tva_amount' => round((float) $tax['tva_amount'], 2),
                    'total_ttc' => round((float) $tax['total_ttc'], 2),
                    'allow_invoice' => true,
                ])->save();

                return [
                    'shipping' => $locked,
                    'old_data' => $oldData,
                ];
            });
        });

        /** @var Shipping $submitted */
        $submitted = $txResult['shipping'];
        $oldData = $txResult['old_data'];

        $submitted->refresh();
        $this->loadShippingRelations($submitted);
        $afterData = $submitted->toArray();
        $version = $this->computeShippingVersion($submitted);

        if (!$skipBroadcast) {
            $shippingId = (int) $submitted->id;
            TransactionAfterCommit::run(null, function () use ($actor, $shippingId, $afterData, $oldData): void {
                $this->broadcastChangeAsActor($actor, 'Shipping', 'updated', $shippingId, $afterData, $oldData);
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Shipping', 'updated', (int) $submitted->id, $oldData, $afterData);
        }

        return [
            'shipping' => $submitted,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
        ];
    }

    /**
     * Cancel (soft-delete) an un-invoiced Shipping, reversing BOTH primary
     * and secondary packaging warehouse operations atomically. NEVER uses forceDelete().
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ShippingConflictException
     */
    public function cancelDraftShipping(Shipping $shipping, User $actor, ?string $reason = null, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        $txResult = self::withoutObserverBroadcast(
            ['Shipping', 'DetailShipping', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($shipping, $expectedVersion, $useTransaction, $cleanReason): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($shipping, $expectedVersion, $cleanReason): array {
                    /** @var Shipping $locked */
                    $locked = Shipping::withTrashed()->where('id', $shipping->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeShippingVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ShippingConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertShippingMutable($locked);

                    if ($locked->date) {
                        $this->assertFiscalYearOpen($locked->date->toDateString());
                    }

                    $this->loadShippingRelations($locked);
                    $oldData = $locked->toArray();
                    if ($cleanReason !== null) {
                        $oldData['cancellation_reason'] = $cleanReason;
                    }

                    $warehouseTouched = $this->shippingHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked);
                    $locked->delete();

                    return [
                        'shipping' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var Shipping $cancelled */
        $cancelled = $txResult['shipping'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!$skipBroadcast) {
            $shippingId = (int) $cancelled->id;
            TransactionAfterCommit::run(null, function () use ($actor, $shippingId, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Shipping', 'deleted', $shippingId, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $shippingId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog(
                $actor,
                'Shipping',
                'deleted',
                (int) $cancelled->id,
                $oldData,
                $cleanReason !== null ? ['cancellation_reason' => $cleanReason] : []
            );
        }

        return [
            'shipping' => $cancelled,
            'before' => $oldData,
            'after' => null,
            'deleted' => true,
            'reason' => $cleanReason,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Atomically create multiple draft Shippings inside ONE DB::transaction (D14 all-or-nothing).
     * Pre-validates all items, intra-batch & DB tracking duplicates, combined `max_bulk_total_mad`,
     * cumulative client plafond, and cumulative `stock_out` warehouse/balance depletion before writing
     * any record. Dispatches D13 consolidated summary.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createBulkDraftShippings(array $items, User $actor, string $duplicatePolicy = 'reject', array $options = []): array
    {
        $policy = strtolower(trim($duplicatePolicy));
        if (!in_array($policy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = $this->shippingGuardrails();
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft shipping creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft shipping creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);

        $preparedItems = [];
        $skippedDuplicates = [];
        $seenBatchKeys = [];
        $combinedTotalPrice = 0.0;
        $combinedTotalTva = 0.0;
        $combinedTotalTtc = 0.0;
        $combinedTotalWeight = 0.0;
        $warnings = [];
        $clientAccumulated = [];
        $balanceStockOutAccumulated = [];
        $warehouseStockOutAccumulated = [];

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk shipping item must be an object.'],
                ]);
            }

            if (array_key_exists('allow_invoice', $rawItem) || array_key_exists('invoice_id', $rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice or invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->normalizeAndComputeShipping($rawItem, null, $allowClientTvaOverride);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];

            try {
                $this->assertFiscalYearOpen($header['date']);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $catId = (int) $header['shipping_category_id'];
            $shippingNums = $this->normalizeTrackingList($header['shipping_tracking_number'] ?? null);
            $onpNums = $this->normalizeTrackingList($header['tracking_onp_numbers'] ?? null);

            $intraConflict = $this->detectIntraBatchConflict($catId, $shippingNums, $onpNums, $seenBatchKeys);
            if ($intraConflict !== null) {
                if ($policy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $intraConflict['field'],
                        'tracking_number' => $intraConflict['tracking_number'],
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$intraConflict['field']}" => [
                        "Duplicate tracking number '{$intraConflict['tracking_number']}' within bulk payload.",
                    ],
                ]);
            }

            $dbConflicts = $this->findDuplicateTrackingConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($policy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'],
                        'reason' => 'database_duplicate',
                        'existing_shipping_id' => $first['shipping_id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing shipping #{$first['shipping_id']}.",
                    ],
                ]);
            }

            // Cumulative stock_out depletion across batch items (both balance-level and warehouse-level)
            foreach ($normalized['stock_out_requests'] as $req) {
                if (!empty($req['selected_balance_id'])) {
                    $balKey = (string) $req['selected_balance_id'];
                    $priorBalWeight = $balanceStockOutAccumulated[$balKey] ?? 0.0;
                    $projectedBalWeight = round($priorBalWeight + (float) $req['weight'], 2);

                    if ($projectedBalWeight > (float) $req['available_before'] + 0.009) {
                        $remaining = max(0.0, round((float) $req['available_before'] - $priorBalWeight, 2));
                        throw ValidationException::withMessages([
                            "items.{$idx}.details.{$req['line_index']}.weight" => [
                                sprintf(
                                    'Cumulative bulk stock_out exceeds available stock in balance #%d: requested %.2f kg, remaining %.2f kg.',
                                    $req['selected_balance_id'],
                                    $req['weight'],
                                    $remaining
                                ),
                            ],
                        ]);
                    }
                    $balanceStockOutAccumulated[$balKey] = $projectedBalWeight;
                }

                $whKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}";
                $priorWhWeight = $warehouseStockOutAccumulated[$whKey] ?? 0.0;
                $projectedWhWeight = round($priorWhWeight + (float) $req['weight'], 2);

                if ($projectedWhWeight > (float) $req['warehouse_available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['warehouse_available_before'] - $priorWhWeight, 2));
                    throw ValidationException::withMessages([
                        "items.{$idx}.details.{$req['line_index']}.weight" => [
                            sprintf(
                                'Cumulative bulk stock_out exceeds available stock in warehouse #%d for %s #%d: requested %.2f kg, remaining %.2f kg.',
                                $req['warehouse_id'],
                                $req['stockable_type'],
                                $req['stockable_id'],
                                $req['weight'],
                                $remaining
                            ),
                        ],
                    ]);
                }

                $warehouseStockOutAccumulated[$whKey] = $projectedWhWeight;
            }

            // Cumulative client plafond
            if (!empty($header['client_id'])) {
                $cliId = (int) $header['client_id'];
                $client = Client::query()->whereNull('deleted_at')->find($cliId);
                if ($client && $client->enable_plafond && $client->block_on_plafond) {
                    $mode = $client->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$cliId}:{$dateObj->year}"
                        : "{$cliId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $clientAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkClientPlafond($client, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.client_id" => [
                                $plafondCheck['message'] ?: "Cumulative client plafond exceeded for client #{$cliId}.",
                            ],
                        ]);
                    }
                    $clientAccumulated[$periodKey] = $projectedDelta;
                }
            }

            foreach ($shippingNums as $num) {
                $seenBatchKeys["{$catId}:shipping:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            $combinedTotalPrice = round($combinedTotalPrice + (float) $totals['total_price'], 2);
            $combinedTotalTva = round($combinedTotalTva + (float) $totals['tva_amount'], 2);
            $combinedTotalTtc = round($combinedTotalTtc + (float) $totals['total_ttc'], 2);
            $combinedTotalWeight = round($combinedTotalWeight + (float) $totals['total_weight'], 2);

            foreach ($normalized['warnings'] as $w) {
                $warnings[] = 'Item #' . ($idx + 1) . ': ' . $w;
            }

            $preparedItems[] = [
                'index' => $idx,
                'raw' => $rawItem,
                'normalized' => $normalized,
            ];
        }

        if (empty($preparedItems)) {
            throw ValidationException::withMessages([
                'items' => ['All bulk shipping items matched existing tracking numbers and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedTotalTtc > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total TTC ({$combinedTotalTtc} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $txResult = self::withoutObserverBroadcast(
            ['Shipping', 'DetailShipping', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($preparedItems, $actor, $allowClientTvaOverride): array {
                return DB::transaction(function () use ($preparedItems, $actor, $allowClientTvaOverride): array {
                    $createdShippings = [];
                    $auditRecords = [];
                    $warehouseTouched = false;

                    foreach ($preparedItems as $entry) {
                        $rawItem = $entry['raw'];

                        $result = $this->createDraftShipping($rawItem, $actor, [
                            'use_transaction' => false,
                            'skip_broadcast' => true,
                            'skip_audit_log' => true,
                            'allow_client_tva_override' => $allowClientTvaOverride,
                        ]);

                        /** @var Shipping $created */
                        $created = $result['shipping'];
                        $createdShippings[] = $created;
                        if (!empty($result['warehouse_touched'])) {
                            $warehouseTouched = true;
                        }

                        $auditRecords[] = [
                            'model' => 'Shipping',
                            'action' => 'created',
                            'record_id' => (int) $created->id,
                            'old_data' => [],
                            'new_data' => $result['after'],
                        ];
                    }

                    return [
                        'shippings' => $createdShippings,
                        'audit_records' => $auditRecords,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var array<int, Shipping> $createdShippings */
        $createdShippings = $txResult['shippings'];
        $auditRecords = $txResult['audit_records'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!empty($skippedDuplicates)) {
            $warnings[] = count($skippedDuplicates) . ' duplicate shipping(s) skipped under duplicate_policy=skip.';
        }

        $createdIds = array_map(static fn (Shipping $s): int => (int) $s->id, $createdShippings);

        if (!$skipBroadcast) {
            $summaryData = [
                'updated_ids' => $createdIds,
                'updated_count' => count($createdShippings),
                'created_count' => count($createdShippings),
                'skipped_count' => count($skippedDuplicates),
                'total_weight' => $combinedTotalWeight,
                'total_price' => $combinedTotalPrice,
                'tva_amount' => $combinedTotalTva,
                'total_ttc' => $combinedTotalTtc,
                'currency' => $guardrails['currency'] ?? 'MAD',
                'warehouse_touched' => $warehouseTouched,
            ];

            TransactionAfterCommit::run(null, function () use ($actor, $summaryData, $auditRecords, $warehouseTouched): void {
                $this->dispatchBulkConsolidatedSummary($actor, 'Shipping', 'created', $summaryData, $auditRecords);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', 0, [
                        'is_bulk_summary' => true,
                        'warehouse_touched' => true,
                    ]);
                }
            });
        } elseif (!$skipAuditLog) {
            foreach ($auditRecords as $record) {
                $this->recordDirectAuditLog(
                    $actor,
                    'Shipping',
                    'created',
                    (int) $record['record_id'],
                    [],
                    $record['new_data']
                );
            }
        }

        return [
            'shippings' => $createdShippings,
            'created_ids' => $createdIds,
            'created_count' => count($createdShippings),
            'skipped_count' => count($skippedDuplicates),
            'skipped_duplicates' => $skippedDuplicates,
            'totals' => [
                'total_weight' => $combinedTotalWeight,
                'total_price' => $combinedTotalPrice,
                'tva_amount' => $combinedTotalTva,
                'total_ttc' => $combinedTotalTtc,
            ],
            'warnings' => $warnings,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Exact parity with ShippingController::processWarehouseOperation().
     *
     * @param array<string, mixed> $detailData
     */
    private function processWarehouseOperation(DetailShipping $ds, Shipping $shipping, array $detailData = []): void
    {
        $ds->loadMissing(['warehouse']);
        if ($ds->warehouse_id) {
            $assignedWh = $ds->warehouse ?: Warehouse::withTrashed()->find($ds->warehouse_id);
            if (!$assignedWh || $assignedWh->isSparePartsStock()) {
                return;
            }
        }
        $shipping->loadMissing(['client', 'origin']);

        $weight = (float) ($ds->weight ?? 0);
        $totalPrice = (float) ($ds->total_price ?? 0);
        $packages = (float) ($ds->nbr_box ?? 0);
        $clientName = $shipping->client?->name ?? '';

        if ($ds->warehouse_id && $ds->warehouse_operation && $ds->stockable_type && $ds->stockable_id) {
            if ($ds->warehouse_operation === 'stock_in') {
                WarehouseBalance::create([
                    'warehouse_id' => $ds->warehouse_id,
                    'stockable_type' => $ds->stockable_type,
                    'stockable_id' => $ds->stockable_id,
                    'reception_tracking_number' => null,
                    'warehouse_operation' => 'stock_in',
                    'date' => $shipping->date,
                    'total_weight' => $weight,
                    'remaining_weight' => $weight,
                    'total_price' => $totalPrice,
                    'unit_price' => $ds->unit_price ?? 0,
                    'package_count' => $packages,
                    'package_type_id' => $ds->package_type_id ?? (str_contains((string) $ds->stockable_type, 'PackageType') ? $ds->stockable_id : null),
                    'client_name' => $clientName ?: null,
                    'origin_name' => $shipping->origin?->name,
                    'source_type' => 'DetailShipping',
                    'source_id' => $ds->id,
                    'is_finished' => false,
                ]);
            } else {
                // stock_out: exact selected_balance_id lot traceability or FIFO across earliest open balances
                $selBalId = $detailData['selected_balance_id'] ?? null;
                if ($selBalId) {
                    $balance = WarehouseBalance::query()
                        ->where('id', (int) $selBalId)
                        ->whereHas('warehouse', fn ($w) => $w->merchandise())
                        ->first();

                    if ($balance) {
                        WarehouseBalanceOperation::create([
                            'warehouse_balance_id' => $balance->id,
                            'date' => $shipping->date,
                            'weight' => $weight,
                            'unit_price' => $ds->unit_price ?? 0,
                            'total_price' => $totalPrice,
                            'package_count' => $packages,
                            'source_type' => 'DetailShipping',
                            'source_id' => $ds->id,
                            'client_name' => $clientName ?: null,
                        ]);
                        $balance->recalculateRemaining();
                    }
                } else {
                    $typeVariants = $this->morphTypeVariants((string) $ds->stockable_type);
                    $balances = WarehouseBalance::query()
                        ->where('warehouse_id', $ds->warehouse_id)
                        ->whereIn('stockable_type', $typeVariants)
                        ->where('stockable_id', $ds->stockable_id)
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false)
                        ->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    $remainingOutWeight = $weight;
                    $remainingOutPkgs = $packages;
                    foreach ($balances as $balance) {
                        if ($remainingOutWeight <= 0 && $remainingOutPkgs <= 0) {
                            break;
                        }
                        $availWeight = max(0.0, (float) $balance->remaining_weight);
                        if ($remainingOutWeight > 0 && $availWeight <= 0) {
                            continue;
                        }

                        $deductWeight = $remainingOutWeight > 0 ? min($remainingOutWeight, $availWeight) : 0.0;
                        $deductPkgs = 0.0;
                        if ($remainingOutPkgs > 0) {
                            $deductPkgs = ($remainingOutWeight > 0 && $deductWeight < $remainingOutWeight)
                                ? round($remainingOutPkgs * ($deductWeight / $remainingOutWeight), 2)
                                : $remainingOutPkgs;
                        }
                        $unitPrice = (float) ($ds->unit_price ?? $balance->unit_price ?? 0);
                        $splitTotal = $remainingOutWeight > 0
                            ? round($unitPrice * $deductWeight, 2)
                            : $totalPrice;

                        WarehouseBalanceOperation::create([
                            'warehouse_balance_id' => $balance->id,
                            'date' => $shipping->date,
                            'weight' => $deductWeight,
                            'unit_price' => $unitPrice,
                            'total_price' => $splitTotal,
                            'package_count' => $deductPkgs,
                            'source_type' => 'DetailShipping',
                            'source_id' => $ds->id,
                            'client_name' => $clientName ?: null,
                        ]);
                        $balance->recalculateRemaining();

                        $remainingOutWeight = round($remainingOutWeight - $deductWeight, 2);
                        $remainingOutPkgs = round($remainingOutPkgs - $deductPkgs, 2);
                    }
                }
            }
        }

        // Secondary Packaging / Linked Package Component Stock-out from Emballage Warehouse
        $targetWarehouseId = null;
        if ($ds->warehouse_id && $ds->warehouse && $ds->warehouse->allow_production_effect && !$ds->warehouse->isSparePartsStock()) {
            $targetWarehouseId = $ds->warehouse_id;
        } else {
            $effWarehouse = Warehouse::merchandise()->where('allow_production_effect', true)->first();
            if ($effWarehouse) {
                $targetWarehouseId = $effWarehouse->id;
            }
        }

        if ($targetWarehouseId) {
            $packageTypeId = $ds->package_type_id;
            $nbrBox = (float) ($ds->nbr_box ?? 0);
            if ($packageTypeId && $nbrBox > 0) {
                $packagesToDeduct = [];

                // a) Linked Package Components (e.g. Carton linked to Package 24)
                $parentLinks = PackageTypeComponent::where('target_package_type_id', $packageTypeId)->get();

                if ($parentLinks->count() > 0) {
                    foreach ($parentLinks as $link) {
                        $packagesToDeduct[] = [
                            'package_type_id' => $link->package_type_id,
                            'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                        ];
                    }
                } else {
                    $packagesToDeduct[] = [
                        'package_type_id' => $packageTypeId,
                        'count' => $nbrBox,
                    ];
                }

                // b) Secondary Packaging Config Components (e.g. caisses, cellophane, plastique, etc.)
                $secConfig = PackageSecondaryConfig::getConfigForPackageAndDate($packageTypeId, $shipping->date);
                if ($secConfig) {
                    foreach ($secConfig->resolved_components as $comp) {
                        $cQte = (float) ($comp['qte'] ?? 0);
                        if ($cQte > 0 && !empty($comp['name'])) {
                            $cName = trim($comp['name']);
                            $matchedPkg = PackageType::where('name_fr', 'LIKE', $cName)
                                ->orWhere('name_en', 'LIKE', $cName)
                                ->orWhere('name_es', 'LIKE', $cName)
                                ->first();
                            if ($matchedPkg && $matchedPkg->id !== $packageTypeId) {
                                $packagesToDeduct[] = [
                                    'package_type_id' => $matchedPkg->id,
                                    'count' => $nbrBox * $cQte,
                                ];
                            }
                        }
                    }
                }

                foreach ($packagesToDeduct as $pkgItem) {
                    $pTypeId = $pkgItem['package_type_id'];
                    $remainingToDeduct = $pkgItem['count'];

                    $packageBalances = WarehouseBalance::where('warehouse_id', $targetWarehouseId)
                        ->whereHas('warehouse', fn ($w) => $w->merchandise())
                        ->where(function ($q) use ($pTypeId) {
                            $q->where(function ($q2) use ($pTypeId) {
                                $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                    ->where('stockable_id', $pTypeId);
                            })->orWhere('package_type_id', $pTypeId);
                        })
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false)
                        ->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    foreach ($packageBalances as $packageBalance) {
                        if ($remainingToDeduct <= 0) {
                            break;
                        }
                        $alreadyOut = (float) $packageBalance->operations()->sum('package_count');
                        $avail = max(0, (float) ($packageBalance->package_count ?? 0) - $alreadyOut);
                        if ($avail <= 0) {
                            continue;
                        }

                        $deductCount = min($remainingToDeduct, $avail);
                        WarehouseBalanceOperation::create([
                            'warehouse_balance_id' => $packageBalance->id,
                            'date' => $shipping->date,
                            'weight' => 0,
                            'unit_price' => $packageBalance->unit_price ?? 0,
                            'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                            'package_count' => $deductCount,
                            'source_type' => 'DetailShipping',
                            'source_id' => $ds->id,
                            'client_name' => $clientName ?: null,
                        ]);
                        $packageBalance->recalculateRemaining();
                        $remainingToDeduct -= $deductCount;
                    }
                }
            }
        }
    }

    /**
     * Reverse both primary and secondary packaging warehouse operations for a Shipping.
     * Exact parity with ShippingController::reverseWarehouseOperations().
     */
    private function reverseWarehouseOperations(Shipping $shipping): void
    {
        $details = $shipping->detailShippings()->whereNull('deleted_at')->get();
        foreach ($details as $ds) {
            WarehouseBalance::where('source_type', 'DetailShipping')
                ->where('source_id', $ds->id)
                ->delete();

            $ops = WarehouseBalanceOperation::where('source_type', 'DetailShipping')
                ->where('source_id', $ds->id)
                ->get();
            foreach ($ops as $op) {
                $balance = $op->warehouseBalance;
                $op->delete();
                if ($balance) {
                    $balance->recalculateRemaining();
                }
            }
        }
    }

    /**
     * Broadcast a single model change + persist notification + audit log using an explicit actor.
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
        } catch (Throwable $e) {
            Log::warning('[ShippingsDomainService] broadcastChangeAsActor failed: ' . $e->getMessage());
        }
    }

    /**
     * Consolidated bulk summary dispatch: writes per-record AuditLogs + ONE consolidated broadcast/notification.
     *
     * @param array<string, mixed> $summaryData
     * @param array<int, array<string, mixed>> $auditRecords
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
            $oldData = (array) ($record['old_data'] ?? $record['before'] ?? []);
            $newData = (array) ($record['new_data'] ?? $record['after'] ?? []);
            $this->createAuditLog($itemModel, $itemAction, $itemRecordId, $actorName, $actorId, $oldData, $newData);
        }

        $warehouseTouched = !empty($summaryData['warehouse_touched']);
        WarehouseCacheService::bumpIfRelevant($modelName);
        if ($warehouseTouched) {
            WarehouseCacheService::bumpIfRelevant('WarehouseBalance');
        }

        try {
            $this->invalidateBootstrapCache();

            $permissionMap = Notification::permissionMap();
            $permissionKey = $permissionMap[$modelName] ?? 'shippings.view';
            if ($permissionKey === '') {
                $permissionKey = 'shippings.view';
            }

            $summaryPayload = array_merge($summaryData, [
                'is_bulk_summary' => true,
                'warehouse_touched' => $warehouseTouched,
            ]);

            $users = User::query()
                ->where('is_active', true)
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
                } catch (Throwable $pe) {
                    Log::warning('[ShippingsDomainService] Bulk WebPush dispatch failed: ' . $pe->getMessage());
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
        } catch (Throwable $e) {
            Log::warning('[ShippingsDomainService] dispatchBulkConsolidatedSummary failed: ' . $e->getMessage());
        }
    }

    public function loadShippingRelations(Shipping $shipping): Shipping
    {
        $shipping->load(FishProcessTypeFilterHelper::withStockableMorph(
            self::SHIPPING_RELATIONS,
            'detailShippings.stockable'
        ));

        return $shipping;
    }

    /**
     * Compute available remaining weight in a target merchandise warehouse for `stock_out` lines.
     */
    public function getAvailableStockOutWeight(
        int $warehouseId,
        string $stockableType,
        int $stockableId,
        ?int $ignoreShippingId = null
    ): float {
        $typeVariants = $this->morphTypeVariants($stockableType);

        $balances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $stockableId)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->get(['id', 'remaining_weight']);

        $available = (float) $balances->sum(static fn (WarehouseBalance $b): float => max(0.0, (float) $b->remaining_weight));

        if ($ignoreShippingId !== null) {
            $detailIds = DetailShipping::query()
                ->where('shipping_id', $ignoreShippingId)
                ->whereNull('deleted_at')
                ->pluck('id');

            if ($detailIds->isNotEmpty()) {
                $creditedWeight = (float) WarehouseBalanceOperation::query()
                    ->whereNull('deleted_at')
                    ->where('source_type', 'DetailShipping')
                    ->whereIn('source_id', $detailIds)
                    ->whereHas('warehouseBalance', function ($q) use ($warehouseId, $typeVariants, $stockableId): void {
                        $q->whereNull('deleted_at')
                            ->where('warehouse_id', $warehouseId)
                            ->whereIn('stockable_type', $typeVariants)
                            ->where('stockable_id', $stockableId)
                            ->where('warehouse_operation', 'stock_in');
                    })
                    ->sum('weight');

                $available += $creditedWeight;
            }
        }

        return round(max(0.0, $available), 2);
    }

    /**
     * Compute available remaining package count in a target merchandise warehouse for PackageType `stock_out`.
     */
    public function getAvailableStockOutPackages(
        int $warehouseId,
        int $packageTypeId,
        ?int $ignoreShippingId = null
    ): float {
        $typeVariants = $this->morphTypeVariants('PackageType');

        $balances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $packageTypeId)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->get(['id', 'package_count']);

        $available = 0.0;
        foreach ($balances as $balance) {
            $outPkgs = (float) $balance->operations()->whereNull('deleted_at')->sum('package_count');
            $available += max(0.0, (float) ($balance->package_count ?? 0) - $outPkgs);
        }

        if ($ignoreShippingId !== null) {
            $detailIds = DetailShipping::query()
                ->where('shipping_id', $ignoreShippingId)
                ->whereNull('deleted_at')
                ->pluck('id');

            if ($detailIds->isNotEmpty()) {
                $creditedPkgs = (float) WarehouseBalanceOperation::query()
                    ->whereNull('deleted_at')
                    ->where('source_type', 'DetailShipping')
                    ->whereIn('source_id', $detailIds)
                    ->whereHas('warehouseBalance', function ($q) use ($warehouseId, $typeVariants, $packageTypeId): void {
                        $q->whereNull('deleted_at')
                            ->where('warehouse_id', $warehouseId)
                            ->whereIn('stockable_type', $typeVariants)
                            ->where('stockable_id', $packageTypeId)
                            ->where('warehouse_operation', 'stock_in');
                    })
                    ->sum('package_count');

                $available += $creditedPkgs;
            }
        }

        return round(max(0.0, $available), 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function shippingGuardrails(): array
    {
        return (array) config('ai_mutations.shippings', [
            'currency' => 'MAD',
            'max_single_shipping_mad' => 5000000,
            'max_bulk_total_mad' => 25000000,
            'max_line_items' => 50,
            'max_unit_price_mad' => 100000,
            'max_weight_kg' => 500000,
            'max_boxes' => 50000,
            'max_bulk_items' => 0,
        ]);
    }

    private function runInOptionalTransaction(bool $useTransaction, callable $fn): mixed
    {
        return $useTransaction ? DB::transaction($fn) : $fn();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function validateHeaderForeignKeys(array $data): void
    {
        if (!ShippingCategory::query()->whereNull('deleted_at')->whereKey((int) $data['shipping_category_id'])->exists()) {
            throw ValidationException::withMessages([
                'shipping_category_id' => ['The selected shipping_category_id does not exist.'],
            ]);
        }

        if (!empty($data['client_id']) && !Client::query()->whereNull('deleted_at')->whereKey((int) $data['client_id'])->exists()) {
            throw ValidationException::withMessages([
                'client_id' => ['The selected client_id does not exist.'],
            ]);
        }

        if (!empty($data['fishery_id']) && !Fishery::query()->whereNull('deleted_at')->whereKey((int) $data['fishery_id'])->exists()) {
            throw ValidationException::withMessages([
                'fishery_id' => ['The selected fishery_id does not exist.'],
            ]);
        }

        if (!empty($data['ship_id']) && !Ship::query()->whereNull('deleted_at')->whereKey((int) $data['ship_id'])->exists()) {
            throw ValidationException::withMessages([
                'ship_id' => ['The selected ship_id does not exist.'],
            ]);
        }

        if (!empty($data['origin_id']) && !Origin::query()->whereNull('deleted_at')->whereKey((int) $data['origin_id'])->exists()) {
            throw ValidationException::withMessages([
                'origin_id' => ['The selected origin_id does not exist.'],
            ]);
        }

        if (!empty($data['truck_ids']) && is_array($data['truck_ids'])) {
            $truckIds = array_values(array_unique(array_map('intval', $data['truck_ids'])));
            $existingCount = Truck::query()->whereNull('deleted_at')->whereIn('id', $truckIds)->count();
            if ($existingCount !== count($truckIds)) {
                throw ValidationException::withMessages([
                    'truck_ids' => ['One or more selected truck_ids do not exist.'],
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function validateDetailForeignKeys(array $detail, string $prefix): void
    {
        if (!DetailShippingCategory::query()->whereNull('deleted_at')->whereKey((int) $detail['detail_shipping_category_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.detail_shipping_category_id" => ['The selected detail_shipping_category_id does not exist.'],
            ]);
        }

        if (!empty($detail['package_type_id']) && !PackageType::query()->whereNull('deleted_at')->whereKey((int) $detail['package_type_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.package_type_id" => ['The selected package_type_id does not exist.'],
            ]);
        }

        if (!empty($detail['warehouse_id']) && !Warehouse::query()->whereNull('deleted_at')->whereKey((int) $detail['warehouse_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.warehouse_id" => ['The selected warehouse_id does not exist.'],
            ]);
        }

        if (!empty($detail['truck_id']) && !Truck::query()->whereNull('deleted_at')->whereKey((int) $detail['truck_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.truck_id" => ['The selected truck_id does not exist.'],
            ]);
        }
    }

    private function normalizeMorphType(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strtolower($trimmed) === 'text') {
            return null;
        }

        $clean = ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $trimmed), '\\/');

        return match (strtolower($clean)) {
            'fishtype', 'fish_type', 'fish' => 'FishType',
            'guanotype', 'guano_type', 'guano' => 'GuanoType',
            'packagetype', 'package_type', 'package' => 'PackageType',
            default => throw ValidationException::withMessages([
                'stockable_type' => ["Unsupported stockable_type: {$raw}"],
            ]),
        };
    }

    private function normalizeMorphShort(?string $type): string
    {
        $raw = (string) ($type ?? '');
        if (str_contains($raw, 'FishType')) {
            return 'FishType';
        }
        if (str_contains($raw, 'GuanoType')) {
            return 'GuanoType';
        }
        if (str_contains($raw, 'PackageType')) {
            return 'PackageType';
        }

        return ltrim(str_replace(['App\\Models\\', 'App/Models/'], '', $raw), '\\/');
    }

    /**
     * @return array<int, string>
     */
    private function morphTypeVariants(string $type): array
    {
        $short = $this->normalizeMorphShort($type);
        if ($short === '') {
            return [$type];
        }

        return array_values(array_unique([$type, $short, 'App\\Models\\' . $short]));
    }

    private function resolveStockableOrFail(string $morphType, int $id, string $prefix): FishType|GuanoType|PackageType
    {
        $model = match ($morphType) {
            'FishType' => FishType::query()->whereNull('deleted_at')->find($id),
            'GuanoType' => GuanoType::query()->whereNull('deleted_at')->find($id),
            'PackageType' => PackageType::query()->whereNull('deleted_at')->find($id),
            default => null,
        };

        if (!$model) {
            throw ValidationException::withMessages([
                "{$prefix}.stockable_id" => ["Selected {$morphType} (#{$id}) does not exist."],
            ]);
        }

        return $model;
    }

    /**
     * @return array<int, string>
     */
    private function normalizeTrackingList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_string($item) && !is_numeric($item)) {
                continue;
            }
            $clean = trim((string) $item);
            if ($clean !== '') {
                $out[] = $clean;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param array<int, string> $shippingNums
     * @param array<int, string> $onpNums
     * @param array<string, bool> $seenKeys
     * @return array{field: string, tracking_number: string}|null
     */
    private function detectIntraBatchConflict(
        int $categoryId,
        array $shippingNums,
        array $onpNums,
        array $seenKeys
    ): ?array {
        foreach ($shippingNums as $num) {
            if (isset($seenKeys["{$categoryId}:shipping:{$num}"])) {
                return ['field' => 'shipping_tracking_number', 'tracking_number' => $num];
            }
        }

        foreach ($onpNums as $num) {
            if (isset($seenKeys["{$categoryId}:onp:{$num}"])) {
                return ['field' => 'tracking_onp_numbers', 'tracking_number' => $num];
            }
        }

        return null;
    }

    /**
     * Re-verify stock_out availability (including selected_balance_id) after old ops are reversed in updateDraftShipping.
     *
     * @param array<int, array<string, mixed>> $details
     */
    private function assertStockOutAvailabilityAfterReversal(array $details): void
    {
        $balAccum = [];
        $whAccum = [];

        foreach ($details as $idx => $d) {
            if (($d['warehouse_operation'] ?? null) !== 'stock_out') {
                continue;
            }

            $weight = (float) ($d['weight'] ?? 0);
            $selBalId = isset($d['selected_balance_id']) ? (int) $d['selected_balance_id'] : null;

            if ($selBalId !== null) {
                $balance = WarehouseBalance::query()
                    ->whereNull('deleted_at')
                    ->with('warehouse')
                    ->lockForUpdate()
                    ->find($selBalId);

                if (!$balance || !$balance->warehouse || !$balance->warehouse->isMerchandiseStock() || $balance->warehouse_operation !== 'stock_in' || $balance->is_finished) {
                    throw ValidationException::withMessages([
                        "details.{$idx}.selected_balance_id" => ["Selected balance #{$selBalId} is unavailable or finished."],
                    ]);
                }

                if ($weight > 0) {
                    $avail = max(0.0, (float) $balance->remaining_weight);
                    $prior = $balAccum[$selBalId] ?? 0.0;
                    $projected = round($prior + $weight, 2);
                    if ($projected > $avail + 0.009) {
                        throw ValidationException::withMessages([
                            "details.{$idx}.weight" => [
                                sprintf(
                                    'Insufficient stock in selected balance #%d: requested %.2f kg, available %.2f kg.',
                                    $selBalId,
                                    $weight,
                                    max(0.0, round($avail - $prior, 2))
                                ),
                            ],
                        ]);
                    }
                    $balAccum[$selBalId] = $projected;
                }
                continue;
            }

            if (empty($d['warehouse_id']) || empty($d['stockable_type']) || empty($d['stockable_id']) || $weight <= 0) {
                continue;
            }

            $whId = (int) $d['warehouse_id'];
            $sType = (string) $d['stockable_type'];
            $sId = (int) $d['stockable_id'];
            $available = $this->getAvailableStockOutWeight($whId, $sType, $sId);

            $key = "{$whId}:{$sType}:{$sId}";
            $prior = $whAccum[$key] ?? 0.0;
            $projected = round($prior + $weight, 2);

            if ($projected > $available + 0.009) {
                throw ValidationException::withMessages([
                    "details.{$idx}.weight" => [
                        sprintf(
                            'Insufficient stock in warehouse #%d for %s #%d: requested %.2f kg, available %.2f kg.',
                            $whId,
                            $sType,
                            $sId,
                            $weight,
                            max(0.0, round($available - $prior, 2))
                        ),
                    ],
                ]);
            }

            $whAccum[$key] = $projected;
        }
    }

    private function assertClientPlafond(?int $clientId, string $date, float $clientAmount): void
    {
        if ($clientId === null || $clientId <= 0) {
            return;
        }

        $client = Client::query()->whereNull('deleted_at')->find($clientId);
        if ($client && $client->enable_plafond && $client->block_on_plafond) {
            $check = $this->plafondService->checkClientPlafond($client, $date, $clientAmount);
            if (!empty($check['is_blocked'])) {
                throw ValidationException::withMessages([
                    'client_id' => [$check['message'] ?: 'Client plafond reached; shipping operation is blocked.'],
                ]);
            }
        }
    }

    private function computeClientPlafondDelta(Shipping $existing, Client $client, string $newDate, float $newTotalPrice): float
    {
        $oldClientId = $existing->client_id !== null ? (int) $existing->client_id : null;
        if ($oldClientId !== (int) $client->id || !$existing->date) {
            return round($newTotalPrice, 2);
        }

        $oldDate = Carbon::parse($existing->date);
        $targetDate = Carbon::parse($newDate);
        $mode = $client->plafond_mode ?: 'monthly';

        $samePeriod = $mode === 'yearly'
            ? ((int) $oldDate->year === (int) $targetDate->year)
            : ((int) $oldDate->year === (int) $targetDate->year && (int) $oldDate->month === (int) $targetDate->month);

        if (!$samePeriod) {
            return round($newTotalPrice, 2);
        }

        return max(0.0, round($newTotalPrice - (float) ($existing->total_price ?? 0), 2));
    }

    /**
     * @param array<int, array<string, mixed>> $details
     */
    private function hasWarehouseOperations(array $details): bool
    {
        foreach ($details as $d) {
            if (!empty($d['warehouse_id']) && !empty($d['warehouse_operation']) && !empty($d['stockable_type']) && !empty($d['stockable_id'])) {
                return true;
            }
            if (!empty($d['package_type_id']) && (float) ($d['nbr_box'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    private function shippingHasWarehouseOps(Shipping $shipping): bool
    {
        $detailIds = $shipping->detailShippings()->whereNull('deleted_at')->pluck('id');
        if ($detailIds->isEmpty()) {
            return false;
        }

        $hasBalances = WarehouseBalance::query()
            ->where('source_type', 'DetailShipping')
            ->whereIn('source_id', $detailIds)
            ->exists();

        if ($hasBalances) {
            return true;
        }

        return WarehouseBalanceOperation::query()
            ->where('source_type', 'DetailShipping')
            ->whereIn('source_id', $detailIds)
            ->exists();
    }

    private function recordDirectAuditLog(
        User $actor,
        string $model,
        string $action,
        int $recordId,
        array $oldData,
        array $newData
    ): void {
        $actorName = trim((string) $actor->name) !== '' ? (string) $actor->name : 'System';
        $this->createAuditLog($model, $action, $recordId, $actorName, (int) $actor->id, $oldData, $newData);
    }

    private function prefixValidationException(ValidationException $e, string $prefix): ValidationException
    {
        $prefixed = [];
        foreach ($e->errors() as $field => $messages) {
            $prefixed["{$prefix}.{$field}"] = $messages;
        }

        return ValidationException::withMessages($prefixed);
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
