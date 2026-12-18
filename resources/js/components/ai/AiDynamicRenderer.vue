<template>
  <div
    class="ai-dynamic-renderer"
    :class="{
      'ai-dynamic-renderer--compact': compact,
      'ai-dynamic-renderer--dark': isDark,
    }"
  >
    <!-- Skeleton Loader State (Zero CLS) -->
    <div v-if="loading" class="d-flex flex-column ga-3">
      <v-row dense style="row-gap: 4px;">
        <v-col v-for="k in 3" :key="'dyn-kpi-skel-' + k" cols="12" sm="4">
          <v-card class="rounded-xl border pa-4 app-skel-card" elevation="0">
            <div class="d-flex align-center justify-space-between mb-2">
              <v-skeleton-loader type="text" width="55%" class="app-skel-cell" />
              <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="heading" width="70%" class="app-skel-cell mb-1" />
            <v-skeleton-loader type="text" width="40%" class="app-skel-cell" />
          </v-card>
        </v-col>
      </v-row>

      <v-card class="rounded-xl border pa-4 app-skel-card" elevation="0">
        <v-skeleton-loader type="heading" width="35%" class="app-skel-cell mb-3" />
        <v-skeleton-loader type="image" height="220" class="rounded-xl app-skel-transparent" />
      </v-card>
    </div>

    <!-- Normalized Declarative UI Components -->
    <div v-else-if="normalizedComponents.length > 0" class="d-flex flex-column ga-3">
      <template v-for="comp in normalizedComponents" :key="comp.id">
        <!-- 1. KPI CARDS -->
        <div v-if="comp.type === 'kpi_cards'" class="ai-ui-section">
          <div v-if="comp.title" class="d-flex align-center flex-wrap ga-2 mb-3">
            <v-icon size="16" color="#42A5F5">mdi-view-dashboard-outline</v-icon>
            <span class="text-caption font-weight-bold text-high-emphasis">{{ comp.title }}</span>
            <span v-if="comp.subtitle" class="text-caption text-medium-emphasis">{{ comp.subtitle }}</span>
          </div>

          <v-row dense style="row-gap: 4px;">
            <v-col
              v-for="(card, cIdx) in comp.cards"
              :key="`${comp.id}-kpi-${cIdx}`"
              cols="12"
              :sm="kpiSmCols(comp.cards.length)"
              :md="kpiMdCols(comp.cards.length)"
            >
              <v-card
                class="ai-kpi-card rounded-xl border pa-4 h-100"
                :class="{ 'ai-kpi-card--clickable': Boolean(card.route) }"
                elevation="0"
                :role="card.route ? 'button' : undefined"
                :tabindex="card.route ? 0 : undefined"
                @click="card.route ? handleNavigate(card.route) : null"
                @keydown.enter.space.prevent="card.route ? handleNavigate(card.route) : null"
              >
                <div class="d-flex align-start justify-space-between ga-3">
                  <div class="min-w-0 flex-grow-1">
                    <div
                      class="text-caption text-medium-emphasis font-weight-medium ai-kpi-label"
                      :title="card.label"
                    >
                      {{ card.label }}
                    </div>
                    <div class="text-subtitle-1 font-weight-bold text-high-emphasis mt-2 ai-kpi-value">
                      {{ card.formattedValue }}
                    </div>
                  </div>
                  <v-avatar size="36" rounded="lg" :color="card.color" variant="tonal" class="flex-shrink-0">
                    <v-icon size="19" :color="card.color">{{ card.icon }}</v-icon>
                  </v-avatar>
                </div>

                <div v-if="card.trend || card.subtitle" class="d-flex align-center justify-space-between flex-wrap ga-2 mt-3">
                  <v-chip
                    v-if="card.trend"
                    size="x-small"
                    variant="tonal"
                    :color="card.trendDirection === 'up' ? 'success' : (card.trendDirection === 'down' ? 'error' : '#42A5F5')"
                    class="font-weight-bold"
                  >
                    <v-icon start size="12">
                      {{ card.trendDirection === 'up' ? 'mdi-trending-up' : (card.trendDirection === 'down' ? 'mdi-trending-down' : 'mdi-minus') }}
                    </v-icon>
                    {{ card.trend }}
                  </v-chip>
                  <span v-if="card.subtitle" class="text-caption text-medium-emphasis ai-kpi-subtitle" :title="card.subtitle">
                    {{ card.subtitle }}
                  </span>
                </div>
              </v-card>
            </v-col>
          </v-row>
        </div>

        <!-- 2. APEX CHART -->
        <v-card
          v-else-if="comp.type === 'apex_chart'"
          class="ai-ui-card rounded-xl border pa-4"
          elevation="0"
        >
          <AiApexChart
            :chart-type="comp.chartType"
            :series="comp.series"
            :categories="comp.categories"
            :options="comp.options"
            :title="comp.title"
            :subtitle="comp.subtitle"
            :unit="comp.unit"
            :height="comp.height || 260"
            :colors="comp.colors"
            :stacked="comp.stacked"
            :horizontal="comp.horizontal"
            :allow-type-switch="true"
          />
        </v-card>

        <!-- 3. SEARCHABLE DATA TABLE -->
        <v-card
          v-else-if="comp.type === 'data_table'"
          class="ai-ui-card rounded-xl border overflow-hidden"
          elevation="0"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 pa-4 border-b">
            <div class="d-flex align-center ga-3 min-w-0">
              <v-avatar size="30" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                <v-icon size="17" color="#42A5F5">mdi-table-large</v-icon>
              </v-avatar>
              <div class="min-w-0">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="text-subtitle-2 font-weight-bold text-high-emphasis">
                    {{ comp.title || $t('table') }}
                  </span>
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                    {{ comp.rows.length === 1 ? $t('ai_row_count_one') : $t('ai_row_count_many', { count: comp.rows.length }) }}
                  </v-chip>
                </div>
                <div v-if="comp.subtitle" class="text-caption text-medium-emphasis mt-1">
                  {{ comp.subtitle }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center ga-2 ga-sm-3 flex-wrap w-100 w-sm-auto">
              <v-text-field
                v-if="comp.searchable && comp.rows.length > 0"
                v-model="tableSearch[comp.id]"
                :placeholder="$t('search')"
                density="compact"
                variant="outlined"
                rounded
                color="#42A5F5"
                class="ai-table-search text-ai-input"
                hide-details
                clearable
                prepend-inner-icon="mdi-magnify"
              />
              <v-btn
                v-if="comp.rows.length > 0"
                size="small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="ai-ui-btn px-3"
                prepend-icon="mdi-download"
                :title="$t('ai_ui_export_table_csv')"
                @click="exportTableCsv(comp)"
              >
                {{ $t('export_csv') }}
              </v-btn>
            </div>
          </div>

          <div v-if="comp.rows.length === 0" class="pa-6 text-center text-medium-emphasis text-body-2">
            <v-icon size="32" color="#42A5F5" class="mb-2">mdi-table-off</v-icon>
            <div>{{ $t('ai_no_data_table') }}</div>
          </div>

          <v-data-table
            v-else
            :headers="comp.headers"
            :items="comp.rows"
            :search="tableSearch[comp.id] || ''"
            :items-per-page="comp.pageSize"
            :hide-default-footer="comp.rows.length <= comp.pageSize"
            density="compact"
            hover
            class="ai-data-table bg-transparent"
          >
            <template
              v-for="col in comp.headers"
              :key="`slot-${comp.id}-${col.key}`"
              #[`item.${col.key}`]="{ value }"
            >
              <v-chip
                v-if="isBadgeColumn(col, value)"
                size="x-small"
                variant="tonal"
                :color="getStatusChipColor(value)"
                class="font-weight-medium"
              >
                {{ formatTableCell(value, col, comp.currencyLabel) }}
              </v-chip>
              <span
                v-else
                :class="col.align === 'end' ? 'font-weight-medium text-no-wrap ai-table-cell-num' : 'ai-table-cell-text'"
              >
                {{ formatTableCell(value, col, comp.currencyLabel) }}
              </span>
            </template>
          </v-data-table>

          <div
            v-if="comp.summary && Object.keys(comp.summary).length > 0"
            class="d-flex align-center flex-wrap ga-3 px-4 py-3 border-t text-caption ai-table-summary"
          >
            <div v-for="(val, key) in comp.summary" :key="`${comp.id}-sum-${key}`" class="d-flex align-center flex-wrap ga-1 min-w-0">
              <span class="text-medium-emphasis">{{ formatKeyTitle(key) }}:</span>
              <strong class="text-high-emphasis">{{ formatSummaryVal(val, key, comp.currencyLabel) }}</strong>
            </div>
          </div>
        </v-card>

        <!-- 4. ROUTE NAVIGATION BUTTONS -->
        <v-card
          v-else-if="comp.type === 'route_buttons'"
          class="ai-ui-card rounded-xl border pa-4"
          elevation="0"
        >
          <div v-if="comp.title" class="d-flex align-center ga-2 mb-3">
            <v-icon size="16" color="#42A5F5">mdi-compass-outline</v-icon>
            <span class="text-caption font-weight-bold text-high-emphasis">{{ comp.title }}</span>
          </div>

          <div class="d-flex flex-wrap ga-2">
            <v-btn
              v-for="(btn, bIdx) in comp.buttons"
              :key="`${comp.id}-btn-${bIdx}`"
              :color="btn.color || '#42A5F5'"
              :variant="btn.variant || 'tonal'"
              size="small"
              rounded="pill"
              class="ai-route-btn ai-ui-btn text-none font-weight-bold px-3"
              :prepend-icon="btn.icon"
              append-icon="mdi-arrow-top-right"
              :title="btn.description || btn.routePath"
              @click="handleNavigate(btn)"
            >
              {{ btn.label }}
            </v-btn>
          </div>
        </v-card>

        <!-- 5. COMPARISON GRID -->
        <v-card
          v-else-if="comp.type === 'comparison_grid'"
          class="ai-ui-card rounded-xl border pa-4"
          elevation="0"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
            <div class="d-flex align-center ga-3">
              <v-avatar size="30" rounded="lg" color="#42A5F5" variant="tonal" class="flex-shrink-0">
                <v-icon size="17" color="#42A5F5">mdi-scale-balance</v-icon>
              </v-avatar>
              <div>
                <div class="text-subtitle-2 font-weight-bold text-high-emphasis">
                  {{ comp.title || $t('ai_ui_delta') }}
                </div>
                <div v-if="comp.subtitle" class="text-caption text-medium-emphasis mt-1">
                  {{ comp.subtitle }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center flex-wrap ga-2">
              <v-chip size="x-small" color="#42A5F5" variant="flat" class="text-white font-weight-bold">
                {{ comp.leftLabel || $t('ai_ui_comparison_current') }}
              </v-chip>
              <v-chip size="x-small" color="secondary" variant="tonal" class="font-weight-bold">
                {{ comp.rightLabel || $t('ai_ui_comparison_previous') }}
              </v-chip>
            </div>
          </div>

          <div class="d-flex flex-column ga-3">
            <div
              v-for="(row, rIdx) in comp.rows"
              :key="`${comp.id}-cmp-${rIdx}`"
              class="ai-compare-row rounded-xl border pa-3"
            >
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
                <div class="d-flex align-center ga-2 min-w-0">
                  <v-icon size="16" color="#42A5F5" class="flex-shrink-0">{{ row.icon }}</v-icon>
                  <span class="text-body-2 font-weight-bold text-high-emphasis ai-compare-label">{{ row.label }}</span>
                </div>
                <v-chip
                  size="x-small"
                  variant="tonal"
                  :color="row.better === 'up' || row.better === 'left' ? 'success' : (row.better === 'down' ? 'error' : '#42A5F5')"
                  class="font-weight-bold"
                >
                  {{ row.deltaFormatted }}
                  <template v-if="row.deltaPercent !== null">
                    ({{ row.deltaPercent > 0 ? '+' : '' }}{{ row.deltaPercent }}%)
                  </template>
                </v-chip>
              </div>

              <v-row dense align="center" style="row-gap: 6px;">
                <v-col cols="12" sm="6">
                  <div class="d-flex align-center justify-space-between text-caption mb-2">
                    <span class="text-medium-emphasis">{{ comp.leftLabel }}</span>
                    <strong class="text-high-emphasis">{{ row.leftFormatted }}</strong>
                  </div>
                  <v-progress-linear
                    :model-value="row.leftRatio"
                    color="#42A5F5"
                    height="8"
                    rounded
                  />
                </v-col>
                <v-col cols="12" sm="6">
                  <div class="d-flex align-center justify-space-between text-caption mb-2">
                    <span class="text-medium-emphasis">{{ comp.rightLabel }}</span>
                    <strong class="text-high-emphasis">{{ row.rightFormatted }}</strong>
                  </div>
                  <v-progress-linear
                    :model-value="row.rightRatio"
                    color="secondary"
                    height="8"
                    rounded
                  />
                </v-col>
              </v-row>
            </div>
          </div>
        </v-card>

        <!-- 6. ALERT BANNER -->
        <v-alert
          v-else-if="comp.type === 'alert_banner'"
          :type="comp.variant"
          variant="tonal"
          rounded="xl"
          border="start"
          :icon="comp.icon"
          class="ai-ui-alert pa-4"
        >
          <div class="d-flex align-center justify-space-between flex-wrap ga-3">
            <div class="min-w-0">
              <div v-if="comp.title" class="text-subtitle-2 font-weight-bold mb-1">{{ comp.title }}</div>
              <div class="text-body-2">{{ comp.message }}</div>
            </div>
            <v-btn
              v-if="comp.route"
              size="small"
              variant="tonal"
              :color="comp.variant === 'info' ? '#42A5F5' : comp.variant"
              rounded="pill"
              class="ai-route-btn ai-ui-btn text-none font-weight-bold flex-shrink-0 px-3"
              append-icon="mdi-arrow-top-right"
              @click="handleNavigate(comp.route)"
            >
              {{ comp.routeLabel || $t('ai_ui_open_page') }}
            </v-btn>
          </div>
        </v-alert>

        <!-- 7. DECLARATIVE CUSTOM VUETIFY TREE (CSP-SAFE) -->
        <v-card
          v-else-if="comp.type === 'custom_vuetify'"
          class="ai-ui-card rounded-xl border pa-4"
          elevation="0"
        >
          <div v-if="comp.title" class="d-flex align-center ga-2 mb-3">
            <v-icon size="16" color="#42A5F5">mdi-widgets-outline</v-icon>
            <span class="text-subtitle-2 font-weight-bold text-high-emphasis">{{ comp.title }}</span>
          </div>
          <AiCustomVuetifyTree
            v-for="(node, nIdx) in comp.nodes"
            :key="`${comp.id}-node-${nIdx}`"
            :node="node"
            @navigate="handleNavigate"
            @prompt="p => emit('prompt', p)"
          />
        </v-card>
      </template>
    </div>
  </div>
</template>

<script setup>
import { computed, defineComponent, h, reactive } from 'vue';
import { useRouter } from 'vue-router';
import { useTheme } from 'vuetify';
import {
  VAlert,
  VAvatar,
  VBadge,
  VBtn,
  VCard,
  VCardActions,
  VCardSubtitle,
  VCardText,
  VCardTitle,
  VChip,
  VCol,
  VDivider,
  VIcon,
  VList,
  VListItem,
  VListItemSubtitle,
  VListItemTitle,
  VProgressCircular,
  VProgressLinear,
  VRow,
  VSheet,
  VSpacer,
  VTab,
  VTable,
  VTabs,
} from 'vuetify/components';
import AiApexChart from '@/components/ai/AiApexChart.vue';
import {
  detectUnitFromHint,
  formatAiMetricValue,
  normalizeUiComponentsList,
  resolveSafeRoute,
  toFiniteNumber,
} from '@/utils/aiComponentCompiler.js';

const VUETIFY_TAG_MAP = {
  'v-row': VRow,
  'v-col': VCol,
  'v-card': VCard,
  'v-card-title': VCardTitle,
  'v-card-subtitle': VCardSubtitle,
  'v-card-text': VCardText,
  'v-card-actions': VCardActions,
  'v-sheet': VSheet,
  'v-avatar': VAvatar,
  'v-chip': VChip,
  'v-icon': VIcon,
  'v-btn': VBtn,
  'v-alert': VAlert,
  'v-divider': VDivider,
  'v-progress-linear': VProgressLinear,
  'v-progress-circular': VProgressCircular,
  'v-list': VList,
  'v-list-item': VListItem,
  'v-list-item-title': VListItemTitle,
  'v-list-item-subtitle': VListItemSubtitle,
  'v-table': VTable,
  'v-tabs': VTabs,
  'v-tab': VTab,
  'v-badge': VBadge,
  'v-spacer': VSpacer,
};

const AiCustomVuetifyTree = defineComponent({
  name: 'AiCustomVuetifyTree',
  props: {
    node: {
      type: Object,
      required: true,
    },
  },
  emits: ['navigate', 'prompt'],
  setup(nodeProps, { emit: nodeEmit }) {
    const renderNode = (node) => {
      if (!node || typeof node !== 'object') return null;
      const targetTag = VUETIFY_TAG_MAP[node.tag] || node.tag || 'div';
      const boundProps = { ...(node.props || {}) };

      if (node.route) {
        boundProps.onClick = () => nodeEmit('navigate', node.route);
        boundProps.style = { ...(boundProps.style || {}), cursor: 'pointer' };
      } else if (node.prompt) {
        boundProps.onClick = () => nodeEmit('prompt', node.prompt);
        boundProps.style = { ...(boundProps.style || {}), cursor: 'pointer' };
      }

      const childVNodes = [];
      if (node.text) {
        childVNodes.push(node.text);
      }
      if (Array.isArray(node.children)) {
        for (const ch of node.children) {
          const rendered = renderNode(ch);
          if (rendered !== null) childVNodes.push(rendered);
        }
      }

      return h(targetTag, boundProps, childVNodes.length > 0 ? childVNodes : undefined);
    };

    return () => renderNode(nodeProps.node);
  },
});

const props = defineProps({
  components: {
    type: [Array, Object, String],
    default: () => [],
  },
  loading: {
    type: Boolean,
    default: false,
  },
  compact: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(['navigate', 'prompt']);
const router = useRouter();
const theme = useTheme();
const tableSearch = reactive({});

const isDark = computed(() => Boolean(theme?.global?.current?.value?.dark));

function resolvePreferredCurrencyLabel(hintText = '') {
  const hint = String(hintText || '');
  if (/\bdh\b|\bdirham/i.test(hint) && !/\bmad\b/i.test(hint)) {
    return 'DH';
  }
  return 'MAD';
}

const normalizedComponents = computed(() => {
  const list = normalizeUiComponentsList(props.components, isDark.value);
  return list.map((comp) => {
    if (comp.type === 'kpi_cards') {
      const sectionHint = `${comp.title || ''} ${comp.subtitle || ''}`;
      return {
        ...comp,
        cards: comp.cards.map((card) => {
          if (card.unit !== 'currency') return card;
          const currencyLabel = resolvePreferredCurrencyLabel(`${card.label || ''} ${card.subtitle || ''} ${sectionHint}`);
          const numericVal = typeof card.value === 'number' ? card.value : toFiniteNumber(card.value, NaN);
          if (Number.isFinite(numericVal) && /\b(?:DH|MAD)\b$/i.test(String(card.formattedValue || ''))) {
            return {
              ...card,
              formattedValue: formatAiMetricValue(numericVal, 'currency', { currencyLabel }),
            };
          }
          return card;
        }),
      };
    }

    if (comp.type === 'data_table') {
      const colHints = (comp.headers || []).map((h) => `${h.key || ''} ${h.title || ''}`).join(' ');
      const currencyLabel = resolvePreferredCurrencyLabel(`${comp.title || ''} ${comp.subtitle || ''} ${colHints}`);
      return { ...comp, currencyLabel };
    }

    if (comp.type === 'comparison_grid') {
      const sectionHint = `${comp.title || ''} ${comp.subtitle || ''}`;
      return {
        ...comp,
        rows: comp.rows.map((row) => {
          if (row.unit !== 'currency') return row;
          const currencyLabel = resolvePreferredCurrencyLabel(`${row.label || ''} ${sectionHint}`);
          const opts = { currencyLabel };
          return {
            ...row,
            leftFormatted: formatAiMetricValue(row.leftValue, 'currency', opts),
            rightFormatted: formatAiMetricValue(row.rightValue, 'currency', opts),
            deltaFormatted: `${row.delta > 0 ? '+' : ''}${formatAiMetricValue(row.delta, 'currency', opts)}`,
          };
        }),
      };
    }

    return comp;
  });
});

function kpiSmCols(count) {
  if (count <= 1) return 12;
  return 6;
}

function kpiMdCols(count) {
  if (props.compact) {
    return count <= 1 ? 12 : 6;
  }
  if (count <= 1) return 12;
  if (count === 2) return 6;
  if (count === 4) return 3;
  return 4;
}

function isBadgeColumn(col, value) {
  if (value === null || value === undefined || value === '') return false;
  const key = String(col.key || '').toLowerCase();
  return ['status', 'state', 'type', 'regime', 'category', 'scope', 'tva'].some(k => key.includes(k))
    && String(value).length <= 28;
}

function getStatusChipColor(value) {
  const s = String(value || '').toLowerCase();
  if (/(active|paid|settled|success|approved|completed|0%|dakhla)/.test(s)) return 'success';
  if (/(pending|draft|partial|warning|medium)/.test(s)) return 'warning';
  if (/(error|failed|blocked|cancelled|overdue|unpaid)/.test(s)) return 'error';
  return '#42A5F5';
}

function formatTableCell(value, col, currencyLabel = 'MAD') {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') return value ? '✓' : '—';
  const currencyOpts = { currencyLabel };
  if (col.format && col.format !== 'text') {
    return formatAiMetricValue(value, col.format, currencyOpts);
  }
  if (typeof value === 'number') {
    return formatAiMetricValue(value, col.unit || 'number', currencyOpts);
  }
  return String(value);
}

function formatKeyTitle(key) {
  return String(key || '').replace(/[_-]+/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}

function formatSummaryVal(val, key, currencyLabel = 'MAD') {
  if (typeof val === 'number') {
    return formatAiMetricValue(val, detectUnitFromHint(String(key), 'number'), { currencyLabel });
  }
  return String(val ?? '—');
}

function handleNavigate(routeTarget) {
  const resolved = resolveSafeRoute(routeTarget);
  if (!resolved) return;

  emit('navigate', resolved);
  if (router && typeof router.push === 'function') {
    if (resolved.routePath) {
      router.push(resolved.routePath).catch(() => {});
    } else if (resolved.routeName) {
      router.push({ name: resolved.routeName, query: resolved.query }).catch(() => {});
    }
  }
}

function exportTableCsv(comp) {
  if (!comp || !Array.isArray(comp.headers) || !Array.isArray(comp.rows) || comp.rows.length === 0) return;

  const escapeCsv = (val) => {
    const str = String(val ?? '');
    if (/[",\n\r;]/.test(str)) {
      return `"${str.replace(/"/g, '""')}"`;
    }
    return str;
  };

  const headerLine = comp.headers.map(h => escapeCsv(h.title)).join(',');
  const dataLines = comp.rows.map(row =>
    comp.headers.map(h => escapeCsv(row[h.key])).join(',')
  );
  const csvContent = '\uFEFF' + [headerLine, ...dataLines].join('\r\n');
  const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);

  const link = document.createElement('a');
  const safeName = (comp.title || 'ai_table').toLowerCase().replace(/[^a-z0-9_-]+/g, '_');
  link.href = url;
  link.setAttribute('download', `${safeName}.csv`);
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}
</script>

<style scoped>
.ai-dynamic-renderer {
  width: 100%;
  min-width: 0;
}

.ai-ui-card,
.ai-kpi-card {
  background: rgba(var(--v-theme-surface), 0.92);
  border-color: rgba(var(--v-theme-on-surface), 0.09) !important;
  min-width: 0;
  max-width: 100%;
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-dynamic-renderer--dark .ai-ui-card,
.ai-dynamic-renderer--dark .ai-kpi-card {
  background: rgba(15, 23, 42, 0.72);
  border-color: rgba(66, 165, 245, 0.22) !important;
}

.ai-kpi-card--clickable {
  cursor: pointer;
}

.ai-kpi-card--clickable:focus-visible {
  outline: 2px solid #42A5F5;
  outline-offset: 2px;
}

.ai-kpi-card--clickable:active {
  transform: scale(0.97);
}

.ai-kpi-label {
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
  line-height: 1.35;
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-kpi-value {
  line-height: 1.25;
  overflow-wrap: anywhere;
  word-break: break-word;
  font-variant-numeric: tabular-nums;
}

.ai-kpi-subtitle {
  overflow-wrap: anywhere;
  word-break: break-word;
  line-height: 1.3;
}

.ai-compare-row {
  background: rgba(var(--v-theme-on-surface), 0.02);
  border-color: rgba(var(--v-theme-on-surface), 0.07) !important;
  min-width: 0;
}

.ai-dynamic-renderer--dark .ai-compare-row {
  background: rgba(255, 255, 255, 0.03);
  border-color: rgba(66, 165, 245, 0.18) !important;
}

.ai-compare-label,
.ai-ui-alert,
.ai-table-summary {
  overflow-wrap: anywhere;
  word-break: break-word;
}

.ai-ui-btn,
.ai-route-btn {
  max-width: 100%;
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-route-btn {
  height: auto !important;
  min-height: 30px;
  padding-top: 5px !important;
  padding-bottom: 5px !important;
}

.ai-route-btn :deep(.v-btn__content) {
  white-space: normal;
  text-align: start;
  line-height: 1.3;
}

.ai-ui-btn:active,
.ai-route-btn:active {
  transform: scale(0.97);
}

.ai-table-search {
  min-width: 140px;
  max-width: 240px;
  flex: 1 1 150px;
}

.ai-data-table :deep(.v-table__wrapper) {
  overflow-x: auto;
  -webkit-overflow-scrolling: touch;
  max-width: 100%;
}

.ai-data-table :deep(th) {
  font-size: 12px !important;
  font-weight: 700 !important;
  white-space: nowrap;
  padding: 10px 14px !important;
}

.ai-data-table :deep(td) {
  font-size: 12.5px !important;
  padding: 8px 14px !important;
}

.ai-table-cell-text {
  display: inline-block;
  white-space: normal;
  overflow-wrap: anywhere;
  word-break: break-word;
  min-width: 90px;
  max-width: 260px;
  line-height: 1.35;
}

.ai-table-cell-num {
  font-variant-numeric: tabular-nums;
}

.ai-data-table :deep(.v-data-table-footer) {
  flex-wrap: wrap;
  gap: 6px;
  padding: 8px 12px;
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

@media (hover: hover) and (pointer: fine) {
  .ai-kpi-card--clickable:hover {
    border-color: rgba(66, 165, 245, 0.48) !important;
    transform: translateY(-1px);
    box-shadow: 0 6px 18px rgba(21, 101, 192, 0.10);
  }

  .ai-route-btn:hover {
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-ui-card,
  .ai-kpi-card,
  .ai-ui-btn,
  .ai-route-btn {
    transition: border-color 150ms ease, box-shadow 150ms ease;
  }

  .ai-kpi-card--clickable:hover,
  .ai-kpi-card--clickable:active,
  .ai-ui-btn:active,
  .ai-route-btn:hover,
  .ai-route-btn:active {
    transform: none;
  }
}
</style>
