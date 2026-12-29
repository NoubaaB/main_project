<?php

namespace App\Services\Production;

use App\Events\ModelChanged;
use App\Exceptions\ProductionConflictException;
use App\Models\Charge;
use App\Models\Client;
use App\Models\ClientFiscalYearClosing;
use App\Models\DetailProduction;
use App\Models\DetailProductionCategory;
use App\Models\DetailProductionPackage;
use App\Models\Fishery;
use App\Models\FishType;
use App\Models\FiscalYearClosing;
use App\Models\GuanoType;
use App\Models\Notification;
use App\Models\Origin;
use App\Models\PackageSecondaryConfig;
use App\Models\PackageType;
use App\Models\PackageTypeComponent;
use App\Models\Production;
use App\Models\ProductionCategory;
use App\Models\QualityControl;
use App\Models\Ship;
use App\Models\StockLotMovement;
use App\Models\Supplier;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\PlafondService;
use App\Services\SecondaryPackagingService;
use App\Services\Stock\StockLotLedgerService;
use App\Services\WarehouseCacheService;
use App\Services\WebPushService;
use App\Support\DetailStockRegimeValidator;
use App\Support\FishProcessTypeFilterHelper;
use App\Support\TransactionAfterCommit;
use App\Traits\BroadcastsModelChanges;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductionDomainService
{
    use BroadcastsModelChanges;

    public const PRODUCTION_RELATIONS = [
        'productionCategory',
        'supplier',
        'client',
        'fishery',
        'ship',
        'origin',
        'charge.detailCharges.stockable',
        'supplierInvoice',
        'clientInvoice',
        'qualityControls.creator',
        'qualityControls.approver',
        'detailProductions.detailProductionCategory',
        'detailProductions.stockable',
        'detailProductions.warehouse',
        'detailProductions.packageType',
        'detailProductions.truck',
        'detailProductionPackages.packageType',
        'detailProductionPackages.warehouse',
    ];

    public const HEADER_ALLOWLIST = [
        'date',
        'production_category_id',
        'reception_tracking_number',
        'tracking_onp_numbers',
        'production_tracking_number',
        'production_type',
        'fishery_id',
        'ship_id',
        'origin_id',
        'charge_id',
        'supplier_id',
        'client_id',
        'currency',
        'total_price',
        'total_weight',
        'total_secondary_packaging_cost',
        'total_packaging_consumed',
        'fresh_reception_weight',
        'frozen_production_weight',
        'guano_production_weight',
        'equilibrium',
        'equilibrium_status',
        'details',
        'package_details',
    ];

    public const DETAIL_ALLOWLIST = [
        'detail_production_category_id',
        'article_description',
        'stockable_type',
        'stockable_id',
        'weight',
        'unit_price',
        'total_price',
        'secondary_packaging_cost',
        'secondary_packaging_details',
        'package_type_id',
        'nbr_box',
        'warehouse_id',
        'warehouse_operation',
        'truck_id',
    ];

    public function __construct(
        private ?SecondaryPackagingService $secondaryPackagingService = null,
        private ?PlafondService $plafondService = null
    ) {
        $this->secondaryPackagingService ??= app(SecondaryPackagingService::class);
        $this->plafondService ??= app(PlafondService::class);
    }

    /**
     * Compute a deterministic SHA-256 optimistic-concurrency version hash for a Production.
     */
    public function computeProductionVersion(Production $production): string
    {
        $activeDetails = $production->detailProductions()
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get([
                'id',
                'detail_production_category_id',
                'stockable_type',
                'stockable_id',
                'weight',
                'unit_price',
                'total_price',
                'secondary_packaging_cost',
                'nbr_box',
                'package_type_id',
                'warehouse_id',
                'warehouse_operation',
                'truck_id',
                'updated_at',
            ]);

        $detailSnapshot = $activeDetails->map(function (DetailProduction $dp): array {
            return [
                'id' => (int) $dp->id,
                'detail_production_category_id' => (int) $dp->detail_production_category_id,
                'stockable_type' => $dp->stockable_type !== null ? (string) $dp->stockable_type : null,
                'stockable_id' => $dp->stockable_id !== null ? (int) $dp->stockable_id : null,
                'weight' => $this->formatDecimal($dp->weight ?? 0),
                'unit_price' => $this->formatDecimal($dp->unit_price ?? 0),
                'total_price' => $this->formatDecimal($dp->total_price ?? 0),
                'secondary_packaging_cost' => $this->formatDecimal($dp->secondary_packaging_cost ?? 0),
                'nbr_box' => $this->formatDecimal($dp->nbr_box ?? 0),
                'package_type_id' => $dp->package_type_id !== null ? (int) $dp->package_type_id : null,
                'warehouse_id' => $dp->warehouse_id !== null ? (int) $dp->warehouse_id : null,
                'warehouse_operation' => $dp->warehouse_operation !== null ? (string) $dp->warehouse_operation : null,
                'truck_id' => $dp->truck_id !== null ? (int) $dp->truck_id : null,
                'updated_at' => $this->formatUtcTimestamp($dp->updated_at),
            ];
        })->values()->all();

        $packageSnapshot = [];
        if (Schema::hasTable('detail_production_packages')) {
            $activePackages = $production->detailProductionPackages()
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get([
                    'id',
                    'package_type_id',
                    'nbr_box',
                    'multiplier',
                    'consumed_quantity',
                    'warehouse_id',
                    'notes',
                    'updated_at',
                ]);

            $packageSnapshot = $activePackages->map(function (DetailProductionPackage $pkg): array {
                return [
                    'id' => (int) $pkg->id,
                    'package_type_id' => (int) $pkg->package_type_id,
                    'nbr_box' => $this->formatDecimal($pkg->nbr_box ?? 0),
                    'multiplier' => number_format(round((float) ($pkg->multiplier ?? 1), 4), 4, '.', ''),
                    'consumed_quantity' => $this->formatDecimal($pkg->consumed_quantity ?? 0),
                    'warehouse_id' => $pkg->warehouse_id !== null ? (int) $pkg->warehouse_id : null,
                    'notes' => $pkg->notes !== null ? (string) $pkg->notes : null,
                    'updated_at' => $this->formatUtcTimestamp($pkg->updated_at),
                ];
            })->values()->all();
        }

        $qcApproved = Schema::hasTable('quality_controls')
            && QualityControl::query()
                ->where('production_id', $production->id)
                ->whereNull('deleted_at')
                ->where('approval_status', 'approved')
                ->exists();

        $payload = [
            'id' => (int) $production->id,
            'updated_at' => $this->formatUtcTimestamp($production->updated_at),
            'deleted_at' => $this->formatUtcTimestamp($production->deleted_at),
            'date' => $production->date ? Carbon::parse($production->date)->toDateString() : null,
            'production_category_id' => (int) $production->production_category_id,
            'charge_id' => $production->charge_id !== null ? (int) $production->charge_id : null,
            'supplier_id' => $production->supplier_id !== null ? (int) $production->supplier_id : null,
            'client_id' => $production->client_id !== null ? (int) $production->client_id : null,
            'production_type' => $production->production_type !== null ? (string) $production->production_type : null,
            'total_weight' => $this->formatDecimal($production->total_weight ?? 0),
            'total_price' => $this->formatDecimal($production->total_price ?? 0),
            'total_secondary_packaging_cost' => $this->formatDecimal($production->total_secondary_packaging_cost ?? 0),
            'total_packaging_consumed' => $this->formatDecimal($production->total_packaging_consumed ?? 0),
            'fresh_reception_weight' => $this->formatDecimal($production->fresh_reception_weight ?? 0),
            'frozen_production_weight' => $this->formatDecimal($production->frozen_production_weight ?? 0),
            'guano_production_weight' => $this->formatDecimal($production->guano_production_weight ?? 0),
            'equilibrium' => $this->formatDecimal($production->equilibrium ?? 0),
            'equilibrium_status' => (string) ($production->equilibrium_status ?? 'balanced'),
            'allow_invoice' => (bool) $production->allow_invoice,
            'supplier_invoice_id' => $production->supplier_invoice_id !== null ? (int) $production->supplier_invoice_id : null,
            'client_invoice_id' => $production->client_invoice_id !== null ? (int) $production->client_invoice_id : null,
            'qc_approved' => $qcApproved,
            'detail_count' => count($detailSnapshot),
            'detail_productions' => $detailSnapshot,
            'detail_production_packages' => $packageSnapshot,
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Assert that a Production is mutable (not deleted, not invoiced by supplier or client,
     * and has no approved QualityControl record).
     *
     * @throws ValidationException
     */
    public function assertProductionMutable(Production $production, bool $requireDraftDetails = false): void
    {
        if ($production->deleted_at !== null) {
            throw ValidationException::withMessages([
                'production_id' => ["Production #{$production->id} has been cancelled/deleted and cannot be modified."],
            ]);
        }

        if ($production->supplier_invoice_id !== null) {
            throw ValidationException::withMessages([
                'production_id' => ["Production #{$production->id} is linked to supplier invoice #{$production->supplier_invoice_id} and is locked."],
            ]);
        }

        if ($production->client_invoice_id !== null) {
            throw ValidationException::withMessages([
                'production_id' => ["Production #{$production->id} is linked to client invoice #{$production->client_invoice_id} and is locked."],
            ]);
        }

        if (Schema::hasTable('quality_controls')) {
            $hasApprovedQc = QualityControl::query()
                ->where('production_id', $production->id)
                ->whereNull('deleted_at')
                ->where('approval_status', 'approved')
                ->exists();

            if ($hasApprovedQc) {
                throw ValidationException::withMessages([
                    'production_id' => ["Production #{$production->id} has an approved quality control inspection and is locked."],
                ]);
            }
        }
    }

    /**
     * Assert that both supplier and client fiscal years for the given date are open.
     *
     * @throws ValidationException
     */
    public function assertFiscalYearsOpen(string $date, ?int $chargeId = null): void
    {
        try {
            $year = (int) Carbon::parse($date)->year;
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'date' => ['The date must be a valid date.'],
            ]);
        }

        if (Schema::hasTable('fiscal_year_closings')) {
            $supplierClosed = FiscalYearClosing::query()
                ->where('year', $year)
                ->where('is_closed', true)
                ->whereNull('deleted_at')
                ->exists();

            if ($supplierClosed) {
                throw ValidationException::withMessages([
                    'date' => ["Supplier fiscal year {$year} is closed and cannot accept production mutations."],
                ]);
            }
        }

        if (Schema::hasTable('client_fiscal_year_closings')) {
            $clientClosed = ClientFiscalYearClosing::query()
                ->where('year', $year)
                ->where('is_closed', true)
                ->whereNull('deleted_at')
                ->exists();

            if ($clientClosed) {
                throw ValidationException::withMessages([
                    'date' => ["Client fiscal year {$year} is closed and cannot accept production mutations."],
                ]);
            }
        }
    }

    /**
     * Check for duplicate tracking numbers within `production_category_id` and 1-to-1 `charge_id`
     * uniqueness across active Productions.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateConflicts(array $input, ?int $ignoreProductionId = null): array
    {
        $conflicts = [];
        $seen = [];

        $chargeId = isset($input['charge_id']) && is_numeric($input['charge_id']) && (int) $input['charge_id'] > 0
            ? (int) $input['charge_id']
            : null;

        if ($chargeId !== null) {
            $existingChargeProd = Production::query()
                ->whereNull('deleted_at')
                ->where('charge_id', $chargeId)
                ->when($ignoreProductionId !== null, fn ($q) => $q->whereKeyNot($ignoreProductionId))
                ->orderBy('id')
                ->first([
                    'id',
                    'date',
                    'charge_id',
                    'supplier_id',
                    'client_id',
                    'production_category_id',
                ]);

            if ($existingChargeProd) {
                $conflicts[] = [
                    'production_id' => (int) $existingChargeProd->id,
                    'field' => 'charge_id',
                    'charge_id' => $chargeId,
                    'date' => $existingChargeProd->date?->format('Y-m-d'),
                    'supplier_id' => $existingChargeProd->supplier_id !== null ? (int) $existingChargeProd->supplier_id : null,
                    'client_id' => $existingChargeProd->client_id !== null ? (int) $existingChargeProd->client_id : null,
                ];
            }
        }

        $categoryId = isset($input['production_category_id']) && is_numeric($input['production_category_id'])
            ? (int) $input['production_category_id']
            : null;

        if ($categoryId === null || $categoryId <= 0) {
            return $conflicts;
        }

        $productionNumbers = $this->normalizeTrackingList($input['production_tracking_number'] ?? null);
        $receptionNumbers = $this->normalizeTrackingList($input['reception_tracking_number'] ?? null);
        $onpNumbers = $this->normalizeTrackingList($input['tracking_onp_numbers'] ?? null);

        if (empty($productionNumbers) && empty($receptionNumbers) && empty($onpNumbers)) {
            return $conflicts;
        }

        $query = Production::query()
            ->whereNull('deleted_at')
            ->where('production_category_id', $categoryId);

        if ($ignoreProductionId !== null) {
            $query->whereKeyNot($ignoreProductionId);
        }

        $query->where(function ($outer) use ($productionNumbers, $receptionNumbers, $onpNumbers): void {
            foreach ($productionNumbers as $num) {
                $outer->orWhereJsonContains('production_tracking_number', $num);
            }
            foreach ($receptionNumbers as $num) {
                $outer->orWhereJsonContains('reception_tracking_number', $num);
            }
            foreach ($onpNumbers as $num) {
                $outer->orWhereJsonContains('tracking_onp_numbers', $num);
            }
        });

        $matches = $query->orderBy('id')->get([
            'id',
            'date',
            'supplier_id',
            'client_id',
            'production_category_id',
            'production_tracking_number',
            'reception_tracking_number',
            'tracking_onp_numbers',
        ]);

        foreach ($matches as $match) {
            $trackingFields = [
                'production_tracking_number' => [$productionNumbers, $this->normalizeTrackingList($match->production_tracking_number)],
                'reception_tracking_number' => [$receptionNumbers, $this->normalizeTrackingList($match->reception_tracking_number)],
                'tracking_onp_numbers' => [$onpNumbers, $this->normalizeTrackingList($match->tracking_onp_numbers)],
            ];

            foreach ($trackingFields as $field => [$incoming, $existing]) {
                foreach ($incoming as $num) {
                    if (in_array($num, $existing, true)) {
                        $key = "{$match->id}:{$field}:{$num}";
                        if (!isset($seen[$key])) {
                            $seen[$key] = true;
                            $conflicts[] = [
                                'production_id' => (int) $match->id,
                                'field' => $field,
                                'tracking_number' => $num,
                                'date' => $match->date?->format('Y-m-d'),
                                'supplier_id' => $match->supplier_id !== null ? (int) $match->supplier_id : null,
                                'client_id' => $match->client_id !== null ? (int) $match->client_id : null,
                            ];
                        }
                    }
                }
            }
        }

        return $conflicts;
    }

    /**
     * Validate, normalize, and server-side recompute all production header/line totals,
     * secondary packaging costs, warehouse stock-out availability, charge traceability,
     * and production equilibrium. NEVER trusts client totals/packaging/equilibrium/invoice flags.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalizeAndComputeProduction(array $input, ?int $ignoreProductionId = null): array
    {
        $guardrails = $this->productionGuardrails();
        $requiredCurrency = strtoupper((string) ($guardrails['currency'] ?? 'MAD'));

        if (array_key_exists('currency', $input) && $input['currency'] !== null && trim((string) $input['currency']) !== '') {
            $currency = strtoupper(trim((string) $input['currency']));
            if ($currency !== $requiredCurrency) {
                throw ValidationException::withMessages([
                    'currency' => ["Unsupported currency '{$currency}'. Production strictly requires '{$requiredCurrency}'."],
                ]);
            }
        }

        $maxLines = max(1, (int) ($guardrails['max_line_items'] ?? 50));
        $maxUnitPrice = (float) ($guardrails['max_unit_price_mad'] ?? 100000);
        $maxWeight = (float) ($guardrails['max_weight_kg'] ?? 500000);
        $maxBoxes = (int) ($guardrails['max_boxes'] ?? 50000);
        $maxSingleProductionMad = (float) ($guardrails['max_single_production_mad'] ?? 5000000);

        $validator = Validator::make($input, [
            'date' => 'required|date|before_or_equal:today',
            'production_category_id' => 'required|integer|min:1',
            'reception_tracking_number' => 'nullable|array',
            'reception_tracking_number.*' => 'nullable|string|max:120',
            'tracking_onp_numbers' => 'nullable|array',
            'tracking_onp_numbers.*' => 'nullable|string|max:120',
            'production_tracking_number' => 'nullable|array',
            'production_tracking_number.*' => 'nullable|string|max:120',
            'production_type' => ['nullable', 'string', Rule::in(['intern', 'extern', 'standard', 'sous_traitance', 'guano'])],
            'fishery_id' => 'nullable|integer|min:1',
            'ship_id' => 'nullable|integer|min:1',
            'origin_id' => 'nullable|integer|min:1',
            'charge_id' => 'nullable|integer|min:1',
            'supplier_id' => 'nullable|integer|min:1',
            'client_id' => 'nullable|integer|min:1',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_secondary_packaging_cost' => 'nullable|numeric|min:0',
            'fresh_reception_weight' => 'nullable|numeric|min:0',
            'frozen_production_weight' => 'nullable|numeric|min:0',
            'guano_production_weight' => 'nullable|numeric|min:0',
            'equilibrium' => 'nullable|numeric',
            'equilibrium_status' => 'nullable|string|max:50',
            'details' => ['required', 'array', 'min:1', "max:{$maxLines}"],
            'details.*.detail_production_category_id' => 'required|integer|min:1',
            'details.*.article_description' => 'nullable|string|max:1000',
            'details.*.stockable_type' => 'nullable|string|max:120',
            'details.*.stockable_id' => 'nullable|integer|min:1',
            'details.*.weight' => ['nullable', 'numeric', 'min:0', "max:{$maxWeight}"],
            'details.*.unit_price' => ['nullable', 'numeric', 'min:0', "max:{$maxUnitPrice}"],
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.secondary_packaging_cost' => 'nullable|numeric|min:0',
            'details.*.secondary_packaging_details' => 'nullable|array',
            'details.*.package_type_id' => 'nullable|integer|min:1',
            'details.*.nbr_box' => ['nullable', 'numeric', 'min:0', "max:{$maxBoxes}"],
            'details.*.warehouse_id' => ['nullable', 'integer', 'min:1', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => ['nullable', 'string', Rule::in(['stock_in', 'stock_out'])],
            'details.*.truck_id' => 'nullable|integer|min:1',
            'package_details' => 'nullable|array',
            'package_details.*.package_type_id' => 'required|integer|exists:package_types,id',
            'package_details.*.nbr_box' => 'required|numeric|gt:0',
            'package_details.*.multiplier' => 'nullable|numeric|gt:0',
            'package_details.*.warehouse_id' => [
                'nullable',
                'integer',
                'exists:warehouses,id',
                new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE),
                DetailStockRegimeValidator::packagingWarehouseRule(),
            ],
            'package_details.*.notes' => 'nullable|string|max:500',
        ]);

        $validated = $validator->validate();
        $this->validateHeaderForeignKeys($validated);

        $grandfatheredPairs = $ignoreProductionId !== null
            ? DetailStockRegimeValidator::buildGrandfatheredPairs(
                DetailProduction::query()
                    ->where('production_id', $ignoreProductionId)
                    ->whereNull('deleted_at')
                    ->get(['detail_production_category_id', 'warehouse_id']),
                'detail_production_category_id'
            )
            : [];
        DetailStockRegimeValidator::validateDetails(
            $validated['details'],
            DetailProductionCategory::class,
            'detail_production_category_id',
            $grandfatheredPairs
        );

        $productionCategory = ProductionCategory::query()->whereNull('deleted_at')->find((int) $validated['production_category_id']);
        $enableDetailPackage = (bool) ($productionCategory?->enable_detail_package ?? false);
        $normalizedPackageDetails = [];
        $totalPackagingConsumed = 0.0;
        if ($enableDetailPackage && !empty($validated['package_details'])) {
            foreach (array_values($validated['package_details']) as $pkg) {
                $pkgNbrBox = round((float) $pkg['nbr_box'], 2);
                $pkgMultiplier = isset($pkg['multiplier']) && $pkg['multiplier'] !== null && $pkg['multiplier'] !== ''
                    ? round((float) $pkg['multiplier'], 4)
                    : 1.0;
                $pkgConsumed = round($pkgNbrBox * $pkgMultiplier, 2);
                $normalizedPackageDetails[] = [
                    'package_type_id' => (int) $pkg['package_type_id'],
                    'nbr_box' => $pkgNbrBox,
                    'multiplier' => $pkgMultiplier,
                    'consumed_quantity' => $pkgConsumed,
                    'warehouse_id' => !empty($pkg['warehouse_id']) ? (int) $pkg['warehouse_id'] : null,
                    'notes' => isset($pkg['notes']) && trim((string) $pkg['notes']) !== '' ? trim((string) $pkg['notes']) : null,
                ];
                $totalPackagingConsumed = round($totalPackagingConsumed + $pkgConsumed, 2);
            }
        }

        $date = Carbon::parse((string) $validated['date'])->toDateString();
        $receptionTracking = $this->normalizeTrackingList($validated['reception_tracking_number'] ?? null);
        $onpTracking = $this->normalizeTrackingList($validated['tracking_onp_numbers'] ?? null);
        $productionTracking = $this->normalizeTrackingList($validated['production_tracking_number'] ?? null);

        $supplierId = isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null;
        $fisheryId = isset($validated['fishery_id']) ? (int) $validated['fishery_id'] : null;
        $shipId = isset($validated['ship_id']) ? (int) $validated['ship_id'] : null;
        $originId = isset($validated['origin_id']) ? (int) $validated['origin_id'] : null;
        $chargeId = isset($validated['charge_id']) ? (int) $validated['charge_id'] : null;
        $clientId = isset($validated['client_id']) ? (int) $validated['client_id'] : null;

        /** @var Charge|null $linkedCharge */
        $linkedCharge = null;
        if ($chargeId !== null) {
            $linkedCharge = Charge::query()
                ->whereNull('deleted_at')
                ->with(['detailCharges.stockable', 'supplier', 'origin', 'fishery', 'ship'])
                ->find($chargeId);

            if (!$linkedCharge) {
                throw ValidationException::withMessages([
                    'charge_id' => ["The selected charge (#{$chargeId}) does not exist or has been deleted."],
                ]);
            }

            if (empty($receptionTracking) && !empty($linkedCharge->reception_tracking_number)) {
                $receptionTracking = $this->normalizeTrackingList($linkedCharge->reception_tracking_number);
            }
            if (empty($onpTracking) && !empty($linkedCharge->tracking_onp_numbers)) {
                $onpTracking = $this->normalizeTrackingList($linkedCharge->tracking_onp_numbers);
            }
            if ($supplierId === null && $linkedCharge->supplier_id !== null) {
                $supplierId = (int) $linkedCharge->supplier_id;
            }
            if ($originId === null && $linkedCharge->origin_id !== null) {
                $originId = (int) $linkedCharge->origin_id;
            }
            if ($fisheryId === null && $linkedCharge->fishery_id !== null) {
                $fisheryId = (int) $linkedCharge->fishery_id;
            }
            if ($shipId === null && $linkedCharge->ship_id !== null) {
                $shipId = (int) $linkedCharge->ship_id;
            }
        }

        $categories = DetailProductionCategory::query()->whereNull('deleted_at')->get()->keyBy('id');
        $configs = PackageSecondaryConfig::query()
            ->whereNull('deleted_at')
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $warnings = [];
        $overriddenFields = [];
        $normalizedDetails = [];
        $totalWeight = 0.0;
        $totalPrice = 0.0;
        $totalSecondaryPackagingCost = 0.0;
        $frozenProductionWeight = 0.0;
        $guanoProductionWeight = 0.0;

        $lotTrackingForStockOut = $receptionTracking[0] ?? null;
        $stockOutRequests = [];
        $intraStockOutAccumulated = [];
        $fishTypeCache = [];

        foreach (array_values($validated['details']) as $idx => $rawDetail) {
            $this->validateDetailForeignKeys($rawDetail, "details.{$idx}");
            $stockableType = $this->normalizeMorphType($rawDetail['stockable_type'] ?? null);
            $stockableId = isset($rawDetail['stockable_id']) ? (int) $rawDetail['stockable_id'] : null;

            if ($stockableId !== null && $stockableType === null) {
                throw ValidationException::withMessages([
                    "details.{$idx}.stockable_type" => ['stockable_type is required when stockable_id is provided.'],
                ]);
            }

            $stockableModel = null;
            if ($stockableType !== null && $stockableId !== null) {
                $stockableModel = $this->resolveStockableOrFail($stockableType, $stockableId, "details.{$idx}");
                if ($stockableType === 'FishType' && $stockableModel instanceof FishType) {
                    $fishTypeCache[$stockableId] = $stockableModel;
                }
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
            $detailCategoryId = (int) $rawDetail['detail_production_category_id'];

            // Verify stock_out availability in target merchandise warehouse
            if ($warehouseOp === 'stock_out' && $warehouseId !== null && $stockableType !== null && $stockableId !== null) {
                if ($weight > 0) {
                    $availableWeight = $this->getAvailableStockOutWeight(
                        $warehouseId,
                        $stockableType,
                        $stockableId,
                        $lotTrackingForStockOut,
                        $ignoreProductionId
                    );
                    $stockKey = "{$warehouseId}:{$stockableType}:{$stockableId}:" . ($lotTrackingForStockOut ?? '');
                    $priorRequested = $intraStockOutAccumulated[$stockKey] ?? 0.0;
                    $cumulativeRequested = round($priorRequested + $weight, 2);

                    if ($cumulativeRequested > $availableWeight + 0.009) {
                        $remainingForLine = max(0.0, round($availableWeight - $priorRequested, 2));
                        throw ValidationException::withMessages([
                            "details.{$idx}.weight" => [
                                sprintf(
                                    'Insufficient stock in warehouse #%d for %s #%d%s: requested %.2f kg, available %.2f kg.',
                                    $warehouseId,
                                    $stockableType,
                                    $stockableId,
                                    $lotTrackingForStockOut ? " (lot {$lotTrackingForStockOut})" : '',
                                    $weight,
                                    $remainingForLine
                                ),
                            ],
                        ]);
                    }

                    $intraStockOutAccumulated[$stockKey] = $cumulativeRequested;
                    $stockOutRequests[] = [
                        'line_index' => $idx,
                        'warehouse_id' => $warehouseId,
                        'stockable_type' => $stockableType,
                        'stockable_id' => $stockableId,
                        'tracking_number' => $lotTrackingForStockOut,
                        'weight' => $weight,
                        'available_before' => $availableWeight,
                    ];
                } elseif ($nbrBox > 0 && $stockableType === 'PackageType') {
                    $availableBoxes = $this->getAvailableStockOutPackages(
                        $warehouseId,
                        $stockableId,
                        $lotTrackingForStockOut,
                        $ignoreProductionId
                    );
                    $pkgKey = "pkg:{$warehouseId}:{$stockableId}:" . ($lotTrackingForStockOut ?? '');
                    $priorBoxes = $intraStockOutAccumulated[$pkgKey] ?? 0.0;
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

                    $intraStockOutAccumulated[$pkgKey] = $cumulativeBoxes;
                }
            }

            $enriched = $this->secondaryPackagingService->enrichDetail([
                'detail_production_category_id' => $detailCategoryId,
                'package_type_id' => $packageTypeId,
                'nbr_box' => $nbrBox,
            ], $date, $categories, $configs);

            $computedSecCost = round((float) ($enriched['secondary_packaging_cost'] ?? 0), 2);
            $computedSecDetails = $enriched['secondary_packaging_details'] ?? null;

            if (array_key_exists('secondary_packaging_cost', $rawDetail) && $rawDetail['secondary_packaging_cost'] !== null && $rawDetail['secondary_packaging_cost'] !== '') {
                $clientSecCost = round((float) $rawDetail['secondary_packaging_cost'], 2);
                if (abs($clientSecCost - $computedSecCost) > 0.01) {
                    $warnings[] = "Line {$lineNo} client secondary_packaging_cost ({$clientSecCost} MAD) ignored; server recomputed {$computedSecCost} MAD.";
                    $overriddenFields[] = "details.{$idx}.secondary_packaging_cost";
                }
            }
            if (array_key_exists('secondary_packaging_details', $rawDetail) && $rawDetail['secondary_packaging_details'] !== null) {
                if ($rawDetail['secondary_packaging_details'] != $computedSecDetails) {
                    $warnings[] = "Line {$lineNo} client secondary_packaging_details ignored; server recomputed authoritative breakdown.";
                    $overriddenFields[] = "details.{$idx}.secondary_packaging_details";
                }
            }

            $normalizedDetails[] = [
                'detail_production_category_id' => $detailCategoryId,
                'article_description' => isset($rawDetail['article_description']) && trim((string) $rawDetail['article_description']) !== ''
                    ? trim((string) $rawDetail['article_description'])
                    : null,
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableType !== null ? $stockableId : null,
                'weight' => $weight,
                'unit_price' => $unitPrice,
                'total_price' => $computedLineTotal,
                'secondary_packaging_cost' => $computedSecCost,
                'secondary_packaging_details' => $computedSecDetails,
                'package_type_id' => $packageTypeId,
                'nbr_box' => $nbrBox,
                'warehouse_id' => $warehouseId,
                'warehouse_operation' => $warehouseOp,
                'truck_id' => isset($rawDetail['truck_id']) ? (int) $rawDetail['truck_id'] : null,
            ];

            $totalWeight = round($totalWeight + $weight, 2);
            $totalPrice = round($totalPrice + $computedLineTotal, 2);
            $totalSecondaryPackagingCost = round($totalSecondaryPackagingCost + $computedSecCost, 2);

            if ($stockableType === 'FishType' && $stockableId !== null) {
                $fishModel = $fishTypeCache[$stockableId] ?? null;
                if ($fishModel && $fishModel->type === 'frozen') {
                    $frozenProductionWeight = round($frozenProductionWeight + $weight, 2);
                }
            } elseif ($stockableType === 'GuanoType') {
                $guanoProductionWeight = round($guanoProductionWeight + $weight, 2);
            }
        }

        if ($totalWeight > $maxWeight) {
            throw ValidationException::withMessages([
                'details' => ["Total production weight ({$totalWeight} kg) exceeds the maximum allowed ({$maxWeight} kg)."],
            ]);
        }

        if ($totalPrice > $maxSingleProductionMad) {
            throw ValidationException::withMessages([
                'details' => ["Recomputed total price ({$totalPrice} MAD) exceeds max_single_production_mad ({$maxSingleProductionMad} MAD)."],
            ]);
        }

        // Server-side equilibrium recomputation (matching ProductionController::computeEquilibrium)
        $freshReceptionWeight = 0.0;
        if ($linkedCharge && $linkedCharge->detailCharges) {
            foreach ($linkedCharge->detailCharges as $dc) {
                if ($dc->deleted_at !== null) {
                    continue;
                }
                if ($this->normalizeMorphShort($dc->stockable_type) === 'FishType' && $dc->stockable && $dc->stockable->type === 'fresh') {
                    $freshReceptionWeight = round($freshReceptionWeight + (float) $dc->weight, 2);
                }
            }
        }

        $equilibrium = round(($frozenProductionWeight + $guanoProductionWeight) - $freshReceptionWeight, 2);
        $equilibriumStatus = $equilibrium > 0 ? 'surplus' : ($equilibrium < 0 ? 'shortage' : 'balanced');

        $clientNumericComparisons = [
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'total_secondary_packaging_cost' => $totalSecondaryPackagingCost,
            'fresh_reception_weight' => $freshReceptionWeight,
            'frozen_production_weight' => $frozenProductionWeight,
            'guano_production_weight' => $guanoProductionWeight,
            'equilibrium' => $equilibrium,
        ];

        foreach ($clientNumericComparisons as $field => $serverVal) {
            if (array_key_exists($field, $input) && $input[$field] !== null && $input[$field] !== '' && is_numeric($input[$field])) {
                $clientVal = round((float) $input[$field], 2);
                if (abs($clientVal - $serverVal) > 0.01) {
                    $warnings[] = "Client-supplied {$field} ({$clientVal}) ignored; server recomputed {$serverVal}.";
                    $overriddenFields[] = $field;
                }
            }
        }

        if (
            array_key_exists('equilibrium_status', $input)
            && $input['equilibrium_status'] !== null
            && trim((string) $input['equilibrium_status']) !== ''
        ) {
            $clientStatus = strtolower(trim((string) $input['equilibrium_status']));
            if ($clientStatus !== $equilibriumStatus) {
                $warnings[] = "Client-supplied equilibrium_status ('{$clientStatus}') ignored; server recomputed '{$equilibriumStatus}'.";
                $overriddenFields[] = 'equilibrium_status';
            }
        }

        $header = [
            'date' => $date,
            'production_category_id' => (int) $validated['production_category_id'],
            'reception_tracking_number' => !empty($receptionTracking) ? $receptionTracking : null,
            'tracking_onp_numbers' => !empty($onpTracking) ? $onpTracking : null,
            'production_tracking_number' => !empty($productionTracking) ? $productionTracking : null,
            'production_type' => isset($validated['production_type']) && trim((string) $validated['production_type']) !== ''
                ? trim((string) $validated['production_type'])
                : null,
            'fishery_id' => $fisheryId,
            'ship_id' => $shipId,
            'origin_id' => $originId,
            'charge_id' => $chargeId,
            'supplier_id' => $supplierId,
            'client_id' => $clientId,
            'total_weight' => $totalWeight,
            'total_price' => $totalPrice,
            'total_secondary_packaging_cost' => $totalSecondaryPackagingCost,
            'total_packaging_consumed' => $totalPackagingConsumed,
            'fresh_reception_weight' => $freshReceptionWeight,
            'frozen_production_weight' => $frozenProductionWeight,
            'guano_production_weight' => $guanoProductionWeight,
            'equilibrium' => $equilibrium,
            'equilibrium_status' => $equilibriumStatus,
        ];

        return [
            'currency' => $requiredCurrency,
            'header' => $header,
            'details' => $normalizedDetails,
            'package_details' => $normalizedPackageDetails,
            'enable_detail_package' => $enableDetailPackage,
            'totals' => [
                'total_weight' => $totalWeight,
                'total_price' => $totalPrice,
                'total_secondary_packaging_cost' => $totalSecondaryPackagingCost,
                'total_packaging_consumed' => $totalPackagingConsumed,
                'fresh_reception_weight' => $freshReceptionWeight,
                'frozen_production_weight' => $frozenProductionWeight,
                'guano_production_weight' => $guanoProductionWeight,
                'equilibrium' => $equilibrium,
                'equilibrium_status' => $equilibriumStatus,
            ],
            'equilibrium' => [
                'fresh_reception_weight' => $freshReceptionWeight,
                'frozen_production_weight' => $frozenProductionWeight,
                'guano_production_weight' => $guanoProductionWeight,
                'equilibrium' => $equilibrium,
                'equilibrium_status' => $equilibriumStatus,
            ],
            'stock_out_requests' => $stockOutRequests,
            'warnings' => $warnings,
            'overridden_fields' => array_values(array_unique($overriddenFields)),
            'client_totals_overridden' => !empty($overriddenFields),
        ];
    }

    /**
     * Create a new draft Production (`allow_invoice = false, supplier_invoice_id = null, client_invoice_id = null`),
     * its DetailProduction rows, and primary + secondary packaging FIFO warehouse operations atomically.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createDraftProduction(array $payload, User $actor, array $options = []): array
    {
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $extraSupplierAmount = round((float) ($options['extra_supplier_amount'] ?? 0.0), 2);
        $extraClientAmount = round((float) ($options['extra_client_amount'] ?? 0.0), 2);

        if (
            array_key_exists('allow_invoice', $payload)
            || array_key_exists('supplier_invoice_id', $payload)
            || array_key_exists('client_invoice_id', $payload)
        ) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['Direct setting of allow_invoice, supplier_invoice_id, or client_invoice_id is prohibited when creating a draft production.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeProduction($payload);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearsOpen($header['date'], $header['charge_id'] ?? null);

        $conflicts = $this->findDuplicateConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            $msg = $first['field'] === 'charge_id'
                ? "Charge #{$first['charge_id']} is already linked to existing production #{$first['production_id']}."
                : "Duplicate tracking number '{$first['tracking_number']}' detected in existing production #{$first['production_id']}.";
            throw ValidationException::withMessages([
                $first['field'] => [$msg],
            ]);
        }

        $this->assertPartnerPlafonds(
            $header['supplier_id'] ?? null,
            $header['client_id'] ?? null,
            $header['date'],
            round((float) $totals['total_price'] + $extraSupplierAmount, 2),
            round((float) $totals['total_price'] + $extraClientAmount, 2)
        );

        $warehouseTouched = $this->hasWarehouseOperations($normalized['details'], $normalized['package_details'] ?? []);

        /** @var Production $production */
        $production = self::withoutObserverBroadcast(
            ['Production', 'DetailProduction', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($useTransaction, $header, $totals, $normalized, $actor): Production {
                return $this->runInOptionalTransaction($useTransaction, function () use ($header, $totals, $normalized, $actor): Production {
                    $production = Production::create([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'total_weight' => $totals['total_weight'],
                        'total_secondary_packaging_cost' => $totals['total_secondary_packaging_cost'],
                        'total_packaging_consumed' => $totals['total_packaging_consumed'] ?? 0,
                        'fresh_reception_weight' => $totals['fresh_reception_weight'],
                        'frozen_production_weight' => $totals['frozen_production_weight'],
                        'guano_production_weight' => $totals['guano_production_weight'],
                        'equilibrium' => $totals['equilibrium'],
                        'equilibrium_status' => $totals['equilibrium_status'],
                        'production_category_id' => $header['production_category_id'],
                        'reception_tracking_number' => $header['reception_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'production_tracking_number' => $header['production_tracking_number'],
                        'production_type' => $header['production_type'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'charge_id' => $header['charge_id'],
                        'supplier_id' => $header['supplier_id'],
                        'client_id' => $header['client_id'],
                        'allow_invoice' => false,
                        'supplier_invoice_id' => null,
                        'client_invoice_id' => null,
                    ]);

                    $production->load(['supplier', 'client', 'origin', 'fishery', 'charge.supplier', 'charge.origin', 'charge.fishery', 'charge.detailCharges.stockable']);

                    $createdPackages = [];
                    foreach (($normalized['package_details'] ?? []) as $pkg) {
                        $createdPackages[] = $production->detailProductionPackages()->create($pkg);
                    }
                    $skipImplicitPackaging = !empty($normalized['enable_detail_package']) && !empty($createdPackages);

                    $totalSecondaryCost = 0.0;
                    foreach ($normalized['details'] as $detail) {
                        $totalSecondaryCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                        $dp = $production->detailProductions()->create($detail);
                        $this->processWarehouseOperation($dp, $production, $skipImplicitPackaging);
                    }

                    foreach ($createdPackages as $pkg) {
                        $this->processPackageWarehouseOperation($pkg, $production, $actor);
                    }

                    $production->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_price' => $totals['total_price'],
                        'total_secondary_packaging_cost' => round($totalSecondaryCost, 2),
                        'total_packaging_consumed' => round((float) ($totals['total_packaging_consumed'] ?? 0), 2),
                        'allow_invoice' => false,
                        'supplier_invoice_id' => null,
                        'client_invoice_id' => null,
                    ])->save();

                    $this->computeEquilibrium($production);

                    return $production;
                });
            }
        );

        $production->refresh();
        $this->loadProductionRelations($production);
        $afterData = $production->toArray();
        $version = $this->computeProductionVersion($production);

        if (!$skipBroadcast) {
            $productionId = (int) $production->id;
            TransactionAfterCommit::run(null, function () use ($actor, $productionId, $afterData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Production', 'created', $productionId, $afterData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $productionId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Production', 'created', (int) $production->id, [], $afterData);
        }

        return [
            'production' => $production,
            'before' => null,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Update an un-invoiced, QC-unapproved draft Production, reversing old primary + secondary
     * packaging warehouse ops and re-applying new lines atomically. Keeps `allow_invoice = false`.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ProductionConflictException
     */
    public function updateDraftProduction(Production $production, array $payload, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        if (
            array_key_exists('allow_invoice', $payload)
            || array_key_exists('supplier_invoice_id', $payload)
            || array_key_exists('client_invoice_id', $payload)
        ) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['allow_invoice, supplier_invoice_id, and client_invoice_id cannot be modified via update_draft_production; use submit_draft_production instead.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeProduction($payload, (int) $production->id);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearsOpen($header['date'], $header['charge_id'] ?? null);

        $txResult = self::withoutObserverBroadcast(
            ['Production', 'DetailProduction', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($production, $expectedVersion, $useTransaction, $header, $totals, $normalized, $actor): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($production, $expectedVersion, $header, $totals, $normalized, $actor): array {
                    /** @var Production $locked */
                    $locked = Production::withTrashed()->where('id', $production->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeProductionVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ProductionConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertProductionMutable($locked, true);

                    if ($locked->date) {
                        $this->assertFiscalYearsOpen($locked->date->toDateString(), $locked->charge_id);
                    }

                    $conflicts = $this->findDuplicateConflicts($header, (int) $locked->id);
                    if (!empty($conflicts)) {
                        $first = $conflicts[0];
                        $msg = $first['field'] === 'charge_id'
                            ? "Charge #{$first['charge_id']} conflicts with existing production #{$first['production_id']}."
                            : "Duplicate tracking number '{$first['tracking_number']}' conflicts with production #{$first['production_id']}.";
                        throw ValidationException::withMessages([
                            $first['field'] => [$msg],
                        ]);
                    }

                    $supplierDelta = null;
                    if (!empty($header['supplier_id'])) {
                        $supplier = Supplier::query()->whereNull('deleted_at')->find((int) $header['supplier_id']);
                        if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                            $supplierDelta = $this->computeSupplierPlafondDelta($locked, $supplier, $header['date'], (float) $totals['total_price']);
                        }
                    }

                    $clientDelta = null;
                    if (!empty($header['client_id'])) {
                        $client = Client::query()->whereNull('deleted_at')->find((int) $header['client_id']);
                        if ($client && $client->enable_plafond && $client->block_on_plafond) {
                            $clientDelta = $this->computeClientPlafondDelta($locked, $client, $header['date'], (float) $totals['total_price']);
                        }
                    }

                    $this->assertPartnerPlafonds(
                        $header['supplier_id'] ?? null,
                        $header['client_id'] ?? null,
                        $header['date'],
                        $supplierDelta ?? (float) $totals['total_price'],
                        $clientDelta ?? (float) $totals['total_price']
                    );

                    $this->loadProductionRelations($locked);
                    $oldData = $locked->toArray();
                    $hadWarehouseOps = $this->productionHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked, $actor);
                    $locked->detailProductions()->delete();
                    $locked->detailProductionPackages()->delete();

                    // Re-verify stock_out availability after reversing old operations under transaction lock
                    $this->assertStockOutAvailabilityWithinBatch([$normalized['details']], $header['reception_tracking_number'][0] ?? null);

                    $locked->update([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'total_weight' => $totals['total_weight'],
                        'total_secondary_packaging_cost' => $totals['total_secondary_packaging_cost'],
                        'total_packaging_consumed' => $totals['total_packaging_consumed'] ?? 0,
                        'fresh_reception_weight' => $totals['fresh_reception_weight'],
                        'frozen_production_weight' => $totals['frozen_production_weight'],
                        'guano_production_weight' => $totals['guano_production_weight'],
                        'equilibrium' => $totals['equilibrium'],
                        'equilibrium_status' => $totals['equilibrium_status'],
                        'production_category_id' => $header['production_category_id'],
                        'reception_tracking_number' => $header['reception_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'production_tracking_number' => $header['production_tracking_number'],
                        'production_type' => $header['production_type'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'charge_id' => $header['charge_id'],
                        'supplier_id' => $header['supplier_id'],
                        'client_id' => $header['client_id'],
                        'allow_invoice' => false,
                    ]);

                    $locked->load(['supplier', 'client', 'origin', 'fishery', 'charge.supplier', 'charge.origin', 'charge.fishery', 'charge.detailCharges.stockable']);

                    $createdPackages = [];
                    foreach (($normalized['package_details'] ?? []) as $pkg) {
                        $createdPackages[] = $locked->detailProductionPackages()->create($pkg);
                    }
                    $skipImplicitPackaging = !empty($normalized['enable_detail_package']) && !empty($createdPackages);

                    $totalSecondaryCost = 0.0;
                    foreach ($normalized['details'] as $detail) {
                        $totalSecondaryCost += (float) ($detail['secondary_packaging_cost'] ?? 0);
                        $dp = $locked->detailProductions()->create($detail);
                        $this->processWarehouseOperation($dp, $locked, $skipImplicitPackaging);
                    }

                    foreach ($createdPackages as $pkg) {
                        $this->processPackageWarehouseOperation($pkg, $locked, $actor);
                    }

                    $locked->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_price' => $totals['total_price'],
                        'total_secondary_packaging_cost' => round($totalSecondaryCost, 2),
                        'total_packaging_consumed' => round((float) ($totals['total_packaging_consumed'] ?? 0), 2),
                        'allow_invoice' => false,
                        'supplier_invoice_id' => null,
                        'client_invoice_id' => null,
                    ])->save();

                    $this->computeEquilibrium($locked);

                    return [
                        'production' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $hadWarehouseOps || $this->hasWarehouseOperations($normalized['details'], $normalized['package_details'] ?? []),
                    ];
                });
            }
        );

        /** @var Production $updated */
        $updated = $txResult['production'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        $updated->refresh();
        $this->loadProductionRelations($updated);
        $afterData = $updated->toArray();
        $version = $this->computeProductionVersion($updated);

        if (!$skipBroadcast) {
            $productionId = (int) $updated->id;
            TransactionAfterCommit::run(null, function () use ($actor, $productionId, $afterData, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Production', 'updated', $productionId, $afterData, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $productionId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Production', 'updated', (int) $updated->id, $oldData, $afterData);
        }

        return [
            'production' => $updated,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Submit a draft Production (`allow_invoice = false -> true`) so it becomes eligible for
     * future manual SupplierInvoice / ClientInvoice grouping. ZERO invoices or payments are created.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ProductionConflictException
     */
    public function submitDraftProduction(Production $production, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        $txResult = self::withoutObserverBroadcast(['Production'], function () use ($production, $expectedVersion, $useTransaction): array {
            return $this->runInOptionalTransaction($useTransaction, function () use ($production, $expectedVersion): array {
                /** @var Production $locked */
                $locked = Production::withTrashed()->where('id', $production->id)->lockForUpdate()->firstOrFail();

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computeProductionVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new ProductionConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $this->assertProductionMutable($locked, false);

                if ((bool) $locked->allow_invoice) {
                    throw ValidationException::withMessages([
                        'production_id' => ["Production #{$locked->id} is already submitted for invoicing."],
                    ]);
                }

                $activeDetails = $locked->detailProductions()->whereNull('deleted_at')->get();
                if ($activeDetails->isEmpty()) {
                    throw ValidationException::withMessages([
                        'production_id' => ["Production #{$locked->id} has no active detail lines and cannot be submitted."],
                    ]);
                }

                $dateStr = $locked->date ? $locked->date->toDateString() : now()->toDateString();
                $this->assertFiscalYearsOpen($dateStr, $locked->charge_id);

                $this->loadProductionRelations($locked);
                $oldData = $locked->toArray();
                $previousTotalPrice = (float) ($locked->total_price ?? 0);

                $sumWeight = round((float) $activeDetails->sum('weight'), 2);
                $sumPrice = round((float) $activeDetails->sum(function (DetailProduction $dp): float {
                    $w = (float) ($dp->weight ?? 0);
                    $up = (float) ($dp->unit_price ?? 0);
                    $nbr = (float) ($dp->nbr_box ?? 0);
                    if ($w > 0 && $up > 0) {
                        return round($w * $up, 2);
                    }
                    if ($nbr > 0 && $up > 0 && $w <= 0) {
                        return round($nbr * $up, 2);
                    }
                    return 0.0;
                }), 2);

                $delta = max(0.0, round($sumPrice - $previousTotalPrice, 2));
                $this->assertPartnerPlafonds(
                    $locked->supplier_id !== null ? (int) $locked->supplier_id : null,
                    $locked->client_id !== null ? (int) $locked->client_id : null,
                    $dateStr,
                    $delta,
                    $delta
                );

                $locked->forceFill([
                    'total_weight' => $sumWeight,
                    'total_price' => $sumPrice,
                    'allow_invoice' => true,
                ])->save();

                $this->computeEquilibrium($locked);

                return [
                    'production' => $locked,
                    'old_data' => $oldData,
                ];
            });
        });

        /** @var Production $submitted */
        $submitted = $txResult['production'];
        $oldData = $txResult['old_data'];

        $submitted->refresh();
        $this->loadProductionRelations($submitted);
        $afterData = $submitted->toArray();
        $version = $this->computeProductionVersion($submitted);

        if (!$skipBroadcast) {
            $productionId = (int) $submitted->id;
            TransactionAfterCommit::run(null, function () use ($actor, $productionId, $afterData, $oldData): void {
                $this->broadcastChangeAsActor($actor, 'Production', 'updated', $productionId, $afterData, $oldData);
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Production', 'updated', (int) $submitted->id, $oldData, $afterData);
        }

        return [
            'production' => $submitted,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
        ];
    }

    /**
     * Cancel (soft-delete) an un-invoiced, QC-unapproved Production, reversing BOTH primary
     * and secondary packaging warehouse operations atomically. NEVER uses forceDelete().
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ProductionConflictException
     */
    public function cancelDraftProduction(Production $production, User $actor, ?string $reason = null, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        $txResult = self::withoutObserverBroadcast(
            ['Production', 'DetailProduction', 'DetailProductionPackage', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($production, $expectedVersion, $useTransaction, $cleanReason, $actor): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($production, $expectedVersion, $cleanReason, $actor): array {
                    /** @var Production $locked */
                    $locked = Production::withTrashed()->where('id', $production->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeProductionVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ProductionConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertProductionMutable($locked, true);

                    if ($locked->date) {
                        $this->assertFiscalYearsOpen($locked->date->toDateString(), $locked->charge_id);
                    }

                    $this->loadProductionRelations($locked);
                    $oldData = $locked->toArray();
                    if ($cleanReason !== null) {
                        $oldData['cancellation_reason'] = $cleanReason;
                    }

                    $warehouseTouched = $this->productionHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked, $actor);
                    $locked->detailProductionPackages()->delete();
                    $locked->delete();

                    return [
                        'production' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var Production $cancelled */
        $cancelled = $txResult['production'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!$skipBroadcast) {
            $productionId = (int) $cancelled->id;
            TransactionAfterCommit::run(null, function () use ($actor, $productionId, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Production', 'deleted', $productionId, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $productionId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog(
                $actor,
                'Production',
                'deleted',
                (int) $cancelled->id,
                $oldData,
                $cleanReason !== null ? ['cancellation_reason' => $cleanReason] : []
            );
        }

        return [
            'production' => $cancelled,
            'before' => $oldData,
            'after' => null,
            'deleted' => true,
            'reason' => $cleanReason,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Atomically create multiple draft Productions inside ONE DB::transaction (D14 all-or-nothing).
     * Pre-validates all items, intra-batch & DB tracking/`charge_id` duplicates, combined
     * `max_bulk_total_mad`, cumulative supplier & client plafond, and cumulative `stock_out`
     * warehouse depletion before writing any record. Dispatches D13 consolidated summary.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createBulkDraftProductions(array $items, User $actor, string $duplicatePolicy = 'reject', array $options = []): array
    {
        $policy = strtolower(trim($duplicatePolicy));
        if (!in_array($policy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = $this->productionGuardrails();
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft production creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft production creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);

        $preparedItems = [];
        $skippedDuplicates = [];
        $seenBatchKeys = [];
        $seenChargeIds = [];
        $combinedTotalPrice = 0.0;
        $combinedTotalWeight = 0.0;
        $combinedSecondaryCost = 0.0;
        $warnings = [];
        $supplierAccumulated = [];
        $clientAccumulated = [];
        $stockOutAccumulated = [];

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk production item must be an object.'],
                ]);
            }

            if (
                array_key_exists('allow_invoice', $rawItem)
                || array_key_exists('supplier_invoice_id', $rawItem)
                || array_key_exists('client_invoice_id', $rawItem)
            ) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice, supplier_invoice_id, or client_invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->normalizeAndComputeProduction($rawItem);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            $header = $normalized['header'];
            $totals = $normalized['totals'];

            try {
                $this->assertFiscalYearsOpen($header['date'], $header['charge_id'] ?? null);
            } catch (ValidationException $e) {
                throw $this->prefixValidationException($e, "items.{$idx}");
            }

            // Intra-batch 1-to-1 charge_id duplicate check
            $itemChargeId = $header['charge_id'] ?? null;
            if ($itemChargeId !== null && isset($seenChargeIds[(int) $itemChargeId])) {
                if ($policy === 'skip') {
                    $skippedDuplicates[] = [
                        'index' => $idx,
                        'field' => 'charge_id',
                        'charge_id' => (int) $itemChargeId,
                        'reason' => 'intra_batch_duplicate',
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.charge_id" => [
                        "Duplicate charge_id '#{$itemChargeId}' within bulk payload.",
                    ],
                ]);
            }

            $catId = (int) $header['production_category_id'];
            $prodNums = $this->normalizeTrackingList($header['production_tracking_number'] ?? null);
            $receptionNums = $this->normalizeTrackingList($header['reception_tracking_number'] ?? null);
            $onpNums = $this->normalizeTrackingList($header['tracking_onp_numbers'] ?? null);

            $intraConflict = $this->detectIntraBatchConflict($catId, $prodNums, $receptionNums, $onpNums, $seenBatchKeys);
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

            $dbConflicts = $this->findDuplicateConflicts($header);
            if (!empty($dbConflicts)) {
                $first = $dbConflicts[0];
                if ($policy === 'skip') {
                    $skippedDuplicates[] = array_filter([
                        'index' => $idx,
                        'field' => $first['field'],
                        'tracking_number' => $first['tracking_number'] ?? null,
                        'charge_id' => $first['charge_id'] ?? null,
                        'reason' => 'database_duplicate',
                        'existing_production_id' => $first['production_id'],
                    ], static fn ($v) => $v !== null);
                    continue;
                }

                $msg = $first['field'] === 'charge_id'
                    ? "Charge #{$first['charge_id']} conflicts with existing production #{$first['production_id']}."
                    : "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing production #{$first['production_id']}.";
                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [$msg],
                ]);
            }

            // Cumulative stock_out depletion across batch items
            foreach ($normalized['stock_out_requests'] as $req) {
                $stockKey = "{$req['warehouse_id']}:{$req['stockable_type']}:{$req['stockable_id']}:" . ($req['tracking_number'] ?? '');
                $priorWeight = $stockOutAccumulated[$stockKey] ?? 0.0;
                $projectedWeight = round($priorWeight + (float) $req['weight'], 2);

                if ($projectedWeight > (float) $req['available_before'] + 0.009) {
                    $remaining = max(0.0, round((float) $req['available_before'] - $priorWeight, 2));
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

                $stockOutAccumulated[$stockKey] = $projectedWeight;
            }

            // Cumulative supplier plafond
            if (!empty($header['supplier_id'])) {
                $supId = (int) $header['supplier_id'];
                $supplier = Supplier::query()->whereNull('deleted_at')->find($supId);
                if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                    $mode = $supplier->plafond_mode ?: 'monthly';
                    $dateObj = Carbon::parse($header['date']);
                    $periodKey = $mode === 'yearly'
                        ? "{$supId}:{$dateObj->year}"
                        : "{$supId}:{$dateObj->year}-{$dateObj->month}";

                    $priorBatchAmount = $supplierAccumulated[$periodKey] ?? 0.0;
                    $projectedDelta = round($priorBatchAmount + (float) $totals['total_price'], 2);

                    $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $header['date'], $projectedDelta);
                    if (!empty($plafondCheck['is_blocked'])) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.supplier_id" => [
                                $plafondCheck['message'] ?: "Cumulative supplier plafond exceeded for supplier #{$supId}.",
                            ],
                        ]);
                    }
                    $supplierAccumulated[$periodKey] = $projectedDelta;
                }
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

            // Commit intra-batch tracking / charge keys only once item passes all validation checks
            if ($itemChargeId !== null) {
                $seenChargeIds[(int) $itemChargeId] = true;
            }
            foreach ($prodNums as $num) {
                $seenBatchKeys["{$catId}:production:{$num}"] = true;
            }
            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

            $combinedTotalPrice = round($combinedTotalPrice + (float) $totals['total_price'], 2);
            $combinedTotalWeight = round($combinedTotalWeight + (float) $totals['total_weight'], 2);
            $combinedSecondaryCost = round($combinedSecondaryCost + (float) $totals['total_secondary_packaging_cost'], 2);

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
                'items' => ['All bulk production items matched existing tracking numbers or charge_ids and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedTotalPrice > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total price ({$combinedTotalPrice} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $txResult = self::withoutObserverBroadcast(
            ['Production', 'DetailProduction', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($preparedItems, $actor): array {
                return DB::transaction(function () use ($preparedItems, $actor): array {
                    $createdProductions = [];
                    $auditRecords = [];
                    $warehouseTouched = false;

                    foreach ($preparedItems as $entry) {
                        $rawItem = $entry['raw'];

                        $result = $this->createDraftProduction($rawItem, $actor, [
                            'use_transaction' => false,
                            'skip_broadcast' => true,
                            'skip_audit_log' => true,
                        ]);

                        /** @var Production $created */
                        $created = $result['production'];
                        $createdProductions[] = $created;
                        if (!empty($result['warehouse_touched'])) {
                            $warehouseTouched = true;
                        }

                        $auditRecords[] = [
                            'model' => 'Production',
                            'action' => 'created',
                            'record_id' => (int) $created->id,
                            'old_data' => [],
                            'new_data' => $result['after'],
                        ];
                    }

                    return [
                        'productions' => $createdProductions,
                        'audit_records' => $auditRecords,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var array<int, Production> $createdProductions */
        $createdProductions = $txResult['productions'];
        $auditRecords = $txResult['audit_records'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!empty($skippedDuplicates)) {
            $warnings[] = count($skippedDuplicates) . ' duplicate production(s) skipped under duplicate_policy=skip.';
        }

        $createdIds = array_map(static fn (Production $p): int => (int) $p->id, $createdProductions);

        if (!$skipBroadcast) {
            $summaryData = [
                'updated_ids' => $createdIds,
                'updated_count' => count($createdProductions),
                'created_count' => count($createdProductions),
                'skipped_count' => count($skippedDuplicates),
                'total_weight' => $combinedTotalWeight,
                'total_price' => $combinedTotalPrice,
                'total_secondary_packaging_cost' => $combinedSecondaryCost,
                'currency' => $guardrails['currency'] ?? 'MAD',
                'warehouse_touched' => $warehouseTouched,
            ];

            TransactionAfterCommit::run(null, function () use ($actor, $summaryData, $auditRecords, $warehouseTouched): void {
                $this->dispatchBulkConsolidatedSummary($actor, 'Production', 'created', $summaryData, $auditRecords);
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
                    'Production',
                    'created',
                    (int) $record['record_id'],
                    [],
                    $record['new_data']
                );
            }
        }

        return [
            'productions' => $createdProductions,
            'created_ids' => $createdIds,
            'created_count' => count($createdProductions),
            'skipped_count' => count($skippedDuplicates),
            'skipped_duplicates' => $skippedDuplicates,
            'totals' => [
                'total_weight' => $combinedTotalWeight,
                'total_price' => $combinedTotalPrice,
                'total_secondary_packaging_cost' => $combinedSecondaryCost,
            ],
            'warnings' => $warnings,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Exact parity with ProductionController::processWarehouseOperation().
     */
    private function processWarehouseOperation(DetailProduction $dp, Production $production, ?bool $skipImplicitPackagingDeduction = null): void
    {
        $dp->loadMissing(['detailProductionCategory', 'warehouse']);
        if ($dp->warehouse_id) {
            $assignedWh = $dp->warehouse ?: Warehouse::withTrashed()->find($dp->warehouse_id);
            if (!$assignedWh || $assignedWh->isSparePartsStock()) {
                return;
            }
        }
        $production->loadMissing(['client', 'supplier', 'origin', 'fishery', 'charge.supplier', 'charge.origin', 'charge.fishery']);

        $weight = $dp->weight ?? 0;
        $totalPrice = $dp->total_price ?? 0;
        $packages = $dp->nbr_box ?? 0;
        $supplierName = $production->supplier?->name ?? '';
        $clientName = $production->client?->name ?? '';

        $trackingNumber = $production->reception_tracking_number[0] ?? null;
        if (!$trackingNumber && $production->charge) {
            $trackingNumber = $production->charge->reception_tracking_number[0] ?? null;
        }

        $balanceDate = $production->date;
        if ($production->charge) {
            $balanceDate = $production->charge->date;
        }

        $originName = $production->origin?->name;
        $fisheryName = $production->fishery?->name;
        if ($production->charge) {
            if (!$originName) {
                $originName = $production->charge->origin?->name;
            }
            if (!$fisheryName) {
                $fisheryName = $production->charge->fishery?->name;
            }
            if (!$supplierName && $production->charge && $production->charge->supplier) {
                $supplierName = $production->charge->supplier->name;
            }
        }

        // 1. Primary Stock Operation
        if ($dp->warehouse_id && $dp->warehouse_operation && $dp->stockable_type && $dp->stockable_id) {
            if ($dp->warehouse_operation === 'stock_in') {
                WarehouseBalance::create([
                    'warehouse_id' => $dp->warehouse_id,
                    'stockable_type' => $dp->stockable_type,
                    'stockable_id' => $dp->stockable_id,
                    'reception_tracking_number' => $trackingNumber,
                    'warehouse_operation' => 'stock_in',
                    'date' => $balanceDate,
                    'total_weight' => $weight,
                    'remaining_weight' => $weight,
                    'total_price' => $totalPrice,
                    'unit_price' => $dp->unit_price ?? 0,
                    'package_count' => $packages,
                    'package_type_id' => $dp->package_type_id,
                    'supplier_name' => $supplierName ?: null,
                    'origin_name' => $originName,
                    'fishery_name' => $fisheryName,
                    'client_name' => $clientName ?: null,
                    'source_type' => 'DetailProduction',
                    'source_id' => $dp->id,
                    'is_finished' => false,
                ]);
            } else {
                $typeVariants = $this->morphTypeVariants($dp->stockable_type);
                $balances = WarehouseBalance::query()
                    ->where('warehouse_id', $dp->warehouse_id)
                    ->whereIn('stockable_type', $typeVariants)
                    ->where('stockable_id', $dp->stockable_id)
                    ->where('warehouse_operation', 'stock_in')
                    ->where('is_finished', false)
                    ->when($trackingNumber, fn ($q) => $q->where('reception_tracking_number', $trackingNumber))
                    ->orderBy('date', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $remainingOutWeight = (float) $weight;
                $remainingOutPkgs = (float) $packages;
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
                    $unitPrice = (float) ($dp->unit_price ?? $balance->unit_price ?? 0);
                    $splitTotal = $remainingOutWeight > 0
                        ? round($unitPrice * $deductWeight, 2)
                        : (float) $totalPrice;

                    WarehouseBalanceOperation::create([
                        'warehouse_balance_id' => $balance->id,
                        'date' => $production->date,
                        'weight' => $deductWeight,
                        'unit_price' => $unitPrice,
                        'total_price' => $splitTotal,
                        'package_count' => $deductPkgs,
                        'source_type' => 'DetailProduction',
                        'source_id' => $dp->id,
                        'client_name' => $clientName ?: null,
                    ]);
                    $balance->recalculateRemaining();

                    $remainingOutWeight = round($remainingOutWeight - $deductWeight, 2);
                    $remainingOutPkgs = round($remainingOutPkgs - $deductPkgs, 2);
                }
            }
        }

        // 2. Secondary Packaging Stock-out FIFO
        if ($skipImplicitPackagingDeduction === null) {
            $production->loadMissing('productionCategory');
            $skipImplicitPackagingDeduction = (bool) ($production->productionCategory?->enable_detail_package ?? false)
                && $production->detailProductionPackages()->whereNull('deleted_at')->exists();
        }

        $category = $dp->detailProductionCategory;
        if (!$skipImplicitPackagingDeduction && (!$category || $category->allow_secondary_packaging || $category->allow_package_type || $category->allow_nbr_box)) {
            $targetWarehouseId = null;
            if ($dp->warehouse_id && $dp->warehouse && !$dp->warehouse->isSparePartsStock()) {
                $targetWarehouseId = $dp->warehouse_id;
            }
            if (!$targetWarehouseId) {
                $effWarehouse = Warehouse::merchandise()->where('allow_production_effect', true)->first();
                if ($effWarehouse) {
                    $targetWarehouseId = $effWarehouse->id;
                }
            }

            $packageTypeId = $dp->package_type_id;
            $nbrBox = (float) ($dp->nbr_box ?? 0);
            if ($packageTypeId && $nbrBox > 0) {
                $rawDeductions = [];

                $directLinks = PackageTypeComponent::where('package_type_id', $packageTypeId)->get();
                foreach ($directLinks as $link) {
                    $rawDeductions[] = [
                        'package_type_id' => $link->target_package_type_id,
                        'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                    ];
                }

                $parentLinks = PackageTypeComponent::where('target_package_type_id', $packageTypeId)->get();
                foreach ($parentLinks as $link) {
                    $rawDeductions[] = [
                        'package_type_id' => $link->package_type_id,
                        'count' => $nbrBox * (float) ($link->multiplier ?? 1.0),
                    ];
                }

                $secConfig = PackageSecondaryConfig::getConfigForPackageAndDate($packageTypeId, $production->date);
                if ($secConfig) {
                    foreach ($secConfig->resolved_components as $comp) {
                        $cQte = (float) ($comp['qte'] ?? 0);
                        if ($cQte > 0) {
                            $cName = trim($comp['name'] ?? '');
                            $cKey = trim($comp['key'] ?? '');

                            $matchedPkg = null;
                            if ($cName !== '') {
                                $matchedPkg = PackageType::where('name_fr', 'LIKE', '%' . $cName . '%')
                                    ->orWhere('name_en', 'LIKE', '%' . $cName . '%')
                                    ->orWhere('name_es', 'LIKE', '%' . $cName . '%')
                                    ->first();
                            }
                            if (!$matchedPkg && $cKey !== '') {
                                $matchedPkg = PackageType::where('name_fr', 'LIKE', '%' . $cKey . '%')
                                    ->orWhere('name_en', 'LIKE', '%' . $cKey . '%')
                                    ->orWhere('name_es', 'LIKE', '%' . $cKey . '%')
                                    ->first();
                            }
                            if ($matchedPkg && $matchedPkg->id !== $packageTypeId) {
                                $rawDeductions[] = [
                                    'package_type_id' => $matchedPkg->id,
                                    'count' => $nbrBox * $cQte,
                                ];
                            }
                        }
                    }
                }

                if (empty($rawDeductions)) {
                    $rawDeductions[] = [
                        'package_type_id' => $packageTypeId,
                        'count' => $nbrBox,
                    ];
                }

                $groupedDeductions = [];
                foreach ($rawDeductions as $item) {
                    $pid = $item['package_type_id'];
                    if (!isset($groupedDeductions[$pid])) {
                        $groupedDeductions[$pid] = 0;
                    }
                    $groupedDeductions[$pid] += $item['count'];
                }

                foreach ($groupedDeductions as $pTypeId => $remainingToDeduct) {
                    $query = WarehouseBalance::where(function ($q) use ($pTypeId) {
                        $q->where(function ($q2) use ($pTypeId) {
                            $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                ->where('stockable_id', $pTypeId);
                        })->orWhere('package_type_id', $pTypeId);
                    })
                        ->whereHas('warehouse', fn ($w) => $w->merchandise())
                        ->where('warehouse_operation', 'stock_in')
                        ->where('is_finished', false);

                    if ($targetWarehouseId) {
                        $query->where('warehouse_id', $targetWarehouseId);
                    }

                    $packageBalances = $query->orderBy('date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    if ($packageBalances->isEmpty() && $targetWarehouseId) {
                        $packageBalances = WarehouseBalance::where(function ($q) use ($pTypeId) {
                            $q->where(function ($q2) use ($pTypeId) {
                                $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                                    ->where('stockable_id', $pTypeId);
                            })->orWhere('package_type_id', $pTypeId);
                        })
                            ->whereHas('warehouse', fn ($w) => $w->merchandise())
                            ->where('warehouse_operation', 'stock_in')
                            ->where('is_finished', false)
                            ->orderBy('date', 'asc')
                            ->orderBy('id', 'asc')
                            ->get();
                    }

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
                            'date' => $production->date,
                            'weight' => 0,
                            'unit_price' => $packageBalance->unit_price ?? 0,
                            'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                            'package_count' => $deductCount,
                            'source_type' => 'DetailProduction',
                            'source_id' => $dp->id,
                            'client_name' => $clientName ?: null,
                        ]);
                        $packageBalance->recalculateRemaining();
                        $remainingToDeduct -= $deductCount;
                    }
                }
            }
        }
    }

    private function processPackageWarehouseOperation(DetailProductionPackage $pkg, Production $production, ?User $actor = null): void
    {
        if (!$pkg->warehouse_id || (float) $pkg->consumed_quantity <= 0) {
            return;
        }

        $warehouse = Warehouse::whereNull('deleted_at')->find($pkg->warehouse_id);
        if (!$warehouse || !$warehouse->isMerchandiseStock()) {
            return;
        }

        $production->loadMissing(['client']);
        $productionTracking = $production->production_tracking_number[0] ?? null;
        $clientName = $production->client?->name ?? '';
        $ledger = app(StockLotLedgerService::class);

        $pTypeId = (int) $pkg->package_type_id;
        $remainingToDeduct = round((float) $pkg->consumed_quantity, 2);

        $packageBalances = WarehouseBalance::where(function ($q) use ($pTypeId) {
                $q->where(function ($q2) use ($pTypeId) {
                    $q2->whereIn('stockable_type', ['PackageType', 'App\\Models\\PackageType'])
                        ->where('stockable_id', $pTypeId);
                })->orWhere('package_type_id', $pTypeId);
            })
            ->where('warehouse_id', $pkg->warehouse_id)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->orderBy('date', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($packageBalances as $packageBalance) {
            if ($remainingToDeduct <= 0.001) {
                break;
            }
            $alreadyOut = (float) $packageBalance->operations()->whereNull('deleted_at')->sum('package_count');
            $avail = max(0.0, round((float) ($packageBalance->package_count ?? 0) - $alreadyOut, 2));
            if ($avail <= 0.001) {
                continue;
            }

            $deductCount = round(min($remainingToDeduct, $avail), 2);
            if (WarehouseBalance::normalizeStockableType((string) $packageBalance->stockable_type) === 'PackageType') {
                $ledger->recordExit([
                    'warehouse_balance_id' => $packageBalance->id,
                    'weight' => 0,
                    'package_count' => $deductCount,
                    'unit_price' => $packageBalance->unit_price ?? 0,
                    'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                    'movement_type' => StockLotMovement::TYPE_PRODUCTION_CONSUMPTION,
                    'movement_date' => $production->date,
                    'reference_code' => $productionTracking ?? "PROD-{$production->id}",
                    'source_type' => 'DetailProductionPackage',
                    'source_id' => $pkg->id,
                    'client_name' => $clientName ?: null,
                ], $actor);
            } else {
                WarehouseBalanceOperation::create([
                    'warehouse_balance_id' => $packageBalance->id,
                    'date' => $production->date,
                    'weight' => 0,
                    'unit_price' => $packageBalance->unit_price ?? 0,
                    'total_price' => round(($packageBalance->unit_price ?? 0) * $deductCount, 2),
                    'package_count' => $deductCount,
                    'source_type' => 'DetailProductionPackage',
                    'source_id' => $pkg->id,
                    'client_name' => $clientName ?: null,
                ]);
                $packageBalance->recalculateRemaining();
            }
            $remainingToDeduct = round($remainingToDeduct - $deductCount, 2);
        }
    }

    /**
     * Reverse both primary and secondary packaging warehouse operations for a Production.
     * Exact parity with ProductionController::reverseWarehouseOperations().
     */
    private function reverseWarehouseOperations(Production $production, ?User $actor = null): void
    {
        $ledger = app(StockLotLedgerService::class);
        $details = $production->detailProductions()->whereNull('deleted_at')->get();
        foreach ($details as $dp) {
            WarehouseBalance::where('source_type', 'DetailProduction')
                ->where('source_id', $dp->id)
                ->delete();

            $ops = WarehouseBalanceOperation::where('source_type', 'DetailProduction')
                ->where('source_id', $dp->id)
                ->get();
            foreach ($ops as $op) {
                $balance = $op->warehouseBalance;
                $op->delete();
                if ($balance) {
                    $balance->recalculateRemaining();
                }
            }
        }

        if (Schema::hasTable('detail_production_packages')) {
            $pkgRows = $production->detailProductionPackages()->whereNull('deleted_at')->get();
            foreach ($pkgRows as $pkg) {
                $reversals = $ledger->reverseBySource(
                    'DetailProductionPackage',
                    (int) $pkg->id,
                    "Production #{$production->id} reversed",
                    $actor
                );
                if (empty($reversals)) {
                    $ops = WarehouseBalanceOperation::where('source_type', 'DetailProductionPackage')
                        ->where('source_id', $pkg->id)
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
        }
    }

    /**
     * Compute and persist equilibrium fields on a Production.
     */
    private function computeEquilibrium(Production $production): void
    {
        $production->loadMissing(['charge.detailCharges.stockable', 'detailProductions.stockable']);

        $freshWeight = 0.0;
        if ($production->charge && $production->charge->detailCharges) {
            foreach ($production->charge->detailCharges as $dc) {
                if ($dc->deleted_at !== null) {
                    continue;
                }
                if ($this->normalizeMorphShort($dc->stockable_type) === 'FishType' && $dc->stockable && $dc->stockable->type === 'fresh') {
                    $freshWeight += (float) $dc->weight;
                }
            }
        }

        $frozenWeight = 0.0;
        $guanoWeight = 0.0;
        foreach ($production->detailProductions as $dp) {
            if ($dp->deleted_at !== null) {
                continue;
            }
            $short = $this->normalizeMorphShort($dp->stockable_type);
            if ($short === 'FishType' && $dp->stockable && $dp->stockable->type === 'frozen') {
                $frozenWeight += (float) $dp->weight;
            } elseif ($short === 'GuanoType') {
                $guanoWeight += (float) $dp->weight;
            }
        }

        $equilibrium = round(($frozenWeight + $guanoWeight) - $freshWeight, 2);
        $status = $equilibrium > 0 ? 'surplus' : ($equilibrium < 0 ? 'shortage' : 'balanced');

        $production->forceFill([
            'fresh_reception_weight' => round($freshWeight, 2),
            'frozen_production_weight' => round($frozenWeight, 2),
            'guano_production_weight' => round($guanoWeight, 2),
            'equilibrium' => $equilibrium,
            'equilibrium_status' => $status,
        ])->save();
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
            Log::warning('[ProductionDomainService] broadcastChangeAsActor failed: ' . $e->getMessage());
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
            $permissionKey = $permissionMap[$modelName] ?? 'production.view';
            if ($permissionKey === '') {
                $permissionKey = 'production.view';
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
                    Log::warning('[ProductionDomainService] Bulk WebPush dispatch failed: ' . $pe->getMessage());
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
            Log::warning('[ProductionDomainService] dispatchBulkConsolidatedSummary failed: ' . $e->getMessage());
        }
    }

    public function loadProductionRelations(Production $production): Production
    {
        $production->load(FishProcessTypeFilterHelper::withStockableMorph(
            self::PRODUCTION_RELATIONS,
            ['detailProductions.stockable', 'charge.detailCharges.stockable']
        ));

        return $production;
    }

    /**
     * Compute available remaining weight in a target merchandise warehouse for `stock_out` lines.
     */
    public function getAvailableStockOutWeight(
        int $warehouseId,
        string $stockableType,
        int $stockableId,
        ?string $trackingNumber = null,
        ?int $ignoreProductionId = null
    ): float {
        $typeVariants = $this->morphTypeVariants($stockableType);

        $balances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $stockableId)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->when($trackingNumber, fn ($q) => $q->where('reception_tracking_number', $trackingNumber))
            ->get(['id', 'remaining_weight']);

        $available = (float) $balances->sum(static fn (WarehouseBalance $b): float => max(0.0, (float) $b->remaining_weight));

        if ($ignoreProductionId !== null) {
            $detailIds = DetailProduction::query()
                ->where('production_id', $ignoreProductionId)
                ->whereNull('deleted_at')
                ->pluck('id');

            if ($detailIds->isNotEmpty()) {
                // Include any balances touched by the existing production even if currently marked is_finished=true
                $creditedWeight = (float) WarehouseBalanceOperation::query()
                    ->whereNull('deleted_at')
                    ->where('source_type', 'DetailProduction')
                    ->whereIn('source_id', $detailIds)
                    ->whereHas('warehouseBalance', function ($q) use ($warehouseId, $typeVariants, $stockableId, $trackingNumber): void {
                        $q->whereNull('deleted_at')
                            ->where('warehouse_id', $warehouseId)
                            ->whereIn('stockable_type', $typeVariants)
                            ->where('stockable_id', $stockableId)
                            ->where('warehouse_operation', 'stock_in')
                            ->when($trackingNumber, fn ($sub) => $sub->where('reception_tracking_number', $trackingNumber));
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
        ?string $trackingNumber = null,
        ?int $ignoreProductionId = null
    ): float {
        $typeVariants = $this->morphTypeVariants('PackageType');

        $balances = WarehouseBalance::query()
            ->whereNull('deleted_at')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('stockable_type', $typeVariants)
            ->where('stockable_id', $packageTypeId)
            ->where('warehouse_operation', 'stock_in')
            ->where('is_finished', false)
            ->when($trackingNumber, fn ($q) => $q->where('reception_tracking_number', $trackingNumber))
            ->get(['id', 'package_count']);

        $available = 0.0;
        foreach ($balances as $balance) {
            $outPkgs = (float) $balance->operations()->whereNull('deleted_at')->sum('package_count');
            $available += max(0.0, (float) ($balance->package_count ?? 0) - $outPkgs);
        }

        if ($ignoreProductionId !== null) {
            $detailIds = DetailProduction::query()
                ->where('production_id', $ignoreProductionId)
                ->whereNull('deleted_at')
                ->pluck('id');

            if ($detailIds->isNotEmpty()) {
                $creditedPkgs = (float) WarehouseBalanceOperation::query()
                    ->whereNull('deleted_at')
                    ->where('source_type', 'DetailProduction')
                    ->whereIn('source_id', $detailIds)
                    ->whereHas('warehouseBalance', function ($q) use ($warehouseId, $typeVariants, $packageTypeId, $trackingNumber): void {
                        $q->whereNull('deleted_at')
                            ->where('warehouse_id', $warehouseId)
                            ->whereIn('stockable_type', $typeVariants)
                            ->where('stockable_id', $packageTypeId)
                            ->where('warehouse_operation', 'stock_in')
                            ->when($trackingNumber, fn ($sub) => $sub->where('reception_tracking_number', $trackingNumber));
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
    private function productionGuardrails(): array
    {
        return (array) config('ai_mutations.production', [
            'currency' => 'MAD',
            'max_single_production_mad' => 5000000,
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
        if (!ProductionCategory::query()->whereNull('deleted_at')->whereKey((int) $data['production_category_id'])->exists()) {
            throw ValidationException::withMessages([
                'production_category_id' => ['The selected production_category_id does not exist.'],
            ]);
        }

        if (!empty($data['supplier_id']) && !Supplier::query()->whereNull('deleted_at')->whereKey((int) $data['supplier_id'])->exists()) {
            throw ValidationException::withMessages([
                'supplier_id' => ['The selected supplier_id does not exist.'],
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
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function validateDetailForeignKeys(array $detail, string $prefix): void
    {
        if (!DetailProductionCategory::query()->whereNull('deleted_at')->whereKey((int) $detail['detail_production_category_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.detail_production_category_id" => ['The selected detail_production_category_id does not exist.'],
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
     * @param array<int, string> $prodNums
     * @param array<int, string> $receptionNums
     * @param array<int, string> $onpNums
     * @param array<string, bool> $seenKeys
     * @return array{field: string, tracking_number: string}|null
     */
    private function detectIntraBatchConflict(
        int $categoryId,
        array $prodNums,
        array $receptionNums,
        array $onpNums,
        array $seenKeys
    ): ?array {
        foreach ($prodNums as $num) {
            if (isset($seenKeys["{$categoryId}:production:{$num}"])) {
                return ['field' => 'production_tracking_number', 'tracking_number' => $num];
            }
        }

        foreach ($receptionNums as $num) {
            if (isset($seenKeys["{$categoryId}:reception:{$num}"])) {
                return ['field' => 'reception_tracking_number', 'tracking_number' => $num];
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
     * @param array<int, array<int, array<string, mixed>>> $detailSets
     */
    private function assertStockOutAvailabilityWithinBatch(array $detailSets, ?string $trackingNumber): void
    {
        $accumulated = [];
        foreach ($detailSets as $details) {
            foreach ($details as $idx => $d) {
                if (($d['warehouse_operation'] ?? null) !== 'stock_out') {
                    continue;
                }
                if (empty($d['warehouse_id']) || empty($d['stockable_type']) || empty($d['stockable_id'])) {
                    continue;
                }
                $weight = (float) ($d['weight'] ?? 0);
                if ($weight <= 0) {
                    continue;
                }

                $whId = (int) $d['warehouse_id'];
                $sType = (string) $d['stockable_type'];
                $sId = (int) $d['stockable_id'];
                $available = $this->getAvailableStockOutWeight($whId, $sType, $sId, $trackingNumber);

                $key = "{$whId}:{$sType}:{$sId}:" . ($trackingNumber ?? '');
                $prior = $accumulated[$key] ?? 0.0;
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

                $accumulated[$key] = $projected;
            }
        }
    }

    private function assertPartnerPlafonds(
        ?int $supplierId,
        ?int $clientId,
        string $date,
        float $supplierAmount,
        float $clientAmount
    ): void {
        if ($supplierId !== null && $supplierId > 0) {
            $supplier = Supplier::query()->whereNull('deleted_at')->find($supplierId);
            if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                $check = $this->plafondService->checkSupplierPlafond($supplier, $date, $supplierAmount);
                if (!empty($check['is_blocked'])) {
                    throw ValidationException::withMessages([
                        'supplier_id' => [$check['message'] ?: 'Supplier plafond reached; production operation is blocked.'],
                    ]);
                }
            }
        }

        if ($clientId !== null && $clientId > 0) {
            $client = Client::query()->whereNull('deleted_at')->find($clientId);
            if ($client && $client->enable_plafond && $client->block_on_plafond) {
                $check = $this->plafondService->checkClientPlafond($client, $date, $clientAmount);
                if (!empty($check['is_blocked'])) {
                    throw ValidationException::withMessages([
                        'client_id' => [$check['message'] ?: 'Client plafond reached; production operation is blocked.'],
                    ]);
                }
            }
        }
    }

    private function computeSupplierPlafondDelta(Production $existing, Supplier $supplier, string $newDate, float $newTotalPrice): float
    {
        $oldSupplierId = $existing->supplier_id !== null ? (int) $existing->supplier_id : null;
        if ($oldSupplierId !== (int) $supplier->id || !$existing->date) {
            return round($newTotalPrice, 2);
        }

        $oldDate = Carbon::parse($existing->date);
        $targetDate = Carbon::parse($newDate);
        $mode = $supplier->plafond_mode ?: 'monthly';

        $samePeriod = $mode === 'yearly'
            ? ((int) $oldDate->year === (int) $targetDate->year)
            : ((int) $oldDate->year === (int) $targetDate->year && (int) $oldDate->month === (int) $targetDate->month);

        if (!$samePeriod) {
            return round($newTotalPrice, 2);
        }

        return max(0.0, round($newTotalPrice - (float) ($existing->total_price ?? 0), 2));
    }

    private function computeClientPlafondDelta(Production $existing, Client $client, string $newDate, float $newTotalPrice): float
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
     * @param array<int, array<string, mixed>> $packageDetails
     */
    private function hasWarehouseOperations(array $details, array $packageDetails = []): bool
    {
        foreach ($details as $d) {
            if (!empty($d['warehouse_id']) && !empty($d['warehouse_operation']) && !empty($d['stockable_type']) && !empty($d['stockable_id'])) {
                return true;
            }
            if (!empty($d['package_type_id']) && (float) ($d['nbr_box'] ?? 0) > 0) {
                return true;
            }
        }

        foreach ($packageDetails as $pkg) {
            if (!empty($pkg['warehouse_id']) && (float) ($pkg['consumed_quantity'] ?? $pkg['nbr_box'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    private function productionHasWarehouseOps(Production $production): bool
    {
        $detailIds = $production->detailProductions()->whereNull('deleted_at')->pluck('id');
        if ($detailIds->isNotEmpty()) {
            $hasBalances = WarehouseBalance::query()
                ->where('source_type', 'DetailProduction')
                ->whereIn('source_id', $detailIds)
                ->exists();

            if ($hasBalances) {
                return true;
            }

            if (WarehouseBalanceOperation::query()
                ->where('source_type', 'DetailProduction')
                ->whereIn('source_id', $detailIds)
                ->exists()) {
                return true;
            }
        }

        if (Schema::hasTable('detail_production_packages')) {
            $pkgIds = $production->detailProductionPackages()->whereNull('deleted_at')->pluck('id');
            if ($pkgIds->isNotEmpty()) {
                return WarehouseBalanceOperation::query()
                    ->where('source_type', 'DetailProductionPackage')
                    ->whereIn('source_id', $pkgIds)
                    ->exists();
            }
        }

        return false;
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
