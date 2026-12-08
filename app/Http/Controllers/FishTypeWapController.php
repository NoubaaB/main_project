<?php

namespace App\Http\Controllers;

use App\Models\FishType;
use App\Models\FishTypeWap;
use App\Rules\WarehouseStockScopeRule;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;

class FishTypeWapController extends Controller
{
    use BroadcastsModelChanges;

    /**
     * Display a listing of WAP rules for a given fish type.
     */
    public function index($fishTypeId)
    {
        $waps = FishTypeWap::with('warehouse')
            ->where('fish_type_id', $fishTypeId)
            ->orderBy('date_start', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['waps' => $waps], 200);
    }

    /**
     * Store a newly created WAP rule for a fish type.
     */
    public function store(Request $request, $fishTypeId)
    {
        $fishType = FishType::findOrFail($fishTypeId);
        $this->normalizeWapRequest($request);

        $data = $request->validate([
            'warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'wap' => 'required|numeric|min:0',
        ]);

        $data['fish_type_id'] = $fishType->id;
        $data['warehouse_id'] = $data['warehouse_id'] ?? null;

        $wap = FishTypeWap::create($data);
        $wap->load('warehouse');

        $this->broadcastChange('FishTypeWap', 'created', $wap->id, $wap->toArray());

        return response()->json([
            'wap' => $wap,
            'summary_snackbar' => [
                'model' => 'FishTypeWap',
                'action' => 'created',
                'title' => $fishType->name_fr ?? $fishType->name,
                'wap' => (float) $wap->wap,
                'scope' => $wap->scope,
                'is_ongoing' => $wap->is_ongoing,
            ],
        ], 201);
    }

    /**
     * Update the specified WAP rule.
     */
    public function update(Request $request, $id)
    {
        $wap = FishTypeWap::findOrFail($id);
        $this->normalizeWapRequest($request);

        $data = $request->validate([
            'warehouse_id' => ['nullable', 'exists:warehouses,id', new WarehouseStockScopeRule(WarehouseStockScopeRule::SCOPE_MERCHANDISE)],
            'date_start' => 'required|date',
            'date_end' => 'nullable|date|after_or_equal:date_start',
            'wap' => 'required|numeric|min:0',
        ]);

        $data['warehouse_id'] = array_key_exists('warehouse_id', $data) ? $data['warehouse_id'] : $wap->warehouse_id;

        $oldData = $wap->toArray();
        $wap->update($data);
        $wap->load(['warehouse', 'fishType']);

        $this->broadcastChange('FishTypeWap', 'updated', $wap->id, $wap->toArray(), $oldData);

        return response()->json([
            'wap' => $wap,
            'summary_snackbar' => [
                'model' => 'FishTypeWap',
                'action' => 'updated',
                'title' => $wap->fishType?->name_fr ?? $wap->fishType?->name,
                'wap' => (float) $wap->wap,
                'scope' => $wap->scope,
                'is_ongoing' => $wap->is_ongoing,
            ],
        ], 200);
    }

    private function normalizeWapRequest(Request $request): void
    {
        if ($request->has('warehouse_id') && in_array($request->input('warehouse_id'), ['', 'null', 'all', 'company_all', 0, '0'], true)) {
            $request->merge(['warehouse_id' => null]);
        }

        if ($request->has('is_ongoing') && $request->boolean('is_ongoing')) {
            $request->merge(['date_end' => null]);
        } elseif ($request->has('date_end') && (!is_string($request->date_end) || strtotime($request->date_end) === false)) {
            $request->merge(['date_end' => null]);
        }
    }

    /**
     * Remove the specified WAP rule.
     */
    public function destroy($id)
    {
        $wap = FishTypeWap::with('fishType')->findOrFail($id);
        $wapId = $wap->id;
        $title = $wap->fishType?->name_fr ?? $wap->fishType?->name;
        $wap->delete();

        $this->broadcastChange('FishTypeWap', 'deleted', (int)$wapId);

        return response()->json([
            'message' => 'WAP rule deleted',
            'summary_snackbar' => [
                'model' => 'FishTypeWap',
                'action' => 'deleted',
                'title' => $title,
            ],
        ], 200);
    }
}
