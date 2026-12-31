<?php

namespace App\Services\Charges;

use App\Events\ModelChanged;
use App\Exceptions\ChargeConflictException;
use App\Models\AuditLog;
use App\Models\Charge;
use App\Models\ChargeCategory;
use App\Models\DetailCharge;
use App\Models\DetailChargeCategory;
use App\Models\Fishery;
use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Models\FiscalYearClosing;
use App\Models\GuanoType;
use App\Models\Notification;
use App\Models\Origin;
use App\Models\PackageType;
use App\Models\Production;
use App\Models\Ship;
use App\Models\Supplier;
use App\Models\Truck;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBalance;
use App\Models\WarehouseBalanceOperation;
use App\Rules\WarehouseStockScopeRule;
use App\Services\FishPriceService;
use App\Services\GuanoPriceService;
use App\Services\MoroccanTaxService;
use App\Services\PackagePriceService;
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

class ChargesDomainService
{
    use BroadcastsModelChanges;

    public const CHARGE_RELATIONS = [
        'chargeCategory',
        'supplier',
        'trucks',
        'fishery',
        'ship',
        'origin',
        'production.qualityControls',
        'supplierInvoice',
        'detailCharges.detailChargeCategory',
        'detailCharges.stockable',
        'detailCharges.warehouse',
        'detailCharges.packageType',
        'detailCharges.truck',
        'detailCharges.supplier',
    ];

    public const HEADER_ALLOWLIST = [
        'date',
        'charge_category_id',
        'supplier_id',
        'fishery_id',
        'ship_id',
        'origin_id',
        'description',
        'truck_ids',
        'reception_tracking_number',
        'tracking_onp_numbers',
        'tva_rate',
        'currency',
        'total_price',
        'total_weight',
        'total_weight_invoice',
        'tva_amount',
        'total_ttc',
        'details',
    ];

    public const DETAIL_ALLOWLIST = [
        'detail_charge_category_id',
        'article_description',
        'stockable_type',
        'stockable_id',
        'weight',
        'weight_invoice',
        'unit_price',
        'total_price',
        'package_type_id',
        'nbr_box',
        'warehouse_id',
        'warehouse_operation',
        'truck_id',
        'supplier_id',
    ];

    public function __construct(
        private ?MoroccanTaxService $taxService = null,
        private ?PlafondService $plafondService = null
    ) {
        $this->taxService ??= app(MoroccanTaxService::class);
        $this->plafondService ??= app(PlafondService::class);
    }

    /**
     * Compute a deterministic SHA-256 optimistic-concurrency version hash for a Charge.
     */
    public function computeChargeVersion(Charge $charge): string
    {
        $activeDetails = $charge->detailCharges()
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get([
                'id',
                'detail_charge_category_id',
                'stockable_type',
                'stockable_id',
                'weight',
                'weight_invoice',
                'unit_price',
                'total_price',
                'nbr_box',
                'package_type_id',
                'warehouse_id',
                'warehouse_operation',
                'updated_at',
            ]);

        $detailSnapshot = $activeDetails->map(function (DetailCharge $dc): array {
            return [
                'id' => (int) $dc->id,
                'detail_charge_category_id' => (int) $dc->detail_charge_category_id,
                'stockable_type' => $dc->stockable_type !== null ? (string) $dc->stockable_type : null,
                'stockable_id' => $dc->stockable_id !== null ? (int) $dc->stockable_id : null,
                'weight' => $this->formatDecimal($dc->weight ?? 0),
                'weight_invoice' => $dc->weight_invoice !== null ? $this->formatDecimal($dc->weight_invoice) : null,
                'unit_price' => $this->formatDecimal($dc->unit_price ?? 0),
                'total_price' => $this->formatDecimal($dc->total_price ?? 0),
                'nbr_box' => $this->formatDecimal($dc->nbr_box ?? 0),
                'package_type_id' => $dc->package_type_id !== null ? (int) $dc->package_type_id : null,
                'warehouse_id' => $dc->warehouse_id !== null ? (int) $dc->warehouse_id : null,
                'warehouse_operation' => $dc->warehouse_operation !== null ? (string) $dc->warehouse_operation : null,
                'updated_at' => $this->formatUtcTimestamp($dc->updated_at),
            ];
        })->values()->all();

        $payload = [
            'id' => (int) $charge->id,
            'updated_at' => $this->formatUtcTimestamp($charge->updated_at),
            'deleted_at' => $this->formatUtcTimestamp($charge->deleted_at),
            'date' => $charge->date ? Carbon::parse($charge->date)->toDateString() : null,
            'charge_category_id' => (int) $charge->charge_category_id,
            'supplier_id' => $charge->supplier_id !== null ? (int) $charge->supplier_id : null,
            'total_weight' => $this->formatDecimal($charge->total_weight ?? 0),
            'total_weight_invoice' => $this->formatDecimal($charge->total_weight_invoice ?? 0),
            'total_price' => $this->formatDecimal($charge->total_price ?? 0),
            'tva_rate' => $this->formatDecimal($charge->tva_rate ?? 0),
            'tva_amount' => $this->formatDecimal($charge->tva_amount ?? 0),
            'total_ttc' => $this->formatDecimal($charge->total_ttc ?? 0),
            'allow_invoice' => (bool) $charge->allow_invoice,
            'invoice_id' => $charge->invoice_id !== null ? (int) $charge->invoice_id : null,
            'detail_count' => count($detailSnapshot),
            'detail_charges' => $detailSnapshot,
        ];

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Assert that a Charge is mutable (not deleted, not invoiced, and optionally has no linked Production).
     *
     * @throws ValidationException
     */
    public function assertChargeMutable(Charge $charge, bool $requireDraftDetails = false): void
    {
        if ($charge->deleted_at !== null) {
            throw ValidationException::withMessages([
                'charge_id' => ["Charge #{$charge->id} has been cancelled/deleted and cannot be modified."],
            ]);
        }

        if ($charge->invoice_id !== null) {
            throw ValidationException::withMessages([
                'charge_id' => ["Charge #{$charge->id} is linked to supplier invoice #{$charge->invoice_id} and is locked."],
            ]);
        }

        if ($requireDraftDetails) {
            $hasProduction = Production::query()
                ->where('charge_id', $charge->id)
                ->whereNull('deleted_at')
                ->exists();

            if ($hasProduction) {
                throw ValidationException::withMessages([
                    'charge_id' => ["Charge #{$charge->id} is linked to an existing production record and cannot be modified or cancelled."],
                ]);
            }
        }
    }

    /**
     * Assert that the fiscal year for the given date is not closed.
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

        if (Schema::hasTable('fiscal_year_closings')) {
            $isClosed = FiscalYearClosing::query()
                ->where('year', $year)
                ->where('is_closed', true)
                ->whereNull('deleted_at')
                ->exists();

            if ($isClosed) {
                throw ValidationException::withMessages([
                    'date' => ["Fiscal year {$year} is closed and cannot accept charge mutations."],
                ]);
            }
        }
    }

    /**
     * Check for duplicate tracking numbers within the same charge_category_id across active charges.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    public function findDuplicateTrackingConflicts(array $input, ?int $ignoreChargeId = null): array
    {
        $categoryId = isset($input['charge_category_id']) && is_numeric($input['charge_category_id'])
            ? (int) $input['charge_category_id']
            : null;

        if ($categoryId === null || $categoryId <= 0) {
            return [];
        }

        $receptionNumbers = $this->normalizeTrackingList($input['reception_tracking_number'] ?? null);
        $onpNumbers = $this->normalizeTrackingList($input['tracking_onp_numbers'] ?? null);

        if (empty($receptionNumbers) && empty($onpNumbers)) {
            return [];
        }

        $query = Charge::query()
            ->whereNull('deleted_at')
            ->where('charge_category_id', $categoryId);

        if ($ignoreChargeId !== null) {
            $query->where('id', '!=', $ignoreChargeId);
        }

        $query->where(function ($outer) use ($receptionNumbers, $onpNumbers): void {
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
            'charge_category_id',
            'reception_tracking_number',
            'tracking_onp_numbers',
        ]);

        if ($matches->isEmpty()) {
            return [];
        }

        $conflicts = [];
        $seen = [];

        foreach ($matches as $match) {
            $matchReception = $this->normalizeTrackingList($match->reception_tracking_number);
            foreach ($receptionNumbers as $num) {
                if (in_array($num, $matchReception, true)) {
                    $key = "{$match->id}:reception:{$num}";
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        $conflicts[] = [
                            'charge_id' => (int) $match->id,
                            'field' => 'reception_tracking_number',
                            'tracking_number' => $num,
                            'date' => $match->date?->format('Y-m-d'),
                            'supplier_id' => $match->supplier_id !== null ? (int) $match->supplier_id : null,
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
                            'charge_id' => (int) $match->id,
                            'field' => 'tracking_onp_numbers',
                            'tracking_number' => $num,
                            'date' => $match->date?->format('Y-m-d'),
                            'supplier_id' => $match->supplier_id !== null ? (int) $match->supplier_id : null,
                        ];
                    }
                }
            }
        }

        return $conflicts;
    }

    /**
     * Validate, normalize, and server-side recompute all charge header and line totals.
     * NEVER trusts client-supplied line/header totals (`total_price`, `tva_amount`, `total_ttc`).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function normalizeAndComputeCharge(array $input, bool $allowClientTvaOverride = true, ?int $ignoreChargeId = null): array
    {
        $guardrails = $this->chargeGuardrails();
        $requiredCurrency = strtoupper((string) ($guardrails['currency'] ?? 'MAD'));

        if (array_key_exists('currency', $input) && $input['currency'] !== null && trim((string) $input['currency']) !== '') {
            $currency = strtoupper(trim((string) $input['currency']));
            if ($currency !== $requiredCurrency) {
                throw ValidationException::withMessages([
                    'currency' => ["Unsupported currency '{$currency}'. Charges strictly require '{$requiredCurrency}'."],
                ]);
            }
        }

        $maxLines = max(1, (int) ($guardrails['max_line_items'] ?? 50));
        $maxUnitPrice = (float) ($guardrails['max_unit_price_mad'] ?? 100000);
        $maxWeight = (float) ($guardrails['max_weight_kg'] ?? 500000);
        $maxSingleChargeMad = (float) ($guardrails['max_single_charge_mad'] ?? 5000000);

        $validator = Validator::make($input, [
            'date' => 'required|date|before_or_equal:today',
            'charge_category_id' => 'required|integer|min:1',
            'reception_tracking_number' => 'nullable|array',
            'reception_tracking_number.*' => 'nullable|string|max:120',
            'tracking_onp_numbers' => 'nullable|array',
            'tracking_onp_numbers.*' => 'nullable|string|max:120',
            'fishery_id' => 'nullable|integer|min:1',
            'ship_id' => 'nullable|integer|min:1',
            'origin_id' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:1000',
            'supplier_id' => 'nullable|integer|min:1',
            'truck_ids' => 'nullable|array',
            'truck_ids.*' => 'integer|min:1',
            'tva_rate' => 'nullable|numeric|min:0|max:100',
            'total_price' => 'nullable|numeric|min:0',
            'total_weight' => 'nullable|numeric|min:0',
            'total_weight_invoice' => 'nullable|numeric|min:0',
            'tva_amount' => 'nullable|numeric|min:0',
            'total_ttc' => 'nullable|numeric|min:0',
            'details' => ['required', 'array', 'min:1', "max:{$maxLines}"],
            'details.*.detail_charge_category_id' => 'required|integer|min:1',
            'details.*.article_description' => 'nullable|string|max:1000',
            'details.*.stockable_type' => 'nullable|string|max:120',
            'details.*.stockable_id' => 'nullable|integer|min:1',
            'details.*.weight' => ['nullable', 'numeric', 'min:0', "max:{$maxWeight}"],
            'details.*.unit_price' => ['nullable', 'numeric', 'min:0', "max:{$maxUnitPrice}"],
            'details.*.total_price' => 'nullable|numeric|min:0',
            'details.*.weight_invoice' => ['nullable', 'numeric', 'min:0', "max:{$maxWeight}"],
            'details.*.package_type_id' => 'nullable|integer|min:1',
            'details.*.nbr_box' => 'nullable|numeric|min:0',
            'details.*.warehouse_id' => ['nullable', 'integer', 'min:1', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'details.*.warehouse_operation' => ['nullable', 'string', Rule::in(['stock_in', 'stock_out'])],
            'details.*.truck_id' => 'nullable|integer|min:1',
            'details.*.supplier_id' => 'nullable|integer|min:1',
        ]);

        $validated = $validator->validate();
        $this->validateHeaderForeignKeys($validated);

        $grandfatheredPairs = $ignoreChargeId !== null
            ? DetailStockRegimeValidator::buildGrandfatheredPairs(
                DetailCharge::query()
                    ->where('charge_id', $ignoreChargeId)
                    ->whereNull('deleted_at')
                    ->get(['detail_charge_category_id', 'warehouse_id']),
                'detail_charge_category_id'
            )
            : [];
        DetailStockRegimeValidator::validateDetails(
            $validated['details'],
            DetailChargeCategory::class,
            'detail_charge_category_id',
            $grandfatheredPairs
        );

        $date = Carbon::parse((string) $validated['date'])->toDateString();
        $receptionTracking = $this->normalizeTrackingList($validated['reception_tracking_number'] ?? null);
        $onpTracking = $this->normalizeTrackingList($validated['tracking_onp_numbers'] ?? null);
        $truckIds = array_values(array_unique(array_map('intval', (array) ($validated['truck_ids'] ?? []))));

        $warnings = [];
        $overriddenFields = [];
        $normalizedDetails = [];
        $fishPriceCheckDetails = [];
        $totalWeight = 0.0;
        $totalWeightInvoice = 0.0;
        $totalPrice = 0.0;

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
                $this->assertStockableExists($stockableType, $stockableId, "details.{$idx}");
            }

            $fishPriceCheckDetails[$idx] = [
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableType !== null ? $stockableId : null,
                'unit_price' => $rawDetail['unit_price'] ?? null,
            ];

            $weight = isset($rawDetail['weight']) && $rawDetail['weight'] !== ''
                ? round((float) $rawDetail['weight'], 2)
                : 0.0;
            $unitPrice = isset($rawDetail['unit_price']) && $rawDetail['unit_price'] !== ''
                ? round((float) $rawDetail['unit_price'], 2)
                : 0.0;
            $nbrBox = isset($rawDetail['nbr_box']) && $rawDetail['nbr_box'] !== ''
                ? round((float) $rawDetail['nbr_box'], 2)
                : 0.0;

            $hasExplicitWeightInvoice = array_key_exists('weight_invoice', $rawDetail)
                && $rawDetail['weight_invoice'] !== null
                && $rawDetail['weight_invoice'] !== '';
            $weightInvoice = $hasExplicitWeightInvoice
                ? round((float) $rawDetail['weight_invoice'], 2)
                : ($weight > 0 ? $weight : null);

            if ($weight > 0 && $unitPrice > 0) {
                $computedLineTotal = round($weight * $unitPrice, 2);
            } elseif ($nbrBox > 0 && $unitPrice > 0 && $weight <= 0) {
                $computedLineTotal = round($nbrBox * $unitPrice, 2);
            } else {
                $computedLineTotal = 0.0;
            }

            if (array_key_exists('total_price', $rawDetail) && $rawDetail['total_price'] !== null && $rawDetail['total_price'] !== '') {
                $clientLineTotal = round((float) $rawDetail['total_price'], 2);
                if (abs($clientLineTotal - $computedLineTotal) > 0.01) {
                    $lineNo = $idx + 1;
                    $warnings[] = "Line {$lineNo} client total_price ({$clientLineTotal} MAD) ignored; server recomputed {$computedLineTotal} MAD.";
                    $overriddenFields[] = "details.{$idx}.total_price";
                }
            }

            $warehouseId = isset($rawDetail['warehouse_id']) ? (int) $rawDetail['warehouse_id'] : null;
            $warehouseOp = isset($rawDetail['warehouse_operation']) && trim((string) $rawDetail['warehouse_operation']) !== ''
                ? trim((string) $rawDetail['warehouse_operation'])
                : null;

            $normalizedDetails[] = [
                'detail_charge_category_id' => (int) $rawDetail['detail_charge_category_id'],
                'article_description' => isset($rawDetail['article_description']) && trim((string) $rawDetail['article_description']) !== ''
                    ? trim((string) $rawDetail['article_description'])
                    : null,
                'stockable_type' => $stockableType,
                'stockable_id' => $stockableType !== null ? $stockableId : null,
                'weight' => $weight,
                'weight_invoice' => $weightInvoice,
                'unit_price' => $unitPrice,
                'total_price' => $computedLineTotal,
                'package_type_id' => isset($rawDetail['package_type_id']) ? (int) $rawDetail['package_type_id'] : null,
                'nbr_box' => $nbrBox,
                'warehouse_id' => $warehouseId,
                'warehouse_operation' => $warehouseOp,
                'truck_id' => isset($rawDetail['truck_id']) ? (int) $rawDetail['truck_id'] : null,
                'supplier_id' => isset($rawDetail['supplier_id']) ? (int) $rawDetail['supplier_id'] : null,
            ];

            $totalWeight = round($totalWeight + $weight, 2);
            $totalWeightInvoice = round($totalWeightInvoice + ($weightInvoice ?? $weight), 2);
            $totalPrice = round($totalPrice + $computedLineTotal, 2);
        }

        $grandfatheredFishPrices = [];
        $grandfatheredGuanoPrices = [];
        $grandfatheredPackagePrices = [];
        if ($ignoreChargeId !== null) {
            $existingCharge = Charge::query()
                ->whereNull('deleted_at')
                ->find($ignoreChargeId, ['id', 'charge_category_id', 'date']);
            $existingDateYmd = $existingCharge?->date ? Carbon::parse($existingCharge->date)->toDateString() : null;
            $existingDetails = DetailCharge::query()
                ->where('charge_id', $ignoreChargeId)
                ->whereNull('deleted_at')
                ->get(['stockable_type', 'stockable_id', 'unit_price']);
            $grandfatheredFishPrices = FishPriceService::buildGrandfatheredFishPriceMultiset(
                $existingDetails,
                'charge',
                $existingCharge?->charge_category_id !== null ? (int) $existingCharge->charge_category_id : null,
                $existingDateYmd,
                (int) $validated['charge_category_id'],
                $date
            );
            $grandfatheredGuanoPrices = GuanoPriceService::buildGrandfatheredGuanoPriceMultiset(
                $existingDetails,
                'charge',
                $existingCharge?->charge_category_id !== null ? (int) $existingCharge->charge_category_id : null,
                $existingDateYmd,
                (int) $validated['charge_category_id'],
                $date
            );
            $grandfatheredPackagePrices = PackagePriceService::buildGrandfatheredPackagePriceMultiset(
                $existingDetails,
                'purchase_unit_price',
                $existingDateYmd,
                $date
            );
        }
        FishPriceService::assertReadonlyFishPrices(
            $fishPriceCheckDetails,
            'charge',
            (int) $validated['charge_category_id'],
            $date,
            $grandfatheredFishPrices
        );
        GuanoPriceService::assertReadonlyGuanoPrices(
            $fishPriceCheckDetails,
            'charge',
            (int) $validated['charge_category_id'],
            $date,
            $grandfatheredGuanoPrices
        );
        PackagePriceService::assertReadonlyPackagePrices(
            $fishPriceCheckDetails,
            'purchase_unit_price',
            $date,
            $grandfatheredPackagePrices
        );

        if ($totalWeight > $maxWeight) {
            throw ValidationException::withMessages([
                'details' => ["Total charge weight ({$totalWeight} kg) exceeds the maximum allowed ({$maxWeight} kg)."],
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

        $tax = $this->taxService->calculateTaxForAmount($totalPrice, 'charge', 'local', $explicitTvaRate);
        $computedTvaRate = round((float) $tax['tva_rate'], 2);
        $computedTvaAmount = round((float) $tax['tva_amount'], 2);
        $computedTotalTtc = round((float) $tax['total_ttc'], 2);

        if ($computedTotalTtc > $maxSingleChargeMad) {
            throw ValidationException::withMessages([
                'details' => ["Recomputed total TTC ({$computedTotalTtc} MAD) exceeds max_single_charge_mad ({$maxSingleChargeMad} MAD)."],
            ]);
        }

        $clientHeaderComparisons = [
            'total_weight' => $totalWeight,
            'total_weight_invoice' => $totalWeightInvoice,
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
            'charge_category_id' => (int) $validated['charge_category_id'],
            'reception_tracking_number' => !empty($receptionTracking) ? $receptionTracking : null,
            'tracking_onp_numbers' => !empty($onpTracking) ? $onpTracking : null,
            'fishery_id' => isset($validated['fishery_id']) ? (int) $validated['fishery_id'] : null,
            'ship_id' => isset($validated['ship_id']) ? (int) $validated['ship_id'] : null,
            'origin_id' => isset($validated['origin_id']) ? (int) $validated['origin_id'] : null,
            'description' => isset($validated['description']) && trim((string) $validated['description']) !== ''
                ? trim((string) $validated['description'])
                : null,
            'supplier_id' => isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null,
            'total_weight' => $totalWeight,
            'total_weight_invoice' => $totalWeightInvoice,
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
                'total_weight_invoice' => $totalWeightInvoice,
                'total_price' => $totalPrice,
                'tva_rate' => $computedTvaRate,
                'tva_amount' => $computedTvaAmount,
                'total_ttc' => $computedTotalTtc,
            ],
            'tax' => $tax,
            'warnings' => $warnings,
            'overridden_fields' => array_values(array_unique($overriddenFields)),
            'client_totals_overridden' => !empty($overriddenFields),
        ];
    }

    /**
     * Create a new draft Charge (`allow_invoice = false, invoice_id = null`), its DetailCharge rows,
     * and merchandise WarehouseBalance/WarehouseBalanceOperation rows atomically.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createDraftCharge(array $payload, User $actor, array $options = []): array
    {
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);
        $extraSupplierAmount = round((float) ($options['extra_supplier_amount'] ?? 0.0), 2);

        if (array_key_exists('allow_invoice', $payload) || array_key_exists('invoice_id', $payload)) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['Direct setting of allow_invoice or invoice_id is prohibited when creating a draft charge.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeCharge($payload, $allowClientTvaOverride);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearOpen($header['date']);

        $conflicts = $this->findDuplicateTrackingConflicts($header);
        if (!empty($conflicts)) {
            $first = $conflicts[0];
            throw ValidationException::withMessages([
                $first['field'] => [
                    "Duplicate tracking number '{$first['tracking_number']}' detected in existing charge #{$first['charge_id']}.",
                ],
            ]);
        }

        if (!empty($header['supplier_id'])) {
            $supplier = Supplier::query()->whereNull('deleted_at')->find((int) $header['supplier_id']);
            if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                $plafondCheck = $this->plafondService->checkSupplierPlafond(
                    $supplier,
                    $header['date'],
                    round((float) $totals['total_price'] + $extraSupplierAmount, 2)
                );
                if (!empty($plafondCheck['is_blocked'])) {
                    throw ValidationException::withMessages([
                        'supplier_id' => [$plafondCheck['message'] ?: 'Supplier plafond reached; charge creation is blocked.'],
                    ]);
                }
            }
        }

        $warehouseTouched = $this->hasWarehouseOperations($normalized['details']);

        /** @var Charge $charge */
        $charge = self::withoutObserverBroadcast(
            ['Charge', 'DetailCharge', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($useTransaction, $header, $totals, $normalized): Charge {
                return $this->runInOptionalTransaction($useTransaction, function () use ($header, $totals, $normalized): Charge {
                    $charge = Charge::create([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'total_weight' => $totals['total_weight'],
                        'total_weight_invoice' => $totals['total_weight_invoice'],
                        'charge_category_id' => $header['charge_category_id'],
                        'reception_tracking_number' => $header['reception_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'description' => $header['description'],
                        'supplier_id' => $header['supplier_id'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ]);

                    if (!empty($normalized['truck_ids'])) {
                        $charge->trucks()->sync($normalized['truck_ids']);
                    }

                    $charge->load(['supplier', 'origin', 'fishery']);

                    foreach ($normalized['details'] as $detail) {
                        $dc = $charge->detailCharges()->create($detail);
                        $this->processWarehouseOperation($dc, $charge);
                    }

                    $charge->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_weight_invoice' => $totals['total_weight_invoice'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    return $charge;
                });
            }
        );

        $charge->refresh();
        $this->loadChargeRelations($charge);
        PackagePriceService::attachChargeMismatches($charge);
        $afterData = $charge->toArray();
        $version = $this->computeChargeVersion($charge);

        if (!$skipBroadcast) {
            $chargeId = (int) $charge->id;
            TransactionAfterCommit::run(null, function () use ($actor, $chargeId, $afterData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Charge', 'created', $chargeId, $afterData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $chargeId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Charge', 'created', (int) $charge->id, [], $afterData);
        }

        return [
            'charge' => $charge,
            'before' => null,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Update an un-invoiced draft Charge, reversing old warehouse ops and re-applying new lines atomically.
     * Cannot flip `allow_invoice` directly (only `submitDraftCharge` may set `allow_invoice = true`).
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ChargeConflictException
     */
    public function updateDraftCharge(Charge $charge, array $payload, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);

        if (array_key_exists('allow_invoice', $payload) || array_key_exists('invoice_id', $payload)) {
            throw ValidationException::withMessages([
                'allow_invoice' => ['allow_invoice cannot be modified via update_draft_charge; use submit_draft_charge instead.'],
            ]);
        }

        $normalized = $this->normalizeAndComputeCharge($payload, $allowClientTvaOverride, (int) $charge->id);
        $header = $normalized['header'];
        $totals = $normalized['totals'];

        $this->assertFiscalYearOpen($header['date']);

        $txResult = self::withoutObserverBroadcast(
            ['Charge', 'DetailCharge', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($charge, $expectedVersion, $useTransaction, $header, $totals, $normalized): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($charge, $expectedVersion, $header, $totals, $normalized): array {
                    /** @var Charge $locked */
                    $locked = Charge::withTrashed()->where('id', $charge->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeChargeVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ChargeConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertChargeMutable($locked, true);

                    if ($locked->date) {
                        $this->assertFiscalYearOpen($locked->date->toDateString());
                    }

                    $conflicts = $this->findDuplicateTrackingConflicts($header, (int) $locked->id);
                    if (!empty($conflicts)) {
                        $first = $conflicts[0];
                        throw ValidationException::withMessages([
                            $first['field'] => [
                                "Duplicate tracking number '{$first['tracking_number']}' conflicts with charge #{$first['charge_id']}.",
                            ],
                        ]);
                    }

                    if (!empty($header['supplier_id'])) {
                        $supplier = Supplier::query()->whereNull('deleted_at')->find((int) $header['supplier_id']);
                        if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                            $delta = $this->computeSupplierPlafondDelta($locked, $supplier, $header['date'], (float) $totals['total_price']);
                            $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $header['date'], $delta);
                            if (!empty($plafondCheck['is_blocked'])) {
                                throw ValidationException::withMessages([
                                    'supplier_id' => [$plafondCheck['message'] ?: 'Supplier plafond reached; charge update is blocked.'],
                                ]);
                            }
                        }
                    }

                    $this->loadChargeRelations($locked);
                    $oldData = $locked->toArray();
                    $hadWarehouseOps = $this->chargeHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked);
                    $locked->detailCharges()->delete();

                    $locked->update([
                        'date' => $header['date'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'total_weight' => $totals['total_weight'],
                        'total_weight_invoice' => $totals['total_weight_invoice'],
                        'charge_category_id' => $header['charge_category_id'],
                        'reception_tracking_number' => $header['reception_tracking_number'],
                        'tracking_onp_numbers' => $header['tracking_onp_numbers'],
                        'fishery_id' => $header['fishery_id'],
                        'ship_id' => $header['ship_id'],
                        'origin_id' => $header['origin_id'],
                        'description' => $header['description'],
                        'supplier_id' => $header['supplier_id'],
                        'allow_invoice' => false,
                    ]);

                    $locked->trucks()->sync($normalized['truck_ids']);
                    $locked->load(['supplier', 'origin', 'fishery']);

                    foreach ($normalized['details'] as $detail) {
                        $dc = $locked->detailCharges()->create($detail);
                        $this->processWarehouseOperation($dc, $locked);
                    }

                    $locked->forceFill([
                        'total_weight' => $totals['total_weight'],
                        'total_weight_invoice' => $totals['total_weight_invoice'],
                        'total_price' => $totals['total_price'],
                        'tva_rate' => $totals['tva_rate'],
                        'tva_amount' => $totals['tva_amount'],
                        'total_ttc' => $totals['total_ttc'],
                        'allow_invoice' => false,
                        'invoice_id' => null,
                    ])->save();

                    return [
                        'charge' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $hadWarehouseOps || $this->hasWarehouseOperations($normalized['details']),
                    ];
                });
            }
        );

        /** @var Charge $updated */
        $updated = $txResult['charge'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        $updated->refresh();
        $this->loadChargeRelations($updated);
        PackagePriceService::attachChargeMismatches($updated);
        $afterData = $updated->toArray();
        $version = $this->computeChargeVersion($updated);

        if (!$skipBroadcast) {
            $chargeId = (int) $updated->id;
            TransactionAfterCommit::run(null, function () use ($actor, $chargeId, $afterData, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Charge', 'updated', $chargeId, $afterData, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $chargeId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Charge', 'updated', (int) $updated->id, $oldData, $afterData);
        }

        return [
            'charge' => $updated,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
            'totals' => $totals,
            'warnings' => $normalized['warnings'],
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Submit a draft Charge (`allow_invoice = false -> true`), making it eligible for future manual
     * SupplierInvoice grouping. NEVER creates a SupplierInvoice or payment.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ChargeConflictException
     */
    public function submitDraftCharge(Charge $charge, User $actor, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);

        $txResult = self::withoutObserverBroadcast(['Charge'], function () use ($charge, $expectedVersion, $useTransaction): array {
            return $this->runInOptionalTransaction($useTransaction, function () use ($charge, $expectedVersion): array {
                /** @var Charge $locked */
                $locked = Charge::withTrashed()->where('id', $charge->id)->lockForUpdate()->firstOrFail();

                if ($expectedVersion !== null && $expectedVersion !== '') {
                    $actualVersion = $this->computeChargeVersion($locked);
                    if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                        throw new ChargeConflictException(
                            (int) $locked->id,
                            (string) $expectedVersion,
                            $actualVersion
                        );
                    }
                }

                $this->assertChargeMutable($locked, false);

                if ((bool) $locked->allow_invoice) {
                    throw ValidationException::withMessages([
                        'charge_id' => ["Charge #{$locked->id} is already submitted for invoicing."],
                    ]);
                }

                $activeDetails = $locked->detailCharges()->whereNull('deleted_at')->get();
                if ($activeDetails->isEmpty()) {
                    throw ValidationException::withMessages([
                        'charge_id' => ["Charge #{$locked->id} has no active detail lines and cannot be submitted."],
                    ]);
                }

                $dateStr = $locked->date ? $locked->date->toDateString() : now()->toDateString();
                $this->assertFiscalYearOpen($dateStr);

                $this->loadChargeRelations($locked);
                $oldData = $locked->toArray();
                $previousTotalPrice = (float) ($locked->total_price ?? 0);

                $sumWeight = round((float) $activeDetails->sum('weight'), 2);
                $sumWeightInvoice = round((float) $activeDetails->sum(function (DetailCharge $dc): float {
                    return $dc->weight_invoice !== null ? (float) $dc->weight_invoice : (float) ($dc->weight ?? 0);
                }), 2);
                $sumPrice = round((float) $activeDetails->sum(function (DetailCharge $dc): float {
                    $w = (float) ($dc->weight ?? 0);
                    $up = (float) ($dc->unit_price ?? 0);
                    $nbr = (float) ($dc->nbr_box ?? 0);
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
                    'charge',
                    'local',
                    $locked->tva_rate !== null ? (float) $locked->tva_rate : null
                );

                if ($locked->supplier_id) {
                    $supplier = Supplier::query()->whereNull('deleted_at')->find((int) $locked->supplier_id);
                    if ($supplier && $supplier->enable_plafond && $supplier->block_on_plafond) {
                        $delta = max(0.0, round($sumPrice - $previousTotalPrice, 2));
                        $plafondCheck = $this->plafondService->checkSupplierPlafond($supplier, $dateStr, $delta);
                        if (!empty($plafondCheck['is_blocked'])) {
                            throw ValidationException::withMessages([
                                'supplier_id' => [$plafondCheck['message'] ?: 'Supplier plafond reached; charge submission is blocked.'],
                            ]);
                        }
                    }
                }

                $locked->forceFill([
                    'total_weight' => $sumWeight,
                    'total_weight_invoice' => $sumWeightInvoice,
                    'total_price' => $sumPrice,
                    'tva_rate' => round((float) $tax['tva_rate'], 2),
                    'tva_amount' => round((float) $tax['tva_amount'], 2),
                    'total_ttc' => round((float) $tax['total_ttc'], 2),
                    'allow_invoice' => true,
                ])->save();

                return [
                    'charge' => $locked,
                    'old_data' => $oldData,
                ];
            });
        });

        /** @var Charge $submitted */
        $submitted = $txResult['charge'];
        $oldData = $txResult['old_data'];

        $submitted->refresh();
        $this->loadChargeRelations($submitted);
        PackagePriceService::attachChargeMismatches($submitted);
        $afterData = $submitted->toArray();
        $version = $this->computeChargeVersion($submitted);

        if (!$skipBroadcast) {
            $chargeId = (int) $submitted->id;
            TransactionAfterCommit::run(null, function () use ($actor, $chargeId, $afterData, $oldData): void {
                $this->broadcastChangeAsActor($actor, 'Charge', 'updated', $chargeId, $afterData, $oldData);
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog($actor, 'Charge', 'updated', (int) $submitted->id, $oldData, $afterData);
        }

        return [
            'charge' => $submitted,
            'before' => $oldData,
            'after' => $afterData,
            'version' => $version,
        ];
    }

    /**
     * Cancel (soft-delete) an un-invoiced Charge with no linked Production,
     * reversing its merchandise warehouse operations atomically. NEVER uses forceDelete().
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     * @throws ChargeConflictException
     */
    public function cancelDraftCharge(Charge $charge, User $actor, ?string $reason = null, array $options = []): array
    {
        $expectedVersion = $options['expected_version'] ?? null;
        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $skipAuditLog = (bool) ($options['skip_audit_log'] ?? false);
        $useTransaction = (bool) ($options['use_transaction'] ?? true);
        $cleanReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        $txResult = self::withoutObserverBroadcast(
            ['Charge', 'DetailCharge', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($charge, $expectedVersion, $useTransaction, $cleanReason): array {
                return $this->runInOptionalTransaction($useTransaction, function () use ($charge, $expectedVersion, $cleanReason): array {
                    /** @var Charge $locked */
                    $locked = Charge::withTrashed()->where('id', $charge->id)->lockForUpdate()->firstOrFail();

                    if ($expectedVersion !== null && $expectedVersion !== '') {
                        $actualVersion = $this->computeChargeVersion($locked);
                        if (!hash_equals((string) $expectedVersion, $actualVersion)) {
                            throw new ChargeConflictException(
                                (int) $locked->id,
                                (string) $expectedVersion,
                                $actualVersion
                            );
                        }
                    }

                    $this->assertChargeMutable($locked, true);

                    if ($locked->date) {
                        $this->assertFiscalYearOpen($locked->date->toDateString());
                    }

                    $this->loadChargeRelations($locked);
                    $oldData = $locked->toArray();
                    if ($cleanReason !== null) {
                        $oldData['cancellation_reason'] = $cleanReason;
                    }

                    $warehouseTouched = $this->chargeHasWarehouseOps($locked);

                    $this->reverseWarehouseOperations($locked);
                    $locked->delete();

                    return [
                        'charge' => $locked,
                        'old_data' => $oldData,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var Charge $cancelled */
        $cancelled = $txResult['charge'];
        $oldData = $txResult['old_data'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!$skipBroadcast) {
            $chargeId = (int) $cancelled->id;
            TransactionAfterCommit::run(null, function () use ($actor, $chargeId, $oldData, $warehouseTouched): void {
                $this->broadcastChangeAsActor($actor, 'Charge', 'deleted', $chargeId, $oldData);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', $chargeId);
                }
            });
        } elseif (!$skipAuditLog) {
            $this->recordDirectAuditLog(
                $actor,
                'Charge',
                'deleted',
                (int) $cancelled->id,
                $oldData,
                $cleanReason !== null ? ['cancellation_reason' => $cleanReason] : []
            );
        }

        return [
            'charge' => $cancelled,
            'before' => $oldData,
            'after' => null,
            'deleted' => true,
            'reason' => $cleanReason,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Atomically create multiple draft Charges inside ONE DB::transaction (D14 all-or-nothing).
     * Validates all items, intra-batch & DB tracking duplicates, max_bulk_total_mad, and
     * per-supplier cumulative plafond before writing any record.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function createBulkDraftCharges(array $items, User $actor, string $duplicatePolicy = 'reject', array $options = []): array
    {
        $policy = strtolower(trim($duplicatePolicy));
        if (!in_array($policy, ['reject', 'skip'], true)) {
            throw ValidationException::withMessages([
                'duplicate_policy' => ["Invalid duplicate_policy '{$duplicatePolicy}'. Allowed: reject, skip."],
            ]);
        }

        $guardrails = $this->chargeGuardrails();
        $maxBulkItems = max(0, (int) ($guardrails['max_bulk_items'] ?? 0)); // 0 or negative = unlimited record count
        $maxBulkTotalMad = (float) ($guardrails['max_bulk_total_mad'] ?? 25000000);

        if (empty($items)) {
            throw ValidationException::withMessages([
                'items' => ['Bulk draft charge creation requires a non-empty items array.'],
            ]);
        }

        if ($maxBulkItems > 0 && count($items) > $maxBulkItems) {
            throw ValidationException::withMessages([
                'items' => ["Bulk draft charge creation cannot exceed {$maxBulkItems} items per request."],
            ]);
        }

        $skipBroadcast = (bool) ($options['skip_broadcast'] ?? $options['suppress_broadcast'] ?? false);
        $allowClientTvaOverride = (bool) ($options['allow_client_tva_override'] ?? true);

        $preparedItems = [];
        $skippedDuplicates = [];
        $seenBatchKeys = [];
        $combinedTotalTtc = 0.0;
        $combinedTotalPrice = 0.0;
        $combinedTotalWeight = 0.0;
        $combinedTotalWeightInvoice = 0.0;
        $warnings = [];
        $supplierAccumulated = [];

        foreach (array_values($items) as $idx => $rawItem) {
            if (!is_array($rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}" => ['Each bulk charge item must be an object.'],
                ]);
            }

            if (array_key_exists('allow_invoice', $rawItem) || array_key_exists('invoice_id', $rawItem)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.allow_invoice" => ['Direct setting of allow_invoice or invoice_id is prohibited.'],
                ]);
            }

            try {
                $normalized = $this->normalizeAndComputeCharge($rawItem, $allowClientTvaOverride);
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

            $catId = (int) $header['charge_category_id'];
            $receptionNums = $this->normalizeTrackingList($header['reception_tracking_number'] ?? null);
            $onpNums = $this->normalizeTrackingList($header['tracking_onp_numbers'] ?? null);

            $intraConflict = $this->detectIntraBatchConflict($catId, $receptionNums, $onpNums, $seenBatchKeys);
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
                        'existing_charge_id' => $first['charge_id'],
                    ];
                    continue;
                }

                throw ValidationException::withMessages([
                    "items.{$idx}.{$first['field']}" => [
                        "Duplicate tracking number '{$first['tracking_number']}' conflicts with existing charge #{$first['charge_id']}.",
                    ],
                ]);
            }

            foreach ($receptionNums as $num) {
                $seenBatchKeys["{$catId}:reception:{$num}"] = true;
            }
            foreach ($onpNums as $num) {
                $seenBatchKeys["{$catId}:onp:{$num}"] = true;
            }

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

            $combinedTotalTtc = round($combinedTotalTtc + (float) $totals['total_ttc'], 2);
            $combinedTotalPrice = round($combinedTotalPrice + (float) $totals['total_price'], 2);
            $combinedTotalWeight = round($combinedTotalWeight + (float) $totals['total_weight'], 2);
            $combinedTotalWeightInvoice = round($combinedTotalWeightInvoice + (float) $totals['total_weight_invoice'], 2);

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
                'items' => ['All bulk charge items matched existing tracking numbers and were skipped; nothing to create.'],
            ]);
        }

        if ($combinedTotalTtc > $maxBulkTotalMad) {
            throw ValidationException::withMessages([
                'items' => ["Combined bulk total TTC ({$combinedTotalTtc} MAD) exceeds max_bulk_total_mad ({$maxBulkTotalMad} MAD)."],
            ]);
        }

        $txResult = self::withoutObserverBroadcast(
            ['Charge', 'DetailCharge', 'WarehouseBalance', 'WarehouseBalanceOperation'],
            function () use ($preparedItems, $actor, $allowClientTvaOverride): array {
                return DB::transaction(function () use ($preparedItems, $actor, $allowClientTvaOverride): array {
                    $createdCharges = [];
                    $auditRecords = [];
                    $warehouseTouched = false;
                    $supplierRunningExtra = [];

                    foreach ($preparedItems as $entry) {
                        $idx = $entry['index'];
                        $rawItem = $entry['raw'];
                        $header = $entry['normalized']['header'];
                        $totals = $entry['normalized']['totals'];

                        $supId = $header['supplier_id'] ?? null;
                        $extraAmount = 0.0;
                        $periodKey = null;
                        if ($supId) {
                            $dateObj = Carbon::parse($header['date']);
                            $periodKey = "{$supId}:{$dateObj->year}-{$dateObj->month}";
                            $extraAmount = $supplierRunningExtra[$periodKey] ?? 0.0;
                        }

                        // Notice: createDraftCharge queries current DB usage (which already includes earlier items
                        // written inside this transaction!), so we do NOT pass extraSupplierAmount here.
                        $result = $this->createDraftCharge($rawItem, $actor, [
                            'use_transaction' => false,
                            'skip_broadcast' => true,
                            'skip_audit_log' => true,
                            'allow_client_tva_override' => $allowClientTvaOverride,
                        ]);

                        /** @var Charge $created */
                        $created = $result['charge'];
                        $createdCharges[] = $created;
                        if (!empty($result['warehouse_touched'])) {
                            $warehouseTouched = true;
                        }

                        if ($periodKey !== null) {
                            $supplierRunningExtra[$periodKey] = round($extraAmount + (float) $totals['total_price'], 2);
                        }

                        $auditRecords[] = [
                            'model' => 'Charge',
                            'action' => 'created',
                            'record_id' => (int) $created->id,
                            'old_data' => [],
                            'new_data' => $result['after'],
                        ];
                    }

                    return [
                        'charges' => $createdCharges,
                        'audit_records' => $auditRecords,
                        'warehouse_touched' => $warehouseTouched,
                    ];
                });
            }
        );

        /** @var array<int, Charge> $createdCharges */
        $createdCharges = $txResult['charges'];
        $auditRecords = $txResult['audit_records'];
        $warehouseTouched = (bool) $txResult['warehouse_touched'];

        if (!empty($skippedDuplicates)) {
            $warnings[] = count($skippedDuplicates) . ' duplicate charge(s) skipped under duplicate_policy=skip.';
        }

        $createdIds = array_map(static fn (Charge $c): int => (int) $c->id, $createdCharges);

        if (!$skipBroadcast) {
            $summaryData = [
                'updated_ids' => $createdIds,
                'updated_count' => count($createdCharges),
                'created_count' => count($createdCharges),
                'skipped_count' => count($skippedDuplicates),
                'total_weight' => $combinedTotalWeight,
                'total_weight_invoice' => $combinedTotalWeightInvoice,
                'total_price' => $combinedTotalPrice,
                'total_ttc' => $combinedTotalTtc,
                'currency' => $guardrails['currency'] ?? 'MAD',
                'warehouse_touched' => $warehouseTouched,
            ];

            TransactionAfterCommit::run(null, function () use ($actor, $summaryData, $auditRecords, $warehouseTouched): void {
                $this->dispatchBulkConsolidatedSummary($actor, 'Charge', 'created', $summaryData, $auditRecords);
                if ($warehouseTouched) {
                    $this->broadcastChangeAsActor($actor, 'WarehouseBalance', 'updated', 0, [
                        'is_bulk_summary' => true,
                        'warehouse_touched' => true,
                    ]);
                }
            });
        } else {
            foreach ($auditRecords as $record) {
                $this->recordDirectAuditLog(
                    $actor,
                    'Charge',
                    'created',
                    (int) $record['record_id'],
                    [],
                    $record['new_data']
                );
            }
        }

        return [
            'charges' => $createdCharges,
            'created_ids' => $createdIds,
            'created_count' => count($createdCharges),
            'skipped_count' => count($skippedDuplicates),
            'skipped_duplicates' => $skippedDuplicates,
            'totals' => [
                'total_weight' => $combinedTotalWeight,
                'total_weight_invoice' => $combinedTotalWeightInvoice,
                'total_price' => $combinedTotalPrice,
                'total_ttc' => $combinedTotalTtc,
            ],
            'warnings' => $warnings,
            'warehouse_touched' => $warehouseTouched,
        ];
    }

    /**
     * Exact parity with ChargeController::processWarehouseOperation().
     */
    private function processWarehouseOperation(DetailCharge $dc, Charge $charge): void
    {
        if (!$dc->warehouse_id || !$dc->warehouse_operation || !$dc->stockable_type || !$dc->stockable_id) {
            return;
        }

        $warehouse = $dc->relationLoaded('warehouse')
            ? $dc->warehouse
            : Warehouse::withTrashed()->find($dc->warehouse_id);

        if (!$warehouse || $warehouse->isSparePartsStock()) {
            return;
        }

        $weight = $dc->weight ?? 0;
        $totalPrice = $dc->total_price ?? 0;
        $packages = $dc->nbr_box ?? 0;
        $supplierName = $charge->supplier?->name ?? '';
        $trackingNumber = $charge->reception_tracking_number[0] ?? null;

        if ($dc->warehouse_operation === 'stock_in') {
            $unitPrice = $dc->unit_price ?? 0;
            if (str_contains((string) $dc->stockable_type, 'FishType')) {
                $wap = FishTypeWap::getWapForFishType($dc->stockable_id, $dc->warehouse_id, $charge->date);
                if ($wap !== null) {
                    $unitPrice = $wap;
                    $totalPrice = round($wap * (float) $weight, 2);
                }
            }

            WarehouseBalance::create([
                'warehouse_id' => $dc->warehouse_id,
                'stockable_type' => $dc->stockable_type,
                'stockable_id' => $dc->stockable_id,
                'reception_tracking_number' => $trackingNumber,
                'warehouse_operation' => 'stock_in',
                'date' => $charge->date,
                'total_weight' => $weight,
                'remaining_weight' => $weight,
                'total_price' => $totalPrice,
                'unit_price' => $unitPrice,
                'package_count' => $packages,
                'package_type_id' => $dc->package_type_id,
                'supplier_name' => $supplierName ?: null,
                'origin_name' => $charge->origin?->name,
                'fishery_name' => $charge->fishery?->name,
                'source_type' => 'DetailCharge',
                'source_id' => $dc->id,
                'is_finished' => false,
            ]);
        } else {
            $balance = WarehouseBalance::query()
                ->where('warehouse_id', $dc->warehouse_id)
                ->where('stockable_type', $dc->stockable_type)
                ->where('stockable_id', $dc->stockable_id)
                ->where('warehouse_operation', 'stock_in')
                ->where('is_finished', false)
                ->when($trackingNumber, fn ($q) => $q->where('reception_tracking_number', $trackingNumber))
                ->orderBy('date', 'asc')
                ->first();

            if ($balance) {
                WarehouseBalanceOperation::create([
                    'warehouse_balance_id' => $balance->id,
                    'date' => $charge->date,
                    'weight' => $weight,
                    'unit_price' => $dc->unit_price ?? 0,
                    'total_price' => $totalPrice,
                    'package_count' => $packages,
                    'source_type' => 'DetailCharge',
                    'source_id' => $dc->id,
                    'client_name' => null,
                ]);
                $balance->recalculateRemaining();
            }
        }
    }

    /**
     * Exact parity with ChargeController::reverseWarehouseOperations().
     */
    private function reverseWarehouseOperations(Charge $charge): void
    {
        $details = $charge->detailCharges()->whereNull('deleted_at')->get();
        foreach ($details as $dc) {
            if (!$dc->warehouse_id || !$dc->stockable_type || !$dc->stockable_id) {
                continue;
            }

            if ($dc->warehouse_operation === 'stock_in') {
                WarehouseBalance::query()
                    ->where('source_type', 'DetailCharge')
                    ->where('source_id', $dc->id)
                    ->delete();
            } else {
                $ops = WarehouseBalanceOperation::query()
                    ->where('source_type', 'DetailCharge')
                    ->where('source_id', $dc->id)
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
            Log::warning('[ChargesDomainService] broadcastChangeAsActor failed: ' . $e->getMessage());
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
            $permissionKey = $permissionMap[$modelName] ?? 'charges.view';
            if ($permissionKey === '') {
                $permissionKey = 'charges.view';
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
                    Log::warning('[ChargesDomainService] Bulk WebPush dispatch failed: ' . $pe->getMessage());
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
            Log::warning('[ChargesDomainService] dispatchBulkConsolidatedSummary failed: ' . $e->getMessage());
        }
    }

    public function loadChargeRelations(Charge $charge): Charge
    {
        $relations = FishProcessTypeFilterHelper::withStockableMorph(
            self::CHARGE_RELATIONS,
            'detailCharges.stockable'
        );
        if (method_exists($charge, 'qualityControl')) {
            $relations[] = 'qualityControl';
        }
        $charge->load($relations);

        return $charge;
    }

    /**
     * @return array<string, mixed>
     */
    private function chargeGuardrails(): array
    {
        return (array) config('ai_mutations.charges', [
            'currency' => 'MAD',
            'max_single_charge_mad' => 5000000,
            'max_bulk_total_mad' => 25000000,
            'max_line_items' => 50,
            'max_unit_price_mad' => 100000,
            'max_weight_kg' => 500000,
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
        if (!ChargeCategory::query()->whereNull('deleted_at')->whereKey((int) $data['charge_category_id'])->exists()) {
            throw ValidationException::withMessages([
                'charge_category_id' => ['The selected charge_category_id does not exist.'],
            ]);
        }

        if (!empty($data['supplier_id']) && !Supplier::query()->whereNull('deleted_at')->whereKey((int) $data['supplier_id'])->exists()) {
            throw ValidationException::withMessages([
                'supplier_id' => ['The selected supplier_id does not exist.'],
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
            foreach ($data['truck_ids'] as $idx => $truckId) {
                if (!Truck::query()->whereNull('deleted_at')->whereKey((int) $truckId)->exists()) {
                    throw ValidationException::withMessages([
                        "truck_ids.{$idx}" => ["The selected truck (#{$truckId}) does not exist."],
                    ]);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function validateDetailForeignKeys(array $detail, string $prefix): void
    {
        if (!DetailChargeCategory::query()->whereNull('deleted_at')->whereKey((int) $detail['detail_charge_category_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.detail_charge_category_id" => ['The selected detail_charge_category_id does not exist.'],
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

        if (!empty($detail['supplier_id']) && !Supplier::query()->whereNull('deleted_at')->whereKey((int) $detail['supplier_id'])->exists()) {
            throw ValidationException::withMessages([
                "{$prefix}.supplier_id" => ['The selected supplier_id does not exist.'],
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

    private function assertStockableExists(string $morphType, int $id, string $prefix): void
    {
        $exists = match ($morphType) {
            'FishType' => FishType::query()->whereNull('deleted_at')->whereKey($id)->exists(),
            'GuanoType' => GuanoType::query()->whereNull('deleted_at')->whereKey($id)->exists(),
            'PackageType' => PackageType::query()->whereNull('deleted_at')->whereKey($id)->exists(),
            default => false,
        };

        if (!$exists) {
            throw ValidationException::withMessages([
                "{$prefix}.stockable_id" => ["Selected {$morphType} (#{$id}) does not exist."],
            ]);
        }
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
     * @param array<int, string> $receptionNums
     * @param array<int, string> $onpNums
     * @param array<string, bool> $seenKeys
     * @return array{field: string, tracking_number: string}|null
     */
    private function detectIntraBatchConflict(int $categoryId, array $receptionNums, array $onpNums, array $seenKeys): ?array
    {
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
     * @param array<int, array<string, mixed>> $details
     */
    private function hasWarehouseOperations(array $details): bool
    {
        foreach ($details as $d) {
            if (!empty($d['warehouse_id']) && !empty($d['warehouse_operation']) && !empty($d['stockable_type']) && !empty($d['stockable_id'])) {
                return true;
            }
        }

        return false;
    }

    private function chargeHasWarehouseOps(Charge $charge): bool
    {
        return $charge->detailCharges()
            ->whereNull('deleted_at')
            ->whereNotNull('warehouse_id')
            ->whereNotNull('warehouse_operation')
            ->whereNotNull('stockable_type')
            ->whereNotNull('stockable_id')
            ->exists();
    }

    private function computeSupplierPlafondDelta(Charge $existing, Supplier $supplier, string $newDate, float $newTotalPrice): float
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
