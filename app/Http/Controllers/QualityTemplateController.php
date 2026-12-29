<?php

namespace App\Http\Controllers;

use App\Models\QualityTemplate;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class QualityTemplateController extends Controller
{
    use BroadcastsModelChanges;

    public function index(Request $request)
    {
        $query = QualityTemplate::query()->ordered();

        if ($request->filled('source_module')) {
            $mod = (string) $request->input('source_module');
            $query->where(function ($q) use ($mod) {
                $q->where('source_module', $mod)->orWhere('source_module', 'all');
            });
        }
        if ($request->filled('storage_type')) {
            $st = (string) $request->input('storage_type');
            $query->where(function ($q) use ($st) {
                $q->where('storage_type', $st)->orWhere('storage_type', 'all');
            });
        }
        if ($request->boolean('active_only')) {
            $query->where('is_active', true);
        }

        return response()->json(['quality_templates' => $query->get()]);
    }

    public function store(Request $request)
    {
        $data = $this->validateTemplate($request);
        $data['is_system'] = false;

        if (empty($data['code'])) {
            $baseCode = Str::slug(($data['name_en'] ?? '') ?: $data['name_fr'], '_');
            $baseCode = substr($baseCode ?: 'template', 0, 64);
            $code = $baseCode;
            $suffix = 1;
            while (QualityTemplate::withTrashed()->where('code', $code)->exists()) {
                $code = $baseCode . '_' . $suffix++;
            }
            $data['code'] = $code;
        }

        $data['name_en'] = !empty($data['name_en']) ? $data['name_en'] : $data['name_fr'];
        $data['name_es'] = !empty($data['name_es']) ? $data['name_es'] : $data['name_fr'];
        $data['source_module'] = $data['source_module'] ?? 'all';
        $data['storage_type'] = $data['storage_type'] ?? 'all';
        $data['parameter_ids'] = array_values(array_unique(array_map('intval', $data['parameter_ids'] ?? [])));
        if (!isset($data['display_order'])) {
            $data['display_order'] = ((int) QualityTemplate::max('display_order')) + 10;
        }

        $template = $this->withoutObserverBroadcast(['QualityTemplate'], function () use ($data) {
            return DB::transaction(function () use ($data) {
                if (!empty($data['is_default'])) {
                    QualityTemplate::where('source_module', $data['source_module'])
                        ->where('storage_type', $data['storage_type'])
                        ->update(['is_default' => false]);
                }
                return QualityTemplate::create($data);
            });
        });

        $this->broadcastChange('QualityTemplate', 'created', $template->id, $template->toArray());

        return response()->json(['quality_template' => $template], 201);
    }

    public function update(Request $request, QualityTemplate $qualityTemplate)
    {
        $data = $this->validateTemplate($request, $qualityTemplate->id);
        $oldData = $qualityTemplate->toArray();

        if ($qualityTemplate->is_system) {
            unset($data['code'], $data['is_system']);
        } else {
            $data['is_system'] = false;
        }

        if (array_key_exists('name_fr', $data)) {
            $data['name_en'] = !empty($data['name_en']) ? $data['name_en'] : $data['name_fr'];
            $data['name_es'] = !empty($data['name_es']) ? $data['name_es'] : $data['name_fr'];
        }
        if (isset($data['parameter_ids'])) {
            $data['parameter_ids'] = array_values(array_unique(array_map('intval', $data['parameter_ids'])));
        }

        $targetModule = $data['source_module'] ?? $qualityTemplate->source_module;
        $targetStorage = $data['storage_type'] ?? $qualityTemplate->storage_type;

        $this->withoutObserverBroadcast(['QualityTemplate'], function () use ($qualityTemplate, $data, $targetModule, $targetStorage) {
            DB::transaction(function () use ($qualityTemplate, $data, $targetModule, $targetStorage) {
                if (!empty($data['is_default'])) {
                    QualityTemplate::where('id', '!=', $qualityTemplate->id)
                        ->where('source_module', $targetModule)
                        ->where('storage_type', $targetStorage)
                        ->update(['is_default' => false]);
                }
                $qualityTemplate->update($data);
            });
        });
        $qualityTemplate->refresh();

        $this->broadcastChange('QualityTemplate', 'updated', $qualityTemplate->id, $qualityTemplate->toArray(), $oldData);

        return response()->json(['quality_template' => $qualityTemplate]);
    }

    public function destroy(QualityTemplate $qualityTemplate)
    {
        if ($qualityTemplate->is_system) {
            return response()->json([
                'message' => 'System quality templates cannot be deleted. You can deactivate them instead.',
            ], 422);
        }

        $id = (int) $qualityTemplate->id;
        $oldData = $qualityTemplate->toArray();

        $this->withoutObserverBroadcast(['QualityTemplate'], fn () => $qualityTemplate->delete());
        $this->broadcastChange('QualityTemplate', 'deleted', $id, $oldData);

        return response()->json(['message' => 'Quality template deleted']);
    }

    private function validateTemplate(Request $request, ?int $ignoreId = null): array
    {
        $codeRule = Rule::unique('quality_templates', 'code');
        if ($ignoreId !== null) {
            $codeRule->ignore($ignoreId);
        }

        return $request->validate([
            'code' => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_\-]+$/', $codeRule],
            'name_fr' => 'required|string|max:160',
            'name_en' => 'nullable|string|max:160',
            'name_es' => 'nullable|string|max:160',
            'description_fr' => 'nullable|string|max:2000',
            'description_en' => 'nullable|string|max:2000',
            'description_es' => 'nullable|string|max:2000',
            'source_module' => 'nullable|string|in:all,production,charge,shipping,standalone',
            'storage_type' => 'nullable|string|in:all,fresh,chilled,frozen',
            'default_inspection_type' => 'nullable|string|in:reception,pre_freezing,post_freezing,recheck,export_release',
            'parameter_ids' => 'required|array',
            'parameter_ids.*' => 'integer|exists:quality_parameters,id',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'display_order' => 'nullable|integer|min:0|max:65000',
        ]);
    }
}
