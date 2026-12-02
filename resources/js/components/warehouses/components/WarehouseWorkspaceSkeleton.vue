<template>
  <div class="wh-skel-wrapper">
    <!-- Hero Quick KPI Badges Skeleton -->
    <div v-if="variant === 'hero-badges'" class="d-flex align-center ga-2 flex-wrap">
      <div
        v-for="i in count"
        :key="'hero-skel-' + i"
        class="wh-hero-kpi-skel rounded-xl px-3 py-2"
      >
        <v-skeleton-loader type="text" width="76" class="app-skel-transparent mx-auto mb-1" />
        <v-skeleton-loader type="text" width="56" class="app-skel-transparent mx-auto" />
      </div>
    </div>

    <!-- 4-Card KPI Strip Skeleton (Zero CLS: min-height 116px) -->
    <v-row v-else-if="variant === 'kpi-strip'" dense>
      <v-col v-for="i in count" :key="'kpi-skel-' + i" cols="12" sm="6" lg="3">
        <v-card class="rounded-xl border pa-4 app-skel-card" elevation="0" style="min-height: 118px;">
          <div class="d-flex align-start justify-space-between ga-2 mb-3">
            <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
              <v-skeleton-loader type="avatar" class="app-skel-cell flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="72%" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="heading" width="88%" class="app-skel-cell" />
              </div>
            </div>
            <v-skeleton-loader type="chip" width="54" height="22" class="app-skel-cell flex-shrink-0" />
          </div>
          <v-skeleton-loader type="text" width="100%" class="app-skel-cell mb-2" />
          <div class="d-flex align-center justify-space-between ga-2">
            <v-skeleton-loader type="chip" width="84" height="20" class="app-skel-cell" />
            <v-skeleton-loader type="text" width="90" class="app-skel-cell" />
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Chamber / Partner Accordion List Skeleton -->
    <div v-else-if="variant === 'chamber-list' || variant === 'partner-list'" class="d-flex flex-column ga-3">
      <v-card
        v-for="i in count"
        :key="'list-skel-' + i"
        class="rounded-2xl border pa-3 pa-md-4 app-skel-card"
        elevation="0"
        style="min-height: 76px;"
      >
        <div class="d-flex align-center justify-space-between flex-wrap ga-3">
          <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
            <v-skeleton-loader type="avatar" class="app-skel-cell flex-shrink-0" />
            <div class="flex-grow-1" style="max-width: 280px;">
              <v-skeleton-loader type="text" width="75%" class="app-skel-cell mb-1" />
              <v-skeleton-loader type="text" width="52%" class="app-skel-cell" />
            </div>
          </div>
          <div class="d-flex align-center ga-2 flex-wrap">
            <v-skeleton-loader type="chip" width="78" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="94" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="108" height="24" class="app-skel-cell" />
          </div>
        </div>
      </v-card>
    </div>

    <!-- Inline Table Rows Skeleton (Must be placed directly inside <tbody>) -->
    <template v-else-if="variant === 'lot-rows'">
      <tr v-for="r in count" :key="'lot-row-skel-' + r" class="app-skeleton-table-row">
        <td>
          <v-skeleton-loader type="chip" width="92" height="22" class="app-skel-cell" />
        </td>
        <td>
          <v-skeleton-loader type="text" width="110" class="app-skel-cell" />
        </td>
        <td>
          <v-skeleton-loader type="text" width="150" class="app-skel-cell" />
        </td>
        <td class="text-right">
          <v-skeleton-loader type="text" width="48" class="app-skel-cell ml-auto" />
        </td>
        <td class="text-right">
          <v-skeleton-loader type="text" width="72" class="app-skel-cell ml-auto" />
        </td>
        <td v-if="columns >= 8" class="text-right">
          <v-skeleton-loader type="chip" width="84" height="22" class="app-skel-cell ml-auto" />
        </td>
        <td v-if="columns >= 9" class="text-right">
          <v-skeleton-loader type="text" width="68" class="app-skel-cell ml-auto" />
        </td>
        <td class="text-right">
          <v-skeleton-loader type="text" width="80" class="app-skel-cell ml-auto" />
        </td>
        <td class="text-center">
          <div class="d-flex align-center justify-center ga-1">
            <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="avatar" width="24" height="24" class="app-skel-cell" />
          </div>
        </td>
      </tr>
    </template>

    <!-- Generic Data Table Rows Skeleton (Inside <tbody>, aligns to headers if passed) -->
    <template v-else-if="variant === 'table'">
      <tr v-for="r in count" :key="'tbl-row-skel-' + r" class="app-skeleton-table-row">
        <template v-if="headers && headers.length">
          <td v-for="h in headers" :key="'tbl-cell-skel-' + r + '-' + h.key">
            <v-skeleton-loader
              :type="resolveHeaderSkeletonType(h.key)"
              :width="resolveHeaderSkeletonWidth(h.key)"
              :class="[
                'app-skel-cell',
                h.align === 'right' ? 'ml-auto' : (h.align === 'center' ? 'mx-auto' : '')
              ]"
            />
          </td>
        </template>
        <template v-else>
          <td v-for="c in columns" :key="'tbl-col-skel-' + r + '-' + c">
            <v-skeleton-loader
              :type="c === 1 ? 'avatar' : (c === 2 || c === columns ? 'chip' : 'text')"
              class="app-skel-cell"
            />
          </td>
        </template>
      </tr>
    </template>

    <!-- Chart Frame Skeleton -->
    <v-card v-else-if="variant === 'chart'" class="rounded-xl border pa-4 app-skel-card" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
        <v-skeleton-loader type="heading" width="38%" class="app-skel-cell" />
        <v-skeleton-loader type="button" width="110" height="32" class="app-skel-cell" />
      </div>
      <v-skeleton-loader type="image" :height="height" class="rounded-xl app-skel-transparent" />
    </v-card>

    <!-- 2D Floorplan Skeleton -->
    <v-card v-else-if="variant === 'floorplan'" class="rounded-2xl border pa-4 app-skel-card" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-3">
        <v-skeleton-loader type="heading" width="240" class="app-skel-cell" />
        <div class="d-flex align-center ga-2">
          <v-skeleton-loader v-for="p in 3" :key="'fp-pill-' + p" type="chip" width="96" height="24" class="app-skel-cell" />
        </div>
      </div>
      <v-skeleton-loader type="image" :height="height" class="rounded-xl app-skel-transparent" />
    </v-card>

    <!-- Timeline / Pedigree Skeleton -->
    <div v-else-if="variant === 'timeline'" class="d-flex flex-column">
      <div
        v-for="i in count"
        :key="'tl-skel-' + i"
        class="d-flex align-start ga-3 py-3 border-b"
      >
        <v-skeleton-loader type="avatar" width="36" height="36" class="app-skel-cell flex-shrink-0" />
        <div class="flex-grow-1 min-w-0">
          <v-skeleton-loader type="text" width="38%" class="app-skel-cell mb-1.5" />
          <v-skeleton-loader type="text" width="68%" class="app-skel-cell" />
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
defineOptions({ name: 'WarehouseWorkspaceSkeleton' });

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
  if (key === 'expand' || key === 'actions') return 'avatar';
  if (
    key.includes('status') ||
    key.includes('lot') ||
    key.includes('number') ||
    key.includes('chamber') ||
    key.includes('boxes') ||
    key.includes('direction') ||
    key.includes('source')
  ) {
    return 'chip';
  }
  return 'text';
}

function resolveHeaderSkeletonWidth(key = '') {
  if (key === 'expand') return 26;
  if (key === 'actions') return 88;
  if (key.includes('lot') || key.includes('number')) return 96;
  if (key.includes('status') || key.includes('direction')) return 78;
  if (key.includes('boxes')) return 58;
  return undefined;
}
</script>

<style scoped>
.wh-hero-kpi-skel {
  background: rgba(255, 255, 255, 0.14);
  border: 1px solid rgba(255, 255, 255, 0.22);
  min-width: 112px;
  min-height: 48px;
}
</style>
