<template>
  <!-- Hero Quick KPI Badges Skeleton -->
  <div v-if="variant === 'hero-badges'" v-bind="$attrs" class="d-flex align-center ga-2 flex-wrap">
    <div
      v-for="i in count"
      :key="'hero-skel-' + i"
      class="wh-hero-kpi-skel d-flex flex-column align-center justify-center"
    >
      <v-skeleton-loader type="text" width="68" height="15" class="app-skel-cell wh-hero-bone mx-auto mb-1" />
      <v-skeleton-loader type="text" width="52" height="10" class="app-skel-cell wh-hero-bone mx-auto" />
    </div>
  </div>

  <!-- 4-Card KPI Strip Skeleton (Zero CLS: min-height 118px, 40x40 rounded-12px icon) -->
  <v-row v-else-if="variant === 'kpi-strip'" v-bind="$attrs" dense>
    <v-col v-for="i in count" :key="'kpi-skel-' + i" cols="12" sm="6" lg="3">
      <v-card class="rounded-xl border app-skel-card wh-skel-kpi-card h-100" elevation="0">
        <div class="d-flex align-start justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
            <v-skeleton-loader
              type="avatar"
              width="40"
              height="40"
              class="app-skel-cell wh-skel-icon-sq flex-shrink-0"
            />
            <div class="flex-grow-1 min-w-0">
              <v-skeleton-loader type="text" width="72%" height="11" class="app-skel-cell mb-1" />
              <v-skeleton-loader type="heading" width="88%" height="22" class="app-skel-cell" />
            </div>
          </div>
          <v-skeleton-loader type="chip" width="54" height="20" class="app-skel-cell wh-skel-chip flex-shrink-0" />
        </div>
        <v-skeleton-loader type="text" width="100%" height="6" class="app-skel-cell wh-skel-bar mb-2" />
        <div class="d-flex align-center justify-space-between ga-2">
          <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell wh-skel-chip" />
          <v-skeleton-loader type="text" width="76" height="12" class="app-skel-cell" />
        </div>
      </v-card>
    </v-col>
  </v-row>

  <!-- Chamber / Partner Accordion List Skeleton -->
  <div v-else-if="variant === 'chamber-list' || variant === 'partner-list'" v-bind="$attrs" class="d-flex flex-column ga-3">
    <v-card
      v-for="i in count"
      :key="'list-skel-' + i"
      class="rounded-2xl border pa-3 pa-md-4 app-skel-card"
      elevation="0"
      style="min-height: 76px;"
    >
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
          <v-skeleton-loader
            type="avatar"
            width="38"
            height="38"
            class="app-skel-cell wh-skel-icon-sq-sm flex-shrink-0"
          />
          <div class="flex-grow-1" style="max-width: 280px;">
            <v-skeleton-loader type="text" width="75%" height="14" class="app-skel-cell mb-1" />
            <v-skeleton-loader type="text" width="52%" height="11" class="app-skel-cell" />
          </div>
        </div>
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-skeleton-loader type="chip" width="78" height="24" class="app-skel-cell wh-skel-chip" />
          <v-skeleton-loader type="chip" width="94" height="24" class="app-skel-cell wh-skel-chip" />
          <v-skeleton-loader type="chip" width="108" height="24" class="app-skel-cell wh-skel-chip" />
        </div>
      </div>
    </v-card>
  </div>

  <!-- Inline Table Rows Skeleton (Vue 3 fragment: renders <tr> directly inside <tbody>) -->
  <template v-else-if="variant === 'lot-rows'">
    <tr v-for="r in count" :key="'lot-row-skel-' + r" class="app-skeleton-table-row">
      <td>
        <v-skeleton-loader type="chip" width="92" height="22" class="app-skel-cell wh-skel-chip" />
      </td>
      <td>
        <v-skeleton-loader type="text" width="110" height="12" class="app-skel-cell" />
      </td>
      <td>
        <v-skeleton-loader type="text" width="144" height="12" class="app-skel-cell" />
      </td>
      <td class="text-right">
        <v-skeleton-loader type="text" width="48" height="12" class="app-skel-cell ml-auto" />
      </td>
      <td class="text-right">
        <v-skeleton-loader type="text" width="72" height="12" class="app-skel-cell ml-auto" />
      </td>
      <td v-if="columns >= 8" class="text-right">
        <v-skeleton-loader type="chip" width="84" height="22" class="app-skel-cell wh-skel-chip ml-auto" />
      </td>
      <td v-if="columns >= 9" class="text-right">
        <v-skeleton-loader type="text" width="68" height="12" class="app-skel-cell ml-auto" />
      </td>
      <td class="text-right">
        <v-skeleton-loader type="text" width="80" height="12" class="app-skel-cell ml-auto" />
      </td>
      <td class="text-center">
        <div class="d-flex align-center justify-center ga-1">
          <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell wh-skel-avatar-exact" />
          <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell wh-skel-avatar-exact" />
          <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell wh-skel-avatar-exact" />
        </div>
      </td>
    </tr>
  </template>

  <!-- Generic Data Table Rows Skeleton (Vue 3 fragment: renders <tr> directly inside <tbody>) -->
  <template v-else-if="variant === 'table'">
    <tr v-for="r in count" :key="'tbl-row-skel-' + r" class="app-skeleton-table-row">
      <template v-if="headers && headers.length">
        <td
          v-for="h in headers"
          :key="'tbl-cell-skel-' + r + '-' + h.key"
          :class="h.align === 'right' ? 'text-right' : (h.align === 'center' ? 'text-center' : '')"
        >
          <div v-if="h.key === 'actions'" class="d-flex align-center justify-center ga-1">
            <v-skeleton-loader
              v-for="a in 3"
              :key="'tbl-act-' + r + '-' + a"
              type="avatar"
              width="24"
              height="24"
              class="app-skel-cell wh-skel-avatar-exact"
            />
          </div>
          <v-skeleton-loader
            v-else-if="h.key === 'expand'"
            type="avatar"
            width="22"
            height="22"
            class="app-skel-cell wh-skel-avatar-exact mx-auto"
          />
          <v-skeleton-loader
            v-else
            :type="resolveHeaderSkeletonType(h.key)"
            :width="resolveHeaderSkeletonWidth(h.key)"
            :height="resolveHeaderSkeletonType(h.key) === 'chip' ? 22 : 12"
            :class="[
              'app-skel-cell',
              resolveHeaderSkeletonType(h.key) === 'chip' ? 'wh-skel-chip' : '',
              h.align === 'right' ? 'ml-auto' : (h.align === 'center' ? 'mx-auto' : '')
            ]"
          />
        </td>
      </template>
      <template v-else>
        <td
          v-for="c in columns"
          :key="'tbl-col-skel-' + r + '-' + c"
          :class="c === columns ? 'text-center' : (c >= columns - 2 && columns >= 6 ? 'text-right' : '')"
        >
          <v-skeleton-loader
            :type="c === 2 || c === columns ? 'chip' : 'text'"
            :width="c === 1 ? 84 : (c === 2 ? 78 : (c === columns ? 82 : (c >= columns - 2 && columns >= 6 ? 72 : 112)))"
            :height="c === 2 || c === columns ? 22 : 12"
            :class="[
              'app-skel-cell',
              c === 2 || c === columns ? 'wh-skel-chip' : '',
              c === columns ? 'mx-auto' : (c >= columns - 2 && columns >= 6 ? 'ml-auto' : '')
            ]"
          />
        </td>
      </template>
    </tr>
  </template>

  <!-- Chart Frame Skeleton -->
  <v-card v-else-if="variant === 'chart'" v-bind="$attrs" class="rounded-xl border pa-4 app-skel-card" elevation="0">
    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
      <v-skeleton-loader type="heading" width="38%" height="20" class="app-skel-cell" />
      <v-skeleton-loader type="button" width="110" height="32" class="app-skel-cell wh-skel-btn" />
    </div>
    <v-skeleton-loader type="image" :height="height" class="rounded-xl app-skel-transparent wh-skel-full-image" />
  </v-card>

  <!-- 2D Floorplan Skeleton -->
  <v-card v-else-if="variant === 'floorplan'" v-bind="$attrs" class="rounded-2xl border pa-4 app-skel-card" elevation="0">
    <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
      <v-skeleton-loader type="heading" width="240" height="20" class="app-skel-cell" />
      <div class="d-flex align-center ga-2 flex-wrap">
        <v-skeleton-loader
          v-for="p in 3"
          :key="'fp-pill-' + p"
          type="chip"
          width="96"
          height="24"
          class="app-skel-cell wh-skel-chip"
        />
      </div>
    </div>
    <v-skeleton-loader type="image" :height="height" class="rounded-xl app-skel-transparent wh-skel-full-image" />
  </v-card>

  <!-- Timeline / Pedigree Skeleton -->
  <div v-else-if="variant === 'timeline'" v-bind="$attrs" class="d-flex flex-column">
    <div
      v-for="i in count"
      :key="'tl-skel-' + i"
      class="d-flex align-start justify-space-between ga-3 py-3 border-b"
    >
      <div class="d-flex align-start ga-3 flex-grow-1 min-w-0">
        <v-skeleton-loader
          type="avatar"
          width="36"
          height="36"
          class="app-skel-cell wh-skel-avatar-exact flex-shrink-0"
        />
        <div class="flex-grow-1 min-w-0">
          <div class="d-flex align-center ga-2 mb-1">
            <v-skeleton-loader type="text" width="38%" height="14" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="64" height="20" class="app-skel-cell wh-skel-chip" />
          </div>
          <v-skeleton-loader type="text" width="68%" height="12" class="app-skel-cell" />
        </div>
      </div>
      <div class="d-flex flex-column align-end ga-1 flex-shrink-0">
        <v-skeleton-loader type="text" width="76" height="14" class="app-skel-cell ml-auto" />
        <v-skeleton-loader type="text" width="58" height="11" class="app-skel-cell ml-auto" />
      </div>
    </div>
  </div>
</template>

<script setup>
defineOptions({
  name: 'WarehouseWorkspaceSkeleton',
  inheritAttrs: false,
});

defineProps({
  variant: {
    type: String,
    default: 'kpi-strip',
    validator: (v) => [
      'hero-badges',
      'kpi-strip',
      'chamber-list',
      'partner-list',
      'lot-rows',
      'table',
      'chart',
      'floorplan',
      'timeline',
    ].includes(v),
  },
  count: {
    type: Number,
    default: 4,
  },
  columns: {
    type: Number,
    default: 8,
  },
  height: {
    type: [Number, String],
    default: 320,
  },
  headers: {
    type: Array,
    default: () => [],
  },
});

function resolveHeaderSkeletonType(key = '') {
  if (key === 'expand') return 'avatar';
  if (key === 'actions') return 'button';
  if (
    key.includes('status') ||
    key.includes('lot') ||
    key.includes('number') ||
    key.includes('chamber') ||
    key.includes('direction') ||
    key.includes('source')
  ) {
    return 'chip';
  }
  return 'text';
}

function resolveHeaderSkeletonWidth(key = '') {
  if (key === 'expand') return 22;
  if (key === 'actions') return 84;
  if (key.includes('lot') || key.includes('number')) return 96;
  if (key.includes('status') || key.includes('direction')) return 78;
  if (key.includes('chamber')) return 92;
  if (key.includes('boxes')) return 58;
  if (key.includes('weight') || key.includes('valuation')) return 78;
  return 110;
}
</script>

<style scoped>
.wh-hero-kpi-skel {
  background: rgba(255, 255, 255, 0.14);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255, 255, 255, 0.22);
  border-radius: 12px;
  padding: 6px 13px;
  min-width: 104px;
  min-height: 46px;
}

.wh-hero-bone :deep(.v-skeleton-loader__text) {
  background: rgba(255, 255, 255, 0.28) !important;
  height: 100% !important;
  border-radius: 6px !important;
}

.wh-skel-kpi-card {
  border-radius: 16px !important;
  padding: 14px 16px;
  min-height: 118px;
}

.wh-skel-icon-sq :deep(.v-skeleton-loader__avatar) {
  width: 40px !important;
  min-width: 40px !important;
  max-width: 40px !important;
  height: 40px !important;
  min-height: 40px !important;
  max-height: 40px !important;
  border-radius: 12px !important;
  margin: 0 !important;
}

.wh-skel-icon-sq-sm :deep(.v-skeleton-loader__avatar) {
  width: 38px !important;
  min-width: 38px !important;
  max-width: 38px !important;
  height: 38px !important;
  min-height: 38px !important;
  max-height: 38px !important;
  border-radius: 10px !important;
  margin: 0 !important;
}

.wh-skel-avatar-exact :deep(.v-skeleton-loader__avatar) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 50% !important;
  margin: 0 !important;
}

.wh-skel-chip :deep(.v-skeleton-loader__chip) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 9999px !important;
  margin: 0 !important;
}

.wh-skel-btn :deep(.v-skeleton-loader__button) {
  width: 100% !important;
  min-width: 0 !important;
  max-width: 100% !important;
  height: 100% !important;
  min-height: 0 !important;
  max-height: 100% !important;
  border-radius: 8px !important;
  margin: 0 !important;
}

.wh-skel-bar :deep(.v-skeleton-loader__text) {
  height: 6px !important;
  border-radius: 9999px !important;
  margin: 0 !important;
}

.wh-skel-full-image :deep(.v-skeleton-loader__image) {
  width: 100% !important;
  height: 100% !important;
  border-radius: inherit !important;
  margin: 0 !important;
}
</style>
