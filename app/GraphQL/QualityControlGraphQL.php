<?php

namespace App\GraphQL;

use App\Http\Controllers\QualityControlController;
use App\Http\Controllers\QualityParameterController;
use App\Http\Controllers\QualitySettingController;
use App\Http\Controllers\QualityTemplateController;
use App\Models\QualityControl;
use GraphQL\Error\UserError;
use Illuminate\Http\Request;

class QualityControlGraphQL
{
    public static function getSDL(): string
    {
        return <<<GQL
extend type Query {
    qualityControls(
        date_start: String
        date_end: String
        source_type: String
        approval_status: String
        conformity_status: String
        overall_grade: String
        decision: String
        search: String
        production_id: Int
        charge_id: Int
        shipping_id: Int
    ): [QualityControlRecord]
    qualityControl(id: ID!): QualityControlRecord
    qualityParameters(
        category: String
        active_only: Boolean
        module: String
        state: String
    ): [QualityParameterType]
    qualityTemplates(
        source_module: String
        storage_type: String
        active_only: Boolean
    ): [QualityTemplateType]
    qualitySettings: QualitySettingType
}

type QualityControlItemType {
    id: ID!
    quality_control_id: Int
    quality_parameter_id: Int
    parameter_code: String
    parameter_type: String
    check_name: String
    result: String
    status: String
    is_critical_breach: Boolean
    value: String
    numeric_value: Float
    boolean_value: Boolean
    unit: String
    display_order: Int
    notes: String
}

type QualityControlRecord {
    id: ID!
    reference_code: String
    source_type: String
    production_id: Int
    charge_id: Int
    shipping_id: Int
    quality_template_id: Int
    lot_id: String
    species: String
    quantity_kg: Float
    catch_date: String
    storage_type: String
    inspection_type: String
    inspector_name: String
    inspection_date: String
    temperature: Float
    skin_grade: String
    eye_grade: String
    gills_grade: String
    abdomen_grade: String
    backbone_grade: String
    organs_grade: String
    texture_grade: String
    odor_grade: String
    overall_grade: String
    decision: String
    conformity_status: String
    conformity_score: Float
    evaluated_params_count: Int
    failed_params_count: Int
    warning_params_count: Int
    critical_failed: Boolean
    notes: String
    corrective_action: String
    reinspection_required: Boolean
    approval_status: String
    approved_at: String
    creator: UserSummary
    approver: UserSummary
    items: [QualityControlItemType]
    created_at: String
    updated_at: String
}

type QualityParameterType {
    id: ID!
    code: String
    category: String
    name_fr: String
    name_en: String
    name_es: String
    description_fr: String
    description_en: String
    description_es: String
    input_type: String
    unit: String
    min_value: Float
    max_value: Float
    warning_min: Float
    warning_max: Float
    target_value: Float
    scale_min: Int
    scale_max: Int
    expected_boolean: Boolean
    applies_to_modules: [String]
    applies_to_states: [String]
    applies_to_inspection_types: [String]
    is_active: Boolean
    is_required: Boolean
    is_critical: Boolean
    is_system: Boolean
    show_on_certificate: Boolean
    legacy_column: String
    icon: String
    weight_score: Float
    display_order: Int
}

type QualityTemplateType {
    id: ID!
    code: String
    name_fr: String
    name_en: String
    name_es: String
    description_fr: String
    description_en: String
    description_es: String
    source_module: String
    storage_type: String
    default_inspection_type: String
    parameter_ids: [Int]
    is_default: Boolean
    is_active: Boolean
    is_system: Boolean
    display_order: Int
}

type QualitySettingType {
    id: ID!
    enable_qc_on_productions: Boolean
    enable_qc_on_charges: Boolean
    enable_qc_on_shippings: Boolean
    auto_evaluate_decision: Boolean
    evaluation_mode: String
    auto_reject_on_critical_fail: Boolean
    auto_reject_on_non_admis: Boolean
    auto_reinspection_on_warning: Boolean
    allow_manual_decision_override: Boolean
    min_pass_score_percent: Float
    min_warning_score_percent: Float
    fresh_temp_min: Float
    fresh_temp_max: Float
    frozen_temp_min: Float
    frozen_temp_max: Float
    require_inspector_signoff: Boolean
    require_supervisor_approval: Boolean
    require_corrective_action_on_fail: Boolean
    lock_production_on_approved_qc: Boolean
    reference_prefix: String
    sanitary_approval_number: String
    regulatory_standard_label: String
    certificate_header_note_fr: String
    certificate_header_note_en: String
    certificate_header_note_es: String
    certificate_footer_note_fr: String
    certificate_footer_note_en: String
    certificate_footer_note_es: String
    show_signature_blocks: Boolean
}
GQL;
    }

    public static function getResolvers(): array
    {
        $hasAnyPerm = static function ($context, array $perms): bool {
            $user = $context['user'] ?? auth()->user();
            if (!$user) {
                return false;
            }
            foreach ($perms as $perm) {
                if ($user->hasPermission($perm)) {
                    return true;
                }
            }
            return false;
        };

        $paramReadPerms = [
            'quality_control.view',
            'production.view',
            'charges.view',
            'shippings.view',
            'settings.quality',
            'settings.manage',
        ];

        return [
            'qualityControls' => function ($root, array $args, $context) use ($hasAnyPerm) {
                if (!$hasAnyPerm($context, ['quality_control.view', 'production.view'])) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $controller = app(QualityControlController::class);
                $resp = $controller->index(new Request($args));
                $data = $resp->getData(true);

                return $data['quality_controls'] ?? [];
            },
            'qualityControl' => function ($root, array $args, $context) use ($hasAnyPerm) {
                if (!$hasAnyPerm($context, ['quality_control.view', 'production.view'])) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $qc = QualityControl::with(['creator:id,name,email', 'approver:id,name,email', 'items.parameter'])
                    ->find($args['id'] ?? null);

                return $qc ? $qc->toArray() : null;
            },
            'qualityParameters' => function ($root, array $args, $context) use ($hasAnyPerm, $paramReadPerms) {
                if (!$hasAnyPerm($context, $paramReadPerms)) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $controller = app(QualityParameterController::class);
                $resp = $controller->index(new Request($args));
                $data = $resp->getData(true);

                return $data['quality_parameters'] ?? [];
            },
            'qualityTemplates' => function ($root, array $args, $context) use ($hasAnyPerm, $paramReadPerms) {
                if (!$hasAnyPerm($context, $paramReadPerms)) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $controller = app(QualityTemplateController::class);
                $resp = $controller->index(new Request($args));
                $data = $resp->getData(true);

                return $data['quality_templates'] ?? [];
            },
            'qualitySettings' => function ($root, array $args, $context) use ($hasAnyPerm, $paramReadPerms) {
                if (!$hasAnyPerm($context, $paramReadPerms)) {
                    throw new UserError('You do not have permission to perform this action.');
                }

                $controller = app(QualitySettingController::class);
                $resp = $controller->index();
                $data = $resp->getData(true);

                return $data['quality_settings'] ?? null;
            },
        ];
    }
}
