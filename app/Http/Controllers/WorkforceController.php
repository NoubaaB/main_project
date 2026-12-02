<?php

namespace App\Http\Controllers;

use App\Models\Workforce;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Traits\BroadcastsModelChanges;

class WorkforceController extends Controller
{
    use BroadcastsModelChanges;
    /**
     * Display a listing of workforces.
     */
    public function index(): JsonResponse
    {
        $workforces = Workforce::orderBy('full_name')->get();
        return response()->json(['workforces' => $workforces], 200);
    }

    /**
     * Store a newly created workforce.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'full_name' => 'required|string|max:255',
            'matricule' => 'required|string|max:100|unique:workforces,matricule',
            'nationality' => 'nullable|string|max:100',
            'sex' => 'required|in:male,female',
            'cni' => 'nullable|string|max:100',
            'is_migrant' => 'boolean',
            'salary_statement' => 'boolean',
            'fixed_daily_pay' => 'boolean',
            'cnss_id' => 'nullable|string|max:100',
            'daily_price' => 'nullable|numeric|min:0',
        ]);

        $workforce = $this->withoutObserverBroadcast(['Workforce'], function () use ($data) {
            return Workforce::create($data);
        });
        $workforce->load($this->workforceRelations($workforce));
        $this->broadcastChange('Workforce', 'created', $workforce->id, $workforce->toArray());

        return response()->json(['workforce' => $workforce], 201);
    }

    /**
     * Update the specified workforce.
     */
    public function update(Request $request, $id): JsonResponse
    {
        $workforce = Workforce::findOrFail($id);

        $data = $request->validate([
            'full_name' => 'required|string|max:255',
            'matricule' => 'required|string|max:100|unique:workforces,matricule,' . $id,
            'nationality' => 'nullable|string|max:100',
            'sex' => 'required|in:male,female',
            'cni' => 'nullable|string|max:100',
            'is_migrant' => 'boolean',
            'salary_statement' => 'boolean',
            'fixed_daily_pay' => 'boolean',
            'cnss_id' => 'nullable|string|max:100',
            'daily_price' => 'nullable|numeric|min:0',
        ]);

        $oldData = $workforce->toArray();
        $this->withoutObserverBroadcast(['Workforce'], function () use ($workforce, $data) {
            $workforce->update($data);
        });
        $workforce = $workforce->fresh();
        $workforce->load($this->workforceRelations($workforce));
        $this->broadcastChange('Workforce', 'updated', $workforce->id, $workforce->toArray(), $oldData);

        return response()->json(['workforce' => $workforce], 200);
    }

    /**
     * Remove the specified workforce.
     */
    public function destroy($id): JsonResponse
    {
        $workforce = Workforce::findOrFail($id);
        $workforceId = $workforce->id;
        $this->withoutObserverBroadcast(['Workforce'], function () use ($workforce) {
            $workforce->delete();
        });
        $this->broadcastChange('Workforce', 'deleted', $workforceId);

        return response()->json(['message' => 'Workforce deleted successfully'], 200);
    }

    private function workforceRelations(Workforce $workforce): array
    {
        $relations = ['teams'];
        foreach (['section', 'corporal'] as $rel) {
            if (method_exists($workforce, $rel)) {
                $relations[] = $rel;
            }
        }
        return $relations;
    }
}
