<?php

namespace App\Http\Controllers;

use App\Models\GuanoType;
use App\Models\GuanoTypePrice;
use App\Services\GuanoPriceService;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GuanoTypePriceController extends Controller
{
    use BroadcastsModelChanges;

    private const CATEGORY_TABLE_BY_MODULE = [
        GuanoTypePrice::MODULE_CHARGE => 'charge_categories',
        GuanoTypePrice::MODULE_PRODUCTION => 'production_categories',
        GuanoTypePrice::MODULE_SHIPPING => 'shipping_categories',
    ];

    /**
     * List guano unit price rules ordered by date_start DESC, id DESC.
     * Optionally filtered by route-bound $guanoType, ?guano_type_id=, and/or ?module=.
     */
    public function index(Request $request, ?GuanoType $guanoType = null): JsonResponse
    {
        $query = GuanoTypePrice::with('guanoType')
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc');

        if ($guanoType !== null && $guanoType->exists) {
            $query->where('guano_type_id', $guanoType->id);
        } elseif ($request->filled('guano_type_id')) {
            $query->where('guano_type_id', (int) $request->input('guano_type_id'));
        }

        if ($request->filled('module')) {
            $query->where('module', strtolower(trim((string) $request->input('module'))));
        }

        $prices = $query->get();

        return response()->json([
            'guano_type_prices' => $prices,
            'prices' => $prices,
        ], 200);
    }

    /**
     * Resolve the active GuanoTypePrice rule for a guano type, module, optional category, and date.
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
            'guano_type_id' => 'required|integer|exists:guano_types,id',
            'module' => ['required', 'string', Rule::in(GuanoTypePrice::VALID_MODULES)],
            'category_id' => 'nullable|integer',
            'date' => 'nullable|date',
        ]);

        $guanoTypeId = (int) $data['guano_type_id'];
        $module = (string) $data['module'];
        $categoryId = isset($data['category_id']) && (int) $data['category_id'] > 0
            ? (int) $data['category_id']
            : null;
        $dateYmd = !empty($data['date'])
            ? $this->normalizeDateParam($data['date'])
            : now()->toDateString();

        $rule = GuanoPriceService::resolveRule($guanoTypeId, $module, $categoryId, $dateYmd);

        return response()->json([
            'guano_type_id' => $guanoTypeId,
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
     * Create a new GuanoTypePrice rule.
     */
    public function store(Request $request, ?GuanoType $guanoType = null): JsonResponse
    {
        $this->normalizePriceRequest($request, $guanoType);

        $data = $this->validatePricePayload($request);

        $payload = [
            'guano_type_id' => (int) $data['guano_type_id'],
            'module' => (string) $data['module'],
            'category_ids' => GuanoTypePrice::normalizeCategoryIds($data['category_ids'] ?? null),
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => $this->normalizeDateParam($data['date_end'] ?? null),
            'unit_price' => round((float) $data['unit_price'], 4),
            'is_readonly' => array_key_exists('is_readonly', $data) ? (bool) $data['is_readonly'] : false,
            'notes' => $data['notes'] ?? null,
        ];

        $rule = GuanoTypePrice::create($payload);
        $rule->load('guanoType');

        $this->broadcastChange('GuanoTypePrice', 'created', (int) $rule->id, $rule->toArray());

        return response()->json([
            'message' => 'Guano unit price rule created successfully.',
            'guano_type_price' => $rule,
            'summary_snackbar' => $this->buildSummarySnackbar($rule, 'created'),
        ], 201);
    }

    /**
     * Update an existing GuanoTypePrice rule.
     */
    public function update(Request $request, GuanoTypePrice $guanoTypePrice): JsonResponse
    {
        $this->normalizePriceRequest($request);

        if (!$request->has('guano_type_id') || $request->input('guano_type_id') === null) {
            $request->merge(['guano_type_id' => $guanoTypePrice->guano_type_id]);
        }
        if (!$request->has('module') || $request->input('module') === null || $request->input('module') === '') {
            $request->merge(['module' => $guanoTypePrice->module]);
        }

        $data = $this->validatePricePayload($request);

        $oldData = $guanoTypePrice->toArray();
        $moduleChanged = strtolower((string) $data['module']) !== strtolower((string) $guanoTypePrice->module);

        if (array_key_exists('category_ids', $data)) {
            $categoryIds = GuanoTypePrice::normalizeCategoryIds($data['category_ids']);
        } elseif ($moduleChanged) {
            $categoryIds = null;
        } else {
            $categoryIds = $guanoTypePrice->category_ids;
        }

        $updatePayload = [
            'guano_type_id' => (int) $data['guano_type_id'],
            'module' => (string) $data['module'],
            'category_ids' => $categoryIds,
            'date_start' => $this->normalizeDateParam($data['date_start']),
            'date_end' => array_key_exists('date_end', $data)
                ? $this->normalizeDateParam($data['date_end'])
                : $this->normalizeDateParam($guanoTypePrice->date_end),
            'unit_price' => round((float) $data['unit_price'], 4),
            'is_readonly' => array_key_exists('is_readonly', $data)
                ? (bool) $data['is_readonly']
                : (bool) $guanoTypePrice->is_readonly,
        ];

        if (array_key_exists('notes', $data)) {
            $updatePayload['notes'] = $data['notes'];
        }

        $guanoTypePrice->update($updatePayload);
        $guanoTypePrice->load('guanoType');

        $this->broadcastChange('GuanoTypePrice', 'updated', (int) $guanoTypePrice->id, $guanoTypePrice->toArray(), $oldData);

        return response()->json([
            'message' => 'Guano unit price rule updated successfully.',
            'guano_type_price' => $guanoTypePrice,
            'summary_snackbar' => $this->buildSummarySnackbar($guanoTypePrice, 'updated'),
        ], 200);
    }

    /**
     * Soft-delete a GuanoTypePrice rule.
     */
    public function destroy(GuanoTypePrice $guanoTypePrice): JsonResponse
    {
        $guanoTypePrice->load('guanoType');
        $ruleId = (int) $guanoTypePrice->id;
        $oldData = $guanoTypePrice->toArray();

        $guanoTypePrice->delete();

        $this->broadcastChange('GuanoTypePrice', 'deleted', $ruleId, [], $oldData);

        return response()->json([
            'message' => 'Guano unit price rule deleted successfully.',
            'summary_snackbar' => $this->buildSummarySnackbar($guanoTypePrice, 'deleted'),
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
            'guano_type_id' => 'required|integer|exists:guano_types,id',
            'module' => ['required', 'string', Rule::in(GuanoTypePrice::VALID_MODULES)],
            'category_ids' => 'nullable|array',
            'category_ids.*' => $categoryItemRules,
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'unit_price' => 'required|numeric|min:0',
            'is_readonly' => 'sometimes|boolean',
            'notes' => 'nullable|string|max:500',
        ]);
    }

    private function normalizePriceRequest(Request $request, ?GuanoType $guanoType = null): void
    {
        if ($guanoType !== null && $guanoType->exists) {
            $request->merge(['guano_type_id' => $guanoType->id]);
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
    private function buildSummarySnackbar(GuanoTypePrice $rule, string $action): array
    {
        $guano = $rule->guanoType;

        return [
            'model' => 'GuanoTypePrice',
            'action' => $action,
            'title' => $guano?->name_fr ?? $guano?->name ?? ("Guano #{$rule->guano_type_id}"),
            'guano_type_id' => (int) $rule->guano_type_id,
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
