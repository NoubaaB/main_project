<template>
  <div
    class="kpi-skel-root"
    role="status"
    aria-busy="true"
    :aria-label="$t('kpi_loading')"
  >
    <!-- 1. KPI Indicators Section Header + Cards Grid (mirrors kpi_dashboard/index.vue + KpiCardGrid.vue) -->
    <section class="mb-6">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
        <div class="d-flex align-center ga-2">
          <v-skeleton-loader type="avatar" width="20" height="20" class="app-skel-cell rounded flex-shrink-0" />
          <v-skeleton-loader type="heading" width="190" height="18" class="app-skel-cell rounded-lg" />
          <v-skeleton-loader type="chip" width="48" height="20" class="app-skel-cell rounded-pill flex-shrink-0" />
        </div>
      </div>

      <v-row>
        <v-col
          v-for="idx in cardCount"
          :key="'kpi-card-skel-' + idx"
          cols="12"
          sm="6"
          lg="4"
          xl="3"
        >
          <v-card class="kpi-skel-card rounded-xl border h-100 d-flex flex-column" elevation="0">
            <v-card-text class="pa-5 d-flex flex-column flex-grow-1">
              <!-- Card Header: 42x42 rounded-12px icon + title + 2 x-small chips + 24x24 help button -->
              <div class="d-flex align-start justify-space-between ga-2 mb-3">
                <div class="d-flex align-start ga-3 flex-grow-1 min-w-0">
                  <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell app-skel-square flex-shrink-0" />
                  <div class="flex-grow-1 min-w-0">
                    <v-skeleton-loader type="text" width="76%" height="14" class="app-skel-cell mb-1" />
                    <div class="d-flex align-center flex-wrap ga-1 mt-1">
                      <v-skeleton-loader type="chip" width="72" height="20" class="app-skel-cell rounded-pill" />
                      <v-skeleton-loader type="chip" width="68" height="20" class="app-skel-cell rounded-pill" />
                    </div>
                  </div>
                </div>
                <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg flex-shrink-0" />
              </div>

              <!-- Primary Metric Block: caption label + primary value -->
              <div class="mb-3">
                <v-skeleton-loader type="text" width="46%" height="11" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="heading" width="64%" height="28" class="app-skel-cell rounded-lg" />
              </div>

              <!-- 3 Secondary Breakdown Rows (mirrors .kpi-breakdown-row) -->
              <div class="d-flex flex-column ga-2 mb-4">
                <div
                  v-for="rowIdx in 3"
                  :key="'kpi-row-skel-' + idx + '-' + rowIdx"
                  class="kpi-skel-breakdown-row d-flex align-center justify-space-between ga-2"
                >
                  <v-skeleton-loader type="text" :width="rowIdx === 2 ? '52%' : '44%'" height="11" class="app-skel-cell" />
                  <v-skeleton-loader type="text" :width="rowIdx === 1 ? '34%' : '28%'" height="11" class="app-skel-cell" />
                </div>
              </div>

              <!-- Footer: verified chip + drill-down pill button + source icon button -->
              <div class="d-flex align-center justify-space-between ga-2 pt-3 border-t mt-auto">
                <v-skeleton-loader type="chip" width="82" height="20" class="app-skel-cell rounded-pill" />
                <div class="d-flex align-center ga-1">
                  <v-skeleton-loader type="button" width="92" height="24" class="app-skel-cell rounded-pill" />
                  <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg" />
                </div>
              </div>
            </v-card-text>
          </v-card>
        </v-col>
      </v-row>
    </section>

    <!-- 2. Analytics Charts Section Header + Charts Grid (mirrors KpiChartsPanel.vue, apexchart :height="310") -->
    <section>
      <div class="d-flex align-center justify-space-between flex-wrap ga-2 mb-4">
        <div class="d-flex align-center ga-2">
          <v-skeleton-loader type="avatar" width="20" height="20" class="app-skel-cell rounded flex-shrink-0" />
          <v-skeleton-loader type="heading" width="176" height="18" class="app-skel-cell rounded-lg" />
          <v-skeleton-loader type="chip" width="28" height="20" class="app-skel-cell rounded-pill flex-shrink-0" />
        </div>
      </div>

      <v-row>
        <v-col
          v-for="c in chartCount"
          :key="'kpi-chart-skel-' + c"
          cols="12"
          lg="6"
        >
          <v-card class="kpi-skel-chart rounded-xl border h-100 d-flex flex-column" elevation="0">
            <v-card-text class="pa-5 d-flex flex-column flex-grow-1">
              <div class="d-flex align-start justify-space-between ga-3 mb-3">
                <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
                  <v-skeleton-loader
                    type="avatar"
                    width="38"
                    height="38"
                    class="app-skel-cell app-skel-radius-inherit flex-shrink-0"
                    style="border-radius: 10px;"
                  />
                  <div class="flex-grow-1 min-w-0">
                    <v-skeleton-loader type="text" width="54%" height="14" class="app-skel-cell mb-1" />
                    <v-skeleton-loader type="text" width="34%" height="11" class="app-skel-cell" />
                  </div>
                </div>
                <v-skeleton-loader type="chip" width="96" height="24" class="app-skel-cell rounded-pill flex-shrink-0" />
              </div>

              <v-divider class="mb-3" />

              <!-- Exact 310px chart canvas skeleton matching apexchart :height="310" -->
              <div class="d-flex flex-column justify-space-between" style="height: 310px;">
                <div class="d-flex align-center ga-3 mb-2">
                  <v-skeleton-loader type="chip" width="76" height="18" class="app-skel-cell rounded-pill" />
                  <v-skeleton-loader type="chip" width="84" height="18" class="app-skel-cell rounded-pill" />
                </div>
                <v-skeleton-loader type="image" height="256" class="rounded-xl app-skel-transparent w-100" />
                <div class="d-flex justify-space-between ga-2 pt-2">
                  <v-skeleton-loader
                    v-for="t in 6"
                    :key="'kpi-tick-' + c + '-' + t"
                    type="text"
                    width="44"
                    height="11"
                    class="app-skel-cell"
                  />
                </div>
              </div>
            </v-card-text>
          </v-card>
        </v-col>
      </v-row>
    </section>
  </div>
</template>

<script>
export default {
  name: 'KpiSkeleton',
  props: {
    cardCount: {
      type: Number,
      default: 8,
    },
    chartCount: {
      type: Number,
      default: 2,
    },
  },
};
</script>

<style scoped>
.kpi-skel-card {
  min-height: 274px;
}

.kpi-skel-chart {
  min-height: 416px;
}

.kpi-skel-breakdown-row {
  padding: 5px 8px;
  border-radius: 8px;
  background: rgba(var(--v-theme-on-surface), 0.03);
}

.v-theme--light .kpi-skel-card,
.v-theme--light .kpi-skel-chart {
  background: #ffffff;
  border-color: rgba(15, 23, 42, 0.08) !important;
}

.v-theme--dark .kpi-skel-card,
.v-theme--dark .kpi-skel-chart {
  background: #131b2e;
  border-color: rgba(255, 255, 255, 0.08) !important;
}
</style>
