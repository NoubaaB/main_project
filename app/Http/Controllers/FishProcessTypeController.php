<?php

namespace App\Http\Controllers;

use App\Models\FishProcessType;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;

class FishProcessTypeController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * Display a listing of fish process types with fish_types count.
     */
    public function index()
    {
        $processTypes = FishProcessType::withCount('fish_types')->get();
        return response()->json(['fish_process_types' => $processTypes], 200);
    }

    /**
     * Store a newly created fish process type (used by autocomplete create-on-enter).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'nullable|string|max:255|unique:fish_process_types,name',
            'description' => 'nullable|string|max:500',
            'productivity_color' => 'nullable|string|max:50',
        ]);

        $processType = $this->withoutObserverBroadcast(['FishProcessType'], fn () => FishProcessType::create($data));
        $processType->loadCount('fish_types');
        $this->broadcastChange('FishProcessType', 'created', $processType->id, $processType->toArray());

        return response()->json(['fish_process_type' => $processType], 201);
    }

    /**
     * Update the specified fish process type.
     */
    public function update(Request $request, $id)
    {
        $processType = FishProcessType::findOrFail($id);

        $data = $request->validate([
            'name' => 'nullable|string|max:255|unique:fish_process_types,name,' . $id,
            'description' => 'nullable|string|max:500',
            'productivity_color' => 'nullable|string|max:50',
        ]);

        $this->withoutObserverBroadcast(['FishProcessType'], fn () => $processType->update($data));
        $processType->loadCount('fish_types');
        $this->broadcastChange('FishProcessType', 'updated', $processType->id, $processType->toArray());

        return response()->json(['fish_process_type' => $processType], 200);
    }

    /**
     * Remove the specified fish process type.
     */
    public function destroy($id)
    {
        $processType = FishProcessType::findOrFail($id);
        $this->withoutObserverBroadcast(['FishProcessType'], fn () => $processType->delete());
        $this->broadcastChange('FishProcessType', 'deleted', (int)$id);

        return response()->json(['message' => 'Fish process type deleted'], 200);
    }
}
