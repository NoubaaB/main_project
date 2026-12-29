import { describe, it, expect, beforeEach, vi } from 'vitest';
import { createPinia, setActivePinia } from 'pinia';
import axios from 'axios';

import {
  QC_ACCENT,
  QC_HERO_GRADIENT,
  QC_CATEGORIES,
  QC_CATEGORY_MAP,
  QC_INPUT_TYPES,
  QC_INPUT_TYPE_MAP,
  EU_GRADES,
  GRADE_COLORS,
  GRADE_ICONS,
  DECISION_COLORS,
  APPROVAL_COLORS,
  CONFORMITY_COLORS,
  CONFORMITY_ICONS,
  DEFAULT_QUALITY_SETTINGS,
  getCategoryMeta,
  getInputTypeMeta,
  getLocalizedParamField,
  filterParametersForContext,
  evaluateParameterItem,
  evaluateInspection,
  getOptimalValueForParameter,
  summarizeRecordQc,
} from '@/utils/qcEvaluation';
import { useQualityControl } from '@/stores/QualityControl';

describe('qcEvaluation.js — Constants & Metadata', () => {
  it('exposes official Petrol-Cyan module tokens and dual array/keyed category & input-type metadata', () => {
    expect(QC_ACCENT).toBe('#0E7490');
    expect(QC_HERO_GRADIENT).toBe('linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%)');

    expect(Array.isArray(QC_CATEGORIES)).toBe(true);
    expect(QC_CATEGORIES).toHaveLength(6);
    expect(QC_CATEGORIES.map((c) => c.value)).toEqual([
      'organoleptic',
      'thermal',
      'physicochemical',
      'hygiene_packaging',
      'logistics_traceability',
      'custom',
    ]);
    // Keyed direct access works without duplicating Object.values entries
    expect(QC_CATEGORIES.thermal.icon).toBe('mdi-thermometer');
    expect(Object.values(QC_CATEGORIES)).toHaveLength(6);
    expect(QC_CATEGORY_MAP.organoleptic.color).toBe('#0E7490');
    expect(getCategoryMeta('unknown_cat').value).toBe('custom');

    expect(Array.isArray(QC_INPUT_TYPES)).toBe(true);
    expect(QC_INPUT_TYPES).toHaveLength(6);
    expect(QC_INPUT_TYPES.map((t) => t.value)).toEqual([
      'numeric_range',
      'eu_grade',
      'score_scale',
      'boolean',
      'select',
      'text',
    ]);
    expect(QC_INPUT_TYPES.numeric_range.labelKey).toBe('qc_type_numeric_range');
    expect(QC_INPUT_TYPE_MAP.boolean.icon).toBe('mdi-check-decagram-outline');
    expect(getInputTypeMeta('numeric_range').value).toBe('numeric_range');

    expect(EU_GRADES).toEqual(['extra', 'a', 'b', 'non_admis']);
    expect(Object.keys(GRADE_COLORS)).toEqual(EU_GRADES);
    expect(Object.keys(GRADE_ICONS)).toEqual(EU_GRADES);
    expect(DECISION_COLORS.rejected).toBeTruthy();
    expect(APPROVAL_COLORS.approved).toBeTruthy();
    expect(CONFORMITY_COLORS.pass).toBeTruthy();
    expect(CONFORMITY_ICONS.fail).toBeTruthy();
  });

  it('resolves localized parameter fields with strict fallback order lang -> fr -> en -> es -> raw', () => {
    const param = {
      name: 'Fallback Name',
      name_fr: 'Peau',
      name_en: 'Skin',
      name_es: 'Piel',
      description_fr: 'Aspect de la peau',
    };

    expect(getLocalizedParamField(param, 'name', 'es')).toBe('Piel');
    expect(getLocalizedParamField(param, 'name', 'EN-US')).toBe('Skin');
    expect(getLocalizedParamField(param, 'name', 'fr')).toBe('Peau');
    // Missing Spanish description falls back to French first
    expect(getLocalizedParamField(param, 'description', 'es')).toBe('Aspect de la peau');
    // Falls back to EN -> ES -> base field when FR is empty
    expect(getLocalizedParamField({ name_en: 'Eyes', name_es: 'Ojos' }, 'name', 'de')).toBe('Eyes');
    expect(getLocalizedParamField({ name_es: 'Ojos' }, 'name', 'fr')).toBe('Ojos');
    expect(getLocalizedParamField({ name: 'Raw Label' }, 'name', 'fr')).toBe('Raw Label');
    expect(getLocalizedParamField(null, 'name', 'en')).toBe('');
  });
});

describe('qcEvaluation.js — Context & Template Filtering', () => {
  const catalog = [
    {
      id: 1,
      code: 'skin_grade',
      display_order: 20,
      is_active: true,
      applies_to_modules: ['production', 'charge'],
      applies_to_states: ['fresh', 'chilled'],
    },
    {
      id: 2,
      code: 'core_temp_frozen',
      display_order: 10,
      is_active: true,
      applies_to_modules: ['production', 'shipping'],
      applies_to_states: ['frozen'],
    },
    {
      id: 3,
      code: 'cold_chain_seal',
      display_order: 30,
      is_active: true,
      applies_to_modules: ['shipping', 'charge'],
      applies_to_states: ['fresh', 'chilled', 'frozen'],
    },
    {
      id: 4,
      code: 'archived_check',
      display_order: 5,
      is_active: false,
      applies_to_modules: ['production'],
      applies_to_states: ['fresh'],
    },
  ];

  it('filters by module & storage state and returns sorted by display_order', () => {
    const prodFresh = filterParametersForContext(catalog, {
      moduleType: 'production',
      storageType: 'fresh',
    });
    expect(prodFresh.map((p) => p.code)).toEqual(['skin_grade']);

    const shipFrozen = filterParametersForContext(catalog, {
      moduleType: 'shipping',
      storageType: 'frozen',
    });
    expect(shipFrozen.map((p) => p.code)).toEqual(['core_temp_frozen', 'cold_chain_seal']);
  });

  it('preserves inactive historical parameters via includeInactiveIds when editing old inspections', () => {
    const withHistorical = filterParametersForContext(catalog, {
      moduleType: 'production',
      storageType: 'fresh',
      includeInactiveIds: [4],
    });
    expect(withHistorical.map((p) => p.code)).toEqual(['archived_check', 'skin_grade']);
  });

  it('uses exact template parameter subset sorted by display_order while preserving includeInactiveIds', () => {
    const template = { id: 10, parameter_ids: [3, 2] };
    const result = filterParametersForContext(catalog, {
      moduleType: 'production',
      storageType: 'fresh',
      template,
      includeInactiveIds: [4],
    });
    expect(result.map((p) => p.code)).toEqual(['archived_check', 'core_temp_frozen', 'cold_chain_seal']);
  });
});

describe('qcEvaluation.js — evaluateParameterItem (All 6 Input Types)', () => {
  it('evaluates numeric_range matching seeded Fresh Core Temp (-1..4°C, optimal 0..2.5°C)', () => {
    const param = {
      input_type: 'numeric_range',
      unit: '°C',
      min_value: -1,
      max_value: 4,
      warning_min: 0,
      warning_max: 2.5,
      is_critical: true,
    };

    expect(evaluateParameterItem(param, 1.5)).toEqual({
      status: 'pass',
      score: 100,
      is_critical_breach: false,
      display_value: '1.5 °C',
    });
    expect(evaluateParameterItem(param, 3.2)).toEqual({
      status: 'warning',
      score: 65,
      is_critical_breach: false,
      display_value: '3.2 °C',
    });
    expect(evaluateParameterItem(param, -0.5).status).toBe('warning');
    expect(evaluateParameterItem(param, 5.5)).toEqual({
      status: 'fail',
      score: 0,
      is_critical_breach: true,
      display_value: '5.5 °C',
    });
    expect(evaluateParameterItem(param, -2)).toEqual({
      status: 'fail',
      score: 0,
      is_critical_breach: true,
      display_value: '-2 °C',
    });
    expect(evaluateParameterItem(param, '')).toEqual({
      status: 'n_a',
      score: null,
      is_critical_breach: false,
      display_value: '',
    });
  });

  it('evaluates numeric_range for BOTH seeded Frozen Temp (-35..-15°C, warn -30..-18°C) and outer-tolerance bands', () => {
    // Seeded core_temp_frozen configuration
    const seededFrozen = {
      input_type: 'numeric_range',
      unit: '°C',
      min_value: -35,
      max_value: -15,
      warning_min: -30,
      warning_max: -18,
      is_critical: true,
    };
    expect(evaluateParameterItem(seededFrozen, -20).status).toBe('pass');
    expect(evaluateParameterItem(seededFrozen, -16.5)).toEqual({
      status: 'warning',
      score: 65,
      is_critical_breach: false,
      display_value: '-16.5 °C',
    });
    expect(evaluateParameterItem(seededFrozen, -32).status).toBe('warning');
    expect(evaluateParameterItem(seededFrozen, -14).is_critical_breach).toBe(true);
    expect(evaluateParameterItem(seededFrozen, -38).is_critical_breach).toBe(true);

    // Outer-tolerance warning band (warn_max > max_value)
    const outerTolerance = {
      input_type: 'numeric_range',
      unit: '°C',
      min_value: -30,
      max_value: -18,
      warning_min: null,
      warning_max: -15,
      is_critical: true,
    };
    expect(evaluateParameterItem(outerTolerance, -21).status).toBe('pass');
    expect(evaluateParameterItem(outerTolerance, -18).status).toBe('pass');
    expect(evaluateParameterItem(outerTolerance, -16.5).status).toBe('warning');
    expect(evaluateParameterItem(outerTolerance, -14).is_critical_breach).toBe(true);
  });

  it('evaluates numeric_range for seeded Histamine (0..100 ppm, warning_max=50) and Glazing (0..12%, optimal 2..8%)', () => {
    const histamine = {
      input_type: 'numeric_range',
      unit: 'ppm',
      min_value: 0,
      max_value: 100,
      warning_min: null,
      warning_max: 50,
      is_critical: true,
    };
    expect(evaluateParameterItem(histamine, 20).status).toBe('pass');
    expect(evaluateParameterItem(histamine, 75).status).toBe('warning');
    expect(evaluateParameterItem(histamine, 110).is_critical_breach).toBe(true);

    const glazing = {
      input_type: 'numeric_range',
      unit: '%',
      min_value: 0,
      max_value: 12,
      warning_min: 2,
      warning_max: 8,
    };
    expect(evaluateParameterItem(glazing, 5).status).toBe('pass');
    expect(evaluateParameterItem(glazing, 1).status).toBe('warning');
    expect(evaluateParameterItem(glazing, 10).status).toBe('warning');
    expect(evaluateParameterItem(glazing, 15).status).toBe('fail');
  });

  it('evaluates eu_grade accurately (extra=100, a=85, b=65 warning, non_admis=0 fail)', () => {
    const param = { input_type: 'eu_grade', is_critical: false };

    expect(evaluateParameterItem(param, 'extra')).toEqual({
      status: 'pass',
      score: 100,
      is_critical_breach: false,
      display_value: 'Extra',
    });
    expect(evaluateParameterItem(param, 'a')).toEqual({
      status: 'pass',
      score: 85,
      is_critical_breach: false,
      display_value: 'A',
    });
    expect(evaluateParameterItem(param, 'b')).toEqual({
      status: 'warning',
      score: 65,
      is_critical_breach: false,
      display_value: 'B',
    });
    expect(evaluateParameterItem(param, 'non_admis')).toEqual({
      status: 'fail',
      score: 0,
      is_critical_breach: false,
      display_value: 'Non Admis',
    });
  });

  it('evaluates score_scale (1..5 default and custom threshold)', () => {
    const param = { input_type: 'score_scale', scale_min: 1, scale_max: 5 };
    expect(evaluateParameterItem(param, 5)).toEqual({
      status: 'pass',
      score: 100,
      is_critical_breach: false,
      display_value: '5/5',
    });
    expect(evaluateParameterItem(param, 4).status).toBe('pass'); // 75%
    expect(evaluateParameterItem(param, 3).status).toBe('warning'); // 50%
    expect(evaluateParameterItem(param, 2).status).toBe('fail'); // 25%
  });

  it('evaluates boolean respecting expected_boolean and critical CCP breach flag', () => {
    const passExpected = { input_type: 'boolean', expected_boolean: true, is_critical: true };
    expect(evaluateParameterItem(passExpected, true)).toEqual({
      status: 'pass',
      score: 100,
      is_critical_breach: false,
      display_value: 'true',
    });
    expect(evaluateParameterItem(passExpected, { boolean_value: false })).toEqual({
      status: 'fail',
      score: 0,
      is_critical_breach: true,
      display_value: 'false',
    });

    const falseExpected = { input_type: 'boolean', expected_boolean: false, is_critical: false };
    expect(evaluateParameterItem(falseExpected, false).status).toBe('pass');
    expect(evaluateParameterItem(falseExpected, true).status).toBe('fail');
  });

  it('evaluates select options and text fields cleanly', () => {
    const selectParam = {
      input_type: 'select',
      is_critical: true,
      options: [
        { value: 'grade_a', score: 100, status: 'pass' },
        { value: 'grade_b', score: 65, status: 'warning' },
        { value: 'reject', score: 0, status: 'fail' },
      ],
    };
    expect(evaluateParameterItem(selectParam, 'grade_a').status).toBe('pass');
    expect(evaluateParameterItem(selectParam, 'grade_b')).toMatchObject({ status: 'warning', score: 65 });
    expect(evaluateParameterItem(selectParam, 'reject')).toMatchObject({
      status: 'fail',
      score: 0,
      is_critical_breach: true,
    });

    const textParam = { input_type: 'text', is_critical: true };
    expect(evaluateParameterItem(textParam, 'Clean icy bed')).toEqual({
      status: 'pass',
      score: null,
      is_critical_breach: false,
      display_value: 'Clean icy bed',
    });
    expect(evaluateParameterItem(textParam, { value: 'Minor bruise', status: 'warning' })).toEqual({
      status: 'warning',
      score: 65,
      is_critical_breach: false,
      display_value: 'Minor bruise',
    });
    expect(evaluateParameterItem(textParam, { value: 'Foreign object found', status: 'fail' })).toEqual({
      status: 'fail',
      score: 0,
      is_critical_breach: true,
      display_value: 'Foreign object found',
    });
    expect(evaluateParameterItem(textParam, '   ').status).toBe('n_a');
  });
});

describe('qcEvaluation.js — evaluateInspection (Policy Modes & Overall Grade)', () => {
  const params = [
    { id: 1, code: 'skin_grade', input_type: 'eu_grade', is_required: true, weight_score: 1 },
    { id: 2, code: 'eye_grade', input_type: 'eu_grade', is_required: true, weight_score: 1 },
    {
      id: 3,
      code: 'core_temp_fresh',
      input_type: 'numeric_range',
      unit: '°C',
      min_value: -1,
      max_value: 4,
      warning_min: 0,
      warning_max: 2.5,
      is_required: true,
      is_critical: true,
      weight_score: 2,
    },
    { id: 4, code: 'packaging_integrity', input_type: 'boolean', expected_boolean: true, is_required: false, weight_score: 1 },
  ];

  it('returns pending when zero parameters are evaluated', () => {
    const res = evaluateInspection([], params, DEFAULT_QUALITY_SETTINGS);
    expect(res).toEqual({
      conformity_status: 'pending',
      conformity_score: null,
      evaluated_params_count: 0,
      required_total: 3,
      required_completed: 0,
      failed_params_count: 0,
      warning_params_count: 0,
      critical_failed: false,
      overall_grade: null,
      decision: null,
      reinspection_required: false,
    });
  });

  it('computes pass / extra / accepted_premium when all criteria are optimal', () => {
    const items = [
      { quality_parameter_id: 1, value: 'extra' },
      { quality_parameter_id: 2, value: 'extra' },
      { quality_parameter_id: 3, numeric_value: 1.2 },
      { quality_parameter_id: 4, boolean_value: true },
    ];
    const res = evaluateInspection(items, params, DEFAULT_QUALITY_SETTINGS);
    expect(res.conformity_status).toBe('pass');
    expect(res.conformity_score).toBe(100);
    expect(res.overall_grade).toBe('extra');
    expect(res.decision).toBe('accepted_premium');
    expect(res.required_completed).toBe(3);
    expect(res.critical_failed).toBe(false);
  });

  it('auto-rejects on critical CCP breach even when weighted score is high', () => {
    const items = {
      1: 'extra',
      2: 'extra',
      3: 6.5, // Critical temperature breach!
      4: true,
    };
    const res = evaluateInspection(items, params, {
      ...DEFAULT_QUALITY_SETTINGS,
      evaluation_mode: 'weighted_score',
      min_pass_score_percent: 50,
      auto_reject_on_critical_fail: true,
    });
    expect(res.critical_failed).toBe(true);
    expect(res.conformity_status).toBe('fail');
    expect(res.overall_grade).toBe('extra'); // EU organoleptic grade remains 'extra'
    expect(res.decision).toBe('rejected'); // Decision is auto-rejected due to critical CCP breach
  });

  it('supports strict_worst downgrade & auto_reinspection_on_warning policy', () => {
    const items = [
      { quality_parameter_id: 1, value: 'extra' },
      { quality_parameter_id: 2, value: 'a' },
      { quality_parameter_id: 3, numeric_value: 3.1 }, // warning band (2.5..4]
    ];
    const res = evaluateInspection(items, params, {
      ...DEFAULT_QUALITY_SETTINGS,
      evaluation_mode: 'strict_worst',
      auto_reinspection_on_warning: true,
    });
    expect(res.conformity_status).toBe('warning');
    expect(res.warning_params_count).toBe(1);
    expect(res.overall_grade).toBe('a');
    expect(res.decision).toBe('accepted_restricted');
    expect(res.reinspection_required).toBe(true);
  });

  it('supports weighted_score evaluation mode for non-critical non-EU items', () => {
    const nonCriticalParams = [
      { id: 1, code: 'p1', input_type: 'boolean', expected_boolean: true, weight_score: 4 },
      { id: 2, code: 'p2', input_type: 'boolean', expected_boolean: true, weight_score: 1 },
    ];
    // Weighted score = (100*4 + 0*1) / 5 = 80% -> passes min_pass_score_percent=80 in weighted_score mode!
    const weightedRes = evaluateInspection({ 1: true, 2: false }, nonCriticalParams, {
      ...DEFAULT_QUALITY_SETTINGS,
      evaluation_mode: 'weighted_score',
      min_pass_score_percent: 80,
    });
    expect(weightedRes.conformity_score).toBe(80);
    expect(weightedRes.conformity_status).toBe('pass');
    expect(weightedRes.overall_grade).toBeNull();
    expect(weightedRes.decision).toBe('accepted');

    // Same input in strict_worst mode fails because failed_params_count > 0
    const strictRes = evaluateInspection({ 1: true, 2: false }, nonCriticalParams, {
      ...DEFAULT_QUALITY_SETTINGS,
      evaluation_mode: 'strict_worst',
    });
    expect(strictRes.conformity_status).toBe('fail');
    expect(strictRes.overall_grade).toBeNull();
    expect(strictRes.decision).toBe('rejected');
  });

  it('keeps conformity_score null and falls back to strict_worst on text-only inspections (PHP parity)', () => {
    const textParams = [
      { id: 1, code: 'lab_note', input_type: 'text', is_required: false, is_critical: true },
    ];
    // Text-only pass in weighted_score mode -> conformity_score=null, status='pass', decision='accepted' (NOT accepted_premium)
    const passRes = evaluateInspection([{ quality_parameter_id: 1, value: 'All clean' }], textParams, {
      ...DEFAULT_QUALITY_SETTINGS,
      evaluation_mode: 'weighted_score',
    });
    expect(passRes.conformity_score).toBeNull();
    expect(passRes.conformity_status).toBe('pass');
    expect(passRes.overall_grade).toBeNull();
    expect(passRes.decision).toBe('accepted');

    // Text item with explicit status='fail' on critical param triggers critical breach -> fail / rejected
    const failRes = evaluateInspection(
      [{ quality_parameter_id: 1, value: 'Contamination observed', status: 'fail' }],
      textParams,
      { ...DEFAULT_QUALITY_SETTINGS, evaluation_mode: 'weighted_score' }
    );
    expect(failRes.critical_failed).toBe(true);
    expect(failRes.conformity_score).toBe(0);
    expect(failRes.conformity_status).toBe('fail');
    expect(failRes.decision).toBe('rejected');
  });

  it('suggests compliant optimal values via getOptimalValueForParameter', () => {
    expect(getOptimalValueForParameter({ input_type: 'eu_grade' })).toBe('extra');
    expect(getOptimalValueForParameter({ input_type: 'boolean', expected_boolean: false })).toBe(false);
    expect(getOptimalValueForParameter({ input_type: 'score_scale', scale_max: 10 })).toBe(10);
    expect(
      getOptimalValueForParameter({
        input_type: 'numeric_range',
        min_value: -1,
        max_value: 4,
        warning_min: 0,
        warning_max: 2.5,
      })
    ).toBe(1.25);
    expect(
      getOptimalValueForParameter({
        input_type: 'numeric_range',
        min_value: -35,
        max_value: -15,
        target_value: -20,
      })
    ).toBe(-20);
  });
});

describe('qcEvaluation.js — summarizeRecordQc', () => {
  it('handles empty / null collections cleanly', () => {
    expect(summarizeRecordQc(null)).toMatchObject({
      count: 0,
      latest: null,
      conformity_status: null,
      badgeColor: null,
      labelKey: 'qc_no_record',
    });
    expect(summarizeRecordQc([])).toMatchObject({ count: 0, latest: null });
  });

  it('picks the latest QC by inspection_date desc then id desc and computes badge metadata', () => {
    const qcs = [
      {
        id: 10,
        inspection_date: '2026-12-01',
        conformity_status: 'fail',
        conformity_score: 40,
        overall_grade: 'non_admis',
        decision: 'rejected',
        approval_status: 'rejected',
      },
      {
        id: 14,
        inspection_date: '2026-12-10',
        conformity_status: 'pass',
        conformity_score: 96.5,
        overall_grade: 'extra',
        decision: 'accepted_premium',
        approval_status: 'approved',
      },
    ];
    const summary = summarizeRecordQc(qcs);
    expect(summary.count).toBe(2);
    expect(summary.latest.id).toBe(14);
    expect(summary.conformity_status).toBe('pass');
    expect(summary.conformity_score).toBe(96.5);
    expect(summary.overall_grade).toBe('extra');
    expect(summary.decision).toBe('accepted_premium');
    expect(summary.approval_status).toBe('approved');
    expect(summary.badgeColor).toBe(GRADE_COLORS.extra);
    expect(summary.badgeIcon).toBe(CONFORMITY_ICONS.pass);
    expect(summary.labelKey).toBe('qc_grade_extra');
  });

  it('maintains backward compatibility with legacy Charge single quality_control object', () => {
    const legacy = { id: 5, status: 'failed', overall_score: 42 };
    const summary = summarizeRecordQc(legacy);
    expect(summary.count).toBe(1);
    expect(summary.conformity_status).toBe('fail');
    expect(summary.conformity_score).toBe(42);
    expect(summary.badgeColor).toBe(CONFORMITY_COLORS.fail);
    expect(summary.labelKey).toBe('qc_conformity_fail');
  });
});

describe('QualityControl Pinia Store — Bootstrap, Getters & Real-Time WS Patching', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.restoreAllMocks();
  });

  it('hydrates bootstrap payload, exposes getters, and patches WS updates surgically', () => {
    const store = useQualityControl();
    store.hydrateBootstrap({
      quality_parameters: [
        { id: 2, code: 'p2', display_order: 20, is_active: true, applies_to_modules: ['production'], applies_to_states: ['fresh'] },
        { id: 1, code: 'p1', display_order: 10, is_active: false, applies_to_modules: ['production'], applies_to_states: ['fresh'] },
      ],
      quality_templates: [
        { id: 10, code: 'tpl1', display_order: 1, is_active: true, source_module: 'production', storage_type: 'fresh', is_default: true },
      ],
      quality_settings: { reference_prefix: 'VM-QC', min_pass_score_percent: 85 },
    });

    expect(store.parametersLoaded).toBe(true);
    expect(store.parameters.map((p) => p.id)).toEqual([1, 2]);
    expect(store.activeParameters.map((p) => p.id)).toEqual([2]);
    expect(store.parametersById[2].code).toBe('p2');
    expect(store.effectiveSettings.reference_prefix).toBe('VM-QC');
    expect(store.effectiveSettings.min_pass_score_percent).toBe(85);
    expect(store.effectiveSettings.auto_reject_on_critical_fail).toBe(true);

    // WS patch parameter created & updated & deleted
    store.patchParameterFromWs('created', 3, { id: 3, code: 'p3', display_order: 5, is_active: true });
    expect(store.parameters.map((p) => p.id)).toEqual([3, 1, 2]);

    store.patchParameterFromWs('deleted', 1, null);
    expect(store.parameters.map((p) => p.id)).toEqual([3, 2]);

    // WS patch setting singleton
    store.patchSettingFromWs({ sanitary_approval_number: 'ONSSA-DAKHLA-01' });
    expect(store.effectiveSettings.sanitary_approval_number).toBe('ONSSA-DAKHLA-01');
    expect(store.effectiveSettings.reference_prefix).toBe('VM-QC');

    // WS patch inspection list
    store.patchInspectionFromWs('created', 99, { id: 99, reference_code: 'QC-2026-0099', conformity_status: 'pass' });
    expect(store.inspections).toHaveLength(1);
    expect(store.inspections[0].reference_code).toBe('QC-2026-0099');

    store.patchInspectionFromWs('deleted', 99, null);
    expect(store.inspections).toHaveLength(0);
  });

  it('handles CRUD actions via axios cleanly', async () => {
    const store = useQualityControl();
    vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: { parameter: { id: 42, code: 'glazing_pct', display_order: 15, is_active: true } },
    });
    const created = await store.createParameter({ code: 'glazing_pct' });
    expect(created.id).toBe(42);
    expect(store.parametersById[42].code).toBe('glazing_pct');

    vi.spyOn(axios, 'patch').mockResolvedValueOnce({
      data: { parameter: { id: 42, code: 'glazing_pct', display_order: 15, is_active: false } },
    });
    await store.toggleParameterActive(42, false);
    expect(store.parametersById[42].is_active).toBe(false);

    const reorderSpy = vi.spyOn(axios, 'post').mockResolvedValueOnce({
      data: { quality_parameters: [{ id: 42, code: 'glazing_pct', display_order: 10, is_active: false }] },
    });
    await store.reorderParameters([{ id: 42, display_order: 10 }]);
    expect(reorderSpy).toHaveBeenCalledWith('/api/quality-parameters/reorder', {
      items: [{ id: 42, display_order: 10 }],
    });
    expect(store.parametersById[42].display_order).toBe(10);

    vi.spyOn(axios, 'delete').mockResolvedValueOnce({ data: { deleted: true } });
    await store.deleteParameter(42);
    expect(store.parametersById[42]).toBeUndefined();
  });
});
