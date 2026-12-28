<template>
  <v-dialog
    :model-value="modelValue"
    :fullscreen="isCompactViewport"
    :max-width="isCompactViewport ? undefined : 880"
    :width="isCompactViewport ? '100%' : '94vw'"
    scrollable
    :z-index="2650"
    @update:model-value="onDialogToggle"
  >
    <v-card
      class="ai-dialog-surface ai-bk-test-dialog d-flex flex-column overflow-hidden"
      :class="[
        isDark ? 'v-theme--dark' : 'v-theme--light',
        isCompactViewport ? 'rounded-0' : 'rounded-xl',
      ]"
      elevation="12"
    >
      <!-- Hero Header -->
      <div class="ai-dialog-header ai-bk-test-hero d-flex align-center justify-space-between ga-3 flex-shrink-0">
        <div class="d-flex align-center ga-3 min-w-0">
          <div class="ai-bk-test-icon flex-shrink-0">
            <v-icon size="20" color="white">mdi-flask-outline</v-icon>
          </div>
          <div class="min-w-0">
            <div class="text-subtitle-1 font-weight-bold text-white text-truncate">
              {{ $t('ai_bk_test_dialog_title') }}
            </div>
            <div class="text-caption text-white text-truncate" style="opacity: 0.86;">
              {{ rule?.code }} · v{{ version?.version_number }}
            </div>
          </div>
        </div>

        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-chip
            v-if="lastSummary"
            size="small"
            :color="lastSummary.all_passed ? 'success' : 'warning'"
            variant="flat"
            class="font-weight-bold"
          >
            {{ $t('ai_bk_test_summary_badge', { passed: lastSummary.passed, total: lastSummary.total }) }}
          </v-chip>

          <v-btn
            icon="mdi-close"
            size="small"
            variant="text"
            color="white"
            :aria-label="$t('close')"
            @click="closeDialog"
          />
        </div>
      </div>

      <!-- Mode Sub-Tabs -->
      <div class="ai-bk-test-tabs px-4 pt-2 border-b d-flex align-center ga-2 flex-shrink-0">
        <v-btn
          size="small"
          :variant="activeTab === 'fixtures' ? 'flat' : 'text'"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold mb-2"
          :class="{ 'text-white': activeTab === 'fixtures' }"
          prepend-icon="mdi-test-tube"
          @click="activeTab = 'fixtures'"
        >
          {{ $t('ai_bk_test_tab_fixtures') }}
        </v-btn>
        <v-btn
          size="small"
          :variant="activeTab === 'preview' ? 'flat' : 'text'"
          color="#42A5F5"
          rounded="pill"
          class="text-none font-weight-bold mb-2"
          :class="{ 'text-white': activeTab === 'preview' }"
          prepend-icon="mdi-calendar-range"
          @click="activeTab = 'preview'"
        >
          {{ $t('ai_bk_test_tab_preview') }}
        </v-btn>
      </div>

      <!-- Scrollable Body -->
      <v-card-text class="ai-dialog-body ai-scroll-pane pa-4 pa-sm-5">
        <v-alert
          v-if="errorMsg"
          type="error"
          variant="tonal"
          density="compact"
          rounded="lg"
          closable
          class="mb-4 text-caption"
          @click:close="errorMsg = ''"
        >
          {{ errorMsg }}
        </v-alert>

        <!-- TAB 1: Unit Test Fixtures & Sample Variables Calculator -->
        <div v-show="activeTab === 'fixtures'" class="d-flex flex-column ga-4">
          <!-- Fixtures Toolbar -->
          <div class="d-flex align-center justify-space-between flex-wrap ga-2">
            <div class="d-flex align-center ga-2 flex-wrap">
              <v-btn
                v-if="canModifyFixtures"
                size="small"
                variant="tonal"
                color="#42A5F5"
                rounded="pill"
                class="text-none font-weight-bold"
                prepend-icon="mdi-plus"
                @click="addFixture"
              >
                {{ $t('ai_bk_add_fixture') }}
              </v-btn>

              <v-btn
                v-if="canModifyFixtures"
                size="small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="text-white text-none font-weight-bold"
                :loading="bkStore.saving"
                prepend-icon="mdi-content-save-outline"
                @click="handleSaveFixtures"
              >
                {{ $t('ai_bk_save_fixtures') }}
              </v-btn>
            </div>

            <v-btn
              v-if="bkStore.canTest"
              size="small"
              variant="flat"
              color="#42A5F5"
              rounded="pill"
              class="text-white text-none font-weight-bold"
              :loading="bkStore.testing"
              prepend-icon="mdi-play-circle-outline"
              @click="handleRunAllFixtures"
            >
              {{ $t('ai_bk_run_all_tests') }}
            </v-btn>
          </div>

          <!-- Fixtures List -->
          <div v-if="fixtures.length === 0" class="ai-bk-box pa-5 rounded-xl text-center text-caption text-medium-emphasis">
            {{ $t('no_data') }}
          </div>

          <div v-else class="d-flex flex-column ga-3">
            <div
              v-for="(fx, idx) in fixtures"
              :key="`fx-${idx}`"
              class="ai-bk-box pa-3 rounded-xl"
            >
              <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-2">
                <div class="d-flex align-center ga-2">
                  <v-chip size="x-small" color="#42A5F5" variant="tonal" class="font-weight-bold">
                    #{{ idx + 1 }}
                  </v-chip>

                  <v-chip
                    v-if="fixtureRunResult(fx, idx)"
                    size="x-small"
                    :color="fixtureRunResult(fx, idx).passed ? 'success' : 'error'"
                    variant="flat"
                    class="font-weight-bold text-white"
                  >
                    <v-icon start size="12">
                      {{ fixtureRunResult(fx, idx).passed ? 'mdi-check-circle' : 'mdi-close-circle' }}
                    </v-icon>
                    {{ fixtureRunResult(fx, idx).passed ? $t('ai_bk_test_passed') : $t('ai_bk_test_failed') }}
                  </v-chip>
                  <v-chip v-else size="x-small" color="grey" variant="tonal" class="font-weight-medium">
                    {{ $t('ai_bk_test_not_run') }}
                  </v-chip>
                </div>

                <v-btn
                  v-if="canModifyFixtures"
                  icon="mdi-delete-outline"
                  size="x-small"
                  variant="tonal"
                  color="error"
                  :aria-label="$t('remove')"
                  @click="fixtures.splice(idx, 1)"
                />
              </div>

              <v-row dense style="row-gap: 8px;">
                <v-col cols="12" sm="5">
                  <v-text-field
                    v-model="fx.name"
                    :label="$t('ai_bk_fixture_name')"
                    :disabled="!canModifyFixtures"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>

                <v-col cols="12" sm="3">
                  <v-select
                    v-model="fx.expected_status"
                    :items="expectedStatusOptions"
                    item-title="title"
                    item-value="value"
                    :label="$t('ai_bk_fixture_expected_status')"
                    :disabled="!canModifyFixtures"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>

                <v-col cols="6" sm="2">
                  <v-text-field
                    v-model.number="fx.expected_value"
                    type="number"
                    step="any"
                    :label="$t('ai_bk_fixture_expected_value')"
                    :disabled="!canModifyFixtures || fx.expected_status !== 'ok'"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>

                <v-col cols="6" sm="2">
                  <v-text-field
                    v-model.number="fx.tolerance"
                    type="number"
                    step="0.0001"
                    min="0"
                    :label="$t('ai_bk_fixture_tolerance')"
                    :disabled="!canModifyFixtures"
                    variant="outlined"
                    density="compact"
                    rounded
                    color="#42A5F5"
                    hide-details="auto"
                  />
                </v-col>
              </v-row>

              <!-- Mock Variable Inputs -->
              <div class="mt-3 pt-2 border-t">
                <div class="text-caption font-weight-bold text-medium-emphasis mb-2">
                  {{ $t('ai_bk_fixture_mock_inputs') }}
                </div>
                <v-row dense style="row-gap: 8px;">
                  <v-col
                    v-for="v in ruleVariables"
                    :key="`fx-${idx}-${v.name}`"
                    cols="12"
                    sm="4"
                  >
                    <v-text-field
                      v-model="fx.mock_inputs[v.name]"
                      type="number"
                      step="any"
                      :label="v.name"
                      :disabled="!canModifyFixtures"
                      variant="outlined"
                      density="compact"
                      rounded
                      color="#42A5F5"
                      hide-details="auto"
                    />
                  </v-col>
                </v-row>
              </div>

              <!-- Run Result Comparison -->
              <div
                v-if="fixtureRunResult(fx, idx)"
                class="mt-3 pa-2 rounded-lg text-caption d-flex align-center justify-space-between flex-wrap ga-2"
                :class="fixtureRunResult(fx, idx).passed ? 'ai-bk-res-pass' : 'ai-bk-res-fail'"
              >
                <div>
                  <strong>{{ $t('ai_bk_log_result') }}:</strong>
                  <span class="ms-1">
                    {{ fixtureRunResult(fx, idx).actual_value ?? fixtureRunResult(fx, idx).actual_status }}
                    <span v-if="fixtureRunResult(fx, idx).actual_value !== null">{{ version?.unit }}</span>
                  </span>
                </div>
                <div v-if="fixtureRunResult(fx, idx).error" class="text-error">
                  {{ fixtureRunResult(fx, idx).error }}
                </div>
              </div>
            </div>
          </div>

          <v-divider color="#42A5F5" class="my-1" />

          <!-- Ad-hoc Sample Variables Calculator -->
          <div class="ai-bk-box pa-4 rounded-xl">
            <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
              <div class="d-flex align-center ga-2">
                <v-icon size="18" color="#42A5F5">mdi-calculator-variant-outline</v-icon>
                <span class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
                  {{ $t('ai_bk_run_sample_eval') }}
                </span>
              </div>

              <v-btn
                v-if="bkStore.canTest"
                size="small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="text-white text-none font-weight-bold"
                :loading="bkStore.testing"
                prepend-icon="mdi-play"
                @click="handleRunSampleEval"
              >
                {{ $t('ai_bk_run_sample_eval') }}
              </v-btn>
            </div>

            <v-row dense style="row-gap: 8px;">
              <v-col
                v-for="v in ruleVariables"
                :key="`sample-${v.name}`"
                cols="12"
                sm="4"
              >
                <v-text-field
                  v-model="sampleInputs[v.name]"
                  type="number"
                  step="any"
                  :label="v.name"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>
            </v-row>

            <div
              v-if="sampleResult"
              class="mt-3 pa-3 rounded-xl"
              :class="sampleResult.ok ? 'ai-bk-res-pass' : 'ai-bk-res-fail'"
            >
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="text-body-2 font-weight-bold">
                  {{ $t('ai_bk_preview_result') }}:
                  <span class="ms-1">
                    {{ sampleResult.value !== null && sampleResult.value !== undefined ? `${sampleResult.value} ${sampleResult.unit || version?.unit || ''}` : sampleResult.status }}
                  </span>
                </div>
                <v-chip
                  size="x-small"
                  :color="sampleResult.ok ? 'success' : 'error'"
                  variant="flat"
                  class="text-white font-weight-bold"
                >
                  {{ sampleResult.status }}
                </v-chip>
              </div>
              <div v-if="sampleResult.error" class="text-caption mt-1">{{ sampleResult.error }}</div>
              <div v-if="sampleResult.warnings?.length" class="text-caption mt-1">
                <strong>{{ $t('warning') }}:</strong> {{ sampleResult.warnings.join(' | ') }}
              </div>
            </div>
          </div>
        </div>

        <!-- TAB 2: Sample Period Live Preview -->
        <div v-show="activeTab === 'preview'" class="d-flex flex-column ga-4">
          <!-- Source Permission Readiness Banner -->
          <v-alert
            v-if="sourceAccess"
            :type="sourceAccess.allowed ? 'success' : 'warning'"
            variant="tonal"
            density="compact"
            rounded="xl"
            class="text-caption"
          >
            <div class="font-weight-bold">
              {{ sourceAccess.allowed ? $t('ai_bk_source_authorized') : $t('ai_bk_preview_source_denied_title') }}
            </div>
            <div v-if="!sourceAccess.allowed" class="mt-1">
              {{ $t('ai_bk_preview_source_denied_desc') }}
              <span v-if="sourceAccess.missing_permissions?.length" class="font-weight-bold ms-1">
                ({{ sourceAccess.missing_permissions.join(', ') }})
              </span>
            </div>
          </v-alert>

          <div class="ai-bk-box pa-4 rounded-xl">
            <v-row dense style="row-gap: 10px;">
              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="previewForm.date_from"
                  type="date"
                  :label="$t('ai_bk_preview_date_from')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>

              <v-col cols="12" sm="6">
                <v-text-field
                  v-model="previewForm.date_to"
                  type="date"
                  :label="$t('ai_bk_preview_date_to')"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>

              <v-col
                v-for="fltKey in extraAllowedFilters"
                :key="`pf-${fltKey}`"
                cols="12"
                sm="4"
              >
                <v-text-field
                  v-model="previewForm.filters[fltKey]"
                  :label="fltKey"
                  variant="outlined"
                  density="compact"
                  rounded
                  color="#42A5F5"
                  hide-details="auto"
                />
              </v-col>
            </v-row>

            <div class="d-flex justify-end mt-3">
              <v-btn
                v-if="bkStore.canTest"
                size="small"
                variant="flat"
                color="#42A5F5"
                rounded="pill"
                class="text-white text-none font-weight-bold px-4"
                :loading="bkStore.previewing"
                :disabled="!previewForm.date_from || !previewForm.date_to"
                prepend-icon="mdi-database-search-outline"
                @click="handleRunPeriodPreview"
              >
                {{ $t('ai_bk_preview_run_btn') }}
              </v-btn>
            </div>
          </div>

          <!-- Period Preview Response -->
          <div v-if="previewResult" class="ai-bk-box pa-4 rounded-xl">
            <v-alert
              v-if="previewResult.engine_pending"
              color="#42A5F5"
              icon="mdi-information-outline"
              variant="tonal"
              density="compact"
              rounded="lg"
              class="text-caption"
            >
              {{ $t('ai_bk_preview_engine_pending') }}
            </v-alert>

            <v-alert
              v-else-if="previewResult.permission_denied"
              type="error"
              variant="tonal"
              density="compact"
              rounded="lg"
              class="text-caption"
            >
              <div class="font-weight-bold">{{ $t('ai_bk_preview_source_denied_title') }}</div>
              <div>{{ previewResult.message || $t('ai_bk_preview_source_denied_desc') }}</div>
            </v-alert>

            <div v-else class="d-flex flex-column ga-3">
              <div class="d-flex align-center justify-space-between flex-wrap ga-2">
                <div class="text-subtitle-2 font-weight-bold" style="color: #42A5F5;">
                  {{ $t('ai_bk_preview_result') }}
                </div>
                <v-chip
                  size="small"
                  :color="previewResult.ok ? 'success' : 'warning'"
                  variant="flat"
                  class="text-white font-weight-bold"
                >
                  {{ previewResult.value ?? previewResult.status }} {{ previewResult.value !== null && previewResult.value !== undefined ? (previewResult.unit || version?.unit || '') : '' }}
                </v-chip>
              </div>

              <div v-if="previewResult.inputs && Object.keys(previewResult.inputs).length">
                <div class="text-caption font-weight-bold text-medium-emphasis mb-1">
                  {{ $t('ai_bk_preview_inputs') }}
                </div>
                <div class="d-flex flex-wrap ga-2">
                  <v-chip
                    v-for="(val, key) in previewResult.inputs"
                    :key="`pv-in-${key}`"
                    size="small"
                    color="#42A5F5"
                    variant="tonal"
                    class="font-weight-bold"
                  >
                    {{ key }}: {{ val ?? 'null' }}
                  </v-chip>
                </div>
              </div>

              <div v-if="previewResult.warnings?.length" class="text-caption text-warning">
                <strong>{{ $t('ai_bk_preview_warnings') }}:</strong>
                <ul class="ps-4 mt-1">
                  <li v-for="(w, wi) in previewResult.warnings" :key="`pw-${wi}`">{{ w }}</li>
                </ul>
              </div>
            </div>
          </div>
        </div>
      </v-card-text>

      <!-- Footer -->
      <v-divider color="#42A5F5" />
      <v-card-actions class="ai-dialog-footer px-4 py-3 d-flex justify-end flex-shrink-0">
        <v-btn
          size="small"
          variant="tonal"
          color="red-lighten-1"
          rounded="pill"
          class="text-none font-weight-bold px-4"
          @click="closeDialog"
        >
          {{ $t('close') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useDisplay, useTheme } from 'vuetify';
import { useAiBusinessKnowledge } from '@/stores/aiBusinessKnowledge';

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  rule: { type: Object, default: null },
  version: { type: Object, default: null },
  sourceAccess: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'tested']);

const { t } = useI18n();
const theme = useTheme();
const display = useDisplay();
const bkStore = useAiBusinessKnowledge();

const isDark = computed(() => Boolean(theme.global.current.value.dark));
const isCompactViewport = computed(() => display.width.value < 640);

const activeTab = ref('fixtures');
const errorMsg = ref('');
const fixtures = ref([]);
const lastResults = ref([]);
const lastSummary = ref(null);
const sampleInputs = reactive({});
const sampleResult = ref(null);
const previewResult = ref(null);

const previewForm = reactive({
  date_from: '',
  date_to: '',
  filters: {},
});

const ruleVariables = computed(() =>
  Array.isArray(props.version?.variables) ? props.version.variables : []
);

const extraAllowedFilters = computed(() =>
  (Array.isArray(props.version?.allowed_filters) ? props.version.allowed_filters : [])
    .filter((f) => f !== 'date_from' && f !== 'date_to')
);

const canModifyFixtures = computed(() => {
  const status = props.version?.status;
  const editableStatus = status === 'draft' || status === 'rejected';
  const hasPerm = bkStore.canCreate || bkStore.canEdit || bkStore.canTest;
  return Boolean(editableStatus && hasPerm && !props.rule?.is_archived);
});

const expectedStatusOptions = computed(() => [
  { title: 'ok', value: 'ok' },
  { title: t('ai_bk_zero_cannot_calculate'), value: 'cannot_calculate' },
  { title: 'null', value: 'null' },
  { title: t('ai_bk_null_missing_refuses'), value: 'missing_input' },
]);

function initDialogState() {
  activeTab.value = 'fixtures';
  errorMsg.value = '';
  lastResults.value = [];
  lastSummary.value = null;
  sampleResult.value = null;
  previewResult.value = null;

  const today = new Date();
  const ymdToday = today.toISOString().slice(0, 10);
  const firstDay = `${ymdToday.slice(0, 8)}01`;
  previewForm.date_from = firstDay;
  previewForm.date_to = ymdToday;
  previewForm.filters = {};

  Object.keys(sampleInputs).forEach((k) => delete sampleInputs[k]);
  for (const v of ruleVariables.value) {
    sampleInputs[v.name] = '';
  }

  const existing = Array.isArray(props.version?.tests) ? props.version.tests : [];
  fixtures.value = existing.map((fx) => {
    const inputs = {};
    for (const v of ruleVariables.value) {
      const val = fx.mock_inputs?.[v.name];
      inputs[v.name] = val === null || val === undefined ? '' : val;
    }
    return {
      id: fx.id || null,
      name: fx.name || '',
      description: fx.description || '',
      expected_status: fx.expected_status || 'ok',
      expected_value: fx.expected_value ?? null,
      tolerance: fx.tolerance ?? 0.0001,
      mock_inputs: inputs,
      last_run_passed: fx.last_run_passed,
      last_run_actual: fx.last_run_actual,
      last_run_status: fx.last_run_status,
    };
  });
}

watch(
  () => props.modelValue,
  (open) => {
    if (open) initDialogState();
  },
  { immediate: true }
);

function addFixture() {
  const inputs = {};
  for (const v of ruleVariables.value) {
    inputs[v.name] = '';
  }
  fixtures.value.push({
    id: null,
    name: `Fixture #${fixtures.value.length + 1}`,
    description: '',
    expected_status: 'ok',
    expected_value: 0,
    tolerance: 0.01,
    mock_inputs: inputs,
  });
}

function normalizeInputsMap(rawMap) {
  const out = {};
  for (const v of ruleVariables.value) {
    const raw = rawMap?.[v.name];
    out[v.name] = raw === '' || raw === null || raw === undefined ? null : Number(raw);
  }
  return out;
}

function fixtureRunResult(fx, idx) {
  if (lastResults.value.length) {
    return lastResults.value.find((r) => (fx.id && Number(r.test_id) === Number(fx.id)))
      || lastResults.value[idx]
      || null;
  }
  if (fx.last_run_passed !== null && fx.last_run_passed !== undefined) {
    return {
      passed: Boolean(fx.last_run_passed),
      actual_value: fx.last_run_actual,
      actual_status: fx.last_run_status,
    };
  }
  return null;
}

async function handleSaveFixtures() {
  if (!props.version?.id) return;
  errorMsg.value = '';
  const payload = fixtures.value.map((fx) => ({
    name: String(fx.name || '').trim(),
    description: fx.description || null,
    expected_status: fx.expected_status || 'ok',
    expected_value: fx.expected_status === 'ok' ? Number(fx.expected_value ?? 0) : null,
    tolerance: Number(fx.tolerance ?? 0.0001),
    mock_inputs: normalizeInputsMap(fx.mock_inputs),
  }));

  try {
    const res = await bkStore.saveFixtures(props.version.id, payload, 'replace');
    if (Array.isArray(res?.tests)) {
      fixtures.value = res.tests.map((fx) => ({
        ...fx,
        mock_inputs: { ...fx.mock_inputs },
      }));
    }
    emit('tested', res);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleRunAllFixtures() {
  if (!props.version?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.runTests(props.version.id);
    lastResults.value = Array.isArray(res?.results) ? res.results : [];
    lastSummary.value = res?.summary || null;
    emit('tested', res);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleRunSampleEval() {
  if (!props.version?.id) return;
  errorMsg.value = '';
  try {
    const res = await bkStore.runTests(props.version.id, normalizeInputsMap(sampleInputs));
    sampleResult.value = res?.sample_evaluation || null;
    if (Array.isArray(res?.results) && res.results.length) {
      lastResults.value = res.results;
      lastSummary.value = res.summary || null;
    }
    emit('tested', res);
  } catch (err) {
    errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
  }
}

async function handleRunPeriodPreview() {
  if (!props.version?.id) return;
  errorMsg.value = '';
  previewResult.value = null;

  const cleanFilters = {};
  for (const [k, v] of Object.entries(previewForm.filters || {})) {
    if (v !== null && v !== undefined && String(v).trim() !== '') {
      cleanFilters[k] = String(v).trim();
    }
  }

  try {
    const res = await bkStore.previewPeriod(props.version.id, {
      date_from: previewForm.date_from,
      date_to: previewForm.date_to,
      filters: cleanFilters,
    });
    previewResult.value = res;
  } catch (err) {
    if (err?.response?.status === 403 && err?.response?.data) {
      previewResult.value = err.response.data;
    } else {
      errorMsg.value = bkStore.error || err?.response?.data?.message || t('an_error_occurred');
    }
  }
}

function closeDialog() {
  emit('update:modelValue', false);
}

function onDialogToggle(val) {
  if (!val) closeDialog();
}
</script>

<style scoped>
.ai-bk-test-dialog {
  max-height: 92dvh;
}

.ai-bk-test-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  padding: 14px 18px;
}

.ai-bk-test-icon {
  width: 38px;
  height: 38px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.18);
  border: 1px solid rgba(255, 255, 255, 0.28);
  backdrop-filter: blur(6px);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-bk-test-tabs {
  background: var(--ai-surface, #FFFFFF);
  border-bottom-color: var(--ai-border, rgba(21, 101, 192, 0.14)) !important;
}

.v-theme--dark .ai-bk-test-tabs {
  background: var(--ai-surface, #131B2E);
}

.ai-bk-box {
  background: var(--ai-surface, #FFFFFF);
  border: 1px solid var(--ai-border, rgba(21, 101, 192, 0.14));
}

.v-theme--dark .ai-bk-box {
  background: var(--ai-surface, #131B2E);
}

.ai-bk-res-pass {
  background: rgba(16, 185, 129, 0.1);
  border: 1px solid rgba(16, 185, 129, 0.28);
}

.ai-bk-res-fail {
  background: rgba(239, 68, 68, 0.1);
  border: 1px solid rgba(239, 68, 68, 0.28);
}
</style>
