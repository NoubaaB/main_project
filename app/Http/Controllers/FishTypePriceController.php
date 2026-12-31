<?php

namespace App\Http\Controllers;

use App\Models\FishType;
use App\Models\FishTypePrice;
use App\Services\FishPriceService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FishTypePriceController extends Controller
{
    use BroadcastsModelChanges;

    private const CATEGORY_TABLE_BY_MODULE = [
        FishTypePrice::MODULE_CHARGE => 'charge_categories',
        FishTypePrice::MODULE_PRODUCTION => 'production_categories',
        FishTypePrice::MODULE_SHIPPING => 'shipping_categories',
    ];

    /**
     * List fish unit price rules ordered by date_start DESC, id DESC.
     * Optionally filtered by route-bound $fishType, ?fish_type_id=, and/or ?module=.
     */
    public function index(Request $request, ?FishType $fishType = null): JsonResponse
    {
        $query = FishTypePrice::with('fishType')
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc');

        if ($fishType !== null && $fishType->exists) {
            $query->where('fish_type_id', $fishType->id);
        } elseif ($request->filled('fish_type_id')) {
            $query->where('fish_type_id', (int) $request->input('fish_type_id'));
        }

        if ($request->filled('module')) {
            $query->where('module', strtolower(trim((string) $request->input('module'))));
        }

        $prices = $query->get();

        return response()->json([
            'fish_type_prices' => $prices,
            'prices' => $prices,
        ], 200);
    }

    /**
     * Resolve the active FishTypePrice rule for a fish type, module, optional category, and date.
     */
    public function resolve(Request $request): JsonResponse
    {
        if ($request->has('module') && is_string($request->input('module'))) {
            $request->merge(['module' => strtolower(trim($request->input('module')))]);
        }
        if ($request->has('category_id')) {
            $rawCat = $request->input('category_id');
            if ($rawCat === '' || $rawCat === 'null' || $rawCat === null) {
                $request->merge(['category_id' => null]);
            }
        }

        $data = $request->validate([
            'fish_type_id' => 'required|integer|exists:fish_types,id',
            'module' => ['required', 'string', Rule::in(FishTypePrice::VALID_MODULES)],
            'category_id' => 'nullable|integer',
            'date' => 'nullable|date',
        ]);

        $fishTypeId = (int) $data['fish_type_id'];
        $module = (string) $data['module'];
        $categoryId = isset($data['category_id']) && (int) $data['category_id'] > 0
            ? (int) $data['category_id']
            : null;
        $dateYmd = !empty($data['date'])
            ? $this->normalizeDateParam($data['date'])
            : now()->toDateString();

        $rule = FishPriceService::resolveRule($fishTypeId, $module, $categoryId, $dateYmd);

        return response()->json([
            'fish_type_id' => $fishTypeId,
            'module' => $module,
            'category_id' => $categoryId,
            'date' => $dateYmd,
            'rule' => $rule,
            'unit_price' => $rule !== null ? (float) $rule->unit_price : null,
            'is_readonly' => $rule !== null ? (bool) $rule->is_readonly : false,
            'rule_id' => $rule !== null ? (int) $rule->id : null,
            'scope' => $rule?->scope,
            'matched_category_ids' => $rule !== null ? ($rule->category_ids ?? []) : [],
        ], 200);
    }

    /**
     * Create a new FishTypePrice rule.
     */
    public function store(Request $request, ?FishType $fishType = null): JsonResponse
    {
        $this->normalizePriceRequest($request, $fishType);

        $data = $this->validatePricePayload($request);

        $payload = [
            'fish_type_id' => (int) $data['fish_type_id'],
            'module' => (string) $data['module'],
            'category_ids' => FishTypePrice::normalizeCategoryIds($data['category_ids'] ?? null),
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => $this->normalizeDateParam($data['date_end'] ?? null),
            'unit_price' => round((float) $data['unit_price'], 4),
            'is_readonly' => array_key_exists('is_readonly', $data) ? (bool) $data['is_readonly'] : false,
            'notes' => $data['notes'] ?? null,
        ];

        $rule = FishTypePrice::create($payload);
        $rule->load('fishType');

        $this->broadcastChange('FishTypePrice', 'created', (int) $rule->id, $rule->toArray());

        return response()->json([
            'message' => 'Fish unit price rule created successfully.',
            'fish_type_price' => $rule,
            'summary_snackbar' => $this->buildSummarySnackbar($rule, 'created'),
        ], 201);
    }

    /**
     * Update an existing FishTypePrice rule.
     */
    public function update(Request $request, FishTypePrice $fishTypePrice): JsonResponse
    {
        $this->normalizePriceRequest($request);

        if (!$request->has('fish_type_id') || $request->input('fish_type_id') === null) {
            $request->merge(['fish_type_id' => $fishTypePrice->fish_type_id]);
        }
        if (!$request->has('module') || $request->input('module') === null || $request->input('module') === '') {
            $request->merge(['module' => $fishTypePrice->module]);
        }

        $data = $this->validatePricePayload($request);

        $oldData = $fishTypePrice->toArray();
        $moduleChanged = strtolower((string) $data['module']) !== strtolower((string) $fishTypePrice->module);

        if (array_key_exists('category_ids', $data)) {
            $categoryIds = FishTypePrice::normalizeCategoryIds($data['category_ids']);
        } elseif ($moduleChanged) {
            $categoryIds = null;
        } else {
            $categoryIds = $fishTypePrice->category_ids;
        }

        $updatePayload = [
            'fish_type_id' => (int) $data['fish_type_id'],
            'module' => (string) $data['module'],
            'category_ids' => $categoryIds,
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => array_key_exists('date_end', $data)
                ? $this->normalizeDateParam($data['date_end'])
                : $this->normalizeDateParam($fishTypePrice->date_end),
            'unit_price' => round((float) $data['unit_price'], 4),
            'is_readonly' => array_key_exists('is_readonly', $data)
                ? (bool) $data['is_readonly']
                : (bool) $fishTypePrice->is_readonly,
        ];

        if (array_key_exists('notes', $data)) {
            $updatePayload['notes'] = $data['notes'];
        }

        $fishTypePrice->update($updatePayload);
        $fishTypePrice->load('fishType');

        $this->broadcastChange('FishTypePrice', 'updated', (int) $fishTypePrice->id, $fishTypePrice->toArray(), $oldData);

        return response()->json([
            'message' => 'Fish unit price rule updated successfully.',
            'fish_type_price' => $fishTypePrice,
            'summary_snackbar' => $this->buildSummarySnackbar($fishTypePrice, 'updated'),
        ], 200);
    }

    /**
     * Soft-delete a FishTypePrice rule.
     */
    public function destroy(FishTypePrice $fishTypePrice): JsonResponse
    {
        $fishTypePrice->load('fishType');
        $ruleId = (int) $fishTypePrice->id;
        $oldData = $fishTypePrice->toArray();

        $fishTypePrice->delete();

        $this->broadcastChange('FishTypePrice', 'deleted', $ruleId, [], $oldData);

        return response()->json([
            'message' => 'Fish unit price rule deleted successfully.',
            'summary_snackbar' => $this->buildSummarySnackbar($fishTypePrice, 'deleted'),
        ], 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePricePayload(Request $request): array
    {
        $module = is_string($request->input('module'))
            ? strtolower(trim($request->input('module')))
            : '';
        $categoryTable = self::CATEGORY_TABLE_BY_MODULE[$module] ?? null;

        $categoryItemRules = ['integer', 'min:1'];
        if ($categoryTable !== null) {
            $categoryItemRules[] = Rule::exists($categoryTable, 'id')->whereNull('deleted_at');
        }

        return $request->validate([
            'fish_type_id' => 'required|integer|exists:fish_types,id',
            'module' => ['required', 'string', Rule::in(FishTypePrice::VALID_MODULES)],
            'category_ids' => 'nullable|array',
            'category_ids.*' => $categoryItemRules,
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'unit_price' => 'required|numeric|min:0',
            'is_readonly' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:500',
        ]);
    }

    private function normalizePriceRequest(Request $request, ?FishType $fishType = null): void
    {
        if ($fishType !== null && $fishType->exists) {
            $request->merge(['fish_type_id' => $fishType->id]);
        }

        if ($request->has('module') && is_string($request->input('module'))) {
            $request->merge(['module' => strtolower(trim($request->input('module')))]);
        }

        if ($request->has('is_ongoing') && $request->boolean('is_ongoing')) {
            $request->merge(['date_end' => null]);
        } elseif ($request->has('date_end')) {
            $rawEnd = $request->input('date_end');
            if ($rawEnd === '' || $rawEnd === 'null' || $rawEnd === null) {
                $request->merge(['date_end' => null]);
            }
        }

        if ($request->has('category_ids')) {
            $rawCategories = $request->input('category_ids');
            if (
                $rawCategories === null
                || $rawCategories === ''
                || $rawCategories === 'null'
                || (is_array($rawCategories) && count($rawCategories) === 0)
            ) {
                $request->merge(['category_ids' => null]);
            }
        }

        if ($request->has('unit_price')) {
            $val = $request->input('unit_price');
            if ($val === '' || $val === 'null') {
                $request->merge(['unit_price' => null]);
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
     * @return array<string, mixed>
     */
    private function buildSummarySnackbar(FishTypePrice $rule, string $action): array
    {
        $fish = $rule->fishType;

        return [
            'model' => 'FishTypePrice',
            'action' => $action,
            'title' => $fish?->name_fr ?? $fish?->name ?? ("Fish #{$rule->fish_type_id}"),
            'fish_type_id' => (int) $rule->fish_type_id,
            'module' => $rule->module,
            'scope' => $rule->scope,
            'category_ids' => $rule->category_ids ?? [],
            'date_start' => $this->normalizeDateParam($rule->date_start),
            'date_end' => $this->normalizeDateParam($rule->date_end),
            'is_ongoing' => $rule->is_ongoing,
            'unit_price' => $rule->unit_price !== null ? (float) $rule->unit_price : null,
            'is_readonly' => (bool) $rule->is_readonly,
        ];
    }
}
