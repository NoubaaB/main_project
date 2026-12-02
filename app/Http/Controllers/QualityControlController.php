<?php

namespace App\Http\Controllers;

use App\Models\Production;
use App\Models\QualityControl;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;

class QualityControlController extends Controller
{
    use BroadcastsModelChanges;

    private function gradeRule(): string
    {
        return 'nullable|in:extra,a,b,non_admis';
    }

    /**
     * Get all QC records for a specific production.
     */
    public function show(Production $production)
    {
        $qcs = $production->qualityControls()->with('creator', 'approver')->get();
        return response()->json(['quality_controls' => $qcs]);
    }

    /**
     * Create a QC record for a production (one per species).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'production_id' => 'required|exists:productions,id',
            'lot_id' => 'nullable|string|max:255',
            'species' => 'nullable|string|max:255',
            'quantity_kg' => 'nullable|numeric|min:0',
            'catch_date' => 'nullable|date',
            'storage_type' => 'nullable|in:fresh,chilled,frozen',
            'inspection_type' => 'nullable|in:reception,pre_freezing,post_freezing,recheck,export_release',
            'inspector_name' => 'nullable|string|max:255',
            'inspection_date' => 'required|date',
            'temperature' => 'nullable|numeric',
            'skin_grade' => $this->gradeRule(),
            'eye_grade' => $this->gradeRule(),
            'gills_grade' => $this->gradeRule(),
            'abdomen_grade' => $this->gradeRule(),
            'backbone_grade' => $this->gradeRule(),
            'organs_grade' => $this->gradeRule(),
            'texture_grade' => $this->gradeRule(),
            'odor_grade' => $this->gradeRule(),
            'notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
            'reinspection_required' => 'nullable|boolean',
        ]);

        $data['created_by'] = $request->user()?->id;
        $data['approval_status'] = 'pending';

        $qc = $this->withoutObserverBroadcast(['QualityControl'], function () use ($data) {
            $qc = QualityControl::create($data);
            $result = $qc->computeGrade();
            $qc->update($result);
            return $qc;
        });

        $qc->load('creator', 'approver', 'production:id,charge_id');
        $this->broadcastChange('QualityControl', 'created', $qc->id, $this->buildBroadcastPayload($qc));

        return response()->json(['quality_control' => $qc], 201);
    }

    /**
     * Update an existing QC record.
     */
    public function update(Request $request, QualityControl $qualityControl)
    {
        $data = $request->validate([
            'lot_id' => 'nullable|string|max:255',
            'species' => 'nullable|string|max:255',
            'quantity_kg' => 'nullable|numeric|min:0',
            'catch_date' => 'nullable|date',
            'storage_type' => 'nullable|in:fresh,chilled,frozen',
            'inspection_type' => 'nullable|in:reception,pre_freezing,post_freezing,recheck,export_release',
            'inspector_name' => 'nullable|string|max:255',
            'inspection_date' => 'required|date',
            'temperature' => 'nullable|numeric',
            'skin_grade' => $this->gradeRule(),
            'eye_grade' => $this->gradeRule(),
            'gills_grade' => $this->gradeRule(),
            'abdomen_grade' => $this->gradeRule(),
            'backbone_grade' => $this->gradeRule(),
            'organs_grade' => $this->gradeRule(),
            'texture_grade' => $this->gradeRule(),
            'odor_grade' => $this->gradeRule(),
            'notes' => 'nullable|string|max:2000',
            'corrective_action' => 'nullable|string|max:2000',
            'reinspection_required' => 'nullable|boolean',
        ]);

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($qualityControl, $data) {
            $qualityControl->update($data);
            $result = $qualityControl->computeGrade();
            $qualityControl->update($result);
        });

        $qualityControl->load('creator', 'approver', 'production:id,charge_id');
        $this->broadcastChange('QualityControl', 'updated', $qualityControl->id, $this->buildBroadcastPayload($qualityControl));

        return response()->json(['quality_control' => $qualityControl]);
    }

    /**
     * Approve / reject a QC record.
     */
    public function approve(Request $request, QualityControl $qualityControl)
    {
        $data = $request->validate([
            'approval_status' => 'required|in:approved,rejected,needs_reinspection',
        ]);

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($qualityControl, $data, $request) {
            $qualityControl->update([
                'approval_status' => $data['approval_status'],
                'approved_by' => $request->user()?->id,
            ]);
        });

        $qualityControl->load('creator', 'approver', 'production:id,charge_id');
        $this->broadcastChange('QualityControl', 'updated', $qualityControl->id, $this->buildBroadcastPayload($qualityControl));

        return response()->json(['quality_control' => $qualityControl]);
    }

    /**
     * Delete a QC record.
     */
    public function destroy(QualityControl $qualityControl)
    {
        $id = (int) $qualityControl->id;
        $qualityControl->loadMissing('production:id,charge_id');
        $productionId = $qualityControl->production_id ? (int) $qualityControl->production_id : null;
        $chargeId = $qualityControl->getAttribute('charge_id') ?? $qualityControl->production?->charge_id;

        $this->withoutObserverBroadcast(['QualityControl'], function () use ($qualityControl) {
            $qualityControl->delete();
        });

        $payload = array_filter([
            'production_id' => $productionId,
            'charge_id' => $chargeId !== null ? (int) $chargeId : null,
        ], fn ($v) => $v !== null);

        $this->broadcastChange('QualityControl', 'deleted', $id, $payload);

        return response()->json(['message' => 'Quality control record deleted']);
    }

    private function buildBroadcastPayload(QualityControl $qc): array
    {
        $payload = $qc->toArray();
        $chargeId = $qc->getAttribute('charge_id') ?? $qc->production?->charge_id;
        if ($chargeId !== null) {
            $payload['charge_id'] = (int) $chargeId;
        }
        unset($payload['production']);
        return $payload;
    }
}
