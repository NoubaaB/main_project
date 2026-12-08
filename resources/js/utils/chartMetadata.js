/**
 * Shared metadata, visual identity, design badge, and KPI summary helpers
 * used across MainDashboard and ChartManagement.
 */

const CHART_TYPE_ICONS = {
  bar: 'mdi-chart-bar',
  line: 'mdi-chart-line',
  area: 'mdi-chart-areaspline',
  donut: 'mdi-chart-donut',
  pie: 'mdi-chart-pie',
  mixed: 'mdi-chart-multiline',
  radar: 'mdi-spider-web',
  scatter: 'mdi-chart-scatter-plot',
  polarArea: 'mdi-chart-arc',
  statistic: 'mdi-numeric-1-box-outline',
};

const CHART_TYPE_COLORS = {
  bar: '#0d9488',
  line: '#0284c7',
  area: '#059669',
  donut: '#7c3aed',
  pie: '#e11d48',
  mixed: '#d97706',
  radar: '#4f46e5',
  scatter: '#db2777',
  polarArea: '#0891b2',
  statistic: '#0d9488',
};

const CHART_TYPE_LABEL_KEYS = {
  bar: ['visual_type_bar', 'Bar / Column'],
  line: ['visual_type_line', 'Line Trend'],
  area: ['visual_type_area', 'Area Volume'],
  donut: ['visual_type_donut', 'Donut Distribution'],
  pie: ['visual_type_pie', 'Pie Distribution'],
  mixed: ['visual_type_mixed', 'Mixed Multi-Axis'],
  radar: ['visual_type_radar', 'Radar'],
  scatter: ['visual_type_scatter', 'Scatter Plot'],
  polarArea: ['visual_type_polar_area', 'Polar Area'],
  statistic: ['visual_type_stat', 'Single Executive KPI'],
};

const DATE_RANGE_LABEL_KEYS = {
  dynamic: ['dynamic_range', 'Dynamic Range'],
  fixed_month: ['fixed_month', 'Fixed Month'],
  fixed_year: ['fixed_year', 'Fixed Year'],
  all: ['all_dates', 'All Dates'],
};

function asPlainObject(val) {
  return val && typeof val === 'object' && !Array.isArray(val) ? val : {};
}

function translate(t, key, fallback, params = undefined) {
  if (typeof t === 'function') {
    const res = params !== undefined ? t(key, params) : t(key);
    if (res && res !== key) {
      return res;
    }
  }
  return fallback;
}

/**
 * Return the MDI icon name for a chart type (or 'statistic').
 */
export function getChartTypeIcon(type) {
  return CHART_TYPE_ICONS[type] || 'mdi-chart-box-outline';
}

/**
 * Return the signature accent hex color for a chart type (or 'statistic').
 */
export function getChartTypeColor(type) {
  return CHART_TYPE_COLORS[type] || '#0d9488';
}

/**
 * Return a subtle translucent background tint matching the chart type color.
 */
export function getChartTypeBg(type) {
  return `${getChartTypeColor(type)}18`;
}

/**
 * Return the localized display name for a chart type (or 'statistic').
 */
export function getChartTypeName(type, t) {
  const entry = CHART_TYPE_LABEL_KEYS[type];
  if (!entry) return type || '';
  return translate(t, entry[0], entry[1]);
}

/**
 * Return the localized label for a chart date_range_type.
 */
export function getDateRangeLabel(rangeType, t) {
  const entry = DATE_RANGE_LABEL_KEYS[rangeType];
  if (!entry) return rangeType || '';
  return translate(t, entry[0], entry[1]);
}

/**
 * Inspect chart_options and series[*].series_options to produce compact design badges.
 * Returns [{ label, icon, color }].
 */
export function getChartDesignBadges(chart, t) {
  const opts = asPlainObject(chart?.chart_options);
  const allSeries = Array.isArray(chart?.series) ? chart.series.filter(Boolean) : [];
  const visibleSeries = allSeries.filter((s) => s.is_visible !== false);
  const activeSeries = visibleSeries.length ? visibleSeries : allSeries;
  const badges = [];

  if (chart?.chart_type === 'bar' && opts.bar_horizontal) {
    badges.push({
      label: translate(t, 'chart_badge_horizontal', 'Horizontal'),
      icon: 'mdi-align-horizontal-left',
      color: '#0d9488',
    });
  }

  if (opts.stacked) {
    const stackedLabel = translate(t, 'chart_badge_stacked', 'Stacked');
    badges.push({
      label: opts.stack_type === '100%' ? `${stackedLabel} 100%` : stackedLabel,
      icon: 'mdi-layers-outline',
      color: '#0284c7',
    });
  }

  if (
    ['pie', 'donut'].includes(chart?.chart_type) &&
    Number(opts.pie_start_angle) === -90 &&
    Number(opts.pie_end_angle) === 90
  ) {
    badges.push({
      label: translate(t, 'chart_badge_half_donut', 'Half-Donut'),
      icon: 'mdi-chart-arc',
      color: '#7c3aed',
    });
  }

  if (Array.isArray(opts.annotations_yaxis) && opts.annotations_yaxis.length > 0) {
    const count = opts.annotations_yaxis.length;
    const label =
      count === 1
        ? translate(t, 'chart_badge_target', 'Target Line')
        : translate(t, 'chart_badge_targets', `${count} Target(s)`, { count });
    badges.push({
      label,
      icon: 'mdi-target',
      color: '#e11d48',
    });
  }

  if (activeSeries.some((s) => Boolean(asPlainObject(s.series_options).yaxis_opposite))) {
    badges.push({
      label: translate(t, 'chart_badge_dual_axis', 'Dual Axis'),
      icon: 'mdi-axis-y-arrow',
      color: '#0891b2',
    });
  }

  if (allSeries.some((s) => Boolean(s.is_formula))) {
    badges.push({
      label: translate(t, 'chart_badge_formula', 'Formula'),
      icon: 'mdi-function-variant',
      color: '#2563eb',
    });
  }

  if (
    activeSeries.some((s) =>
      ['dashed', 'dotted', 'dashdot'].includes(asPlainObject(s.series_options).stroke_style)
    )
  ) {
    badges.push({
      label: translate(t, 'chart_badge_dashed', 'Dashed'),
      icon: 'mdi-dots-horizontal',
      color: '#6366f1',
    });
  }

  if (activeSeries.some((s) => asPlainObject(s.series_options).fill_type === 'pattern')) {
    badges.push({
      label: translate(t, 'chart_badge_pattern', 'Pattern'),
      icon: 'mdi-texture',
      color: '#9333ea',
    });
  }

  if (activeSeries.some((s) => asPlainObject(s.series_options).fill_type === 'gradient')) {
    badges.push({
      label: translate(t, 'fill_gradient', 'Gradient'),
      icon: 'mdi-gradient-vertical',
      color: '#059669',
    });
  }

  if (
    opts.drop_shadow_enabled ||
    activeSeries.some((s) => Boolean(asPlainObject(s.series_options).drop_shadow_enabled))
  ) {
    badges.push({
      label: translate(t, 'chart_badge_shadow', 'Shadow'),
      icon: 'mdi-box-shadow',
      color: '#d97706',
    });
  }

  if (opts.theme_palette && opts.theme_palette !== 'custom') {
    badges.push({
      label: `${translate(t, 'chart_badge_palette', 'Palette')} · ${opts.theme_palette}`,
      icon: 'mdi-palette-outline',
      color: '#4f46e5',
    });
  }

  return badges;
}

/**
 * Format a numeric metric consistently with project conventions (e.g. "1 234.56 Kg", "94.25%").
 */
export function formatStatMetric(value, unit = '') {
  const num = Number(value);
  const safeNum = Number.isFinite(num) ? num : 0;
  const formatted = safeNum
    .toLocaleString('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
    .replace(/[\u202F\u00A0]/g, ' ')
    .replace(',', '.');

  const cleanUnit = typeof unit === 'string' ? unit.trim() : '';
  if (!cleanUnit) return formatted;
  if (cleanUnit === '%') return `${formatted}%`;
  return `${formatted} ${cleanUnit}`;
}

/**
 * Compute an executive KPI summary for a chart and its fetched `{ categories, series }` payload.
 * Sums additive `sum` series and averages non-empty points for formula, `avg`, `%`, or `DH/KG` series.
 */
export function computeChartStatSummary(chart, data) {
  const categories = Array.isArray(data?.categories) ? data.categories : [];
  const dataSeries = Array.isArray(data?.series) ? data.series : [];
  const primaryDataSeries = dataSeries[0] || null;

  const cfgVisible = Array.isArray(chart?.series)
    ? [...chart.series]
        .filter((s) => s && s.is_visible !== false)
        .sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0))
    : [];

  const primaryCfgSeries =
    (primaryDataSeries?.name && cfgVisible.find((cs) => cs.name === primaryDataSeries.name)) ||
    cfgVisible[0] ||
    null;

  const unit = String(primaryDataSeries?.measure_unit || primaryCfgSeries?.measure_unit || '');
  const isFormula = Boolean(primaryDataSeries?.is_formula ?? primaryCfgSeries?.is_formula);
  const aggFn = String(
    primaryDataSeries?.aggregate_function || primaryCfgSeries?.aggregate_function || 'sum'
  ).toLowerCase();

  let aggregationMode = 'sum';
  if (aggFn === 'min') {
    aggregationMode = 'min';
  } else if (aggFn === 'max') {
    aggregationMode = 'max';
  } else if (isFormula || aggFn === 'avg' || unit === '%' || unit === 'DH/KG') {
    aggregationMode = 'avg';
  }

  const rawPoints = Array.isArray(primaryDataSeries?.data) ? primaryDataSeries.data : [];
  const validPoints = [];
  for (let i = 0; i < rawPoints.length; i += 1) {
    const raw = rawPoints[i];
    if (raw === null || raw === undefined || raw === '') continue;
    const num = Number(raw);
    if (!Number.isFinite(num)) continue;
    validPoints.push({
      value: num,
      period: categories[i] ?? null,
    });
  }

  const periodCount = validPoints.length;
  if (periodCount === 0) {
    return {
      rawValue: 0,
      formatted: formatStatMetric(0, unit),
      unit,
      aggregationMode,
      periodCount: 0,
      latestValue: null,
      latestFormatted: null,
      latestPeriod: null,
      previousValue: null,
      deltaPct: null,
    };
  }

  const numericValues = validPoints.map((p) => p.value);
  let rawValue = 0;
  if (aggregationMode === 'min') {
    rawValue = Math.min(...numericValues);
  } else if (aggregationMode === 'max') {
    rawValue = Math.max(...numericValues);
  } else if (aggregationMode === 'avg') {
    rawValue = numericValues.reduce((sum, v) => sum + v, 0) / periodCount;
  } else {
    rawValue = numericValues.reduce((sum, v) => sum + v, 0);
  }

  const latest = validPoints[periodCount - 1];
  const previous = periodCount > 1 ? validPoints[periodCount - 2] : null;
  let deltaPct = null;
  if (previous !== null && Math.abs(previous.value) > 0) {
    deltaPct = Number((((latest.value - previous.value) / Math.abs(previous.value)) * 100).toFixed(2));
  }

  return {
    rawValue,
    formatted: formatStatMetric(rawValue, unit),
    unit,
    aggregationMode,
    periodCount,
    latestValue: latest.value,
    latestFormatted: formatStatMetric(latest.value, unit),
    latestPeriod: latest.period,
    previousValue: previous ? previous.value : null,
    deltaPct,
  };
}
