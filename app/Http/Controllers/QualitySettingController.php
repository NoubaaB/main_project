<?php

namespace App\Http\Controllers;

use App\Models\QualitySetting;
use App\Traits\BroadcastsModelChanges;
use Illuminate\Http\Request;

class QualitySettingController extends Controller
{
    use BroadcastsModelChanges;

    public function index()
    {
        return response()->json(['quality_settings' => QualitySetting::current()]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'enable_qc_on_productions' => 'boolean',
            'enable_qc_on_charges' => 'boolean',
            'enable_qc_on_shippings' => 'boolean',
            'auto_evaluate_decision' => 'boolean',
            'evaluation_mode' => 'nullable|string|in:strict_worst,weighted_score',
            'auto_reject_on_critical_fail' => 'boolean',
            'auto_reject_on_non_admis' => 'boolean',
            'auto_reinspection_on_warning' => 'boolean',
            'allow_manual_decision_override' => 'boolean',
            'min_pass_score_percent' => 'nullable|numeric|min:0|max:100',
            'min_warning_score_percent' => 'nullable|numeric|min:0|max:100',
            'fresh_temp_min' => 'nullable|numeric|min:-60|max:40',
            'fresh_temp_max' => 'nullable|numeric|min:-60|max:40',
            'frozen_temp_min' => 'nullable|numeric|min:-80|max:10',
            'frozen_temp_max' => 'nullable|numeric|min:-80|max:10',
            'require_inspector_signoff' => 'boolean',
            'require_supervisor_approval' => 'boolean',
            'require_corrective_action_on_fail' => 'boolean',
            'lock_production_on_approved_qc' => 'boolean',
            'reference_prefix' => 'nullable|string|max:20|regex:/^[A-Za-z0-9\-_]+$/',
            'sanitary_approval_number' => 'nullable|string|max:80',
            'regulatory_standard_label' => 'nullable|string|max:160',
            'certificate_header_note_fr' => 'nullable|string|max:2000',
            'certificate_header_note_en' => 'nullable|string|max:2000',
            'certificate_header_note_es' => 'nullable|string|max:2000',
            'certificate_footer_note_fr' => 'nullable|string|max:2000',
            'certificate_footer_note_en' => 'nullable|string|max:2000',
            'certificate_footer_note_es' => 'nullable|string|max:2000',
            'show_signature_blocks' => 'boolean',
        ]);

        $setting = QualitySetting::current();
        $oldData = $setting->toArray();
        $data['updated_by'] = $request->user()?->id;

        $this->withoutObserverBroadcast(['QualitySetting'], fn () => $setting->update($data));
        $setting->refresh();

        $this->broadcastChange('QualitySetting', 'updated', $setting->id, $setting->toArray(), $oldData);

        return response()->json(['quality_settings' => $setting]);
    }

    public function reset(Request $request)
    {
        $setting = QualitySetting::current();
        $oldData = $setting->toArray();

        $defaults = QualitySetting::defaults();
        $defaults['updated_by'] = $request->user()?->id;

        $this->withoutObserverBroadcast(['QualitySetting'], fn () => $setting->update($defaults));
        $setting->refresh();

        $this->broadcastChange('QualitySetting', 'updated', $setting->id, $setting->toArray(), $oldData);

        return response()->json(['quality_settings' => $setting]);
    }
}
