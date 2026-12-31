<?php

namespace App\Http\Controllers;

use App\Models\PackageType;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;

class PackageTypeController extends Controller
{
    use BroadcastsModelChanges;

    public function index()
    {
        $package_types = PackageType::orderBy('name_fr')->get();
        return response()->json(['package_types' => $package_types]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name_fr' => 'required|string|max:255',
            'name_en' => 'nullable|string|max:255',
            'name_es' => 'nullable|string|max:255',
            'name_in_invoice' => 'nullable|string|max:255',
            'size' => 'nullable|max:255',
            'description' => 'nullable|string|max:1000',
            'type_emballage' => 'nullable|string|max:255',
        ]);

        $validated['name_en'] = $validated['name_en'] ?? $validated['name_fr'] ?? $request->input('name', '');
        $validated['name_es'] = $validated['name_es'] ?? $validated['name_fr'] ?? $request->input('name', '');
        $validated['size'] = (int)($validated['size'] ?? 0);
        $validated['name_in_invoice'] = $validated['name_in_invoice'] ?? $validated['name_fr'] ?? '';

        $packageType = $this->withoutObserverBroadcast(['PackageType'], function () use ($validated) {
            return PackageType::create($validated);
        });

        $this->broadcastChange('PackageType', 'created', $packageType->id, $packageType->toArray());

        return response()->json(['package_type' => $packageType], 201);
    }

    public function show(PackageType $packageType)
    {
        return response()->json(['package_type' => $packageType]);
    }

    public function update(Request $request, PackageType $packageType)
    {
        $validated = $request->validate([
            'name_fr' => 'required|string|max:255',
            'name_en' => 'nullable|string|max:255',
            'name_es' => 'nullable|string|max:255',
            'name_in_invoice' => 'nullable|string|max:255',
            'size' => 'nullable|max:255',
            'description' => 'nullable|string|max:1000',
            'type_emballage' => 'nullable|string|max:255',
        ]);

        $this->withoutObserverBroadcast(['PackageType'], function () use ($packageType, $validated) {
            $packageType->update($validated);
        });

        $this->broadcastChange('PackageType', 'updated', $packageType->id, $packageType->toArray());

        return response()->json(['package_type' => $packageType]);
    }

    public function destroy(PackageType $packageType)
    {
        $packageId = $packageType->id;
        $this->withoutObserverBroadcast(['PackageType'], fn () => $packageType->delete());
        $this->broadcastChange('PackageType', 'deleted', $packageId);

        return response()->json(['message' => 'Deleted']);
    }
}
