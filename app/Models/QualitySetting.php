<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class QualitySetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'enable_qc_on_productions',
        'enable_qc_on_charges',
        'enable_qc_on_shippings',
        'auto_evaluate_decision',
        'evaluation_mode',
        'auto_reject_on_critical_fail',
        'auto_reject_on_non_admis',
        'auto_reinspection_on_warning',
        'allow_manual_decision_override',
        'min_pass_score_percent',
        'min_warning_score_percent',
        'fresh_temp_min',
        'fresh_temp_max',
        'frozen_temp_min',
        'frozen_temp_max',
        'require_inspector_signoff',
        'require_supervisor_approval',
        'require_corrective_action_on_fail',
        'lock_production_on_approved_qc',
        'reference_prefix',
        'sanitary_approval_number',
        'regulatory_standard_label',
        'certificate_header_note_fr',
        'certificate_header_note_en',
        'certificate_header_note_es',
        'certificate_footer_note_fr',
        'certificate_footer_note_en',
        'certificate_footer_note_es',
        'show_signature_blocks',
        'updated_by',
    ];

    protected $casts = [
        'enable_qc_on_productions' => 'boolean',
        'enable_qc_on_charges' => 'boolean',
        'enable_qc_on_shippings' => 'boolean',
        'auto_evaluate_decision' => 'boolean',
        'auto_reject_on_critical_fail' => 'boolean',
        'auto_reject_on_non_admis' => 'boolean',
        'auto_reinspection_on_warning' => 'boolean',
        'allow_manual_decision_override' => 'boolean',
        'min_pass_score_percent' => 'float',
        'min_warning_score_percent' => 'float',
        'fresh_temp_min' => 'float',
        'fresh_temp_max' => 'float',
        'frozen_temp_min' => 'float',
        'frozen_temp_max' => 'float',
        'require_inspector_signoff' => 'boolean',
        'require_supervisor_approval' => 'boolean',
        'require_corrective_action_on_fail' => 'boolean',
        'lock_production_on_approved_qc' => 'boolean',
        'show_signature_blocks' => 'boolean',
    ];

    public static function defaults(): array
    {
        return [
            'enable_qc_on_productions' => true,
            'enable_qc_on_charges' => true,
            'enable_qc_on_shippings' => true,
            'auto_evaluate_decision' => true,
            'evaluation_mode' => 'strict_worst',
            'auto_reject_on_critical_fail' => true,
            'auto_reject_on_non_admis' => true,
            'auto_reinspection_on_warning' => false,
            'allow_manual_decision_override' => true,
            'min_pass_score_percent' => 80.00,
            'min_warning_score_percent' => 60.00,
            'fresh_temp_min' => -1.00,
            'fresh_temp_max' => 4.00,
            'frozen_temp_min' => -30.00,
            'frozen_temp_max' => -18.00,
            'require_inspector_signoff' => true,
            'require_supervisor_approval' => false,
            'require_corrective_action_on_fail' => true,
            'lock_production_on_approved_qc' => true,
            'reference_prefix' => 'QC',
            'sanitary_approval_number' => null,
            'regulatory_standard_label' => 'EU Reg. 103/76 & HACCP Cold-Chain',
            'certificate_header_note_fr' => 'Certificat officiel de contrôle qualité interne — Conforme HACCP & Règlement (CE) n° 103/76.',
            'certificate_header_note_en' => 'Official internal quality control certificate — Compliant with HACCP & Regulation (EC) No. 103/76.',
            'certificate_header_note_es' => 'Certificado oficial de control de calidad interno — Conforme HACCP y Reglamento (CE) n.º 103/76.',
            'certificate_footer_note_fr' => 'Document contrôlé et archivé dans le système qualité. Toute non-conformité critique entraîne l\'isolement immédiat du lot.',
            'certificate_footer_note_en' => 'Controlled quality document. Any critical non-conformity triggers immediate lot quarantine.',
            'certificate_footer_note_es' => 'Documento de calidad controlado. Toda no conformidad crítica conlleva el aislamiento inmediato del lote.',
            'show_signature_blocks' => true,
        ];
    }

    public static function current(): self
    {
        $setting = static::query()->find(1) ?? static::query()->first();
        if ($setting) {
            return $setting;
        }

        return static::query()->create(array_merge(['id' => 1], static::defaults()));
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
