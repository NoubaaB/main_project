/**
 * Pure Quality Control Evaluation & Metadata Engine.
 * Mirrors app/Services/QualityControl/QualityEvaluationService.php 100%
 * for live instant client-side conformity previews, filtering, and record badges.
 */

export const QC_ACCENT = '#0E7490';
export const QC_HERO_GRADIENT = 'linear-gradient(135deg, #164E63 0%, #0E7490 45%, #06B6D4 100%)';

function createDualListMap(entries) {
  const arr = entries.map((entry) => Object.freeze({ ...entry }));
  for (const entry of arr) {
    Object.defineProperty(arr, entry.value, {
      value: entry,
      enumerable: false,
      configurable: false,
      writable: false,
    });
  }
  return Object.freeze(arr);
}

export const QC_CATEGORIES = createDualListMap([
  {
    value: 'organoleptic',
    key: 'organoleptic',
    labelKey: 'qc_cat_organoleptic',
    icon: 'mdi-fish',
    color: '#0E7490',
  },
  {
    value: 'thermal',
    key: 'thermal',
    labelKey: 'qc_cat_thermal',
    icon: 'mdi-thermometer',
    color: '#0284C7',
  },
  {
    value: 'physicochemical',
    key: 'physicochemical',
    labelKey: 'qc_cat_physicochemical',
    icon: 'mdi-flask-outline',
    color: '#7C3AED',
  },
  {
    value: 'hygiene_packaging',
    key: 'hygiene_packaging',
    labelKey: 'qc_cat_hygiene_packaging',
    icon: 'mdi-package-variant-closed-check',
    color: '#059669',
  },
  {
    value: 'logistics_traceability',
    key: 'logistics_traceability',
    labelKey: 'qc_cat_logistics_traceability',
    icon: 'mdi-truck-check-outline',
    color: '#D97706',
  },
  {
    value: 'custom',
    key: 'custom',
    labelKey: 'qc_cat_custom',
    icon: 'mdi-tune-variant',
    color: '#546E7A',
  },
]);

export const QC_CATEGORY_MAP = Object.freeze(
  Object.fromEntries(QC_CATEGORIES.map((c) => [c.value, c]))
);

export const QC_INPUT_TYPES = createDualListMap([
  {
    value: 'numeric_range',
    key: 'numeric_range',
    labelKey: 'qc_type_numeric_range',
    icon: 'mdi-gauge',
    color: '#0284C7',
  },
  {
    value: 'eu_grade',
    key: 'eu_grade',
    labelKey: 'qc_type_eu_grade',
    icon: 'mdi-star-circle-outline',
    color: '#0E7490',
  },
  {
    value: 'score_scale',
    key: 'score_scale',
    labelKey: 'qc_type_score_scale',
    icon: 'mdi-numeric-5-box-outline',
    color: '#7C3AED',
  },
  {
    value: 'boolean',
    key: 'boolean',
    labelKey: 'qc_type_boolean',
    icon: 'mdi-check-decagram-outline',
    color: '#059669',
  },
  {
    value: 'select',
    key: 'select',
    labelKey: 'qc_type_select',
    icon: 'mdi-format-list-bulleted-square',
    color: '#D97706',
  },
  {
    value: 'text',
    key: 'text',
    labelKey: 'qc_type_text',
    icon: 'mdi-text-short',
    color: '#546E7A',
  },
]);

export const QC_INPUT_TYPE_MAP = Object.freeze(
  Object.fromEntries(QC_INPUT_TYPES.map((t) => [t.value, t]))
);

export const EU_GRADES = Object.freeze(['extra', 'a', 'b', 'non_admis']);

export const EU_GRADE_RANK = Object.freeze({
  extra: 3,
  a: 2,
  b: 1,
  non_admis: 0,
});

export const EU_GRADE_SCORES = Object.freeze({
  extra: 100,
  a: 85,
  b: 65,
  non_admis: 0,
});

export const EU_GRADE_STATUS = Object.freeze({
  extra: 'pass',
  a: 'pass',
  b: 'warning',
  non_admis: 'fail',
});

export const EU_GRADE_LABELS = Object.freeze({
  extra: 'Extra',
  a: 'A',
  b: 'B',
  non_admis: 'Non Admis',
});

export const GRADE_COLORS = Object.freeze({
  extra: '#059669',
  a: '#0E7490',
  b: '#D97706',
  non_admis: '#DC2626',
});

export const GRADE_ICONS = Object.freeze({
  extra: 'mdi-star-circle',
  a: 'mdi-check-circle',
  b: 'mdi-alert-circle',
  non_admis: 'mdi-close-circle',
});

export const DECISION_COLORS = Object.freeze({
  accepted_premium: '#059669',
  accepted: '#0E7490',
  accepted_restricted: '#D97706',
  rejected: '#DC2626',
});

export const APPROVAL_COLORS = Object.freeze({
  pending: '#D97706',
  approved: '#059669',
  rejected: '#DC2626',
  needs_reinspection: '#EA580C',
});

export const CONFORMITY_COLORS = Object.freeze({
  pass: '#059669',
  warning: '#D97706',
  fail: '#DC2626',
  pending: '#64748B',
  n_a: '#64748B',
});

export const CONFORMITY_ICONS = Object.freeze({
  pass: 'mdi-check-decagram',
  warning: 'mdi-alert-circle',
  fail: 'mdi-close-octagon',
  pending: 'mdi-clock-outline',
  n_a: 'mdi-minus-circle-outline',
});

export const DEFAULT_QUALITY_SETTINGS = Object.freeze({
  enable_qc_on_productions: true,
  enable_qc_on_charges: true,
  enable_qc_on_shippings: true,
  auto_evaluate_decision: true,
  evaluation_mode: 'strict_worst',
  auto_reject_on_critical_fail: true,
  auto_reject_on_non_admis: true,
  auto_reinspection_on_warning: false,
  allow_manual_decision_override: true,
  min_pass_score_percent: 80,
  min_warning_score_percent: 60,
  fresh_temp_min: -1,
  fresh_temp_max: 4,
  frozen_temp_min: -30,
  frozen_temp_max: -18,
  require_inspector_signoff: true,
  require_supervisor_approval: false,
  require_corrective_action_on_fail: true,
  lock_production_on_approved_qc: true,
  reference_prefix: 'QC',
  sanitary_approval_number: '',
  regulatory_standard_label: 'EU Reg. 103/76 & HACCP Cold-Chain',
  certificate_header_note_fr: '',
  certificate_header_note_en: '',
  certificate_header_note_es: '',
  certificate_footer_note_fr: '',
  certificate_footer_note_en: '',
  certificate_footer_note_es: '',
  show_signature_blocks: true,
});

function parseJsonArray(val) {
  if (Array.isArray(val)) return val;
  if (typeof val === 'string') {
    const trimmed = val.trim();
    if (!trimmed) return [];
    if (trimmed.startsWith('[')) {
      try {
        const parsed = JSON.parse(trimmed);
        return Array.isArray(parsed) ? parsed : [];
      } catch {
        return [];
      }
    }
    return trimmed.split(',').map((s) => s.trim()).filter(Boolean);
  }
  return [];
}

function toFiniteNumber(val) {
  if (val === null || val === undefined || val === '' || typeof val === 'boolean') return null;
  const n = Number(val);
  return Number.isFinite(n) ? n : null;
}

function toNullableBoolean(val) {
  if (val === null || val === undefined || val === '') return null;
  if (typeof val === 'boolean') return val;
  if (typeof val === 'number') {
    if (val === 1) return true;
    if (val === 0) return false;
    return null;
  }
  const s = String(val).trim().toLowerCase();
  if (['true', '1', 'yes', 'pass', 'oui', 'si', 'sí'].includes(s)) return true;
  if (['false', '0', 'no', 'fail', 'non'].includes(s)) return false;
  return null;
}

function roundScore(val) {
  return Math.round(val * 100) / 100;
}

export function getCategoryMeta(category) {
  const key = String(category || 'custom').trim().toLowerCase();
  return QC_CATEGORY_MAP[key] || QC_CATEGORY_MAP.custom;
}

export function getInputTypeMeta(inputType) {
  const key = String(inputType || 'text').trim().toLowerCase();
  return QC_INPUT_TYPE_MAP[key] || QC_INPUT_TYPE_MAP.text;
}

/**
 * Resolve a localized field from a parameter, template, or option object.
 * Order: `${field}_${lang}` -> `${field}_fr` -> `${field}_en` -> `${field}_es` -> `obj[field]`.
 */
export function getLocalizedParamField(obj, field, lang = 'en') {
  if (!obj || typeof obj !== 'object' || !field) return '';
  const normLang = String(lang || 'en').trim().toLowerCase().slice(0, 2);
  const candidates = [
    `${field}_${normLang}`,
    `${field}_fr`,
    `${field}_en`,
    `${field}_es`,
    field,
  ];
  const seen = new Set();
  for (const key of candidates) {
    if (seen.has(key)) continue;
    seen.add(key);
    const val = obj[key];
    if (val !== null && val !== undefined && String(val).trim() !== '') {
      return String(val);
    }
  }
  return '';
}

/**
 * Filter and sort parameters applicable for a module + storage state (or explicit template),
 * always preserving `includeInactiveIds` when editing historical records.
 */
export function filterParametersForContext(
  parameters,
  { moduleType = 'production', storageType = 'fresh', template = null, includeInactiveIds = [] } = {}
) {
  if (!Array.isArray(parameters) || parameters.length === 0) return [];

  const includeSet = new Set(
    (Array.isArray(includeInactiveIds) ? includeInactiveIds : [])
      .map((id) => Number(id))
      .filter((id) => Number.isFinite(id) && id > 0)
  );

  const sortParams = (list) =>
    [...list].sort((a, b) => {
      const orderDiff = Number(a?.display_order ?? 0) - Number(b?.display_order ?? 0);
      if (orderDiff !== 0) return orderDiff;
      return Number(a?.id ?? 0) - Number(b?.id ?? 0);
    });

  const templateIds = parseJsonArray(template?.parameter_ids)
    .map((id) => Number(id))
    .filter((id) => Number.isFinite(id) && id > 0);

  if (templateIds.length > 0) {
    const templateSet = new Set(templateIds);
    const matched = parameters.filter((p) => {
      if (!p) return false;
      const pid = Number(p.id);
      if (includeSet.has(pid)) return true;
      return templateSet.has(pid) && p.is_active !== false;
    });
    return sortParams(matched);
  }

  const normModule = moduleType ? String(moduleType).trim().toLowerCase() : '';
  const normState = storageType ? String(storageType).trim().toLowerCase() : '';

  const filtered = parameters.filter((p) => {
    if (!p) return false;
    const pid = Number(p.id);
    if (includeSet.has(pid)) return true;
    if (p.is_active === false) return false;

    if (normModule && normModule !== 'all' && normModule !== 'standalone') {
      const mods = parseJsonArray(p.applies_to_modules).map((m) => String(m).trim().toLowerCase());
      if (mods.length > 0 && !mods.includes('all') && !mods.includes(normModule)) {
        return false;
      }
    }

    if (normState && normState !== 'all') {
      const states = parseJsonArray(p.applies_to_states).map((s) => String(s).trim().toLowerCase());
      if (states.length > 0 && !states.includes('all') && !states.includes(normState)) {
        return false;
      }
    }

    return true;
  });

  return sortParams(filtered);
}

function evaluateNumericBounds(num, param) {
  const minVal = toFiniteNumber(param.min_value);
  const maxVal = toFiniteNumber(param.max_value);
  const warnMin = toFiniteNumber(param.warning_min);
  const warnMax = toFiniteNumber(param.warning_max);

  // Lower bound (supports both inner warning [min..warnMin) and outer tolerance [warnMin..min))
  let lowerFail = false;
  let lowerWarn = false;
  if (minVal !== null && warnMin !== null && warnMin < minVal) {
    if (num < warnMin) lowerFail = true;
    else if (num < minVal) lowerWarn = true;
  } else {
    if (minVal !== null && num < minVal) lowerFail = true;
    else if (warnMin !== null && num < warnMin) lowerWarn = true;
  }

  // Upper bound (supports both inner warning (warnMax..max] and outer tolerance (max..warnMax])
  let upperFail = false;
  let upperWarn = false;
  if (maxVal !== null && warnMax !== null && warnMax > maxVal) {
    if (num > warnMax) upperFail = true;
    else if (num > maxVal) upperWarn = true;
  } else {
    if (maxVal !== null && num > maxVal) upperFail = true;
    else if (warnMax !== null && num > warnMax) upperWarn = true;
  }

  if (lowerFail || upperFail) return { status: 'fail', score: 0 };
  if (lowerWarn || upperWarn) return { status: 'warning', score: 65 };
  return { status: 'pass', score: 100 };
}

/**
 * Evaluate a single parameter input against its configured rules & thresholds.
 * Supports both raw scalar inputs and item objects ({ value, numeric_value, boolean_value }).
 */
export function evaluateParameterItem(param, rawInput, settings = null) {
  if (!param || typeof param !== 'object') {
    return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
  }

  const inputType = String(param.input_type || 'text').trim().toLowerCase();
  const isCritical = Boolean(param.is_critical);
  const isObj = rawInput !== null && typeof rawInput === 'object' && !Array.isArray(rawInput);

  if (inputType === 'numeric_range') {
    const rawNum = isObj ? (rawInput.numeric_value ?? rawInput.value) : rawInput;
    const num = toFiniteNumber(rawNum);
    if (num === null) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    const { status, score } = evaluateNumericBounds(num, param);
    const unitSuffix = param.unit ? ` ${param.unit}` : '';
    return {
      status,
      score,
      is_critical_breach: isCritical && status === 'fail',
      display_value: `${num}${unitSuffix}`,
    };
  }

  if (inputType === 'eu_grade') {
    const rawVal = isObj ? (rawInput.value ?? '') : (rawInput ?? '');
    const grade = String(rawVal).trim().toLowerCase();
    if (!grade) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    const options = parseJsonArray(param.options);
    const matchedOpt = options.find((o) => String(o?.value || '').trim().toLowerCase() === grade);

    let status = EU_GRADE_STATUS[grade] || 'n_a';
    let score = Object.prototype.hasOwnProperty.call(EU_GRADE_SCORES, grade)
      ? EU_GRADE_SCORES[grade]
      : null;

    if (matchedOpt) {
      if (['pass', 'warning', 'fail', 'n_a'].includes(matchedOpt.status)) {
        status = matchedOpt.status;
      }
      const optScore = toFiniteNumber(matchedOpt.score);
      if (optScore !== null) score = optScore;
    }

    if (status === 'n_a' && score === null) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    return {
      status,
      score,
      is_critical_breach: isCritical && status === 'fail',
      display_value: EU_GRADE_LABELS[grade] || grade,
    };
  }

  if (inputType === 'score_scale') {
    const rawNum = isObj ? (rawInput.numeric_value ?? rawInput.value) : rawInput;
    const num = toFiniteNumber(rawNum);
    if (num === null) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    const scaleMin = toFiniteNumber(param.scale_min) ?? 1;
    const scaleMax = toFiniteNumber(param.scale_max) ?? 5;
    let rawPct;
    if (scaleMax <= scaleMin) {
      rawPct = 100;
    } else if (scaleMin <= 0) {
      rawPct = ((num - scaleMin) / (scaleMax - scaleMin)) * 100;
    } else {
      rawPct = (num / scaleMax) * 100;
    }
    const pct = Math.max(0, Math.min(100, roundScore(rawPct)));

    const hasExplicitBounds =
      toFiniteNumber(param.min_value) !== null ||
      toFiniteNumber(param.max_value) !== null ||
      toFiniteNumber(param.warning_min) !== null ||
      toFiniteNumber(param.warning_max) !== null;

    let status = 'pass';
    if (hasExplicitBounds) {
      status = evaluateNumericBounds(num, param).status;
    } else {
      const passThreshold = toFiniteNumber(settings?.min_pass_score_percent) ?? DEFAULT_QUALITY_SETTINGS.min_pass_score_percent;
      const warnThreshold = toFiniteNumber(settings?.min_warning_score_percent) ?? DEFAULT_QUALITY_SETTINGS.min_warning_score_percent;
      if (pct >= passThreshold) status = 'pass';
      else if (pct >= warnThreshold) status = 'warning';
      else status = 'fail';
    }

    return {
      status,
      score: pct,
      is_critical_breach: isCritical && status === 'fail',
      display_value: `${num}/${scaleMax}`,
    };
  }

  if (inputType === 'boolean') {
    const rawBool = isObj
      ? (rawInput.boolean_value !== undefined && rawInput.boolean_value !== null
          ? rawInput.boolean_value
          : rawInput.value)
      : rawInput;
    const boolVal = toNullableBoolean(rawBool);
    if (boolVal === null) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    const expected =
      param.expected_boolean === null || param.expected_boolean === undefined
        ? true
        : Boolean(param.expected_boolean);
    const passed = boolVal === expected;
    const status = passed ? 'pass' : 'fail';

    return {
      status,
      score: passed ? 100 : 0,
      is_critical_breach: isCritical && !passed,
      display_value: boolVal ? 'true' : 'false',
    };
  }

  if (inputType === 'select') {
    const rawVal = isObj ? (rawInput.value ?? '') : (rawInput ?? '');
    const val = String(rawVal).trim();
    if (!val) {
      return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
    }

    const options = parseJsonArray(param.options);
    const matchedOpt = options.find(
      (o) => String(o?.value || '').trim().toLowerCase() === val.toLowerCase()
    );

    let status = 'pass';
    let score = 100;

    if (matchedOpt) {
      status = ['pass', 'warning', 'fail', 'n_a'].includes(matchedOpt.status)
        ? matchedOpt.status
        : 'pass';
      const optScore = toFiniteNumber(matchedOpt.score);
      score =
        optScore !== null
          ? optScore
          : status === 'pass'
            ? 100
            : status === 'warning'
              ? 65
              : status === 'fail'
                ? 0
                : null;
    }

    return {
      status,
      score,
      is_critical_breach: isCritical && status === 'fail',
      display_value: val,
    };
  }

  // Default: text
  const rawText = isObj ? (rawInput.value ?? '') : (rawInput ?? '');
  const text = String(rawText).trim();
  if (!text) {
    return { status: 'n_a', score: null, is_critical_breach: false, display_value: '' };
  }
  const explicitStatus = isObj && rawInput.status ? String(rawInput.status).trim().toLowerCase() : '';
  const status = ['pass', 'warning', 'fail'].includes(explicitStatus) ? explicitStatus : 'pass';
  const score = status === 'fail' ? 0 : status === 'warning' ? 65 : null;
  return {
    status,
    score,
    is_critical_breach: isCritical && status === 'fail',
    display_value: text,
  };
}

/**
 * Suggest an optimal compliant value for a parameter (used by 1-click "Set All Optimal / Pass").
 */
export function getOptimalValueForParameter(param) {
  if (!param || typeof param !== 'object') return null;
  const inputType = String(param.input_type || 'text').trim().toLowerCase();

  if (inputType === 'eu_grade') return 'extra';

  if (inputType === 'boolean') {
    return param.expected_boolean === null || param.expected_boolean === undefined
      ? true
      : Boolean(param.expected_boolean);
  }

  if (inputType === 'score_scale') {
    return toFiniteNumber(param.scale_max) ?? 5;
  }

  if (inputType === 'numeric_range') {
    const target = toFiniteNumber(param.target_value);
    if (target !== null) return target;
    const minVal = toFiniteNumber(param.min_value);
    const maxVal = toFiniteNumber(param.max_value);
    const warnMin = toFiniteNumber(param.warning_min);
    const warnMax = toFiniteNumber(param.warning_max);

    if (minVal !== null && maxVal !== null) {
      // If inner optimal band [warnMin, warnMax] exists inside [minVal, maxVal], pick its midpoint
      const optLow = warnMin !== null && warnMin >= minVal && warnMin <= maxVal ? warnMin : minVal;
      const optHigh = warnMax !== null && warnMax >= minVal && warnMax <= maxVal ? warnMax : maxVal;
      if (optLow <= optHigh) {
        return roundScore((optLow + optHigh) / 2);
      }
      return roundScore((minVal + maxVal) / 2);
    }
    if (minVal !== null) return minVal;
    if (maxVal !== null) return maxVal;
    return 0;
  }

  if (inputType === 'select') {
    const options = parseJsonArray(param.options);
    if (options.length === 0) return null;
    const passOpts = options.filter((o) => !o?.status || o.status === 'pass');
    const pool = passOpts.length > 0 ? passOpts : options;
    const best = [...pool].sort((a, b) => (toFiniteNumber(b?.score) ?? 0) - (toFiniteNumber(a?.score) ?? 0))[0];
    return best?.value ?? null;
  }

  return '';
}

function findItemInputForParameter(items, param) {
  if (!items || !param) return undefined;

  if (Array.isArray(items)) {
    const pid = Number(param.id);
    const pcode = param.code ? String(param.code) : '';
    return items.find((item) => {
      if (!item || typeof item !== 'object') return false;
      if (pid && Number(item.quality_parameter_id) === pid) return true;
      if (pcode && item.parameter_code && String(item.parameter_code) === pcode) return true;
      return false;
    });
  }

  if (typeof items === 'object') {
    if (param.id !== undefined && param.id !== null && Object.prototype.hasOwnProperty.call(items, param.id)) {
      return items[param.id];
    }
    if (param.id !== undefined && param.id !== null && Object.prototype.hasOwnProperty.call(items, String(param.id))) {
      return items[String(param.id)];
    }
    if (param.code && Object.prototype.hasOwnProperty.call(items, param.code)) {
      return items[param.code];
    }
  }

  return undefined;
}

/**
 * Evaluate an entire inspection across active parameters and global policy settings.
 */
export function evaluateInspection(items, parameters = [], settings = {}) {
  const effectiveSettings = { ...DEFAULT_QUALITY_SETTINGS, ...(settings || {}) };
  const paramList = Array.isArray(parameters) ? parameters : [];

  let evaluated_params_count = 0;
  let required_total = 0;
  let required_completed = 0;
  let failed_params_count = 0;
  let warning_params_count = 0;
  let critical_failed = false;

  let weightedSum = 0;
  let totalWeight = 0;
  const euGrades = [];
  let hasNonAdmis = false;

  for (const param of paramList) {
    if (!param) continue;
    if (param.is_required) required_total += 1;

    const rawInput = findItemInputForParameter(items, param);
    if (rawInput === undefined || rawInput === null) continue;

    const res = evaluateParameterItem(param, rawInput, effectiveSettings);
    if (res.status === 'n_a') continue;

    evaluated_params_count += 1;
    if (param.is_required) required_completed += 1;
    if (res.status === 'fail') failed_params_count += 1;
    if (res.status === 'warning') warning_params_count += 1;
    if (res.is_critical_breach) critical_failed = true;

    if (res.score !== null) {
      const weight = toFiniteNumber(param.weight_score);
      const effectiveWeight = weight !== null && weight > 0 ? weight : 1;
      weightedSum += res.score * effectiveWeight;
      totalWeight += effectiveWeight;
    }

    if (String(param.input_type || '').toLowerCase() === 'eu_grade') {
      const rawVal =
        typeof rawInput === 'object' && rawInput !== null
          ? (rawInput.value ?? '')
          : (rawInput ?? '');
      const grade = String(rawVal).trim().toLowerCase();
      if (Object.prototype.hasOwnProperty.call(EU_GRADE_RANK, grade)) {
        euGrades.push(grade);
        if (grade === 'non_admis') hasNonAdmis = true;
      }
    }
  }

  const conformity_score = totalWeight > 0 ? roundScore(weightedSum / totalWeight) : null;

  const evalMode = String(effectiveSettings.evaluation_mode || 'strict_worst').toLowerCase();
  const minPass = toFiniteNumber(effectiveSettings.min_pass_score_percent) ?? 80;
  const minWarn = toFiniteNumber(effectiveSettings.min_warning_score_percent) ?? 60;

  let conformity_status = 'pending';
  if (evaluated_params_count === 0) {
    conformity_status = 'pending';
  } else if (critical_failed && effectiveSettings.auto_reject_on_critical_fail) {
    conformity_status = 'fail';
  } else if (hasNonAdmis && effectiveSettings.auto_reject_on_non_admis) {
    conformity_status = 'fail';
  } else if (evalMode === 'weighted_score' && conformity_score !== null) {
    if (conformity_score >= minPass) {
      conformity_status = 'pass';
    } else if (conformity_score >= minWarn) {
      conformity_status = 'warning';
    } else {
      conformity_status = 'fail';
    }
  } else {
    // strict_worst (default, and fallback when conformity_score is null)
    if (failed_params_count > 0) {
      conformity_status = 'fail';
    } else if (warning_params_count > 0) {
      conformity_status = 'warning';
    } else {
      conformity_status = 'pass';
    }
  }

  let overall_grade = null;
  if (euGrades.length > 0) {
    const minRank = Math.min(...euGrades.map((g) => EU_GRADE_RANK[g]));
    overall_grade =
      minRank === 3 ? 'extra' : minRank === 2 ? 'a' : minRank === 1 ? 'b' : 'non_admis';
  }

  let decision = null;
  if (overall_grade !== null) {
    const decisionMap = {
      extra: 'accepted_premium',
      a: 'accepted',
      b: 'accepted_restricted',
      non_admis: 'rejected',
    };
    decision = decisionMap[overall_grade] || null;
    if (conformity_status === 'fail') {
      decision = 'rejected';
    } else if (
      conformity_status === 'warning' &&
      (decision === 'accepted_premium' || decision === 'accepted')
    ) {
      decision = 'accepted_restricted';
    }
  } else if (conformity_status !== 'pending') {
    if (conformity_status === 'fail') {
      decision = 'rejected';
    } else if (conformity_status === 'warning') {
      decision = 'accepted_restricted';
    } else {
      decision = conformity_score !== null && conformity_score >= 95 ? 'accepted_premium' : 'accepted';
    }
  }

  const reinspection_required = Boolean(
    effectiveSettings.auto_reinspection_on_warning &&
      (conformity_status === 'warning' || conformity_status === 'fail')
  );

  return {
    conformity_status,
    conformity_score,
    evaluated_params_count,
    required_total,
    required_completed,
    failed_params_count,
    warning_params_count,
    critical_failed,
    overall_grade,
    decision,
    reinspection_required,
  };
}

/**
 * Summarize a record's quality_controls array (or legacy single quality_control object)
 * for _qc_status badges in ListCharge, ListProduction, and ListShipping.
 */
export function summarizeRecordQc(qualityControls) {
  let list = [];
  if (Array.isArray(qualityControls)) {
    list = qualityControls.filter((qc) => qc && typeof qc === 'object');
  } else if (qualityControls && typeof qualityControls === 'object' && qualityControls.id) {
    list = [qualityControls];
  }

  if (list.length === 0) {
    return {
      count: 0,
      latest: null,
      conformity_status: null,
      conformity_score: null,
      overall_grade: null,
      decision: null,
      approval_status: null,
      badgeColor: null,
      badgeIcon: 'mdi-clipboard-check-outline',
      labelKey: 'qc_no_record',
    };
  }

  const sorted = [...list].sort((a, b) => {
    const dateA = String(a.inspection_date || a.created_at || '');
    const dateB = String(b.inspection_date || b.created_at || '');
    if (dateA !== dateB) return dateB.localeCompare(dateA);
    return Number(b.id || 0) - Number(a.id || 0);
  });

  const latest = sorted[0];
  const rawConformity = String(latest.conformity_status || '').trim().toLowerCase();
  const rawLegacyStatus = String(latest.status || '').trim().toLowerCase();
  const overall_grade = latest.overall_grade ? String(latest.overall_grade).trim().toLowerCase() : null;
  const decision = latest.decision ? String(latest.decision).trim().toLowerCase() : null;
  const approval_status = latest.approval_status ? String(latest.approval_status).trim().toLowerCase() : null;

  let conformity_status = null;
  if (['pass', 'warning', 'fail', 'pending'].includes(rawConformity)) {
    conformity_status = rawConformity;
  } else if (rawLegacyStatus === 'passed' || rawLegacyStatus === 'pass') {
    conformity_status = 'pass';
  } else if (rawLegacyStatus === 'failed' || rawLegacyStatus === 'fail') {
    conformity_status = 'fail';
  } else if (rawLegacyStatus === 'warning') {
    conformity_status = 'warning';
  } else if (overall_grade === 'non_admis' || decision === 'rejected') {
    conformity_status = 'fail';
  } else if (overall_grade === 'b' || decision === 'accepted_restricted') {
    conformity_status = 'warning';
  } else if (overall_grade === 'extra' || overall_grade === 'a' || decision === 'accepted_premium' || decision === 'accepted') {
    conformity_status = 'pass';
  } else {
    conformity_status = 'pending';
  }

  const conformity_score = toFiniteNumber(
    latest.conformity_score !== undefined && latest.conformity_score !== null
      ? latest.conformity_score
      : latest.overall_score
  );

  let badgeColor = CONFORMITY_COLORS.pending;
  if (conformity_status === 'fail' || overall_grade === 'non_admis' || decision === 'rejected') {
    badgeColor = CONFORMITY_COLORS.fail;
  } else if (conformity_status === 'warning' || overall_grade === 'b' || decision === 'accepted_restricted') {
    badgeColor = CONFORMITY_COLORS.warning;
  } else if (conformity_status === 'pass') {
    badgeColor = overall_grade === 'extra' ? GRADE_COLORS.extra : CONFORMITY_COLORS.pass;
  }

  const badgeIcon =
    CONFORMITY_ICONS[conformity_status] ||
    (overall_grade ? GRADE_ICONS[overall_grade] : null) ||
    'mdi-clipboard-check-outline';

  let labelKey = 'qc_conformity_pending';
  if (overall_grade && EU_GRADES.includes(overall_grade)) {
    labelKey = `qc_grade_${overall_grade}`;
  } else if (conformity_status) {
    labelKey = `qc_conformity_${conformity_status}`;
  }

  return {
    count: list.length,
    latest,
    conformity_status,
    conformity_score,
    overall_grade,
    decision,
    approval_status,
    badgeColor,
    badgeIcon,
    labelKey,
  };
}
