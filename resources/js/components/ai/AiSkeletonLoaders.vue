<template>
  <!-- 1. MODEL LOADING SKELETON / PROGRESS PILL -->
  <div v-if="variant === 'model-loading'" class="ai-skel-model-pill d-flex align-center ga-2 px-3 py-2 rounded-pill border">
    <v-skeleton-loader type="avatar" class="app-skel-cell ai-skel-orb-sm flex-shrink-0" />
    <div class="d-flex flex-column flex-grow-1 min-w-0" style="gap: 4px;">
      <div class="d-flex align-center ga-2 min-w-0">
        <v-skeleton-loader type="text" width="104" class="app-skel-cell ai-skel-text-10 flex-shrink-0" />
        <span v-if="label" class="text-caption font-weight-medium text-truncate" style="color: #42A5F5; max-width: 160px;">
          {{ label }}
        </span>
      </div>
      <v-progress-linear
        indeterminate
        color="#42A5F5"
        height="2"
        rounded
        class="ai-skel-progress"
      />
    </div>
    <v-skeleton-loader type="chip" width="46" height="18" class="app-skel-cell ai-skel-pill-18 flex-shrink-0" />
  </div>

  <!-- 2. CONVERSATION HISTORY SIDEBAR SKELETON -->
  <div v-else-if="variant === 'history'" class="ai-skel-history pa-1">
    <div
      v-for="n in count"
      :key="'hist-skel-' + n"
      class="ai-skel-history-item d-flex align-center ga-3 pa-3 mb-2 rounded-xl border"
    >
      <v-skeleton-loader type="avatar" class="app-skel-cell ai-skel-avatar-sm flex-shrink-0" />
      <div class="flex-grow-1 min-w-0 d-flex flex-column" style="gap: 6px;">
        <v-skeleton-loader
          type="text"
          :width="n % 2 === 0 ? '84%' : '68%'"
          class="app-skel-cell ai-skel-text-12"
        />
        <v-skeleton-loader
          type="text"
          width="48%"
          class="app-skel-cell ai-skel-text-8"
        />
      </div>
      <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell ai-skel-btn-24 flex-shrink-0" />
    </div>
  </div>

  <!-- 3. CHAIN OF THOUGHT (CoT) REASONING SKELETON (Mirrors .ai-cot-panel) -->
  <div v-else-if="variant === 'cot'" class="ai-skel-cot rounded-xl pa-3 mb-3">
    <div class="d-flex align-center justify-space-between ga-2 mb-3">
      <div class="d-flex align-center ga-2 min-w-0">
        <div class="ai-skel-pulse-orb" />
        <v-skeleton-loader type="chip" width="136" height="22" class="app-skel-cell ai-skel-pill-22" />
      </div>
      <v-skeleton-loader type="chip" width="64" height="20" class="app-skel-cell ai-skel-pill-20 flex-shrink-0" />
    </div>
    <div class="d-flex flex-column pl-1" style="gap: 8px;">
      <v-skeleton-loader type="text" width="92%" class="app-skel-cell ai-skel-text-10" />
      <v-skeleton-loader type="text" width="78%" class="app-skel-cell ai-skel-text-10" />
      <v-skeleton-loader type="text" width="60%" class="app-skel-cell ai-skel-text-10" />
    </div>
  </div>

  <!-- 4. ANSWER STREAMING / MARKDOWN BUBBLE SKELETON (Mirrors Prose + 3 KPIs) -->
  <div v-else-if="variant === 'answer'" class="ai-skel-answer">
    <div class="d-flex flex-column mb-4" style="gap: 8px;">
      <v-skeleton-loader type="text" width="96%" class="app-skel-cell ai-skel-text-12" />
      <v-skeleton-loader type="text" width="88%" class="app-skel-cell ai-skel-text-12" />
      <v-skeleton-loader type="text" width="72%" class="app-skel-cell ai-skel-text-12" />
    </div>
    <v-row dense class="ma-0">
      <v-col v-for="k in 3" :key="'ans-kpi-' + k" cols="12" sm="4">
        <div class="ai-skel-surface pa-3 rounded-xl border d-flex flex-column" style="gap: 8px;">
          <v-skeleton-loader type="text" width="56%" class="app-skel-cell ai-skel-text-10" />
          <v-skeleton-loader type="heading" width="76%" class="app-skel-cell ai-skel-heading-18" />
          <v-skeleton-loader type="text" width="42%" class="app-skel-cell ai-skel-text-8" />
        </div>
      </v-col>
    </v-row>
  </div>

  <!-- 5. CHART SKELETON (Matches AiApexChart exact height = zero CLS) -->
  <v-card v-else-if="variant === 'chart'" class="rounded-xl border pa-4 ai-skel-card app-skel-transparent" elevation="0">
    <div class="d-flex align-center justify-space-between mb-3 ga-2">
      <v-skeleton-loader type="heading" width="42%" class="app-skel-cell ai-skel-heading-18" />
      <div class="d-flex align-center ga-2 flex-shrink-0">
        <v-skeleton-loader type="chip" width="72" height="22" class="app-skel-cell ai-skel-pill-22" />
        <v-skeleton-loader type="button" width="84" height="28" class="app-skel-cell ai-skel-btn-28" />
      </div>
    </div>
    <v-skeleton-loader
      type="image"
      :height="chartHeight"
      class="rounded-xl app-skel-transparent w-100"
    />
    <div class="d-flex align-center justify-center ga-3 mt-3">
      <v-skeleton-loader
        v-for="l in 3"
        :key="'leg-' + l"
        type="chip"
        width="68"
        height="18"
        class="app-skel-cell ai-skel-pill-18"
      />
    </div>
  </v-card>

  <!-- 6. DATA TABLE SKELETON (app-skeleton-table-row) -->
  <v-card v-else-if="variant === 'table'" class="rounded-xl border pa-4 ai-skel-card app-skel-transparent" elevation="0">
    <div class="d-flex align-center justify-space-between mb-3 ga-2">
      <v-skeleton-loader type="heading" width="36%" class="app-skel-cell ai-skel-heading-18" />
      <v-skeleton-loader type="heading" width="160" height="32" class="rounded-pill app-skel-input ai-skel-heading-32" />
    </div>
    <v-table density="compact" class="app-skel-transparent">
      <thead>
        <tr>
          <th v-for="c in 4" :key="'th-' + c">
            <v-skeleton-loader type="text" :width="c === 1 ? '60%' : '75%'" class="app-skel-cell ai-skel-text-10" />
          </th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="r in count" :key="'tr-' + r" class="app-skeleton-table-row">
          <td>
            <v-skeleton-loader type="chip" width="72" height="22" class="app-skel-cell ai-skel-pill-22" />
          </td>
          <td>
            <v-skeleton-loader type="text" width="85%" class="app-skel-cell ai-skel-text-12" />
          </td>
          <td>
            <v-skeleton-loader type="text" width="68%" class="app-skel-cell ai-skel-text-12" />
          </td>
          <td class="text-right">
            <v-skeleton-loader type="text" width="62%" class="app-skel-cell ai-skel-text-12 ml-auto" />
          </td>
        </tr>
      </tbody>
    </v-table>
  </v-card>

  <!-- 7. EXCEL PARSING SKELETON -->
  <div v-else-if="variant === 'excel'" class="ai-skel-excel rounded-xl pa-3 border mb-3">
    <div class="d-flex align-center justify-space-between mb-2 ga-2">
      <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
        <v-skeleton-loader type="avatar" class="app-skel-cell ai-skel-avatar-sm flex-shrink-0" />
        <div class="flex-grow-1 min-w-0 d-flex flex-column" style="gap: 6px;">
          <v-skeleton-loader type="text" width="180" class="app-skel-cell ai-skel-text-12" />
          <div class="d-flex align-center ga-2">
            <span v-if="label" class="text-caption font-weight-medium text-truncate" style="color: #42A5F5;">{{ label }}</span>
            <v-skeleton-loader type="text" width="70" class="app-skel-cell ai-skel-text-8" />
          </div>
        </div>
      </div>
      <div class="d-flex align-center ga-2 flex-shrink-0">
        <v-skeleton-loader type="chip" width="64" height="22" class="app-skel-cell ai-skel-pill-22" />
        <v-skeleton-loader type="chip" width="54" height="22" class="app-skel-cell ai-skel-pill-22" />
      </div>
    </div>
    <v-progress-linear
      :model-value="progress > 0 ? progress : undefined"
      :indeterminate="progress <= 0"
      color="#42A5F5"
      height="3"
      rounded
    />
  </div>

  <!-- 8. TRIGGERS & WATCHERS PANEL SKELETON -->
  <div v-else-if="variant === 'triggers'" class="ai-skel-triggers">
    <v-row dense class="mb-3">
      <v-col v-for="k in 3" :key="'trig-kpi-' + k" cols="12" sm="4">
        <div class="ai-skel-surface pa-3 rounded-xl border d-flex flex-column" style="gap: 8px;">
          <v-skeleton-loader type="text" width="60%" class="app-skel-cell ai-skel-text-10" />
          <v-skeleton-loader type="heading" width="45%" class="app-skel-cell ai-skel-heading-18" />
        </div>
      </v-col>
    </v-row>
    <v-card
      v-for="t in count"
      :key="'trig-card-' + t"
      class="rounded-xl border pa-4 mb-3 app-skel-transparent"
      elevation="0"
    >
      <div class="d-flex align-center justify-space-between ga-2 mb-3">
        <div class="d-flex align-center ga-2 flex-grow-1 min-w-0">
          <v-skeleton-loader type="chip" width="76" height="22" class="app-skel-cell ai-skel-pill-22 flex-shrink-0" />
          <v-skeleton-loader type="heading" width="46%" class="app-skel-cell ai-skel-heading-18" />
        </div>
        <div class="d-flex align-center ga-2 flex-shrink-0">
          <v-skeleton-loader type="button" width="28" height="28" class="app-skel-cell ai-skel-btn-28" />
          <v-skeleton-loader type="button" width="28" height="28" class="app-skel-cell ai-skel-btn-28" />
          <v-skeleton-loader type="button" width="28" height="28" class="app-skel-cell ai-skel-btn-28" />
        </div>
      </div>
      <v-skeleton-loader type="chip" width="68%" height="22" class="app-skel-cell ai-skel-pill-22 mb-3" />
      <div class="d-flex align-center justify-space-between ga-2 mb-2">
        <v-skeleton-loader type="text" width="32%" class="app-skel-cell ai-skel-text-10" />
        <v-skeleton-loader type="text" width="28%" class="app-skel-cell ai-skel-text-10" />
      </div>
      <v-skeleton-loader type="text" width="100%" class="app-skel-cell ai-skel-bar-6" />
    </v-card>
  </div>
</template>

<script setup>
defineProps({
  variant: {
    type: String,
    default: 'answer',
    validator: (v) => [
      'model-loading',
      'history',
      'cot',
      'answer',
      'chart',
      'table',
      'excel',
      'triggers',
    ].includes(v),
  },
  count: {
    type: Number,
    default: 4,
  },
  chartHeight: {
    type: [Number, String],
    default: 260,
  },
  progress: {
    type: Number,
    default: 0,
  },
  label: {
    type: String,
    default: '',
  },
});
</script>

<style scoped>
.ai-skel-model-pill {
  min-width: 190px;
  max-width: 290px;
  border-color: rgba(66, 165, 245, 0.28) !important;
  background: rgba(66, 165, 245, 0.08);
}

.ai-skel-cot {
  border: 1px solid rgba(66, 165, 245, 0.24);
  border-left: 3px solid #42A5F5;
  background: rgba(66, 165, 245, 0.04);
}

.ai-skel-excel {
  border-color: rgba(66, 165, 245, 0.25) !important;
  background: rgba(66, 165, 245, 0.04);
}

.ai-skel-history-item {
  border-color: rgba(66, 165, 245, 0.14) !important;
  background: rgba(var(--v-theme-surface), 0.72);
}

.ai-skel-surface {
  border-color: rgba(66, 165, 245, 0.14) !important;
  background: rgba(var(--v-theme-surface), 0.7);
}

.ai-skel-pulse-orb {
  width: 14px;
  height: 14px;
  border-radius: 50%;
  background: linear-gradient(135deg, #1565C0, #42A5F5);
  box-shadow: 0 0 10px rgba(66, 165, 245, 0.55);
  animation: ai-skel-orb-pulse 1.4s ease-in-out infinite;
  flex-shrink: 0;
}

@keyframes ai-skel-orb-pulse {
  0%, 100% {
    transform: scale(0.92);
    opacity: 0.78;
  }
  50% {
    transform: scale(1.1);
    opacity: 1;
  }
}

/* Constrain Vuetify 3 internal skeleton bones so zero overflow or margin bleed occurs */
.ai-skel-orb-sm {
  overflow: hidden;
  height: 16px;
}
.ai-skel-orb-sm :deep(.v-skeleton-loader__avatar) {
  margin: 0 !important;
  width: 16px !important;
  height: 16px !important;
  min-width: 16px !important;
}

.ai-skel-avatar-sm {
  overflow: hidden;
  height: 28px;
}
.ai-skel-avatar-sm :deep(.v-skeleton-loader__avatar) {
  margin: 0 !important;
  width: 28px !important;
  height: 28px !important;
  min-width: 28px !important;
}

.ai-skel-pill-18 {
  overflow: hidden;
  height: 18px;
}
.ai-skel-pill-18 :deep(.v-skeleton-loader__chip) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 18px !important;
  border-radius: 999px !important;
}

.ai-skel-pill-20 {
  overflow: hidden;
  height: 20px;
}
.ai-skel-pill-20 :deep(.v-skeleton-loader__chip) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 20px !important;
  border-radius: 999px !important;
}

.ai-skel-pill-22 {
  overflow: hidden;
  height: 22px;
}
.ai-skel-pill-22 :deep(.v-skeleton-loader__chip) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 22px !important;
  border-radius: 999px !important;
}

.ai-skel-pill-36 :deep(.v-skeleton-loader__heading) {
  margin: 0 !important;
  height: 36px !important;
  border-radius: 999px !important;
}

.ai-skel-btn-24 {
  overflow: hidden;
  height: 24px;
}
.ai-skel-btn-24 :deep(.v-skeleton-loader__button) {
  margin: 0 !important;
  width: 24px !important;
  min-width: 24px !important;
  max-width: 24px !important;
  height: 24px !important;
  border-radius: 8px !important;
}

.ai-skel-btn-28 {
  overflow: hidden;
  height: 28px;
}
.ai-skel-btn-28 :deep(.v-skeleton-loader__button) {
  margin: 0 !important;
  width: 100% !important;
  max-width: 100% !important;
  height: 28px !important;
  border-radius: 8px !important;
}

.ai-skel-heading-18 :deep(.v-skeleton-loader__heading) {
  margin: 0 !important;
  height: 18px !important;
  border-radius: 6px !important;
}

.ai-skel-heading-32 :deep(.v-skeleton-loader__heading) {
  margin: 0 !important;
  height: 32px !important;
  border-radius: 999px !important;
}

.ai-skel-text-12 :deep(.v-skeleton-loader__text) {
  margin: 0 !important;
  height: 12px !important;
  border-radius: 999px !important;
}

.ai-skel-text-10 :deep(.v-skeleton-loader__text) {
  margin: 0 !important;
  height: 10px !important;
  border-radius: 999px !important;
}

.ai-skel-text-8 :deep(.v-skeleton-loader__text) {
  margin: 0 !important;
  height: 8px !important;
  border-radius: 999px !important;
}

.ai-skel-bar-6 :deep(.v-skeleton-loader__text) {
  margin: 0 !important;
  height: 6px !important;
  border-radius: 999px !important;
}

@media (prefers-reduced-motion: reduce) {
  .ai-skel-pulse-orb {
    animation: none !important;
  }
}
</style>
