<template>
  <v-dialog
    :model-value="drillDown.open"
    max-width="1120"
    scrollable
    @update:model-value="onDialogToggle"
  >
    <v-card class="rounded-xl border bg-surface" elevation="12">
      <!-- Dialog Header -->
      <div class="kpi-drill-hero pa-4 px-5 text-white d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="kpi-drill-icon">
            <v-icon size="22" color="white">mdi-table-search</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ drillDown.kpiId ? $t(`kpi_title_${drillDown.kpiId}`) : $t('kpi_drill_down_title') }}
            </div>
            <div class="text-caption text-white" style="opacity: 0.86;">
              {{ $t('kpi_drill_down_subtitle') }}
              <span v-if="periodLabel" class="ml-1 font-weight-medium">• {{ periodLabel }}</span>
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-btn
            v-if="drillDown.routeName"
            size="small"
            variant="flat"
            color="white"
            rounded="pill"
            prepend-icon="mdi-open-in-new"
            class="text-none font-weight-bold px-3"
            style="color: #4A148C;"
            @click="$emit('navigate-module')"
          >
            {{ $t('kpi_open_source_module') }}
          </v-btn>
          <v-btn
            icon="mdi-close"
            variant="text"
            color="white"
            size="small"
            :aria-label="$t('close')"
            @click="$emit('close')"
          />
        </div>
      </div>

      <v-card-text class="pa-4 pa-sm-5">
        <!-- Stream Toggle for operational_trading_spread -->
        <div
          v-if="drillDown.kpiId === 'operational_trading_spread'"
          class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4"
        >
          <span class="text-caption font-weight-bold text-medium-emphasis">
            {{ $t('kpi_drill_stream_filter') }}
          </span>
          <SegmentedPillToggle
            :model-value="drillDown.stream || 'all'"
            :items="streamOptions"
            color="#7B1FA2"
            size="small"
            @update:model-value="(val) => $emit('change-stream', val)"
          />
        </div>

        <!-- Error State -->
        <v-alert
          v-if="drillDown.error"
          variant="tonal"
          color="error"
          rounded="lg"
          icon="mdi-alert-circle-outline"
          class="mb-4"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <span class="text-body-2">{{ translateError(drillDown.error) }}</span>
            <v-btn
              size="small"
              variant="flat"
              color="error"
              rounded="pill"
              prepend-icon="mdi-refresh"
              @click="$emit('retry')"
            >
              {{ $t('retry') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- Loading Skeleton (Per-Column Table Mirroring Zero-CLS Drill-Down Table) -->
        <v-table v-else-if="drillDown.loading" density="comfortable" class="rounded-xl border kpi-drill-table" role="status" aria-busy="true">
          <thead>
            <tr v-if="effectiveColumns.length > 0">
              <th
                v-for="col in effectiveColumns"
                :key="'drill-skel-h-' + col.key"
                :class="isNumericCol(col) ? 'text-right' : 'text-left'"
              >
                {{ translateColLabel(col) }}
              </th>
            </tr>
            <tr v-else>
              <th v-for="c in 6" :key="'drill-skel-fh-' + c" :class="c >= 5 ? 'text-right' : 'text-left'">
                <v-skeleton-loader
                  type="text"
                  :width="c === 1 ? 56 : c === 4 ? 72 : 88"
                  height="12"
                  :class="['app-skel-cell', c >= 5 ? 'ml-auto' : '']"
                />
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in 6" :key="'drill-skel-r-' + r" class="app-skeleton-table-row">
              <template v-if="effectiveColumns.length > 0">
                <td
                  v-for="col in effectiveColumns"
                  :key="'drill-skel-c-' + r + '-' + col.key"
                  :class="isNumericCol(col) ? 'text-right' : 'text-left'"
                >
                  <v-skeleton-loader
                    v-if="col.type === 'status'"
                    type="chip"
                    width="78"
                    height="20"
                    class="app-skel-cell rounded-pill"
                  />
                  <v-skeleton-loader
                    v-else
                    type="text"
                    :width="isNumericCol(col) ? 84 : col.type === 'date' ? 88 : (r % 2 === 0 ? 116 : 138)"
                    height="12"
                    :class="['app-skel-cell', isNumericCol(col) ? 'ml-auto' : '']"
                  />
                </td>
              </template>
              <template v-else>
                <td><v-skeleton-loader type="text" width="52" height="12" class="app-skel-cell" /></td>
                <td><v-skeleton-loader type="text" width="90" height="12" class="app-skel-cell" /></td>
                <td><v-skeleton-loader type="text" :width="r % 2 === 0 ? 132 : 156" height="12" class="app-skel-cell" /></td>
                <td><v-skeleton-loader type="chip" width="76" height="20" class="app-skel-cell rounded-pill" /></td>
                <td class="text-right"><v-skeleton-loader type="text" width="82" height="12" class="app-skel-cell ml-auto" /></td>
                <td class="text-right"><v-skeleton-loader type="text" width="96" height="12" class="app-skel-cell ml-auto" /></td>
              </template>
            </tr>
          </tbody>
        </v-table>

        <!-- Empty State -->
        <div
          v-else-if="!drillDown.rows || drillDown.rows.length === 0"
          class="text-center py-10 px-4 rounded-xl border"
        >
          <v-icon size="42" color="#7B1FA2" class="mb-2">mdi-database-search-outline</v-icon>
          <div class="text-subtitle-1 font-weight-bold text-high-emphasis mb-1">
            {{ $t('kpi_drill_empty_title') }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('kpi_drill_empty_desc') }}
          </div>
        </div>

        <!-- Paginated Server Drill-Down Table -->
        <template v-else>
          <v-table density="comfortable" class="rounded-xl border kpi-drill-table">
            <thead>
              <tr>
                <th
                  v-for="col in effectiveColumns"
                  :key="col.key"
                  :class="isNumericCol(col) ? 'text-right' : 'text-left'"
                >
                  {{ translateColLabel(col) }}
                </th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(row, rIdx) in drillDown.rows" :key="row.id ?? `row-${rIdx}`">
                <td
                  v-for="col in effectiveColumns"
                  :key="`${rIdx}-${col.key}`"
                  :class="isNumericCol(col) ? 'text-right fnm-currency-num' : 'text-left'"
                >
                  <v-chip
                    v-if="col.type === 'status'"
                    size="x-small"
                    variant="tonal"
                    :color="getStatusColor(row[col.key])"
                    class="font-weight-bold"
                  >
                    {{ formatCell(row[col.key], col) }}
                  </v-chip>
                  <span v-else>{{ formatCell(row[col.key], col) }}</span>
                </td>
              </tr>
            </tbody>
          </v-table>
        </template>
      </v-card-text>

      <!-- Pagination Footer -->
      <v-divider />
      <v-card-actions class="pa-4 d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="text-caption text-medium-emphasis fnm-currency-num">
          {{ $t('kpi_drill_pagination_summary', {
            total: drillDown.meta?.total ?? 0,
            page: drillDown.meta?.current_page ?? 1,
            pages: drillDown.meta?.last_page ?? 1
          }) }}
        </div>

        <div class="d-flex align-center ga-2 flex-wrap">
          <v-pagination
            v-if="(drillDown.meta?.last_page || 1) > 1"
            :model-value="drillDown.meta?.current_page || 1"
            :length="drillDown.meta?.last_page || 1"
            :total-visible="5"
            density="compact"
            rounded="circle"
            color="#7B1FA2"
            :disabled="drillDown.loading"
            @update:model-value="(p) => $emit('page-change', p)"
          />
          <v-btn
            variant="tonal"
            color="#7B1FA2"
            rounded="pill"
            size="small"
            class="text-none font-weight-bold px-4"
            @click="$emit('close')"
          >
            {{ $t('close') }}
          </v-btn>
        </div>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import SegmentedPillToggle from '@/components/common/SegmentedPillToggle.vue';

export default {
  name: 'KpiDrillDownDialog',
  components: {
    SegmentedPillToggle,
  },
  props: {
    drillDown: {
      type: Object,
      required: true,
    },
    locale: {
      type: String,
      default: 'en',
    },
    periodLabel: {
      type: String,
      default: '',
    },
  },
  emits: ['close', 'page-change', 'change-stream', 'retry', 'navigate-module'],
  computed: {
    intlLocale() {
      const code = String(this.locale || this.$i18n?.locale || 'en').slice(0, 2);
      if (code === 'fr') return 'fr-FR';
      if (code === 'es') return 'es-ES';
      return 'en-US';
    },
    streamOptions() {
      return [
        { value: 'all', label: this.$t('kpi_stream_all') },
        { value: 'charges', label: this.$t('kpi_stream_charges') },
        { value: 'shippings', label: this.$t('kpi_stream_shippings') },
        { value: 'workforce', label: this.$t('kpi_stream_workforce') },
      ];
    },
    effectiveColumns() {
      if (Array.isArray(this.drillDown.columns) && this.drillDown.columns.length > 0) {
        return this.drillDown.columns;
      }
      const firstRow = this.drillDown.rows?.[0];
      if (!firstRow || typeof firstRow !== 'object') return [];
      return Object.keys(firstRow).map((key) => ({
        key,
        label_key: `kpi_col_${key}`,
        type: 'text',
      }));
    },
  },
  methods: {
    onDialogToggle(val) {
      if (!val) {
        this.$emit('close');
      }
    },

    isNumericCol(col) {
      return col?.type === 'currency' || col?.type === 'number';
    },

    translateColLabel(col) {
      const key = col?.label_key || `kpi_col_${col?.key}`;
      return this.$te && this.$te(key) ? this.$t(key) : String(col?.key || '');
    },

    translateError(err) {
      if (this.$te && this.$te(err)) return this.$t(err);
      return String(err || this.$t('kpi_error_generic'));
    },

    getStatusColor(val) {
      const s = String(val || '').toLowerCase();
      if (['validated', 'finalized', 'paid', 'settled', 'invoiced', 'ok', 'surplus', 'stock_in', 'in_stock', 'shippings'].includes(s)) {
        return 'success';
      }
      if (['draft', 'pending', 'unpaid', 'shortage', 'low_stock', 'stock_out', 'partial', 'charges', 'workforce'].includes(s)) {
        return 'warning';
      }
      if (['cancelled', 'overdue', 'out_of_stock', 'reversed'].includes(s)) {
        return 'error';
      }
      return '#7B1FA2';
    },

    formatCell(val, col) {
      if (val === null || val === undefined || val === '') return '—';
      if (col?.type === 'currency') {
        const num = Number(val);
        if (!Number.isFinite(num)) return '—';
        return `${new Intl.NumberFormat(this.intlLocale, {
          minimumFractionDigits: 2,
          maximumFractionDigits: 2,
        }).format(num)} ${this.$t('kpi_currency_mad')}`;
      }
      if (col?.type === 'number') {
        const num = Number(val);
        if (!Number.isFinite(num)) return '—';
        return new Intl.NumberFormat(this.intlLocale, {
          minimumFractionDigits: 0,
          maximumFractionDigits: 2,
        }).format(num);
      }
      if (col?.type === 'date') {
        const str = String(val);
        const isoMatch = str.match(/^(\d{4}-\d{2}-\d{2})/);
        if (isoMatch) {
          const d = new Date(`${isoMatch[1]}T00:00:00`);
          if (!Number.isNaN(d.getTime())) {
            return new Intl.DateTimeFormat(this.intlLocale, {
              year: 'numeric',
              month: 'short',
              day: '2-digit',
            }).format(d);
          }
        }
        return str;
      }
      if (col?.type === 'status') {
        const key = `kpi_cell_status_${String(val).toLowerCase()}`;
        return this.$te && this.$te(key) ? this.$t(key) : String(val);
      }
      return String(val);
    },
  },
};
</script>

<style scoped>
.kpi-drill-hero {
  background: linear-gradient(135deg, #4A148C 0%, #7B1FA2 45%, #AB47BC 100%);
}

.kpi-drill-icon {
  width: 40px;
  height: 40px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(255, 255, 255, 0.25);
}

.kpi-drill-table {
  overflow-x: auto;
}
</style>
