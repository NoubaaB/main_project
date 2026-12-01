<template>
  <v-card class="ai-vue-card rounded-xl border pa-3 pa-sm-4" elevation="0">
    <!-- Loading Skeleton State (Zero CLS, Light/Dark Adaptive per vue-skeleton-loader) -->
    <template v-if="loading">
      <div class="d-flex align-center justify-space-between ga-2 mb-3 flex-wrap">
        <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 160px;">
          <div class="d-flex align-center ga-2">
            <v-progress-circular indeterminate size="14" width="2" color="#42A5F5" />
            <span class="text-caption ai-vue-accent-text font-weight-bold">
              {{ $t('ai_vue_synthesizing_ui') }}
            </span>
          </div>
          <v-skeleton-loader type="heading" width="52%" class="app-skel-cell" />
          <v-skeleton-loader type="text" width="34%" class="app-skel-cell" />
        </div>
        <div class="d-flex align-center ga-2">
          <v-skeleton-loader type="button" width="32" height="28" class="app-skel-cell" />
        </div>
      </div>

      <!-- KPI Skeleton Row -->
      <div class="ai-vue-skel-kpi-grid mb-3">
        <div
          v-for="k in 4"
          :key="'vue-kpi-skel-' + k"
          class="ai-vue-skel-kpi-tile rounded-xl border pa-3 d-flex align-center ga-2"
        >
          <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell flex-shrink-0" />
          <div class="d-flex flex-column ga-2 flex-grow-1" style="min-width: 0;">
            <v-skeleton-loader type="text" width="58%" class="app-skel-cell" />
            <v-skeleton-loader type="heading" width="82%" class="app-skel-cell" />
          </div>
        </div>
      </div>

      <!-- Tabs + Chart Shimmer -->
      <div class="d-flex align-center ga-2 mb-3">
        <v-skeleton-loader type="chip" width="90" height="28" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="90" height="28" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="90" height="28" class="app-skel-cell" />
      </div>
      <v-skeleton-loader type="image" height="250" class="rounded-xl app-skel-transparent" />
    </template>

    <!-- Loaded Interactive UI Block -->
    <template v-else-if="hasBlockContent">
      <!-- Header Toolbar -->
      <div class="d-flex align-start justify-space-between ga-2 mb-3 flex-wrap">
        <div class="d-flex align-start ga-2" style="min-width: 0; flex: 1 1 200px;">
          <div class="ai-vue-header-icon rounded-lg d-flex align-center justify-center flex-shrink-0 mt-0-5">
            <v-icon size="19" color="#42A5F5">{{ resolvedIcon }}</v-icon>
          </div>

          <div style="min-width: 0; flex: 1 1 auto;">
            <div class="d-flex align-center ga-2 flex-wrap">
              <span
                class="text-subtitle-2 font-weight-bold ai-wrap-anywhere"
                dir="auto"
                :title="resolvedTitle"
              >
                {{ resolvedTitle || $t('ai_vue_interactive_ui') }}
              </span>

              <v-chip
                size="x-small"
                color="#42A5F5"
                variant="tonal"
                class="font-weight-bold flex-shrink-0"
              >
                <v-icon start size="12">mdi-lightning-bolt-outline</v-icon>
                {{ $t('ai_vue_interactive_badge') }}
              </v-chip>

              <v-chip
                v-if="resolvedFiscalBadge"
                size="x-small"
                color="#42A5F5"
                variant="outlined"
                class="font-weight-bold flex-shrink-0"
              >
                <v-icon start size="11">mdi-shield-check-outline</v-icon>
                {{ resolvedFiscalBadge }}
              </v-chip>

              <v-chip
                v-if="compiledResult.parsed?.synthesized"
                size="x-small"
                color="#42A5F5"
                variant="text"
                class="font-weight-medium flex-shrink-0 px-1"
              >
                <v-icon start size="12">mdi-auto-fix</v-icon>
                {{ $t('ai_vue_synthesized_badge') }}
              </v-chip>
            </div>

            <div
              v-if="resolvedSubtitle"
              class="text-caption text-medium-emphasis mt-1 ai-wrap-anywhere"
              dir="auto"
            >
              {{ resolvedSubtitle }}
            </div>
          </div>
        </div>

        <!-- Fullscreen -->
        <div class="d-flex align-center ga-1 flex-wrap ai-vue-controls flex-shrink-0">
          <v-btn
            icon
            size="x-small"
            variant="tonal"
            color="#42A5F5"
            rounded="lg"
            :title="$t('fullscreen_view')"
            @click="fullscreenDialog = true"
          >
            <v-icon size="15">mdi-fullscreen</v-icon>
          </v-btn>
        </div>
      </div>

      <!-- Interactive Preview -->
      <div class="ai-vue-preview-container">
        <!-- Injected Sanitized Scoped CSS -->
        <component :is="'style'" v-if="compiledResult.scopedCss">{{ compiledResult.scopedCss }}</component>

        <!-- Error Boundary Fallback (Clean Neutral Alert — No Raw Code Dump) -->
        <v-alert
          v-if="activeRenderError"
          type="warning"
          variant="tonal"
          density="compact"
          rounded="lg"
          border="start"
          icon="mdi-alert-outline"
          class="mb-2"
        >
          <div class="text-caption font-weight-bold">
            {{ $t('ai_vue_render_fallback_title') }}
          </div>
        </v-alert>

        <!-- Live Interactive Render -->
        <div v-else class="ai-vue-preview-stage" :dir="isRtl ? 'rtl' : 'ltr'">
          <component :is="compiledResult.component" :key="compiledResult.renderKey" />
        </div>
      </div>
    </template>

    <!-- Fullscreen Interactive Dialog -->
    <v-dialog v-model="fullscreenDialog" fullscreen scrollable>
      <v-card class="ai-vue-fullscreen-card d-flex flex-column" :dir="isRtl ? 'rtl' : 'ltr'">
        <!-- AI Prompt Module Hero Header (CLAUDE.md gradient) -->
        <div class="ai-vue-fs-hero flex-shrink-0">
          <div class="d-flex align-center justify-space-between ga-3 px-4 py-3 flex-wrap">
            <div class="d-flex align-center ga-3" style="min-width: 0; flex: 1 1 220px;">
              <div class="ai-vue-fs-hero-icon flex-shrink-0">
                <v-icon size="22" color="white">{{ resolvedIcon }}</v-icon>
              </div>
              <div style="min-width: 0; flex: 1 1 auto;">
                <div class="d-flex align-center ga-2 flex-wrap">
                  <span class="text-subtitle-1 font-weight-bold text-white ai-wrap-anywhere" dir="auto">
                    {{ resolvedTitle || $t('ai_vue_interactive_ui') }}
                  </span>
                  <v-chip
                    v-if="resolvedFiscalBadge"
                    size="x-small"
                    variant="outlined"
                    color="white"
                    class="font-weight-bold"
                    style="border-color: rgba(255,255,255,0.4);"
                  >
                    {{ resolvedFiscalBadge }}
                  </v-chip>
                </div>
                <div
                  v-if="resolvedSubtitle"
                  class="text-caption text-white ai-wrap-anywhere"
                  style="opacity: 0.86;"
                  dir="auto"
                >
                  {{ resolvedSubtitle }}
                </div>
              </div>
            </div>

            <div class="d-flex align-center ga-2 flex-shrink-0">
              <v-btn
                icon
                size="small"
                variant="text"
                color="white"
                :title="$t('exit_fullscreen')"
                @click="fullscreenDialog = false"
              >
                <v-icon>mdi-close</v-icon>
              </v-btn>
            </div>
          </div>
        </div>

        <v-card-text class="pa-4 pa-sm-6 flex-grow-1 overflow-y-auto">
          <component :is="'style'" v-if="compiledResult.scopedCss">{{ compiledResult.scopedCss }}</component>
          <v-alert
            v-if="activeRenderError"
            type="warning"
            variant="tonal"
            density="comfortable"
            rounded="lg"
            border="start"
            icon="mdi-alert-outline"
          >
            <div class="font-weight-bold">{{ $t('ai_vue_render_fallback_title') }}</div>
          </v-alert>
          <div v-else class="ai-vue-preview-stage">
            <component :is="compiledResult.component" :key="'fs-' + compiledResult.renderKey" />
          </div>
        </v-card-text>
      </v-card>
    </v-dialog>

    <!-- Rule 5 Built-in Summary Snackbar (active when parent does not intercept @notify) -->
    <v-snackbar
      v-model="localSnackbar.show"
      :timeout="6000"
      location="top right"
      color="surface"
      rounded="lg"
      elevation="12"
      min-width="300"
      max-width="420"
      class="ai-vue-summary-snackbar"
      @update:modelValue="(val) => { if (!val) stopLocalSnackbarTimer(); }"
    >
      <v-progress-linear
        :model-value="localSnackbar.progress"
        :color="localSnackbar.color || '#42A5F5'"
        height="3"
        class="mb-2"
        rounded
      />
      <div class="d-flex align-center mb-1">
        <v-icon
          :color="localSnackbar.color === 'warning' ? 'warning' : (localSnackbar.color === 'error' ? 'error' : '#42A5F5')"
          class="mr-2 flex-shrink-0"
        >
          {{ localSnackbar.color === 'warning' ? 'mdi-alert-outline' : (localSnackbar.color === 'error' ? 'mdi-alert-circle' : 'mdi-check-circle') }}
        </v-icon>
        <span class="text-subtitle-2 font-weight-bold ai-wrap-anywhere">
          {{ localSnackbar.title }}
        </span>
      </div>
      <v-divider v-if="localSnackbar.detail" class="mb-2" />
      <div v-if="localSnackbar.detail" class="text-caption text-medium-emphasis ai-wrap-anywhere">
        {{ localSnackbar.detail }}
      </div>
      <template #actions>
        <v-btn variant="text" size="small" icon="mdi-close" @click="closeLocalSnackbar" />
      </template>
    </v-snackbar>
  </v-card>
</template>

<script setup>
import { computed, getCurrentInstance, onBeforeUnmount, onErrorCaptured, reactive, ref, watch } from 'vue';
import * as vuetifyComponents from 'vuetify/components';
import * as vuetifyDirectives from 'vuetify/directives';
import VueApexCharts from 'vue3-apexcharts';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useMain } from '@/stores/Main';
import { useCompanySettings } from '@/stores/CompanySettings';
import { compileAiVueComponent, registerAiVueRuntime } from '@/utils/aiVueCompiler';

registerAiVueRuntime({
  components: vuetifyComponents,
  directives: vuetifyDirectives,
  apexchart: VueApexCharts,
  useMain,
  useCompanySettings,
  useRouter,
});

const props = defineProps({
  block: {
    type: [Object, String],
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
  fiscalBadge: {
    type: String,
    default: '',
  },
});

const emit = defineEmits(['follow-up', 'navigate', 'notify']);

const { t } = useI18n();
const main = useMain();
const instance = getCurrentInstance();

const fullscreenDialog = ref(false);
const runtimeError = ref('');

const localSnackbar = reactive({
  show: false,
  title: '',
  detail: '',
  color: '#42A5F5',
  progress: 100,
});
let snackbarTimer = null;

function stopLocalSnackbarTimer() {
  if (snackbarTimer) {
    clearInterval(snackbarTimer);
    snackbarTimer = null;
  }
}

function closeLocalSnackbar() {
  localSnackbar.show = false;
  stopLocalSnackbarTimer();
}

function showLocalSnackbar(payload) {
  stopLocalSnackbarTimer();
  localSnackbar.title = payload?.title || t('ai_vue_interactive_ui');
  localSnackbar.detail = payload?.detail || '';
  localSnackbar.color = payload?.color || '#42A5F5';
  localSnackbar.progress = 100;
  localSnackbar.show = true;
  snackbarTimer = setInterval(() => {
    localSnackbar.progress -= 1.67;
    if (localSnackbar.progress <= 0) {
      closeLocalSnackbar();
    }
  }, 100);
}

function handleHostNotify(payload) {
  const normalized = {
    title: payload?.title || t('ai_vue_interactive_ui'),
    detail: payload?.detail || '',
    color: payload?.color || '#42A5F5',
  };
  emit('notify', normalized);
  const hasParentListener = Boolean(instance?.vnode?.props?.onNotify);
  if (!hasParentListener) {
    showLocalSnackbar(normalized);
  }
}

function handleHostFollowUp(prompt) {
  const clean = String(prompt || '').trim();
  if (!clean) return;
  fullscreenDialog.value = false;
  emit('follow-up', clean);
}

function handleHostNavigate(path) {
  const clean = String(path || '').trim();
  if (!clean) return;
  fullscreenDialog.value = false;
  emit('navigate', clean);
}

const isRtl = computed(() => {
  if (typeof document !== 'undefined' && document.documentElement?.dir === 'rtl') return true;
  return (main.lang?.code || 'en') === 'ar';
});

const compiledResult = computed(() => {
  if (props.loading || !props.block) {
    return {
      component: null,
      compileError: null,
      sanitizedTemplate: '',
      scopedCss: '',
      scopeClass: '',
      sourceCode: '',
      parsed: { title: '', subtitle: '', icon: 'mdi-view-dashboard-outline', synthesized: false },
      warnings: [],
      renderKey: 'ai-vue-empty',
    };
  }
  return compileAiVueComponent(props.block, {
    components: vuetifyComponents,
    directives: vuetifyDirectives,
    apexchart: VueApexCharts,
    useMain,
    useCompanySettings,
    useRouter,
    fiscalBadge: props.fiscalBadge,
    t,
    onFollowUp: handleHostFollowUp,
    onNavigate: handleHostNavigate,
    onNotify: handleHostNotify,
  });
});

watch(
  () => props.block,
  () => {
    runtimeError.value = '';
  }
);

onErrorCaptured((err) => {
  runtimeError.value = err?.message || String(err || 'Runtime render error');
  return false;
});

onBeforeUnmount(() => {
  stopLocalSnackbarTimer();
});

const activeRenderError = computed(() => compiledResult.value.compileError || runtimeError.value || '');

const hasBlockContent = computed(() => Boolean(props.block && (compiledResult.value.sourceCode || compiledResult.value.sanitizedTemplate || compiledResult.value.compileError)));

const resolvedTitle = computed(() => compiledResult.value.parsed?.title || (typeof props.block === 'object' ? props.block?.title : '') || '');
const resolvedSubtitle = computed(() => compiledResult.value.parsed?.subtitle || (typeof props.block === 'object' ? props.block?.subtitle : '') || '');
const resolvedIcon = computed(() => {
  const raw = compiledResult.value.parsed?.icon || (typeof props.block === 'object' ? props.block?.icon : '') || 'mdi-view-dashboard-outline';
  const trimmed = String(raw).trim();
  if (!/^mdi-[a-z0-9-]+$/i.test(trimmed) || trimmed.toLowerCase() === 'mdi-vuejs') {
    return 'mdi-view-dashboard-outline';
  }
  return trimmed;
});
const resolvedFiscalBadge = computed(() => props.fiscalBadge || compiledResult.value.parsed?.fiscalBadge || '');
</script>

<style scoped>
.ai-vue-card {
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  background: rgb(var(--v-theme-surface));
  min-width: 0;
  overflow: hidden;
  transition: border-color 180ms ease;
}

.ai-vue-card:hover {
  border-color: rgba(66, 165, 245, 0.42) !important;
}

.ai-vue-accent-text {
  color: #42A5F5 !important;
}

.ai-vue-header-icon {
  width: 32px;
  height: 32px;
  background: rgba(66, 165, 245, 0.12);
  border: 1px solid rgba(66, 165, 245, 0.22);
}

.ai-vue-preview-container,
.ai-vue-preview-stage {
  min-width: 0;
  width: 100%;
  overflow-x: auto;
}

/* Uniform AddCharge-style input harmony inside dynamic interactive UI */
.ai-vue-preview-stage :deep(.v-field--variant-outlined) {
  border-radius: 24px;
}

.ai-vue-preview-stage :deep(.v-table) {
  background: transparent;
}

.ai-vue-fs-hero {
  background: linear-gradient(135deg, #1565C0 0%, #1E88E5 40%, #42A5F5 100%);
  color: #ffffff;
}

.ai-vue-fs-hero-icon {
  width: 40px;
  height: 40px;
  border-radius: 11px;
  background: rgba(255, 255, 255, 0.18);
  backdrop-filter: blur(6px);
  border: 1px solid rgba(255, 255, 255, 0.25);
  display: flex;
  align-items: center;
  justify-content: center;
}

.ai-vue-skel-kpi-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 8px;
}

.ai-vue-skel-kpi-tile {
  background: rgba(var(--v-theme-on-surface), 0.025);
  border-color: rgba(var(--v-border-color), var(--v-border-opacity)) !important;
  min-width: 0;
}

.ai-vue-card :deep(.app-skel-cell.v-skeleton-loader),
.ai-vue-card :deep(.app-skel-transparent.v-skeleton-loader) {
  background: transparent !important;
}

.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__bone),
.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__text),
.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__heading),
.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__chip),
.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__button),
.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__avatar),
.ai-vue-card :deep(.app-skel-transparent .v-skeleton-loader__image) {
  margin: 0 !important;
}

.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__avatar) {
  width: 100% !important;
  height: 100% !important;
  min-width: 100% !important;
  min-height: 100% !important;
}

.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__text) {
  height: 12px !important;
  border-radius: 6px !important;
}

.ai-vue-card :deep(.app-skel-cell .v-skeleton-loader__heading) {
  height: 18px !important;
  border-radius: 8px !important;
}

.ai-wrap-anywhere {
  overflow-wrap: anywhere;
  word-break: normal;
}
</style>

<style>
.ai-vue-summary-snackbar {
  z-index: 100008 !important;
}
</style>
