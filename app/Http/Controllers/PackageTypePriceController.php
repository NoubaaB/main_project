<?php

namespace App\Http\Controllers;

use App\Models\PackageType;
use App\Models\PackageTypePrice;
use App\Services\PackagePriceService;
use App\Services\SecondaryPackagingService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PackageTypePriceController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * List unit price rules ordered by date_start DESC, id DESC.
     * Optionally filtered by route-bound $packageType or ?package_type_id=.
     */
    public function index(Request $request, ?PackageType $packageType = null): JsonResponse
    {
        $query = PackageTypePrice::with('packageType')
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc');

        if ($packageType !== null && $packageType->exists) {
            $query->where('package_type_id', $packageType->id);
        } elseif ($request->filled('package_type_id')) {
            $query->where('package_type_id', (int) $request->input('package_type_id'));
        }

        $prices = $query->get();

        return response()->json([
            'package_type_prices' => $prices,
            'prices' => $prices,
        ], 200);
    }

    /**
     * Resolve active unit price(s) for a package type and optional date/type.
     */
    public function resolve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'package_type_id' => 'required|integer|exists:package_types,id',
            'date' => 'nullable|date',
            'type' => 'nullable|in:purchase,selling,production',
        ]);

        $packageTypeId = (int) $data['package_type_id'];
        $dateYmd = !empty($data['date'])
            ? $this->normalizeDateParam($data['date'])
            : now()->toDateString();

        $resolved = PackagePriceService::resolveAllForPackageAndDate($packageTypeId, $dateYmd);

        $payload = array_merge([
            'package_type_id' => $packageTypeId,
            'date' => $dateYmd,
        ], $resolved);

        $payload['is_readonly'] = false;

        if (!empty($data['type'])) {
            $fieldMap = [
                'purchase' => [
                    'price' => 'purchase_unit_price',
                    'rule' => 'purchase_rule_id',
                    'readonly' => 'purchase_is_readonly',
                ],
                'selling' => [
                    'price' => 'selling_unit_price',
                    'rule' => 'selling_rule_id',
                    'readonly' => 'selling_is_readonly',
                ],
                'production' => [
                    'price' => 'production_unit_price',
                    'rule' => 'production_rule_id',
                    'readonly' => 'production_is_readonly',
                ],
            ];
            $mapping = $fieldMap[$data['type']];
            $payload['type'] = $data['type'];
            $payload['resolved_unit_price'] = $resolved[$mapping['price']];
            $payload['resolved_rule_id'] = $resolved[$mapping['rule']];
            $payload['is_readonly'] = (bool) $resolved[$mapping['readonly']];
        }

        return response()->json($payload, 200);
    }

    /**
     * Create a new PackageTypePrice rule and recalculate affected productions.
     */
    public function store(Request $request, ?PackageType $packageType = null): JsonResponse
    {
        $this->normalizePriceRequest($request, $packageType);

        $data = $request->validate([
            'package_type_id' => 'required|integer|exists:package_types,id',
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'purchase_unit_price' => 'nullable|numeric|min:0',
            'selling_unit_price' => 'nullable|numeric|min:0',
            'production_unit_price' => 'nullable|numeric|min:0',
            'is_readonly' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $purchase = array_key_exists('purchase_unit_price', $data) && $data['purchase_unit_price'] !== null
            ? round((float) $data['purchase_unit_price'], 4)
            : null;
        $selling = array_key_exists('selling_unit_price', $data) && $data['selling_unit_price'] !== null
            ? round((float) $data['selling_unit_price'], 4)
            : null;
        $production = array_key_exists('production_unit_price', $data) && $data['production_unit_price'] !== null
            ? round((float) $data['production_unit_price'], 4)
            : null;

        if ($purchase === null && $selling === null && $production === null) {
            return response()->json([
                'message' => 'At least one unit price (purchase, selling, or production) is required.',
                'errors' => [
                    'purchase_unit_price' => ['At least one unit price (purchase, selling, or production) is required.'],
                ],
            ], 422);
        }

        $payload = [
            'package_type_id' => (int) $data['package_type_id'],
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => $this->normalizeDateParam($data['date_end'] ?? null),
            'purchase_unit_price' => $purchase,
            'selling_unit_price' => $selling,
            'production_unit_price' => $production,
            'is_readonly' => (bool) ($data['is_readonly'] ?? false),
            'notes' => $data['notes'] ?? null,
        ];

        $rule = PackageTypePrice::create($payload);
        $rule->load('packageType');

        // Note: SecondaryPackagingService::recalculateForPackageTypesAndRanges broadcasts
        // Production 'refresh' automatically whenever productions_count > 0.
        $recalculation = SecondaryPackagingService::recalculateForPackageTypesAndRanges([
            [
                'package_type_id' => (int) $rule->package_type_id,
                'date_start' => $this->normalizeDateParam($rule->date_start),
                'date_end' => $this->normalizeDateParam($rule->date_end),
            ],
        ]);

        $this->broadcastChange('PackageTypePrice', 'created', (int) $rule->id, $rule->toArray());

        return response()->json([
            'message' => 'Package unit price rule created successfully.',
            'package_type_price' => $rule,
            'recalculation' => $recalculation,
            'summary_snackbar' => $this->buildSummarySnackbar($rule, 'created', $recalculation),
        ], 201);
    }

    /**
     * Update an existing PackageTypePrice rule and recalculate union of old and new scopes.
     */
    public function update(Request $request, PackageTypePrice $packageTypePrice): JsonResponse
    {
        $this->normalizePriceRequest($request);

        if (!$request->has('package_type_id') || $request->input('package_type_id') === null) {
            $request->merge(['package_type_id' => $packageTypePrice->package_type_id]);
        }

        $data = $request->validate([
            'package_type_id' => 'required|integer|exists:package_types,id',
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'purchase_unit_price' => 'nullable|numeric|min:0',
            'selling_unit_price' => 'nullable|numeric|min:0',
            'production_unit_price' => 'nullable|numeric|min:0',
            'is_readonly' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:500',
        ]);

        $purchase = array_key_exists('purchase_unit_price', $data)
            ? ($data['purchase_unit_price'] !== null ? round((float) $data['purchase_unit_price'], 4) : null)
            : $packageTypePrice->purchase_unit_price;
        $selling = array_key_exists('selling_unit_price', $data)
            ? ($data['selling_unit_price'] !== null ? round((float) $data['selling_unit_price'], 4) : null)
            : $packageTypePrice->selling_unit_price;
        $production = array_key_exists('production_unit_price', $data)
            ? ($data['production_unit_price'] !== null ? round((float) $data['production_unit_price'], 4) : null)
            : $packageTypePrice->production_unit_price;

        if ($purchase === null && $selling === null && $production === null) {
            return response()->json([
                'message' => 'At least one unit price (purchase, selling, or production) is required.',
                'errors' => [
                    'purchase_unit_price' => ['At least one unit price (purchase, selling, or production) is required.'],
                ],
            ], 422);
        }

        $oldData = $packageTypePrice->toArray();
        $oldScope = [
            'package_type_id' => (int) $packageTypePrice->package_type_id,
            'date_start' => $this->normalizeDateParam($packageTypePrice->date_start),
            'date_end' => $this->normalizeDateParam($packageTypePrice->date_end),
        ];

        $updatePayload = [
            'package_type_id' => (int) $data['package_type_id'],
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => array_key_exists('date_end', $data)
                ? $this->normalizeDateParam($data['date_end'])
                : $this->normalizeDateParam($packageTypePrice->date_end),
            'purchase_unit_price' => $purchase,
            'selling_unit_price' => $selling,
            'production_unit_price' => $production,
            'is_readonly' => array_key_exists('is_readonly', $data)
                ? (bool) $data['is_readonly']
                : (bool) $packageTypePrice->is_readonly,
        ];

        if (array_key_exists('notes', $data)) {
            $updatePayload['notes'] = $data['notes'];
        }

        $packageTypePrice->update($updatePayload);
        $packageTypePrice->load('packageType');

        $newScope = [
            'package_type_id' => (int) $packageTypePrice->package_type_id,
            'date_start' => $this->normalizeDateParam($packageTypePrice->date_start),
            'date_end' => $this->normalizeDateParam($packageTypePrice->date_end),
        ];

        // Note: SecondaryPackagingService::recalculateForPackageTypesAndRanges broadcasts
        // Production 'refresh' automatically whenever productions_count > 0.
        $recalculation = SecondaryPackagingService::recalculateForPackageTypesAndRanges([$oldScope, $newScope]);

        $this->broadcastChange('PackageTypePrice', 'updated', (int) $packageTypePrice->id, $packageTypePrice->toArray(), $oldData);

        return response()->json([
            'message' => 'Package unit price rule updated successfully.',
            'package_type_price' => $packageTypePrice,
            'recalculation' => $recalculation,
            'summary_snackbar' => $this->buildSummarySnackbar($packageTypePrice, 'updated', $recalculation),
        ], 200);
    }

    /**
     * Soft-delete a PackageTypePrice rule and recalculate affected productions.
     */
    public function destroy(PackageTypePrice $packageTypePrice): JsonResponse
    {
        $packageTypePrice->load('packageType');
        $ruleId = (int) $packageTypePrice->id;
        $oldData = $packageTypePrice->toArray();
        $oldScope = [
            'package_type_id' => (int) $packageTypePrice->package_type_id,
            'date_start' => $this->normalizeDateParam($packageTypePrice->date_start),
            'date_end' => $this->normalizeDateParam($packageTypePrice->date_end),
        ];

        $packageTypePrice->delete();

        // Note: SecondaryPackagingService::recalculateForPackageTypesAndRanges broadcasts
        // Production 'refresh' automatically whenever productions_count > 0.
        $recalculation = SecondaryPackagingService::recalculateForPackageTypesAndRanges([$oldScope]);

        $this->broadcastChange('PackageTypePrice', 'deleted', $ruleId, [], $oldData);

        return response()->json([
            'message' => 'Package unit price rule deleted successfully.',
            'recalculation' => $recalculation,
            'summary_snackbar' => $this->buildSummarySnackbar($packageTypePrice, 'deleted', $recalculation),
        ], 200);
    }

    private function normalizePriceRequest(Request $request, ?PackageType $packageType = null): void
    {
        if ($packageType !== null && $packageType->exists) {
            $request->merge(['package_type_id' => $packageType->id]);
        }

        if ($request->has('is_ongoing') && $request->boolean('is_ongoing')) {
            $request->merge(['date_end' => null]);
        } elseif ($request->has('date_end')) {
            $rawEnd = $request->input('date_end');
            if ($rawEnd === '' || $rawEnd === 'null' || $rawEnd === null) {
                $request->merge(['date_end' => null]);
            }
        }

        foreach (PackageTypePrice::VALID_PRICE_FIELDS as $field) {
            if ($request->has($field)) {
                $val = $request->input($field);
                if ($val === '' || $val === 'null') {
                    $request->merge([$field => null]);
                }
            }
        }

        if ($request->has('notes') && is_string($request->input('notes')) && trim($request->input('notes')) === '') {
            $request->merge(['notes' => null]);
        }
    }

    private function normalizeDateParam(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $str = trim((string) $value);

        return $str !== '' ? substr($str, 0, 10) : null;
    }

    /**
     * @param array<string, mixed> $recalculation
     * @return array<string, mixed>
     */
    private function buildSummarySnackbar(PackageTypePrice $rule, string $action, array $recalculation): array
    {
        $pkg = $rule->packageType;

        return [
            'model' => 'PackageTypePrice',
            'action' => $action,
            'title' => $pkg?->name_fr ?? $pkg?->name ?? ("Package #{$rule->package_type_id}"),
            'package_type_id' => (int) $rule->package_type_id,
            'date_start' => $this->normalizeDateParam($rule->date_start),
            'date_end' => $this->normalizeDateParam($rule->date_end),
            'is_ongoing' => $rule->is_ongoing,
            'purchase_unit_price' => $rule->purchase_unit_price !== null ? (float) $rule->purchase_unit_price : null,
            'selling_unit_price' => $rule->selling_unit_price !== null ? (float) $rule->selling_unit_price : null,
            'production_unit_price' => $rule->production_unit_price !== null ? (float) $rule->production_unit_price : null,
            'is_readonly' => (bool) $rule->is_readonly,
            'recalculated_productions_count' => (int) ($recalculation['productions_count'] ?? 0),
        ];
    }
}
