<template>
  <div class="chart-preview-wrap">
    <apexchart
      v-if="hasRenderableData"
      :key="chartRenderKey"
      :type="effectiveType"
      :height="height"
      :options="computedOptions"
      :series="computedSeries"
    />
    <div v-else class="chart-empty">
      <div class="chart-empty-icon">
        <v-icon size="36" color="#0d9488">mdi-chart-box-outline</v-icon>
      </div>
      <div class="text-subtitle-2 font-weight-medium mt-3 text-high-emphasis">{{ $t('no_data_available') || 'Aucune donnée disponible' }}</div>
      <span class="text-caption text-medium-emphasis mt-1">{{ $t('adjust_filters_hint') || 'Configurez vos séries et horizons temporels' }}</span>
    </div>
  </div>
</template>

<script>
const DEFAULT_PALETTE = [
  '#0d9488',
  '#2563eb',
  '#059669',
  '#d97706',
  '#7c3aed',
  '#0284c7',
  '#e11d48',
  '#475569',
];

const CIRCULAR_TYPES = new Set(['pie', 'donut', 'polarArea']);
const PATTERN_STYLES = new Set(['verticalLines', 'horizontalLines', 'slantedLines', 'squares', 'circles']);
const CURVE_TYPES = new Set(['smooth', 'straight', 'stepline', 'linestep', 'monotoneCubic']);
const MARKER_SHAPES = new Set(['circle', 'square', 'rect', 'diamond', 'triangle', 'cross', 'plus', 'star', 'sparkle', 'line']);
const MIXED_SERIES_TYPES = new Set(['column', 'bar', 'line', 'area', 'scatter']);
const LEGEND_POSITIONS = new Set(['top', 'bottom', 'left', 'right']);
const LEGEND_ALIGNS = new Set(['left', 'center', 'right']);
const LINE_CAPS = new Set(['butt', 'round', 'square']);
const GRADIENT_TYPES = new Set(['vertical', 'horizontal', 'diagonal', 'diagonal2']);
const VALID_PALETTE_REGEX = /^palette([1-9]|10)$/;

/**
 * Coerce nullable/PHP-array JSON objects to a plain JS dictionary.
 */
function asPlainObject(val) {
  return val && typeof val === 'object' && !Array.isArray(val) ? val : {};
}

function toFiniteOrNull(val) {
  if (val === null || val === undefined || val === '') return null;
  const num = Number(val);
  return Number.isFinite(num) ? num : null;
}

function clamp(val, min, max) {
  return Math.min(max, Math.max(min, val));
}

function hashString(str) {
  let h1 = 0x811c9dc5;
  let h2 = 0x9e3779b9;
  for (let i = 0; i < str.length; i++) {
    const ch = str.charCodeAt(i);
    h1 ^= ch;
    h1 = Math.imul(h1, 0x01000193);
    h2 ^= ch + i;
    h2 = Math.imul(h2, 0x85ebca6b);
  }
  return `${(h1 >>> 0).toString(36)}-${(h2 >>> 0).toString(36)}-${str.length}`;
}

function resolveDashArray(style) {
  if (style === 'dashed') return 6;
  if (style === 'dotted') return 2;
  if (style === 'dashdot') return '8 4 2 4';
  return 0;
}

function normalizeGradientType(raw) {
  if (raw === 'diagonal1') return 'diagonal';
  return GRADIENT_TYPES.has(raw) ? raw : 'vertical';
}

function normalizePatternStyle(raw) {
  return PATTERN_STYLES.has(raw) ? raw : 'slantedLines';
}

function normalizeMarkerShape(raw) {
  return MARKER_SHAPES.has(raw) ? raw : 'circle';
}

function normalizeStrokeCurve(raw, seriesType) {
  if (seriesType === 'column' || seriesType === 'bar' || seriesType === 'scatter') {
    return 'straight';
  }
  return CURVE_TYPES.has(raw) ? raw : 'smooth';
}

function defaultStrokeWidthForType(seriesType) {
  if (seriesType === 'line' || seriesType === 'area') return 3;
  if (seriesType === 'radar') return 2;
  if (CIRCULAR_TYPES.has(seriesType)) return 2;
  return 0;
}

function defaultFillOpacityForType(seriesType) {
  if (seriesType === 'line') return 1;
  if (seriesType === 'area') return 0.45;
  if (seriesType === 'radar') return 0.25;
  if (seriesType === 'scatter') return 0.85;
  if (seriesType === 'polarArea') return 0.78;
  return 0.88;
}

export default {
  name: 'ChartPreview',
  props: {
    chartConfig: { type: Object, default: () => ({}) },
    categories: { type: Array, default: () => [] },
    series: { type: Array, default: () => [] },
    height: { type: [String, Number], default: 350 },
  },
  computed: {
    isDark() {
      return Boolean(this.$vuetify?.theme?.current?.dark);
    },

    chartType() {
      return this.chartConfig?.chart_type || 'bar';
    },

    chartOpts() {
      return asPlainObject(this.chartConfig?.chart_options);
    },

    isCircular() {
      return CIRCULAR_TYPES.has(this.chartType);
    },

    isPieOrDonut() {
      return this.chartType === 'pie' || this.chartType === 'donut';
    },

    isPolarArea() {
      return this.chartType === 'polarArea';
    },

    isRadar() {
      return this.chartType === 'radar';
    },

    isMixedChart() {
      return this.chartType === 'mixed';
    },

    isHorizontalBar() {
      // ApexCharts strips horizontal bars in mixed/combo charts
      return this.chartType === 'bar' && Boolean(this.chartOpts.bar_horizontal);
    },

    effectiveType() {
      const t = this.chartType;
      if (CIRCULAR_TYPES.has(t)) return t;
      if (t === 'mixed') return 'line';
      if (t === 'bar') return 'bar';
      return t;
    },

    resolvedSeries() {
      const cfgVisible = Array.isArray(this.chartConfig?.series)
        ? this.chartConfig.series.filter((cs) => cs && cs.is_visible !== false)
        : [];
      const fallbackDefaultType = this.chartType === 'bar' ? 'column' : this.chartType;

      return (this.series || []).map((s, idx) => {
        const cfgMatch = cfgVisible.length === (this.series || []).length
          ? cfgVisible[idx]
          : cfgVisible.find((cs) => cs.name && cs.name === s?.name);
        const cfgOpts = asPlainObject(cfgMatch?.series_options);
        const propOpts = asPlainObject(s?.series_options);
        const mergedOpts = Object.keys(propOpts).length > 0 ? { ...cfgOpts, ...propOpts } : cfgOpts;

        let effectiveSeriesType = fallbackDefaultType;
        if (this.isMixedChart) {
          const rawType = s?.type || s?.series_type || cfgMatch?.series_type || 'column';
          effectiveSeriesType = MIXED_SERIES_TYPES.has(rawType) ? rawType : 'column';
        }

        return {
          name: s?.name || cfgMatch?.name || `S${idx}`,
          type: effectiveSeriesType,
          color: s?.color || cfgMatch?.color || null,
          measure_unit: s?.measure_unit || cfgMatch?.measure_unit || 'Kg',
          data: Array.isArray(s?.data) ? s.data : [],
          series_options: mergedOpts,
        };
      });
    },

    circularTargetSeries() {
      if (!this.resolvedSeries.length) return null;
      return (
        this.resolvedSeries.find((s) => CIRCULAR_TYPES.has(s.type)) ||
        this.resolvedSeries[0]
      );
    },

    computedSeries() {
      if (this.isCircular) {
        const target = this.circularTargetSeries;
        if (!target) return [];
        return target.data.map((v) => {
          const n = toFiniteOrNull(v);
          return n !== null && n > 0 ? n : 0;
        });
      }

      return this.resolvedSeries.map((s) => {
        const entry = {
          name: s.name,
          data: s.data,
        };
        if (this.isMixedChart) {
          entry.type = s.type;
        }
        return entry;
      });
    },

    hasRenderableData() {
      if (!this.computedOptions || !this.computedSeries.length) return false;
      if (this.isCircular) {
        return this.computedSeries.some((v) => Number(v) > 0);
      }
      return this.computedSeries.some((s) => Array.isArray(s.data) && s.data.length > 0);
    },

    chartRenderKey() {
      // Force clean destroy() + init() on any visual/structural option change so
      // vue3-apexcharts updateOptions() never leaks removed nested keys or SVG defs.
      const fingerprint = JSON.stringify({
        t: this.effectiveType,
        ct: this.chartType,
        h: this.height,
        d: this.isDark ? 1 : 0,
        c: this.categories,
        co: this.chartOpts,
        s: this.resolvedSeries.map((s) => ({
          n: s.name,
          t: s.type,
          c: s.color,
          u: s.measure_unit,
          o: s.series_options,
        })),
      });
      return `apex-${this.effectiveType}-${this.isDark ? 'd' : 'l'}-${hashString(fingerprint)}`;
    },

    computedOptions() {
      const isDark = this.isDark;
      const { colors, theme } = this.buildColorsAndTheme(isDark);

      const base = {
        chart: this.buildChartSection(isDark),
        theme,
        ...(colors ? { colors } : {}),
        stroke: this.buildStrokeSection(isDark),
        legend: this.buildLegendSection(isDark),
        tooltip: this.buildTooltipSection(isDark),
        dataLabels: this.buildDataLabelsSection(isDark),
        fill: this.buildFillSection(),
        plotOptions: this.buildPlotOptionsSection(isDark),
      };

      if (!this.isCircular && this.chartType !== 'bar') {
        base.markers = this.buildMarkersSection(isDark);
      }

      if (this.isPieOrDonut) {
        base.labels = this.categories;
      } else if (this.isPolarArea) {
        base.labels = this.categories;
        base.yaxis = this.buildPolarYAxis(isDark);
        base.grid = {
          show: false,
          position: 'back',
          padding: { top: 0, right: 0, bottom: 0, left: 0 },
        };
      } else {
        base.grid = this.buildGridSection(isDark);
        base.xaxis = this.buildXAxisSection(isDark);
        base.yaxis = this.buildYAxis(isDark);

        const annotations = this.buildAnnotationsSection();
        if (annotations) {
          base.annotations = annotations;
        }
      }

      return base;
    },
  },
  methods: {
    buildChartSection(isDark) {
      const opts = this.chartOpts;
      const canZoom = !this.isCircular && !this.isRadar && !this.isHorizontalBar;
      const wantZoom = Boolean(opts.toolbar_zoom) && canZoom;
      const wantPan = Boolean(opts.toolbar_pan) && canZoom;
      const zoomEnabled = wantZoom || wantPan;

      const animSpeed = clamp(toFiniteOrNull(opts.animations_speed) ?? 800, 150, 2000);
      const shadowBlur = clamp(toFiniteOrNull(opts.drop_shadow_blur) ?? 4, 1, 20);
      const shadowOpacity = clamp(toFiniteOrNull(opts.drop_shadow_opacity) ?? 0.25, 0.05, 1);

      const perSeriesShadowIndices = this.resolvedSeries
        .map((s, idx) => (s.series_options.drop_shadow_enabled === true ? idx : -1))
        .filter((idx) => idx !== -1);

      let dropShadow = { enabled: false };
      if (perSeriesShadowIndices.length > 0) {
        dropShadow = {
          enabled: true,
          ...(this.isCircular ? {} : { enabledOnSeries: perSeriesShadowIndices }),
          top: 3,
          left: 2,
          blur: shadowBlur,
          opacity: shadowOpacity,
        };
      } else if (opts.drop_shadow_enabled === true) {
        dropShadow = {
          enabled: true,
          top: 3,
          left: 2,
          blur: shadowBlur,
          opacity: shadowOpacity,
        };
      }

      const canStack = ['bar', 'line', 'area', 'mixed'].includes(this.chartType);
      const isStacked = canStack && Boolean(opts.stacked);

      return {
        toolbar: {
          show: opts.toolbar_show ?? true,
          tools: {
            download: opts.toolbar_download ?? true,
            selection: false,
            zoom: wantZoom,
            zoomin: wantZoom,
            zoomout: wantZoom,
            pan: wantPan,
            reset: zoomEnabled,
          },
        },
        zoom: {
          enabled: zoomEnabled,
        },
        animations: {
          enabled: opts.animations_enabled ?? true,
          speed: animSpeed,
        },
        stacked: isStacked,
        ...(isStacked && this.chartType === 'bar' && opts.stack_type === '100%' ? { stackType: '100%' } : {}),
        background: 'transparent',
        fontFamily: "'Inter', sans-serif",
        foreColor: isDark ? 'rgba(255, 255, 255, 0.72)' : '#475569',
        dropShadow,
      };
    },

    buildColorsAndTheme(isDark) {
      const palette = this.chartOpts.theme_palette || 'custom';
      const isPredefined = VALID_PALETTE_REGEX.test(palette);

      const theme = {
        mode: isDark ? 'dark' : 'light',
        ...(isPredefined ? { palette } : {}),
      };

      // When using predefined ApexCharts palette1..palette10, omit root colors
      // so Theme.js does not override the chosen palette.
      if (isPredefined) {
        return { colors: null, theme };
      }

      const isSingleSeriesMultiColor =
        this.isCircular ||
        (this.chartType === 'bar' && this.resolvedSeries.length === 1 && Boolean(this.chartOpts.bar_distributed));

      if (isSingleSeriesMultiColor) {
        const firstColor = this.resolvedSeries[0]?.color;
        const colors = firstColor
          ? [firstColor, ...DEFAULT_PALETTE.filter((c) => c.toLowerCase() !== firstColor.toLowerCase())]
          : [...DEFAULT_PALETTE];
        return { colors, theme };
      }

      const colors = this.resolvedSeries.length
        ? this.resolvedSeries.map((s, idx) => s.color || DEFAULT_PALETTE[idx % DEFAULT_PALETTE.length])
        : [...DEFAULT_PALETTE];

      return { colors, theme };
    },

    buildStrokeSection(isDark) {
      const opts = this.chartOpts;
      const lineCap = LINE_CAPS.has(opts.stroke_line_cap)
        ? opts.stroke_line_cap
        : (LINE_CAPS.has(this.resolvedSeries[0]?.series_options?.stroke_line_cap)
          ? this.resolvedSeries[0].series_options.stroke_line_cap
          : 'round');

      if (this.isCircular) {
        const s0Opts = this.circularTargetSeries?.series_options || {};
        const pieStrokeWidth = clamp(
          toFiniteOrNull(opts.pie_stroke_width) ?? toFiniteOrNull(s0Opts.stroke_width) ?? 2,
          0,
          10
        );
        const borderColor = s0Opts.stroke_color || (isDark ? '#0f172a' : '#ffffff');
        return {
          show: pieStrokeWidth > 0,
          width: pieStrokeWidth,
          colors: [borderColor],
        };
      }

      const widths = [];
      const dashes = [];
      const curves = [];
      let hasCustomStrokeColor = false;

      for (const s of this.resolvedSeries) {
        const sOpts = s.series_options;
        const sType = s.type;
        const w = clamp(toFiniteOrNull(sOpts.stroke_width) ?? defaultStrokeWidthForType(sType), 0, 12);
        widths.push(w);
        dashes.push(resolveDashArray(sOpts.stroke_style));
        curves.push(normalizeStrokeCurve(sOpts.stroke_curve, sType));
        if (sOpts.stroke_color) {
          hasCustomStrokeColor = true;
        }
      }

      const strokeColors = hasCustomStrokeColor
        ? this.resolvedSeries.map((s, idx) => s.series_options.stroke_color || s.color || DEFAULT_PALETTE[idx % DEFAULT_PALETTE.length])
        : undefined;

      // Radar.js:58 computes (defaultSize / 2.1 - strokeWidth) before plotOptions.radar.size overrides;
      // pass scalar width when radar_size is unset to prevent NaN.
      if (this.isRadar) {
        const radarSize = toFiniteOrNull(opts.radar_size);
        const radarWidth = radarSize !== null && radarSize > 0
          ? widths
          : (widths[0] ?? 2);
        return {
          show: true,
          width: radarWidth,
          dashArray: dashes.length === 1 ? dashes[0] : dashes,
          lineCap,
          ...(strokeColors ? { colors: strokeColors } : {}),
        };
      }

      const uniqueCurves = new Set(curves);
      const anyVisibleStroke = widths.some((w) => w > 0);

      return {
        show: anyVisibleStroke,
        width: widths.length === 1 ? widths[0] : widths,
        dashArray: dashes.length === 1 ? dashes[0] : dashes,
        curve: uniqueCurves.size === 1 ? curves[0] : curves,
        lineCap,
        ...(strokeColors ? { colors: strokeColors } : {}),
      };
    },

    buildMarkersSection(isDark) {
      const opts = this.chartOpts;
      const hoverOffset = clamp(toFiniteOrNull(opts.marker_hover_offset) ?? 3, 0, 10);
      const sizes = [];
      const shapes = [];
      const strokeWidths = [];

      for (const s of this.resolvedSeries) {
        const sOpts = s.series_options;
        const sType = s.type;

        let size = 0;
        if (sType === 'column' || sType === 'bar') {
          size = 0;
        } else if (sType === 'scatter') {
          size = Math.max(4, clamp(toFiniteOrNull(sOpts.marker_size) ?? 6, 4, 14));
        } else if (sType === 'radar') {
          size = clamp(toFiniteOrNull(sOpts.marker_size) ?? 4, 0, 14);
        } else {
          size = clamp(toFiniteOrNull(sOpts.marker_size) ?? 0, 0, 14);
        }

        sizes.push(size);
        shapes.push(normalizeMarkerShape(sOpts.marker_shape));
        strokeWidths.push(clamp(toFiniteOrNull(sOpts.marker_stroke_width) ?? 2, 0, 6));
      }

      return {
        size: sizes.length === 1 ? sizes[0] : sizes,
        shape: shapes.length === 1 ? shapes[0] : shapes,
        strokeWidth: strokeWidths.length === 1 ? strokeWidths[0] : strokeWidths,
        strokeColors: isDark ? '#0f172a' : '#ffffff',
        hover: {
          sizeOffset: hoverOffset,
        },
      };
    },

    buildFillSection() {
      const opts = this.chartOpts;
      const gradientShade = opts.gradient_shade === 'dark' ? 'dark' : 'light';
      const gradientType = normalizeGradientType(opts.gradient_type);
      const patternWidth = clamp(toFiniteOrNull(opts.pattern_width) ?? 6, 3, 16);
      const patternHeight = clamp(toFiniteOrNull(opts.pattern_height) ?? 6, 3, 16);
      const shadeIntensity = this.chartType === 'area' ? 0.85 : 0.45;

      const isDistributedBar =
        this.chartType === 'bar' &&
        this.resolvedSeries.length === 1 &&
        Boolean(opts.bar_distributed);

      // Pie/Donut/PolarArea and distributed bars pass item index as seriesNumber in Fill.js,
      // so fill options must be scalars.
      if (this.isCircular || isDistributedBar) {
        const target = this.isCircular ? this.circularTargetSeries : this.resolvedSeries[0];
        const sOpts = target?.series_options || {};
        const sType = target?.type || this.chartType;
        const fillType = ['solid', 'gradient', 'pattern'].includes(sOpts.fill_type)
          ? sOpts.fill_type
          : 'solid';
        const opacity = clamp(
          toFiniteOrNull(sOpts.fill_opacity) ?? defaultFillOpacityForType(sType),
          0,
          1
        );
        const opFrom = clamp(toFiniteOrNull(sOpts.gradient_opacity_from) ?? 0.95, 0, 1);
        const opTo = clamp(toFiniteOrNull(sOpts.gradient_opacity_to) ?? 0.6, 0, 1);
        const patStyle = normalizePatternStyle(sOpts.pattern_style);
        const patStrokeWidth = clamp(toFiniteOrNull(sOpts.pattern_stroke_width) ?? 2, 1, 8);

        return {
          type: fillType,
          opacity,
          gradient: {
            shade: gradientShade,
            type: gradientType,
            shadeIntensity,
            opacityFrom: opFrom,
            opacityTo: opTo,
            stops: [0, 95, 100],
          },
          pattern: {
            style: patStyle,
            width: patternWidth,
            height: patternHeight,
            strokeWidth: patStrokeWidth,
          },
        };
      }

      const types = [];
      const opacities = [];
      const opFroms = [];
      const opTos = [];
      const patternStyles = [];
      const patternStrokeWidths = [];

      for (const s of this.resolvedSeries) {
        const sOpts = s.series_options;
        const sType = s.type;
        const defaultFill = sType === 'area' ? 'gradient' : 'solid';

        // Line.js strokes thin line paths via fill.fillPath(); force 'solid' so lines never stroke with <pattern>.
        const resolvedFillType = sType === 'line'
          ? 'solid'
          : (['solid', 'gradient', 'pattern'].includes(sOpts.fill_type) ? sOpts.fill_type : defaultFill);

        types.push(resolvedFillType);
        opacities.push(clamp(toFiniteOrNull(sOpts.fill_opacity) ?? defaultFillOpacityForType(sType), 0, 1));

        const defFrom = sType === 'area' ? 0.55 : 0.95;
        const defTo = sType === 'area' ? 0.08 : 0.55;
        opFroms.push(clamp(toFiniteOrNull(sOpts.gradient_opacity_from) ?? defFrom, 0, 1));
        opTos.push(clamp(toFiniteOrNull(sOpts.gradient_opacity_to) ?? defTo, 0, 1));

        patternStyles.push(normalizePatternStyle(sOpts.pattern_style));
        patternStrokeWidths.push(clamp(toFiniteOrNull(sOpts.pattern_stroke_width) ?? 2, 1, 8));
      }

      return {
        type: types.length === 1 ? types[0] : types,
        opacity: opacities.length === 1 ? opacities[0] : opacities,
        gradient: {
          shade: gradientShade,
          type: gradientType,
          shadeIntensity,
          opacityFrom: opFroms.length === 1 ? opFroms[0] : opFroms,
          opacityTo: opTos.length === 1 ? opTos[0] : opTos,
          stops: [0, 95, 100],
        },
        pattern: {
          style: patternStyles.length === 1 ? patternStyles[0] : patternStyles,
          width: patternWidth,
          height: patternHeight,
          strokeWidth: patternStrokeWidths.length === 1 ? patternStrokeWidths[0] : patternStrokeWidths,
        },
      };
    },

    buildPlotOptionsSection(isDark) {
      const opts = this.chartOpts;
      const plotOptions = {
        bar: {
          horizontal: this.isHorizontalBar,
          columnWidth: opts.bar_column_width || '55%',
          borderRadius: clamp(toFiniteOrNull(opts.bar_border_radius) ?? 6, 0, 24),
          borderRadiusApplication: ['around', 'end'].includes(opts.bar_border_radius_application)
            ? opts.bar_border_radius_application
            : 'end',
          borderRadiusWhenStacked: ['all', 'last'].includes(opts.bar_border_radius_when_stacked)
            ? opts.bar_border_radius_when_stacked
            : 'last',
          distributed:
            this.chartType === 'bar' &&
            this.resolvedSeries.length === 1 &&
            Boolean(opts.bar_distributed),
          dataLabels: {
            position: ['top', 'center', 'bottom'].includes(opts.bar_data_labels_position)
              ? opts.bar_data_labels_position
              : 'top',
          },
        },
      };

      if (this.isPieOrDonut) {
        const unit = this.circularTargetSeries?.measure_unit || '';
        const donutLabelsShow = opts.donut_labels_show ?? true;
        const donutTotalShow = opts.donut_total_show ?? true;
        const donutTotalAlways = Boolean(opts.donut_total_always);
        const donutTotalLabel = opts.donut_total_label || 'Total';

        plotOptions.pie = {
          startAngle: clamp(toFiniteOrNull(opts.pie_start_angle) ?? 0, -180, 360),
          endAngle: clamp(toFiniteOrNull(opts.pie_end_angle) ?? 360, -180, 360),
          customScale: clamp(toFiniteOrNull(opts.pie_custom_scale) ?? 1, 0.5, 1.3),
          offsetX: clamp(toFiniteOrNull(opts.pie_offset_x) ?? 0, -50, 50),
          offsetY: clamp(toFiniteOrNull(opts.pie_offset_y) ?? 0, -50, 50),
          expandOnClick: opts.pie_expand_on_click ?? true,
          dataLabels: {
            offset: clamp(toFiniteOrNull(opts.pie_data_labels_offset) ?? 0, -30, 30),
          },
          ...(this.chartType === 'donut'
            ? {
                donut: {
                  size: opts.donut_size || '60%',
                  labels: {
                    show: Boolean(donutLabelsShow),
                    name: {
                      show: true,
                      fontSize: '12px',
                      fontWeight: 600,
                      color: isDark ? 'rgba(255, 255, 255, 0.68)' : '#64748b',
                    },
                    value: {
                      show: true,
                      fontSize: '15px',
                      fontWeight: 700,
                      color: isDark ? '#f8fafc' : '#0f172a',
                      formatter: (v) => this.formatNumber(v, unit),
                    },
                    total: {
                      show: Boolean(donutTotalShow),
                      showAlways: donutTotalAlways,
                      label: donutTotalLabel,
                      fontSize: '14px',
                      fontWeight: 700,
                      color: isDark ? '#f8fafc' : '#0f172a',
                      formatter: (w) => {
                        const totals = w?.globals?.seriesTotals;
                        if (!Array.isArray(totals) || !totals.length) return this.formatNumber(0, unit);
                        const sum = totals.reduce((acc, n) => acc + (parseFloat(n) || 0), 0);
                        return this.formatNumber(sum, unit);
                      },
                    },
                  },
                },
              }
            : {}),
        };
      }

      if (this.isPolarArea) {
        const ringColor = isDark ? 'rgba(255, 255, 255, 0.12)' : 'rgba(15, 23, 42, 0.08)';
        plotOptions.polarArea = {
          rings: { strokeWidth: 1, strokeColor: ringColor },
          spokes: { strokeWidth: 1, connectorColors: ringColor },
        };
      }

      if (this.isRadar) {
        const radarSize = toFiniteOrNull(opts.radar_size);
        const polyStroke = opts.radar_polygon_stroke_color || (isDark ? 'rgba(255, 255, 255, 0.12)' : 'rgba(15, 23, 42, 0.09)');
        const polyConn = opts.radar_connector_color || (isDark ? 'rgba(255, 255, 255, 0.12)' : 'rgba(15, 23, 42, 0.09)');
        const polyFill = Array.isArray(opts.radar_polygon_fill_colors) && opts.radar_polygon_fill_colors.length
          ? opts.radar_polygon_fill_colors
          : [isDark ? 'rgba(255, 255, 255, 0.03)' : 'rgba(15, 23, 42, 0.02)', 'transparent'];

        plotOptions.radar = {
          ...(radarSize !== null && radarSize > 0 ? { size: clamp(radarSize, 40, 260) } : {}),
          polygons: {
            strokeColors: polyStroke,
            connectorColors: polyConn,
            fill: { colors: polyFill },
          },
        };
      }

      return plotOptions;
    },

    buildDataLabelsSection(isDark) {
      const opts = this.chartOpts;
      const hasGlobalOpt = opts.data_labels_enabled !== undefined && opts.data_labels_enabled !== null;
      const globalEnabled = hasGlobalOpt ? Boolean(opts.data_labels_enabled) : this.isPieOrDonut;

      let enabled = globalEnabled;
      let enabledOnSeries;

      if (!this.isCircular) {
        const perSeriesStates = this.resolvedSeries.map((s) => {
          const v = s.series_options.data_labels_enabled;
          return typeof v === 'boolean' ? v : globalEnabled;
        });
        const anyOn = perSeriesStates.some(Boolean);
        const allOn = perSeriesStates.every(Boolean);
        enabled = anyOn;
        if (anyOn && !allOn) {
          enabledOnSeries = perSeriesStates
            .map((on, idx) => (on ? idx : -1))
            .filter((idx) => idx !== -1);
        }
      } else {
        const v = this.circularTargetSeries?.series_options?.data_labels_enabled;
        if (typeof v === 'boolean') enabled = v;
      }

      if (!enabled) {
        return { enabled: false };
      }

      const usePill = Boolean(opts.data_labels_pill);
      const offsetY = clamp(toFiniteOrNull(opts.data_labels_offset_y) ?? 0, -30, 30);
      const barInside =
        this.chartType === 'bar' &&
        ['center', 'bottom'].includes(opts.bar_data_labels_position);

      let styleColors = [isDark ? '#e2e8f0' : '#1e293b'];
      if (this.isCircular || (barInside && !usePill)) {
        styleColors = ['#ffffff'];
      }

      const isPercentStack = this.chartType === 'bar' && Boolean(opts.stacked) && opts.stack_type === '100%';

      return {
        enabled: true,
        ...(enabledOnSeries ? { enabledOnSeries } : {}),
        offsetY,
        style: {
          fontSize: this.isCircular ? '12px' : '11px',
          fontWeight: 600,
          colors: styleColors,
        },
        background: usePill
          ? {
              enabled: true,
              foreColor: isDark ? '#f8fafc' : '#0f172a',
              backgroundColor: isDark ? '#0f172a' : '#ffffff',
              borderRadius: 6,
              padding: 4,
              opacity: 0.94,
              borderWidth: 1,
              borderColor: isDark ? 'rgba(148, 163, 184, 0.35)' : 'rgba(15, 23, 42, 0.16)',
              dropShadow: { enabled: false },
            }
          : { enabled: false },
        dropShadow: this.isCircular && !usePill
          ? { enabled: true, top: 1, left: 1, blur: 2, opacity: 0.45 }
          : { enabled: false },
        formatter: (val, { seriesIndex } = {}) => {
          if (this.isCircular) {
            return `${(parseFloat(val) || 0).toFixed(1)}%`;
          }
          if (isPercentStack) {
            return `${(parseFloat(val) || 0).toFixed(0)}%`;
          }
          const unit = this.resolvedSeries[seriesIndex]?.measure_unit || '';
          return this.formatNumber(val, unit);
        },
      };
    },

    buildGridSection(isDark) {
      const opts = this.chartOpts;
      return {
        show: this.isRadar ? false : (opts.grid_show ?? true),
        borderColor: isDark ? 'rgba(255, 255, 255, 0.08)' : 'rgba(0, 0, 0, 0.06)',
        strokeDashArray: clamp(toFiniteOrNull(opts.grid_stroke_dash_array) ?? 4, 0, 12),
        xaxis: {
          lines: { show: Boolean(opts.grid_xaxis_lines) },
        },
        yaxis: {
          lines: { show: opts.grid_yaxis_lines ?? true },
        },
        padding: this.isRadar
          ? { top: 0, right: 0, bottom: 0, left: 0 }
          : { top: 4, right: 12, bottom: 0, left: 12 },
      };
    },

    buildLegendSection(isDark) {
      const opts = this.chartOpts;
      const position = LEGEND_POSITIONS.has(opts.legend_position)
        ? opts.legend_position
        : (this.isCircular ? 'bottom' : 'top');
      const horizontalAlign = LEGEND_ALIGNS.has(opts.legend_horizontal_align)
        ? opts.legend_horizontal_align
        : 'center';

      return {
        show: opts.legend_show ?? true,
        position,
        horizontalAlign,
        floating: Boolean(opts.legend_floating),
        fontSize: '12px',
        fontWeight: 600,
        labels: {
          colors: isDark ? 'rgba(255, 255, 255, 0.8)' : '#334155',
        },
        markers: { radius: 12, offsetX: -2 },
        itemMargin: { horizontal: 10, vertical: 4 },
      };
    },

    buildTooltipSection(isDark) {
      const opts = this.chartOpts;

      // Config.js throws an Error if both tooltip.shared and tooltip.intersect are true.
      let shared = false;
      let intersect = false;
      if (!this.isCircular) {
        const defaultShared = ['line', 'area', 'mixed'].includes(this.chartType);
        if (typeof opts.tooltip_shared === 'boolean') {
          shared = opts.tooltip_shared;
          intersect = !shared;
        } else if (typeof opts.tooltip_intersect === 'boolean') {
          intersect = opts.tooltip_intersect;
          shared = !intersect;
        } else {
          shared = defaultShared;
          intersect = !defaultShared;
        }
      }

      return {
        theme: isDark ? 'dark' : 'light',
        shared,
        intersect,
        ...(this.isCircular ? { fillSeriesColor: false } : {}),
        style: { fontSize: '12px', fontFamily: "'Inter', sans-serif" },
        y: {
          formatter: (v, { seriesIndex } = {}) => {
            const targetSeries = this.isCircular
              ? this.circularTargetSeries
              : this.resolvedSeries[seriesIndex];
            const unit = targetSeries?.measure_unit || 'Kg';
            return this.formatNumber(v, unit);
          },
        },
      };
    },

    buildXAxisSection(isDark) {
      const opts = this.chartOpts;
      const isPercentStack = this.chartType === 'bar' && Boolean(opts.stacked) && opts.stack_type === '100%';
      const primaryUnit = isPercentStack ? '%' : (this.resolvedSeries[0]?.measure_unit || '');
      const labelColor = isDark ? 'rgba(255, 255, 255, 0.6)' : '#64748b';
      const borderColor = isDark ? 'rgba(255, 255, 255, 0.1)' : 'rgba(0, 0, 0, 0.08)';

      const xaxis = {
        categories: this.categories,
        labels: {
          style: {
            fontSize: '11px',
            fontWeight: 500,
            colors: labelColor,
          },
        },
        axisBorder: { color: borderColor },
        axisTicks: { color: borderColor },
      };

      if (this.isHorizontalBar) {
        const s0Opts = this.resolvedSeries[0]?.series_options || {};
        const min = toFiniteOrNull(s0Opts.yaxis_min);
        const max = toFiniteOrNull(s0Opts.yaxis_max);
        if (isPercentStack) {
          xaxis.min = 0;
          xaxis.max = 100;
        } else {
          if (min !== null) xaxis.min = min;
          if (max !== null && (min === null || max > min)) xaxis.max = max;
        }
        xaxis.labels.formatter = (v) => this.formatNumber(v, primaryUnit);
      }

      return xaxis;
    },

    buildPolarYAxis(isDark) {
      const target = this.circularTargetSeries;
      const sOpts = target?.series_options || {};
      const unit = target?.measure_unit || '';
      const max = toFiniteOrNull(sOpts.yaxis_max);
      return {
        show: true,
        ...(max !== null && max > 0 ? { max } : {}),
        labels: {
          style: {
            fontSize: '11px',
            colors: isDark ? 'rgba(255, 255, 255, 0.6)' : '#64748b',
          },
          formatter: (v) => this.formatNumber(v, unit),
        },
      };
    },

    buildYAxis(isDark) {
      const labelColor = isDark ? 'rgba(255, 255, 255, 0.6)' : '#64748b';
      const titleColor = isDark ? 'rgba(255, 255, 255, 0.72)' : '#475569';

      // Horizontal bar charts place categories on Y-axis and forbid multi-YAxis arrays (Config.js:297).
      if (this.isHorizontalBar) {
        return {
          labels: {
            style: { fontSize: '11px', colors: labelColor },
            formatter: (v) => String(v ?? ''),
          },
          title: { text: '' },
        };
      }

      if (this.isRadar) {
        const s0 = this.resolvedSeries[0];
        const s0Opts = s0?.series_options || {};
        const unit = s0?.measure_unit || '';
        const min = toFiniteOrNull(s0Opts.yaxis_min);
        const max = toFiniteOrNull(s0Opts.yaxis_max);
        const hasPositive = Array.isArray(s0?.data) && s0.data.some((v) => (parseFloat(v) || 0) > 0);
        return {
          ...(min !== null ? { min } : {}),
          ...(max !== null && (min === null || max > min) ? { max } : {}),
          ...(s0Opts.yaxis_logarithmic && hasPositive ? { logarithmic: true } : {}),
          labels: {
            style: { fontSize: '11px', colors: labelColor },
            formatter: (v) => this.formatNumber(v, unit),
          },
        };
      }

      if (this.chartType === 'bar' && Boolean(this.chartOpts.stacked) && this.chartOpts.stack_type === '100%') {
        return {
          min: 0,
          max: 100,
          labels: {
            style: { fontSize: '11px', colors: labelColor },
            formatter: (v) => this.formatNumber(v, '%'),
          },
          title: {
            text: '%',
            style: { fontSize: '12px', fontWeight: 600, color: titleColor },
          },
        };
      }

      const axisSpecs = this.resolvedSeries.map((s) => {
        const sOpts = s.series_options;
        const unit = s.measure_unit || 'Kg';
        const opposite = Boolean(sOpts.yaxis_opposite);
        const min = toFiniteOrNull(sOpts.yaxis_min);
        const rawMax = toFiniteOrNull(sOpts.yaxis_max);
        const max = rawMax !== null && (min === null || rawMax > min) ? rawMax : null;
        const hasPositive = s.data.some((v) => (parseFloat(v) || 0) > 0);
        const logarithmic = Boolean(sOpts.yaxis_logarithmic) && hasPositive;
        const groupKey = `${unit}|${opposite ? 1 : 0}|${min ?? ''}|${max ?? ''}|${logarithmic ? 1 : 0}`;
        return { name: s.name, unit, opposite, min, max, logarithmic, groupKey };
      });

      const uniqueGroups = [];
      const groupLeadName = {};
      for (const spec of axisSpecs) {
        if (!(spec.groupKey in groupLeadName)) {
          groupLeadName[spec.groupKey] = spec.name;
          uniqueGroups.push(spec);
        }
      }

      if (uniqueGroups.length <= 1) {
        const spec = uniqueGroups[0] || { unit: '', opposite: false, min: null, max: null, logarithmic: false };
        return {
          opposite: spec.opposite,
          ...(spec.min !== null ? { min: spec.min } : {}),
          ...(spec.max !== null ? { max: spec.max } : {}),
          ...(spec.logarithmic ? { logarithmic: true } : {}),
          labels: {
            style: { fontSize: '11px', colors: labelColor },
            formatter: (v) => this.formatNumber(v, spec.unit),
          },
          title: {
            text: spec.unit,
            style: { fontSize: '12px', fontWeight: 600, color: titleColor },
          },
        };
      }

      const seenGroups = {};
      return axisSpecs.map((spec) => {
        const isFirst = !(spec.groupKey in seenGroups);
        seenGroups[spec.groupKey] = true;

        return {
          seriesName: groupLeadName[spec.groupKey],
          opposite: spec.opposite,
          ...(spec.min !== null ? { min: spec.min } : {}),
          ...(spec.max !== null ? { max: spec.max } : {}),
          ...(spec.logarithmic ? { logarithmic: true } : {}),
          title: isFirst
            ? {
                text: spec.unit,
                style: { fontSize: '12px', fontWeight: 600, color: titleColor },
              }
            : { text: '' },
          labels: {
            style: { fontSize: '11px', colors: labelColor },
            formatter: (v) => this.formatNumber(v, spec.unit),
          },
          show: isFirst,
        };
      });
    },

    buildAnnotationsSection() {
      if (this.isCircular || this.isRadar) return null;
      const rawList = Array.isArray(this.chartOpts.annotations_yaxis)
        ? this.chartOpts.annotations_yaxis
        : [];
      const valid = rawList.filter((a) => a && toFiniteOrNull(a.y) !== null);
      if (!valid.length) return null;

      const maxSeriesIdx = Math.max(0, this.resolvedSeries.length - 1);
      const mapped = valid.map((a) => {
        const yVal = toFiniteOrNull(a.y);
        const y2Val = toFiniteOrNull(a.y2);
        const borderColor = a.borderColor || '#e11d48';
        const borderWidth = clamp(toFiniteOrNull(a.borderWidth) ?? 2, 1, 6);
        const strokeDashArray = clamp(toFiniteOrNull(a.strokeDashArray) ?? 5, 0, 16);
        const labelText = a.labelText ? String(a.labelText) : '';
        const labelBgColor = a.labelBgColor || borderColor;
        const labelTextColor = a.labelTextColor || '#ffffff';
        const fillColor = a.fillColor || 'rgba(225, 29, 72, 0.12)';
        const opacity = clamp(toFiniteOrNull(a.opacity) ?? 0.2, 0, 1);
        const yAxisIndex = clamp(toFiniteOrNull(a.yAxisIndex) ?? 0, 0, maxSeriesIdx);

        const label = labelText
          ? {
              text: labelText,
              borderColor,
              borderRadius: 4,
              ...(this.isHorizontalBar
                ? {
                    position: 'top',
                    textAnchor: 'middle',
                    orientation: 'horizontal',
                    offsetX: 0,
                    offsetY: 12,
                  }
                : {
                    position: 'right',
                    textAnchor: 'end',
                    offsetX: -6,
                    offsetY: 0,
                  }),
              style: {
                color: labelTextColor,
                background: labelBgColor,
                fontSize: '11px',
                fontWeight: 600,
                padding: { left: 6, right: 6, top: 2, bottom: 2 },
              },
            }
          : { text: '' };

        if (this.isHorizontalBar) {
          return {
            x: yVal,
            ...(y2Val !== null ? { x2: y2Val } : {}),
            borderColor,
            borderWidth,
            strokeDashArray,
            fillColor,
            opacity,
            label,
          };
        }

        return {
          y: yVal,
          ...(y2Val !== null ? { y2: y2Val } : {}),
          yAxisIndex,
          borderColor,
          borderWidth,
          strokeDashArray,
          fillColor,
          opacity,
          label,
        };
      });

      return this.isHorizontalBar ? { xaxis: mapped } : { yaxis: mapped };
    },

    formatNumber(val, unit = '') {
      if (val === null || val === undefined) return '0';
      const num = parseFloat(val);
      if (isNaN(num)) return val;
      const suffix = unit ? ` ${unit}` : '';
      const formatted = num.toLocaleString('fr-FR', {
        minimumFractionDigits: num % 1 !== 0 ? 2 : 0,
        maximumFractionDigits: 2,
      }).replace(/\u202F/g, ' ').replace(',', '.');
      if (unit === '%') return formatted + '%';
      return formatted + suffix;
    },
  },
};
</script>

<style scoped>
.chart-preview-wrap {
  width: 100%;
  min-height: 220px;
}
.chart-empty {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  min-height: 240px;
  padding: 32px 16px;
  border-radius: 16px;
  border: 1px dashed rgba(var(--v-theme-on-surface), 0.12);
  background: rgba(var(--v-theme-on-surface), 0.01);
}
.chart-empty-icon {
  width: 64px;
  height: 64px;
  border-radius: 16px;
  background: rgba(13, 148, 136, 0.08);
  display: flex;
  align-items: center;
  justify-content: center;
}
</style>
