<template>
  <v-card
    class="luxury-chart-card rounded-xl border h-100 d-flex flex-column"
    :class="{ 'chart-card--reordering': reorderMode }"
    elevation="0"
  >
    <v-card-text class="pa-5 pa-sm-6 d-flex flex-column flex-grow-1">
      <!-- Rich Card Header -->
      <div class="d-flex align-start justify-space-between flex-wrap ga-3">
        <div class="d-flex align-start ga-3 min-w-0 flex-grow-1">
          <v-icon
            v-if="reorderMode"
            size="20"
            color="#00838F"
            class="chart-drag-handle cursor-grab mt-2 flex-shrink-0"
          >
            mdi-drag-vertical
          </v-icon>

          <div
            class="chart-type-avatar flex-shrink-0"
            :style="{ backgroundColor: getChartTypeBg(chart.chart_type) }"
          >
            <v-icon size="22" :color="getChartTypeColor(chart.chart_type)">
              {{ getChartTypeIcon(chart.chart_type) }}
            </v-icon>
          </div>

          <div class="min-w-0 flex-grow-1">
            <div class="d-flex align-center ga-2 flex-wrap">
              <h3 class="text-subtitle-1 font-weight-bold text-high-emphasis text-truncate" :title="chart.title">
                {{ chart.title }}
              </h3>
            </div>
            <div class="d-flex align-center flex-wrap ga-2 mt-1 text-caption text-medium-emphasis">
              <span class="font-weight-medium" :style="{ color: getChartTypeColor(chart.chart_type) }">
                {{ getChartTypeName(chart.chart_type, $t) }}
              </span>
              <span>•</span>
              <span class="d-inline-flex align-center ga-1">
                <v-icon size="13" color="#00838F">mdi-calendar-range</v-icon>
                {{ dateHorizonSubtitle }}
              </span>
            </div>
          </div>
        </div>

        <!-- Card Actions (Top-right: never collides with bottom-right AI FAB) -->
        <div class="d-flex align-center ga-1 flex-shrink-0 chart-card-actions">
          <template v-if="reorderMode">
            <v-btn
              icon
              size="small"
              variant="tonal"
              color="#00838F"
              rounded="lg"
              :disabled="isFirst"
              @click="$emit('move', { id: chart.id, direction: -1 })"
            >
              <v-icon size="16">mdi-arrow-up</v-icon>
              <v-tooltip activator="parent" location="top">{{ $t('move_up') }}</v-tooltip>
            </v-btn>
            <v-btn
              icon
              size="small"
              variant="tonal"
              color="#00838F"
              rounded="lg"
              :disabled="isLast"
              @click="$emit('move', { id: chart.id, direction: 1 })"
            >
              <v-icon size="16">mdi-arrow-down</v-icon>
              <v-tooltip activator="parent" location="top">{{ $t('move_down') }}</v-tooltip>
            </v-btn>
          </template>
          <template v-else>
            <v-btn
              icon
              size="small"
              variant="tonal"
              color="#00838F"
              rounded="lg"
              :loading="refreshing"
              @click="$emit('refresh', chart.id)"
            >
              <v-icon size="16">mdi-refresh</v-icon>
              <v-tooltip activator="parent" location="top">{{ $t('refresh') }}</v-tooltip>
            </v-btn>

            <v-btn
              icon
              size="small"
              variant="tonal"
              color="#00838F"
              rounded="lg"
              @click="fullscreenOpen = true"
            >
              <v-icon size="16">mdi-fullscreen</v-icon>
              <v-tooltip activator="parent" location="top">{{ $t('fullscreen_view') }}</v-tooltip>
            </v-btn>

            <v-btn
              v-if="canManage"
              icon
              size="small"
              variant="tonal"
              color="#00838F"
              rounded="lg"
              @click="$emit('edit', chart)"
            >
              <v-icon size="16">mdi-pencil-outline</v-icon>
              <v-tooltip activator="parent" location="top">{{ $t('edit_chart') }}</v-tooltip>
            </v-btn>
          </template>
        </div>
      </div>

      <!-- Design Badges & Horizon Strip -->
      <div class="d-flex align-center flex-wrap ga-2 mt-3">
        <v-chip
          size="x-small"
          :variant="chart.date_range_type === 'dynamic' ? 'tonal' : 'outlined'"
          :color="chart.date_range_type === 'dynamic' ? '#00838F' : undefined"
          class="font-weight-medium"
        >
          {{ getDateRangeLabel(chart.date_range_type, $t) }}
        </v-chip>

        <v-chip
          v-for="(badge, bIdx) in designBadges"
          :key="`badge-${chart.id}-${bIdx}`"
          size="x-small"
          variant="tonal"
          :color="badge.color"
          class="font-weight-medium"
        >
          <v-icon start size="11">{{ badge.icon }}</v-icon>
          {{ badge.label }}
        </v-chip>

        <v-chip
          v-if="reorderMode"
          size="x-small"
          variant="outlined"
          color="#00838F"
          class="font-weight-bold fnm-currency-num"
        >
          {{ chart.grid_cols || 6 }}/12
        </v-chip>
      </div>

      <v-divider class="my-4" />

      <!-- Non-blocking subtle refresh indicator when updating existing chart -->
      <v-progress-linear
        v-if="refreshing && chartData"
        indeterminate
        color="#00838F"
        height="2"
        rounded
        class="mb-2"
      />

      <!-- Chart Body: Theme-Adaptive Skeleton or Live ChartPreview (Zero CLS) -->
      <div class="chart-body-wrap flex-grow-1">
        <div
          v-if="!chartData"
          class="d-flex flex-column justify-space-between"
          :style="{ height: chartHeight + 'px' }"
          role="status"
        >
          <!-- Circular Skeleton (Pie / Donut / Polar Area) -->
          <template v-if="isCircularChart">
            <div class="d-flex flex-column align-center justify-center flex-grow-1 ga-4">
              <div class="chart-skel-circle-wrap" :style="{ width: circleSkelSize + 'px', height: circleSkelSize + 'px' }">
                <v-skeleton-loader
                  type="image"
                  :width="circleSkelSize"
                  :height="circleSkelSize"
                  class="rounded-circle app-skel-transparent"
                />
                <div
                  v-if="chart.chart_type === 'donut'"
                  class="chart-skel-donut-hole bg-surface"
                ></div>
              </div>
              <div class="d-flex align-center justify-center flex-wrap ga-2">
                <v-skeleton-loader
                  v-for="l in 4"
                  :key="'c-leg-' + chart.id + '-' + l"
                  type="chip"
                  width="74"
                  height="20"
                  class="app-skel-cell rounded-pill"
                />
              </div>
            </div>
          </template>

          <!-- Cartesian Skeleton (Bar / Line / Area / Mixed / Radar / Scatter) -->
          <template v-else>
            <div class="d-flex align-center justify-center ga-3 mb-2">
              <v-skeleton-loader
                v-for="l in 3"
                :key="'k-leg-' + chart.id + '-' + l"
                type="chip"
                width="84"
                height="20"
                class="app-skel-cell rounded-pill"
              />
            </div>

            <v-skeleton-loader
              type="image"
              :height="chartHeight - 66"
              class="rounded-xl app-skel-transparent w-100"
            />

            <div class="d-flex justify-space-between ga-2 pt-2">
              <v-skeleton-loader
                v-for="t in 6"
                :key="'k-tick-' + chart.id + '-' + t"
                type="text"
                width="44"
                height="12"
                class="app-skel-cell"
              />
            </div>
          </template>
        </div>

        <ChartPreview
          v-else
          :chart-config="chart"
          :categories="chartData.categories || []"
          :series="chartData.series || []"
          :height="chartHeight"
        />
      </div>
    </v-card-text>

    <!-- Fullscreen Expand Modal -->
    <v-dialog
      v-model="fullscreenOpen"
      max-width="1180"
      scrollable
      transition="fade-transition"
      @after-enter="onFullscreenEntered"
    >
      <v-card class="rounded-xl border bg-surface" elevation="12">
        <!-- Modal Header -->
        <div class="pa-5 border-b d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
            <div
              class="chart-type-avatar flex-shrink-0"
              :style="{ backgroundColor: getChartTypeBg(chart.chart_type) }"
            >
              <v-icon size="22" :color="getChartTypeColor(chart.chart_type)">
                {{ getChartTypeIcon(chart.chart_type) }}
              </v-icon>
            </div>
            <div class="min-w-0 flex-grow-1">
              <div class="text-h6 font-weight-bold text-high-emphasis text-truncate">
                {{ chart.title }}
              </div>
              <div class="d-flex align-center flex-wrap ga-2 mt-1 text-caption text-medium-emphasis">
                <span class="font-weight-medium" :style="{ color: getChartTypeColor(chart.chart_type) }">
                  {{ getChartTypeName(chart.chart_type, $t) }}
                </span>
                <span>•</span>
                <span>{{ dateHorizonSubtitle }}</span>
                <v-chip
                  v-for="(badge, bIdx) in designBadges"
                  :key="`modal-badge-${bIdx}`"
                  size="x-small"
                  variant="tonal"
                  :color="badge.color"
                  class="font-weight-medium"
                >
                  <v-icon start size="11">{{ badge.icon }}</v-icon>
                  {{ badge.label }}
                </v-chip>
              </div>
            </div>
          </div>

          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-btn
              variant="tonal"
              color="#00838F"
              size="small"
              rounded="pill"
              prepend-icon="mdi-refresh"
              :loading="refreshing"
              @click="$emit('refresh', chart.id)"
            >
              {{ $t('refresh') }}
            </v-btn>
            <v-btn
              v-if="canManage"
              variant="flat"
              color="#00838F"
              size="small"
              rounded="pill"
              prepend-icon="mdi-pencil-outline"
              class="text-white font-weight-bold"
              @click="editFromFullscreen"
            >
              {{ $t('edit_chart') }}
            </v-btn>
            <v-btn
              icon="mdi-close"
              variant="text"
              size="small"
              @click="fullscreenOpen = false"
            />
          </div>
        </div>

        <v-card-text class="pa-5 pa-sm-6">
          <v-progress-linear
            v-if="refreshing"
            indeterminate
            color="#00838F"
            height="3"
            rounded
            class="mb-4"
          />

          <div v-if="!fullscreenReady || !chartData">
            <v-skeleton-loader type="image" height="520" class="rounded-xl app-skel-transparent w-100" />
          </div>
          <ChartPreview
            v-else
            :chart-config="chart"
            :categories="chartData.categories || []"
            :series="chartData.series || []"
            :height="520"
          />

          <!-- Detailed Series Legend & Configuration Specs Table -->
          <div class="mt-6">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#00838F">mdi-layers-triple-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ $t('series_configuration') }} ({{ (chart.series || []).length }})
                </span>
              </div>
              <v-chip size="x-small" variant="outlined" color="#00838F" class="font-weight-bold fnm-currency-num">
                {{ $t('grid_columns') }}: {{ chart.grid_cols || 6 }}/12
              </v-chip>
            </div>

            <v-table density="comfortable" class="rounded-xl border bg-surface fullscreen-specs-table">
              <thead>
                <tr>
                  <th class="text-left">{{ $t('series') }}</th>
                  <th class="text-left">{{ $t('data_source') }}</th>
                  <th class="text-left">{{ $t('aggregate_function') }}</th>
                  <th class="text-left">{{ $t('filters') }}</th>
                  <th class="text-left">{{ $t('stroke_and_fill') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(s, sIdx) in (chart.series || [])" :key="`spec-${chart.id}-${sIdx}`">
                  <td>
                    <div class="d-flex align-center ga-2 py-2">
                      <span
                        class="spec-series-dot flex-shrink-0"
                        :style="{ backgroundColor: s.color || getChartTypeColor(chart.chart_type) }"
                      ></span>
                      <div class="min-w-0">
                        <div class="font-weight-bold text-body-2 text-high-emphasis">
                          {{ s.name || `S${sIdx}` }}
                        </div>
                        <div class="d-flex align-center ga-1 mt-1 flex-wrap">
                          <v-chip size="x-small" variant="tonal" color="#00838F" class="text-uppercase font-weight-medium">
                            {{ s.series_type || chart.chart_type }}
                          </v-chip>
                          <v-chip v-if="s.is_visible === false" size="x-small" variant="outlined" color="warning">
                            {{ $t('hidden') }}
                          </v-chip>
                        </div>
                      </div>
                    </div>
                  </td>

                  <td>
                    <template v-if="s.is_formula">
                      <v-chip size="x-small" variant="tonal" color="purple" class="font-weight-bold mb-1">
                        <v-icon start size="12">mdi-function-variant</v-icon>
                        {{ $t('formula') }}
                      </v-chip>
                      <div class="text-caption font-weight-medium fnm-currency-num text-high-emphasis">
                        {{ s.formula_expression || '-' }}
                      </div>
                    </template>
                    <template v-else>
                      <span class="text-body-2 font-weight-medium text-high-emphasis">
                        {{ formatDataSource(s.data_source) }}
                      </span>
                    </template>
                  </td>

                  <td>
                    <div class="text-body-2 font-weight-medium text-high-emphasis">
                      <span v-if="!s.is_formula">
                        {{ (s.aggregate_function || 'sum').toUpperCase() }}({{ s.aggregate_field || 'total_weight' }})
                      </span>
                      <span v-else>—</span>
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ formatGroupBy(s.group_by) }} • {{ s.measure_unit || 'Kg' }}
                    </div>
                  </td>

                  <td>
                    <div v-if="formatSeriesFilters(s.filters).length" class="d-flex align-center flex-wrap ga-1 py-1">
                      <v-chip
                        v-for="(flt, fIdx) in formatSeriesFilters(s.filters)"
                        :key="`flt-${sIdx}-${fIdx}`"
                        size="x-small"
                        variant="tonal"
                        color="#00838F"
                        class="font-weight-medium"
                      >
                        {{ flt }}
                      </v-chip>
                    </div>
                    <span v-else class="text-caption text-medium-emphasis">{{ $t('no_filters') }}</span>
                  </td>

                  <td>
                    <div v-if="formatSeriesVisualOptions(s).length" class="d-flex align-center flex-wrap ga-1 py-1">
                      <v-chip
                        v-for="(opt, oIdx) in formatSeriesVisualOptions(s)"
                        :key="`opt-${sIdx}-${oIdx}`"
                        size="x-small"
                        variant="outlined"
                        :color="opt.color"
                        class="font-weight-medium"
                      >
                        {{ opt.label }}
                      </v-chip>
                    </div>
                    <span v-else class="text-caption text-medium-emphasis">—</span>
                  </td>
                </tr>
              </tbody>
            </v-table>
          </div>
        </v-card-text>

        <v-card-actions class="pa-4 border-t">
          <v-spacer />
          <v-btn variant="tonal" color="grey" rounded="pill" @click="fullscreenOpen = false">
            {{ $t('close') }}
          </v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-card>
</template>

<script>
import ChartPreview from '@/components/parameters/ChartManagement/ChartPreview.vue';
import { useAuth } from '@/stores/Auth';
import { useMain } from '@/stores/Main';
import {
  getChartTypeIcon,
  getChartTypeColor,
  getChartTypeBg,
  getChartTypeName,
  getDateRangeLabel,
  getChartDesignBadges,
} from '@/utils/chartMetadata';

const CIRCULAR_TYPES = new Set(['pie', 'donut', 'polarArea']);

export default {
  name: 'MainDashboardChartCard',
  components: { ChartPreview },
  props: {
    chart: {
      type: Object,
      required: true,
    },
    chartData: {
      type: Object,
      default: null,
    },
    refreshing: {
      type: Boolean,
      default: false,
    },
    canManage: {
      type: Boolean,
      default: false,
    },
    reorderMode: {
      type: Boolean,
      default: false,
    },
    isFirst: {
      type: Boolean,
      default: false,
    },
    isLast: {
      type: Boolean,
      default: false,
    },
    dateRange: {
      type: Object,
      default: () => ({ start: null, end: null }),
    },
  },
  emits: ['refresh', 'edit', 'move'],
  data() {
    return {
      fullscreenOpen: false,
      fullscreenReady: false,
      _fullscreenTimer: null,
    };
  },
  watch: {
    fullscreenOpen(val) {
      if (this._fullscreenTimer) {
        clearTimeout(this._fullscreenTimer);
        this._fullscreenTimer = null;
      }
      this.fullscreenReady = false;
      if (val) {
        this._fullscreenTimer = setTimeout(() => {
          this._fullscreenTimer = null;
          if (this.fullscreenOpen) {
            this.fullscreenReady = true;
          }
        }, 200);
      }
    },
  },
  beforeUnmount() {
    if (this._fullscreenTimer) {
      clearTimeout(this._fullscreenTimer);
      this._fullscreenTimer = null;
    }
  },
  computed: {
    auth() {
      return useAuth();
    },
    main() {
      return useMain();
    },
    lang() {
      return this.main.lang?.code || 'en';
    },
    isCircularChart() {
      return CIRCULAR_TYPES.has(this.chart?.chart_type);
    },
    chartHeight() {
      const cols = Number(this.chart?.grid_cols || 6);
      return cols >= 12 ? 380 : 340;
    },
    circleSkelSize() {
      return this.chartHeight >= 380 ? 210 : 184;
    },
    designBadges() {
      return getChartDesignBadges(this.chart, this.$t) || [];
    },
    dateHorizonSubtitle() {
      const c = this.chart;
      if (!c) return '';
      if (c.date_range_type === 'all') return this.$t('all_dates');
      if (c.date_range_type === 'fixed_year') return `${this.$t('fixed_year')} • ${c.fixed_year}`;
      if (c.date_range_type === 'fixed_month') {
        return `${this.$t('fixed_month')} • ${String(c.fixed_month).padStart(2, '0')}/${c.fixed_year}`;
      }
      const start = this.formatDateApi(this.dateRange?.start);
      const end = this.formatDateApi(this.dateRange?.end);
      return start && end ? `${start} → ${end}` : this.$t('dynamic_range');
    },
  },
  methods: {
    getChartTypeIcon,
    getChartTypeColor,
    getChartTypeBg,
    getChartTypeName,
    getDateRangeLabel,

    formatDateApi(d) {
      if (!d) return '';
      const dt = d instanceof Date ? d : new Date(d);
      if (Number.isNaN(dt.getTime())) return '';
      const y = dt.getFullYear();
      const m = String(dt.getMonth() + 1).padStart(2, '0');
      const day = String(dt.getDate()).padStart(2, '0');
      return `${y}-${m}-${day}`;
    },

    onFullscreenEntered() {
      if (this._fullscreenTimer) {
        clearTimeout(this._fullscreenTimer);
        this._fullscreenTimer = null;
      }
      if (this.fullscreenOpen) {
        this.fullscreenReady = true;
      }
    },

    editFromFullscreen() {
      this.fullscreenOpen = false;
      this.$emit('edit', this.chart);
    },

    formatDataSource(source) {
      const map = {
        charges: this.$t('source_charges'),
        productions: this.$t('source_productions'),
        shippings: this.$t('source_shippings'),
        warehouses: this.$t('source_warehouses'),
        fortnight_activities: this.$t('source_fortnight'),
        static_charges: this.$t('source_static_charges'),
      };
      return map[source] || source || '-';
    },

    formatGroupBy(groupBy) {
      if (groupBy === 'day') return this.$t('day');
      if (groupBy === 'year') return this.$t('year');
      return this.$t('month');
    },

    resolveEntityName(list, id) {
      const found = (list || []).find((item) => Number(item.id) === Number(id));
      if (!found) return `#${id}`;
      return found[`name_${this.lang}`] || found.name_fr || found.name_en || found.name || `#${id}`;
    },

    formatSeriesFilters(filters) {
      if (!filters || typeof filters !== 'object' || Array.isArray(filters)) return [];
      const chips = [];

      if (filters.category_id) {
        const catLists = [
          ...(this.auth.charge_category?.list || []),
          ...(this.auth.production_category?.list || []),
          ...(this.auth.sell_category?.list || []),
        ];
        chips.push(`${this.$t('category')}: ${this.resolveEntityName(catLists, filters.category_id)}`);
      }
      if (filters.fish_process_type_id) {
        chips.push(`${this.$t('process_types')}: ${this.resolveEntityName(this.auth.fish_process_type?.list, filters.fish_process_type_id)}`);
      }
      if (filters.supplier_id) {
        chips.push(`${this.$t('supplier')}: ${this.resolveEntityName(this.auth.supplier?.list, filters.supplier_id)}`);
      }
      if (filters.client_id) {
        chips.push(`${this.$t('client')}: ${this.resolveEntityName(this.auth.client?.list, filters.client_id)}`);
      }
      if (filters.fishery_id) {
        chips.push(`${this.$t('fishery')}: ${this.resolveEntityName(this.auth.fishery?.list, filters.fishery_id)}`);
      }
      if (filters.origin_id) {
        chips.push(`${this.$t('origin')}: ${this.resolveEntityName(this.auth.origin?.list, filters.origin_id)}`);
      }
      if (filters.ship_id) {
        chips.push(`${this.$t('ship')}: ${this.resolveEntityName(this.auth.ship?.list, filters.ship_id)}`);
      }
      if (filters.stockable_id) {
        chips.push(`${this.$t('product')}: ${this.resolveEntityName(this.auth.fish_type?.list, filters.stockable_id)}`);
      }
      if (filters.warehouse_id) {
        chips.push(`${this.$t('warehouse_name')}: ${this.resolveEntityName(this.auth.warehouse?.list, filters.warehouse_id)}`);
      }
      if (filters.warehouse_category_id) {
        chips.push(`${this.$t('warehouse_category')}: #${filters.warehouse_category_id}`);
      }
      if (filters.production_type) {
        chips.push(`${this.$t('production_type')}: ${filters.production_type}`);
      }
      if (filters.direction) {
        chips.push(`${this.$t('direction')}: ${filters.direction}`);
      }
      if (filters.section_id) {
        chips.push(`${this.$t('section')}: #${filters.section_id}`);
      }
      if (filters.corporal_id) {
        chips.push(`${this.$t('corporal')}: #${filters.corporal_id}`);
      }

      return chips;
    },

    formatSeriesVisualOptions(series) {
      const opts = series?.series_options && typeof series.series_options === 'object' && !Array.isArray(series.series_options)
        ? series.series_options
        : {};
      const badges = [];

      if (opts.stroke_style && opts.stroke_style !== 'solid') {
        const strokeMap = {
          dashed: this.$t('stroke_dashed'),
          dotted: this.$t('stroke_dotted'),
          dashdot: this.$t('stroke_dashdot'),
        };
        badges.push({ label: strokeMap[opts.stroke_style] || opts.stroke_style, color: '#0284c7' });
      }
      if (opts.stroke_width !== null && opts.stroke_width !== undefined) {
        badges.push({ label: `${this.$t('stroke_width')}: ${opts.stroke_width}px`, color: '#00838F' });
      }
      if (opts.stroke_curve && opts.stroke_curve !== 'smooth') {
        badges.push({ label: opts.stroke_curve, color: '#0d9488' });
      }
      if (opts.fill_type && opts.fill_type !== 'solid') {
        const fillMap = {
          gradient: this.$t('fill_gradient'),
          pattern: this.$t('fill_pattern'),
        };
        const patSuffix = opts.fill_type === 'pattern' && opts.pattern_style ? ` (${opts.pattern_style})` : '';
        badges.push({ label: `${fillMap[opts.fill_type] || opts.fill_type}${patSuffix}`, color: '#7c3aed' });
      }
      if (opts.yaxis_opposite) {
        badges.push({ label: this.$t('yaxis_right_short'), color: '#d97706' });
      }
      if (opts.drop_shadow_enabled) {
        badges.push({ label: this.$t('series_drop_shadow'), color: '#d97706' });
      }
      if (opts.data_labels_enabled === true) {
        badges.push({ label: this.$t('series_data_labels'), color: '#059669' });
      }

      return badges;
    },
  },
};
</script>

<style scoped>
.luxury-chart-card {
  border-radius: 18px !important;
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(var(--v-theme-on-surface), 0.09);
  box-shadow: 0 4px 20px rgba(0, 0, 0, 0.04);
  transition: transform 0.22s ease, box-shadow 0.22s ease, border-color 0.22s ease;
}

.luxury-chart-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 10px 28px rgba(0, 131, 143, 0.09);
}

.v-theme--dark .luxury-chart-card {
  background: rgba(var(--v-theme-surface), 1);
  border-color: rgba(255, 255, 255, 0.09);
  box-shadow: 0 6px 24px rgba(0, 0, 0, 0.32);
}

.chart-card--reordering {
  border-style: dashed !important;
  border-color: rgba(0, 131, 143, 0.45) !important;
}

.chart-type-avatar {
  width: 40px;
  height: 40px;
  border-radius: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
}

.chart-body-wrap {
  min-width: 0;
  width: 100%;
}

.chart-skel-circle-wrap {
  position: relative;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: 50%;
  overflow: hidden;
}

.chart-skel-donut-hole {
  position: absolute;
  width: 56%;
  height: 56%;
  border-radius: 50%;
  pointer-events: none;
}

.spec-series-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  display: inline-block;
}

.fullscreen-specs-table th {
  font-size: 11px !important;
  text-transform: uppercase;
  letter-spacing: 0.4px;
  font-weight: 700 !important;
}

.cursor-grab {
  cursor: grab;
}

.cursor-grab:active {
  cursor: grabbing;
}

.min-w-0 {
  min-width: 0;
}
</style>
