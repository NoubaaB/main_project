<?php

namespace App\Http\Controllers;

use App\Models\QualityParameter;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class QualityParameterController extends Controller
{
    use BroadcastsModelChanges;

    public function index(Request $request)
    {
        $query = QualityParameter::query()->ordered();

        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }
        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }
        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->input('search')));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(code) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(name_fr) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(name_en) LIKE ?', ["%{$search}%"])
                    ->orWhereRaw('LOWER(name_es) LIKE ?', ["%{$search}%"]);
            });
        }

        $params = $query->get();

        if ($request->filled('module')) {
            $mod = (string) $request->input('module');
            $params = $params->filter(function (QualityParameter $p) use ($mod) {
                $mods = is_array($p->applies_to_modules) ? $p->applies_to_modules : [];
                return empty($mods) || in_array($mod, $mods, true) || in_array('all', $mods, true);
            })->values();
        }

        if ($request->filled('state')) {
            $state = (string) $request->input('state');
            $params = $params->filter(function (QualityParameter $p) use ($state) {
                $states = is_array($p->applies_to_states) ? $p->applies_to_states : [];
                return empty($states) || in_array($state, $states, true) || in_array('all', $states, true);
            })->values();
        }

        return response()->json(['quality_parameters' => $params]);
    }

    public function store(Request $request)
    {
        $data = $this->validateParameter($request);
        $data['is_system'] = false;

        if (empty($data['code'])) {
            $baseCode = Str::slug(($data['name_en'] ?? '') ?: $data['name_fr'], '_');
            $baseCode = substr($baseCode ?: 'param', 0, 64);
            $code = $baseCode;
            $suffix = 1;
            while (QualityParameter::withTrashed()->where('code', $code)->exists()) {
                $code = $baseCode . '_' . $suffix++;
            }
            $data['code'] = $code;
        }

        $data['name_en'] = !empty($data['name_en']) ? $data['name_en'] : $data['name_fr'];
        $data['name_es'] = !empty($data['name_es']) ? $data['name_es'] : $data['name_fr'];
        $data['applies_to_modules'] = !empty($data['applies_to_modules']) ? array_values($data['applies_to_modules']) : ['production', 'charge', 'shipping'];
        $data['applies_to_states'] = !empty($data['applies_to_states']) ? array_values($data['applies_to_states']) : ['fresh', 'chilled', 'frozen'];
        if (!isset($data['display_order'])) {
            $data['display_order'] = ((int) QualityParameter::max('display_order')) + 10;
        }

        $param = $this->withoutObserverBroadcast(['QualityParameter'], fn () => QualityParameter::create($data));
        $this->broadcastChange('QualityParameter', 'created', $param->id, $param->toArray());

        return response()->json(['quality_parameter' => $param], 201);
    }

    public function update(Request $request, QualityParameter $qualityParameter)
    {
        $data = $this->validateParameter($request, $qualityParameter->id);
        $oldData = $qualityParameter->toArray();

        // Protect immutable system identifiers on built-in parameters
        if ($qualityParameter->is_system) {
            unset($data['code'], $data['is_system'], $data['legacy_column']);
        } else {
            $data['is_system'] = false;
        }

        if (array_key_exists('name_fr', $data)) {
            $data['name_en'] = !empty($data['name_en']) ? $data['name_en'] : $data['name_fr'];
            $data['name_es'] = !empty($data['name_es']) ? $data['name_es'] : $data['name_fr'];
        }
        if (isset($data['applies_to_modules'])) {
            $data['applies_to_modules'] = array_values($data['applies_to_modules']);
        }
        if (isset($data['applies_to_states'])) {
            $data['applies_to_states'] = array_values($data['applies_to_states']);
        }

        $this->withoutObserverBroadcast(['QualityParameter'], fn () => $qualityParameter->update($data));
        $qualityParameter->refresh();

        $this->broadcastChange('QualityParameter', 'updated', $qualityParameter->id, $qualityParameter->toArray(), $oldData);

        return response()->json(['quality_parameter' => $qualityParameter]);
    }

    public function toggleActive(Request $request, QualityParameter $qualityParameter)
    {
        $oldData = $qualityParameter->toArray();
        $nextActive = $request->has('is_active')
            ? $request->boolean('is_active')
            : !$qualityParameter->is_active;

        $this->withoutObserverBroadcast(['QualityParameter'], function () use ($qualityParameter, $nextActive) {
            $qualityParameter->update(['is_active' => $nextActive]);
        });
        $qualityParameter->refresh();

        $this->broadcastChange('QualityParameter', 'updated', $qualityParameter->id, $qualityParameter->toArray(), $oldData);

        return response()->json(['quality_parameter' => $qualityParameter]);
    }

    public function reorder(Request $request)
    {
        $rawItems = $request->input('items');
        $rawOrder = $request->input('order');

        // Support both `items: [{id, display_order}]`, `order: [{id, display_order}]`, and `order: [id1, id2, ...]`
        $normalized = [];
        if (is_array($rawItems) && !empty($rawItems)) {
            $request->validate([
                'items' => 'required|array|min:1',
                'items.*.id' => 'required|integer|exists:quality_parameters,id',
                'items.*.display_order' => 'required|integer|min:0|max:65000',
            ]);
            foreach ($rawItems as $entry) {
                $normalized[] = ['id' => (int) $entry['id'], 'display_order' => (int) $entry['display_order']];
            }
        } elseif (is_array($rawOrder) && !empty($rawOrder)) {
            if (is_array($rawOrder[0] ?? null)) {
                $request->validate([
                    'order' => 'required|array|min:1',
                    'order.*.id' => 'required|integer|exists:quality_parameters,id',
                    'order.*.display_order' => 'required|integer|min:0|max:65000',
                ]);
                foreach ($rawOrder as $entry) {
                    $normalized[] = ['id' => (int) $entry['id'], 'display_order' => (int) $entry['display_order']];
                }
            } else {
                $request->validate([
                    'order' => 'required|array|min:1',
                    'order.*' => 'required|integer|exists:quality_parameters,id',
                ]);
                foreach (array_values($rawOrder) as $idx => $id) {
                    $normalized[] = ['id' => (int) $id, 'display_order' => ($idx + 1) * 10];
                }
            }
        } else {
            return response()->json(['message' => 'Either order or items array is required.'], 422);
        }

        $this->withoutObserverBroadcast(['QualityParameter'], function () use ($normalized) {
            DB::transaction(function () use ($normalized) {
                foreach ($normalized as $entry) {
                    QualityParameter::where('id', $entry['id'])
                        ->update(['display_order' => $entry['display_order']]);
                }
            });
        });

        $params = QualityParameter::query()->ordered()->get();
        $this->broadcastChange('QualityParameter', 'updated', 0, ['reordered' => true, 'count' => $params->count()]);

        return response()->json(['quality_parameters' => $params]);
    }

    public function destroy(QualityParameter $qualityParameter)
    {
        if ($qualityParameter->is_system) {
            return response()->json([
                'message' => 'System quality parameters cannot be deleted. You can deactivate them instead.',
            ], 422);
        }

        $id = (int) $qualityParameter->id;
        $oldData = $qualityParameter->toArray();

        $this->withoutObserverBroadcast(['QualityParameter'], fn () => $qualityParameter->delete());
        $this->broadcastChange('QualityParameter', 'deleted', $id, $oldData);

        return response()->json(['message' => 'Quality parameter deleted']);
    }

    private function validateParameter(Request $request, ?int $ignoreId = null): array
    {
        $codeRule = Rule::unique('quality_parameters', 'code');
        if ($ignoreId !== null) {
            $codeRule->ignore($ignoreId);
        }

        return $request->validate([
            'code' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_\-]+$/', $codeRule],
            'category' => ['required', 'string', Rule::in(QualityParameter::CATEGORIES)],
            'name_fr' => 'required|string|max:160',
            'name_en' => 'nullable|string|max:160',
            'name_es' => 'nullable|string|max:160',
            'description_fr' => 'nullable|string|max:2000',
            'description_en' => 'nullable|string|max:2000',
            'description_es' => 'nullable|string|max:2000',
            'input_type' => ['required', 'string', Rule::in(QualityParameter::INPUT_TYPES)],
            'unit' => 'nullable|string|max:30',
            'min_value' => 'nullable|numeric',
            'max_value' => 'nullable|numeric',
            'warning_min' => 'nullable|numeric',
            'warning_max' => 'nullable|numeric',
            'target_value' => 'nullable|numeric',
            'scale_min' => 'nullable|integer|min:0|max:100',
            'scale_max' => 'nullable|integer|min:1|max:1000',
            'expected_boolean' => 'nullable|boolean',
            'options' => 'nullable|array',
            'options.*.value' => 'required_with:options|string|max:80',
            'options.*.label_fr' => 'nullable|string|max:160',
            'options.*.label_en' => 'nullable|string|max:160',
            'options.*.label_es' => 'nullable|string|max:160',
            'options.*.description_fr' => 'nullable|string|max:500',
            'options.*.description_en' => 'nullable|string|max:500',
            'options.*.description_es' => 'nullable|string|max:500',
            'options.*.score' => 'nullable|numeric|min:0|max:100',
            'options.*.status' => 'nullable|in:pass,warning,fail',
            'options.*.color' => 'nullable|string|max:30',
            'applies_to_modules' => 'nullable|array',
            'applies_to_modules.*' => 'string|in:production,charge,shipping,standalone,all',
            'applies_to_states' => 'nullable|array',
            'applies_to_states.*' => 'string|in:fresh,chilled,frozen,all',
            'applies_to_inspection_types' => 'nullable|array',
            'applies_to_inspection_types.*' => 'string|in:reception,pre_freezing,post_freezing,recheck,export_release',
            'is_active' => 'boolean',
            'is_required' => 'boolean',
            'is_critical' => 'boolean',
            'show_on_certificate' => 'boolean',
            'icon' => 'nullable|string|max:60',
            'weight_score' => 'nullable|numeric|min:0.01|max:100',
            'display_order' => 'nullable|integer|min:0|max:65000',
        ]);
    }
}
