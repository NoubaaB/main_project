<template>
  <div class="ai-triggers-panel ai-scroll-pane d-flex flex-column h-100 min-h-0 pa-4 pa-sm-5 ga-3 overflow-y-auto">
    <!-- Top Header + Quick Actions -->
    <div class="d-flex align-center justify-space-between flex-wrap ga-3 pb-1 flex-shrink-0">
      <div class="d-flex align-center ga-3 min-w-0">
        <div
          class="ai-trigger-hero-badge d-flex align-center justify-center rounded-lg flex-shrink-0"
          style="width: 40px; height: 40px; background: linear-gradient(135deg, #1565C0 0%, #1E88E5 45%, #42A5F5 100%); color: #fff; box-shadow: 0 6px 16px rgba(21, 101, 192, 0.28);"
        >
          <v-icon size="21">mdi-radar</v-icon>
        </div>
        <div class="min-w-0">
          <div class="text-subtitle-1 font-weight-bold text-truncate" style="line-height: 1.25;">
            {{ $t('ai_triggers_title') }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ $t('ai_triggers_subtitle') }}
          </div>
        </div>
      </div>

      <div class="d-flex align-center ga-3 flex-wrap flex-shrink-0">
        <v-btn
          size="small"
          variant="tonal"
          color="#42A5F5"
          rounded
          class="ai-trigger-btn px-3"
          :loading="loading"
          prepend-icon="mdi-refresh"
          @click="store.fetchTriggers()"
        >
          {{ $t('refresh') }}
        </v-btn>
        <v-btn
          size="small"
          variant="flat"
          color="#42A5F5"
          rounded
          class="ai-trigger-btn text-white font-weight-bold px-3"
          prepend-icon="mdi-plus"
          @click="showCreateForm = !showCreateForm"
        >
          {{ $t('ai_trigger_new') }}
        </v-btn>
      </div>
    </div>

    <!-- Collapsible Quick Create Trigger Form (AddCharge outlined/compact/rounded style) -->
    <v-expand-transition>
      <v-card v-if="showCreateForm" class="ai-trigger-form-card rounded-xl border pa-4 mb-3 flex-shrink-0" elevation="0">
        <div class="d-flex align-center justify-space-between ga-2 pb-3 mb-3 border-b">
          <div class="d-flex align-center ga-2 text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
            <v-icon size="18" color="#42A5F5">mdi-bell-plus-outline</v-icon>
            <span>{{ $t('ai_trigger_create_heading') }}</span>
          </div>
          <v-btn icon size="x-small" variant="text" class="ai-trigger-btn" :title="$t('close')" @click="showCreateForm = false">
            <v-icon size="16">mdi-close</v-icon>
          </v-btn>
        </div>
        <v-row dense style="row-gap: 6px;">
          <v-col cols="12" sm="6">
            <v-text-field
              v-model="newTrigger.title"
              :label="$t('ai_trigger_name')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
              prepend-inner-icon="mdi-tag-outline"
            />
          </v-col>
          <v-col cols="12" sm="6">
            <v-select
              v-model="newTrigger.target_table"
              :items="tableOptions"
              item-title="title"
              item-value="value"
              :label="$t('ai_trigger_table')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
              prepend-inner-icon="mdi-table"
            />
          </v-col>
          <v-col cols="6" sm="3">
            <v-select
              v-model="newTrigger.metric_type"
              :items="metricTypeOptions"
              item-title="title"
              item-value="value"
              :label="$t('ai_trigger_metric')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
            />
          </v-col>
          <v-col cols="6" sm="3">
            <v-text-field
              v-model="newTrigger.metric_column"
              :label="$t('ai_trigger_column')"
              placeholder="total_weight"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
            />
          </v-col>
          <v-col cols="4" sm="2">
            <v-select
              v-model="newTrigger.operator"
              :items="['>=', '>', '<=', '<', '==']"
              :label="$t('ai_trigger_operator')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
            />
          </v-col>
          <v-col cols="8" sm="4">
            <v-text-field
              v-model.number="newTrigger.threshold"
              type="number"
              :label="$t('ai_trigger_threshold')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
              prepend-inner-icon="mdi-gauge"
            />
          </v-col>
          <v-col cols="12" sm="6">
            <v-select
              v-model="newTrigger.scope"
              :items="scopeOptions"
              item-title="title"
              item-value="value"
              :label="$t('ai_trigger_scope')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
              prepend-inner-icon="mdi-calendar-clock"
            />
          </v-col>
          <v-col cols="12" sm="6">
            <v-text-field
              v-model.number="newTrigger.cooldown_minutes"
              type="number"
              min="1"
              :label="$t('ai_trigger_cooldown')"
              :suffix="$t('ai_unit_minutes_short')"
              density="compact"
              variant="outlined"
              rounded
              color="#42A5F5"
              class="text-ai-input"
              hide-details
              prepend-inner-icon="mdi-timer-outline"
            />
          </v-col>
        </v-row>
        <div class="d-flex align-center justify-end flex-wrap ga-3 mt-4 pt-3 border-t">
          <v-btn
            variant="tonal"
            color="red-lighten-1"
            rounded
            size="small"
            class="ai-trigger-btn px-3"
            @click="showCreateForm = false"
          >
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            color="#42A5F5"
            rounded
            size="small"
            class="ai-trigger-btn text-white font-weight-bold px-4"
            :loading="creating"
            :disabled="!canSubmitNewTrigger"
            prepend-icon="mdi-check"
            @click="submitNewTrigger"
          >
            {{ $t('create') }}
          </v-btn>
        </div>
      </v-card>
    </v-expand-transition>

    <!-- Loading Skeleton -->
    <AiSkeletonLoaders v-if="loading && triggers.length === 0" variant="triggers" :count="3" class="flex-shrink-0" />

    <template v-else>
      <!-- Summary KPI Strip -->
      <div class="flex-shrink-0">
        <v-row dense>
          <v-col cols="4">
            <div class="pa-3 rounded-xl border text-center ai-trigger-kpi-card" style="background: rgba(66, 165, 245, 0.06); border-color: rgba(66, 165, 245, 0.22) !important;">
              <div class="text-caption text-medium-emphasis text-truncate mb-1">{{ $t('ai_triggers_total') }}</div>
              <div class="text-h6 font-weight-bold" style="color: #42A5F5;">{{ triggers.length }}</div>
            </div>
          </v-col>
          <v-col cols="4">
            <div class="pa-3 rounded-xl border text-center ai-trigger-kpi-card" style="background: rgba(16, 185, 129, 0.06); border-color: rgba(16, 185, 129, 0.22) !important;">
              <div class="text-caption text-medium-emphasis text-truncate mb-1">{{ $t('ai_triggers_active') }}</div>
              <div class="text-h6 font-weight-bold text-success">{{ activeCount }}</div>
            </div>
          </v-col>
          <v-col cols="4">
            <div class="pa-3 rounded-xl border text-center ai-trigger-kpi-card" style="background: rgba(245, 158, 11, 0.06); border-color: rgba(245, 158, 11, 0.22) !important;">
              <div class="text-caption text-medium-emphasis text-truncate mb-1">{{ $t('ai_triggers_fired') }}</div>
              <div class="text-h6 font-weight-bold text-warning">{{ totalFiredCount }}</div>
            </div>
          </v-col>
        </v-row>
      </div>

      <!-- Search Bar -->
      <v-text-field
        v-if="triggers.length > 0"
        v-model="searchQuery"
        :placeholder="$t('ai_triggers_search')"
        density="compact"
        variant="outlined"
        rounded
        color="#42A5F5"
        hide-details
        clearable
        prepend-inner-icon="mdi-magnify"
        class="flex-shrink-0 text-ai-input"
      />

      <!-- Empty State -->
      <v-card
        v-if="filteredTriggers.length === 0"
        class="rounded-xl border pa-6 pa-sm-8 text-center my-auto flex-shrink-0"
        elevation="0"
        style="border-style: dashed !important; border-color: rgba(66, 165, 245, 0.3) !important;"
      >
        <div
          class="mx-auto mb-3 d-flex align-center justify-center rounded-circle"
          style="width: 64px; height: 64px; background: rgba(66, 165, 245, 0.12);"
        >
          <v-icon size="32" color="#42A5F5">mdi-bell-ring-outline</v-icon>
        </div>
        <div class="text-subtitle-1 font-weight-bold mb-1">
          {{ triggers.length === 0 ? $t('ai_triggers_empty_title') : $t('no_results_found') }}
        </div>
        <div class="text-caption text-medium-emphasis mb-4 mx-auto" style="max-width: 380px;">
          {{ $t('ai_triggers_empty_desc') }}
        </div>
        <div class="d-flex flex-wrap justify-center ga-3">
          <v-chip
            size="small"
            color="#42A5F5"
            variant="tonal"
            class="ai-trigger-btn cursor-pointer font-weight-medium"
            prepend-icon="mdi-lightning-bolt-outline"
            @click="$emit('ask-ai', $t('ai_trigger_example_1'))"
          >
            {{ $t('ai_trigger_example_1') }}
          </v-chip>
          <v-chip
            size="small"
            color="#42A5F5"
            variant="tonal"
            class="ai-trigger-btn cursor-pointer font-weight-medium"
            prepend-icon="mdi-lightning-bolt-outline"
            @click="$emit('ask-ai', $t('ai_trigger_example_2'))"
          >
            {{ $t('ai_trigger_example_2') }}
          </v-chip>
        </div>
      </v-card>

      <!-- Trigger Cards List -->
      <div v-else class="d-flex flex-column ga-3 flex-shrink-0 pb-3">
        <v-card
          v-for="trigger in filteredTriggers"
          :key="trigger.id"
          class="rounded-xl border pa-4 mb-1 ai-trigger-card"
          elevation="0"
        >
          <!-- Header Row -->
          <div class="d-flex align-start justify-space-between flex-wrap ga-3 mb-3">
            <div class="flex-grow-1 min-w-0">
              <div class="d-flex align-center flex-wrap ga-2 mb-2">
                <v-chip
                  size="x-small"
                  :color="getStatusColor(trigger)"
                  variant="flat"
                  class="font-weight-bold text-white"
                >
                  <v-icon start size="11">{{ getStatusIcon(trigger) }}</v-icon>
                  {{ getStatusLabel(trigger) }}
                </v-chip>

                <v-chip
                  size="x-small"
                  color="#42A5F5"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">mdi-calendar-clock</v-icon>
                  {{ formatScope(trigger.scope) }}
                </v-chip>

                <v-chip
                  v-if="trigger.target_table"
                  size="x-small"
                  variant="outlined"
                  color="grey"
                  class="font-weight-medium"
                >
                  {{ trigger.target_table }}
                </v-chip>

                <v-chip
                  v-if="Number(trigger.trigger_count || 0) > 0"
                  size="x-small"
                  color="warning"
                  variant="tonal"
                  class="font-weight-bold"
                >
                  <v-icon start size="11">mdi-fire</v-icon>
                  {{ trigger.trigger_count }}×
                </v-chip>
              </div>

              <div class="text-subtitle-2 font-weight-bold text-truncate" :title="trigger.title">
                {{ trigger.title }}
              </div>
              <div v-if="trigger.description" class="text-caption text-medium-emphasis mt-1">
                {{ trigger.description }}
              </div>
            </div>

            <!-- Controls -->
            <div class="d-flex align-center ga-2 flex-shrink-0">
              <v-btn
                v-if="trigger.route_path"
                icon
                size="small"
                variant="tonal"
                color="#42A5F5"
                class="ai-trigger-btn"
                :title="$t('open_page')"
                @click="$emit('navigate', trigger.route_path)"
              >
                <v-icon size="16">mdi-open-in-new</v-icon>
              </v-btn>

              <v-btn
                icon
                size="small"
                variant="tonal"
                color="#42A5F5"
                class="ai-trigger-btn"
                :loading="store.evaluatingTriggerId === trigger.id"
                :title="$t('ai_trigger_evaluate_now')"
                @click="store.evaluateTrigger(trigger)"
              >
                <v-icon size="16">mdi-radar</v-icon>
              </v-btn>

              <v-btn
                icon
                size="small"
                variant="tonal"
                class="ai-trigger-btn"
                :color="trigger.is_active ? 'warning' : 'success'"
                :loading="store.togglingTriggerId === trigger.id"
                :title="trigger.is_active ? $t('ai_trigger_pause') : $t('ai_trigger_resume')"
                @click="store.toggleTrigger(trigger)"
              >
                <v-icon size="16">{{ trigger.is_active ? 'mdi-pause' : 'mdi-play' }}</v-icon>
              </v-btn>

              <v-btn
                icon
                size="small"
                variant="tonal"
                color="red-lighten-1"
                class="ai-trigger-btn"
                :loading="store.deletingTriggerId === trigger.id"
                :title="$t('delete')"
                @click="confirmDelete(trigger)"
              >
                <v-icon size="16">mdi-delete-outline</v-icon>
              </v-btn>
            </div>
          </div>

          <!-- Formula Chip -->
          <div class="d-flex align-center flex-wrap ga-3 px-3 py-3 rounded-lg mb-3 ai-trigger-formula-box">
            <v-icon size="16" color="#42A5F5">mdi-function-variant</v-icon>
            <code class="text-caption font-weight-bold" style="color: #42A5F5;">
              {{ formatFormula(trigger) }}
            </code>
            <span class="text-caption text-medium-emphasis ml-auto" v-if="trigger.last_evaluated_at">
              {{ $t('ai_trigger_last_checked') }}: {{ formatDateTime(trigger.last_evaluated_at) }}
            </span>
          </div>

          <!-- Live Current Value vs Threshold Progress Bar -->
          <div class="mb-3">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 text-caption mb-2">
              <span>
                <span class="text-medium-emphasis">{{ $t('ai_trigger_current_value') }}:</span>
                <strong class="ml-1">{{ formatMetricValue(trigger.last_value, trigger) }}</strong>
              </span>
              <span>
                <span class="text-medium-emphasis">{{ $t('ai_trigger_threshold') }}:</span>
                <strong class="ml-1" style="color: #42A5F5;">
                  {{ trigger.operator }} {{ formatMetricValue(trigger.threshold, trigger) }}
                </strong>
                <span class="ml-1 font-weight-bold">({{ computeProgress(trigger) }}%)</span>
              </span>
            </div>
            <v-progress-linear
              :model-value="computeProgress(trigger)"
              :color="getProgressColor(trigger)"
              height="8"
              rounded
              bg-opacity="0.14"
            />
          </div>

          <!-- Recent Trigger Logs Accordion -->
          <div class="border-t pt-3 mt-1">
            <v-btn
              variant="text"
              size="small"
              color="#42A5F5"
              rounded="lg"
              class="ai-trigger-btn px-2 text-none font-weight-bold"
              :aria-expanded="String(Boolean(expandedLogs[trigger.id]))"
              :prepend-icon="expandedLogs[trigger.id] ? 'mdi-chevron-up' : 'mdi-chevron-down'"
              @click="toggleLogs(trigger)"
            >
              {{ $t('ai_trigger_recent_logs') }}
            </v-btn>

            <v-expand-transition>
              <div v-if="expandedLogs[trigger.id]" class="mt-3 pl-3 border-s">
                <div v-if="store.loadingTriggerLogs[trigger.id]" class="py-2">
                  <v-progress-linear indeterminate color="#42A5F5" height="2" rounded />
                </div>
                <div
                  v-else-if="!logsFor(trigger.id).length"
                  class="text-caption text-medium-emphasis py-1"
                >
                  {{ $t('ai_trigger_no_logs') }}
                </div>
                <div v-else class="d-flex flex-column ga-3 pb-1">
                  <div
                    v-for="log in logsFor(trigger.id)"
                    :key="log.id"
                    class="d-flex align-center justify-space-between flex-wrap ga-3 pa-3 rounded-lg text-caption ai-trigger-log-row"
                  >
                    <div class="d-flex align-center ga-2 min-w-0">
                      <v-icon size="15" :color="log.matched ? 'warning' : 'success'" class="flex-shrink-0">
                        {{ log.matched ? 'mdi-bell-ring' : 'mdi-check-circle-outline' }}
                      </v-icon>
                      <span class="text-truncate">{{ log.message }}</span>
                    </div>
                    <div class="d-flex align-center ga-3 flex-shrink-0 text-medium-emphasis">
                      <strong>{{ formatMetricValue(log.measured_value, trigger) }}</strong>
                      <span>{{ formatDateTime(log.triggered_at || log.created_at) }}</span>
                    </div>
                  </div>
                </div>
              </div>
            </v-expand-transition>
          </div>
        </v-card>
      </div>
    </template>

    <!-- Delete Confirmation Dialog -->
    <v-dialog v-model="deleteDialog.show" max-width="400" :z-index="2600">
      <v-card class="rounded-xl pa-5">
        <div class="d-flex align-center ga-3 mb-2">
          <v-icon color="red-lighten-1">mdi-alert-circle-outline</v-icon>
          <span class="text-subtitle-1 font-weight-bold">{{ $t('confirm_delete') }}</span>
        </div>
        <div class="text-body-2 text-medium-emphasis mb-4">
          {{ $t('ai_trigger_delete_confirm', { title: deleteDialog.trigger?.title || '' }) }}
        </div>
        <div class="d-flex justify-end ga-3">
          <v-btn variant="tonal" rounded size="small" class="ai-trigger-btn" @click="deleteDialog.show = false">
            {{ $t('cancel') }}
          </v-btn>
          <v-btn
            variant="flat"
            color="red-lighten-1"
            rounded
            size="small"
            class="ai-trigger-btn text-white"
            @click="executeDelete"
          >
            {{ $t('delete') }}
          </v-btn>
        </div>
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup>
import { ref, computed, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAiChat } from '@/stores/aiChat';
import { useMain } from '@/stores/Main';
import AiSkeletonLoaders from './AiSkeletonLoaders.vue';

defineEmits(['ask-ai', 'navigate']);

const { t, locale } = useI18n();
const store = useAiChat();
const main = useMain();

const DATE_LOCALE_MAP = { en: 'en-US', fr: 'fr-FR', es: 'es-ES' };
const resolvedIntlLocale = computed(() => {
  const code = String(locale.value || 'en').toLowerCase().split(/[-_]/)[0];
  return DATE_LOCALE_MAP[code] || 'en-US';
});

const searchQuery = ref('');
const showCreateForm = ref(false);
const creating = ref(false);
const expandedLogs = reactive({});
const deleteDialog = reactive({ show: false, trigger: null });

const newTrigger = reactive({
  title: '',
  target_table: 'charges',
  metric_type: 'sum',
  metric_column: 'total_weight',
  operator: '>=',
  threshold: 100000,
  scope: 'daily',
  cooldown_minutes: 60,
});

const tableOptions = computed(() => [
  { title: t('charges'), value: 'charges' },
  { title: t('ai_table_detail_charges'), value: 'detail_charges' },
  { title: t('productions'), value: 'productions' },
  { title: t('ai_table_detail_productions'), value: 'detail_productions' },
  { title: t('shippings'), value: 'shippings' },
  { title: t('ai_table_detail_shippings'), value: 'detail_shippings' },
  { title: t('ai_table_warehouse_balances'), value: 'warehouse_balances' },
  { title: t('supplier_invoices'), value: 'supplier_invoices' },
  { title: t('client_invoices'), value: 'client_invoices' },
]);

const metricTypeOptions = [
  { title: 'SUM', value: 'sum' },
  { title: 'COUNT', value: 'count' },
  { title: 'AVG', value: 'avg' },
  { title: 'MAX', value: 'max' },
  { title: 'MIN', value: 'min' },
];

const scopeOptions = computed(() => [
  { title: t('ai_scope_daily'), value: 'daily' },
  { title: t('ai_scope_monthly'), value: 'monthly' },
  { title: t('ai_scope_yearly'), value: 'yearly' },
  { title: t('ai_scope_all_time'), value: 'all_time' },
]);

const loading = computed(() => store.loadingTriggers);
const triggers = computed(() => store.triggers || []);

const activeCount = computed(() => triggers.value.filter((tr) => tr.is_active).length);
const totalFiredCount = computed(() =>
  triggers.value.reduce((acc, tr) => acc + Number(tr.trigger_count || 0), 0)
);

const filteredTriggers = computed(() => {
  const q = String(searchQuery.value || '').trim().toLowerCase();
  if (!q) return triggers.value;
  return triggers.value.filter((tr) =>
    [tr.title, tr.description, tr.target_table, tr.metric_column, tr.scope]
      .filter(Boolean)
      .some((f) => String(f).toLowerCase().includes(q))
  );
});

const canSubmitNewTrigger = computed(
  () => Boolean(newTrigger.title.trim() && newTrigger.target_table && Number.isFinite(Number(newTrigger.threshold)))
);

async function submitNewTrigger() {
  if (!canSubmitNewTrigger.value) return;
  creating.value = true;
  const created = await store.createTrigger({ ...newTrigger });
  creating.value = false;
  if (created) {
    showCreateForm.value = false;
    newTrigger.title = '';
  }
}

function inferUnit(trigger) {
  if (trigger?.unit) return trigger.unit;
  const col = String(trigger?.metric_column || '').toLowerCase();
  if (/weight|kg|poids/.test(col)) return 'kg';
  if (/price|amount|total|ttc|ht|balance|solde/.test(col) && !/weight|box|count/.test(col)) {
    return main.currency || 'Dh';
  }
  return '';
}

function formatMetricValue(val, trigger) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (!Number.isFinite(num)) return String(val);
  const unit = inferUnit(trigger);
  const formatted = new Intl.NumberFormat(resolvedIntlLocale.value, { maximumFractionDigits: 2 }).format(num);
  return unit ? `${formatted} ${unit}` : formatted;
}

function formatFormula(trigger) {
  const fn = String(trigger.metric_type || 'SUM').toUpperCase();
  const col = trigger.metric_column || '*';
  const op = trigger.operator || '>=';
  const threshold = formatMetricValue(trigger.threshold, trigger);
  return `${fn}(${col}) ${op} ${threshold}`;
}

function formatScope(scope) {
  const map = {
    daily: t('ai_scope_daily'),
    monthly: t('ai_scope_monthly'),
    yearly: t('ai_scope_yearly'),
    all_time: t('ai_scope_all_time'),
  };
  return map[scope] || scope || t('ai_scope_daily');
}

function getStatusColor(trigger) {
  if (!trigger.is_active) return 'grey-darken-1';
  if (trigger.last_triggered_at && computeProgress(trigger) >= 100) return 'warning';
  return 'success';
}

function getStatusIcon(trigger) {
  if (!trigger.is_active) return 'mdi-pause-circle-outline';
  if (trigger.last_triggered_at && computeProgress(trigger) >= 100) return 'mdi-bell-ring';
  return 'mdi-check-circle-outline';
}

function getStatusLabel(trigger) {
  if (!trigger.is_active) return t('ai_trigger_status_paused');
  if (trigger.last_triggered_at && computeProgress(trigger) >= 100) return t('ai_trigger_status_triggered');
  return t('active');
}

function computeProgress(trigger) {
  const threshold = Number(trigger.threshold || 0);
  const current = Number(trigger.last_value || 0);
  if (threshold <= 0) return current > 0 ? 100 : 0;
  const pct = Math.round((current / threshold) * 100);
  return Math.max(0, Math.min(100, pct));
}

function getProgressColor(trigger) {
  if (!trigger.is_active) return 'grey';
  const pct = computeProgress(trigger);
  if (pct >= 100) return 'warning';
  if (pct >= 80) return '#42A5F5';
  return 'success';
}

function formatDateTime(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso);
  return new Intl.DateTimeFormat(resolvedIntlLocale.value, {
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  }).format(d);
}

function toggleLogs(trigger) {
  const id = trigger.id;
  expandedLogs[id] = !expandedLogs[id];
  if (expandedLogs[id] && !store.triggerLogs[id]) {
    store.fetchTriggerLogs(id);
  }
}

function logsFor(triggerId) {
  return store.triggerLogs[triggerId] || [];
}

function confirmDelete(trigger) {
  deleteDialog.trigger = trigger;
  deleteDialog.show = true;
}

async function executeDelete() {
  const trig = deleteDialog.trigger;
  deleteDialog.show = false;
  if (trig) {
    await store.deleteTrigger(trig);
  }
}
</script>

<style scoped>
.ai-triggers-panel {
  min-height: 0;
}

.ai-triggers-panel > * {
  flex-shrink: 0;
}

.ai-trigger-kpi-card {
  transition:
    border-color 180ms cubic-bezier(0.23, 1, 0.32, 1),
    transform 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-trigger-form-card {
  border-color: rgba(66, 165, 245, 0.28) !important;
}

.ai-trigger-card {
  border-color: rgba(66, 165, 245, 0.22) !important;
  transition:
    border-color 200ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 200ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-trigger-formula-box {
  background: rgba(66, 165, 245, 0.07);
  border: 1px solid rgba(66, 165, 245, 0.2);
}

.ai-trigger-log-row {
  background: rgba(var(--v-theme-on-surface), 0.035);
  border: 1px solid rgba(var(--v-theme-on-surface), 0.06);
}

.ai-trigger-btn {
  transition:
    transform 160ms cubic-bezier(0.23, 1, 0.32, 1),
    box-shadow 180ms cubic-bezier(0.23, 1, 0.32, 1);
}

.ai-trigger-btn:active {
  transform: scale(0.97);
}

.text-ai-input :deep(.v-field--focused .v-field__outline) {
  color: #42A5F5 !important;
}

@media (hover: hover) and (pointer: fine) {
  .ai-trigger-card:hover {
    border-color: rgba(66, 165, 245, 0.48) !important;
    box-shadow: 0 6px 20px rgba(21, 101, 192, 0.08);
  }

  .ai-trigger-kpi-card:hover {
    transform: translateY(-1px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-trigger-card,
  .ai-trigger-kpi-card,
  .ai-trigger-btn {
    transition: border-color 150ms ease, box-shadow 150ms ease;
  }

  .ai-trigger-btn:active,
  .ai-trigger-kpi-card:hover {
    transform: none;
  }
}
</style>
