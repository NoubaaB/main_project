<template>
  <div
    class="kpi-skel-root"
    role="status"
    aria-busy="true"
    :aria-label="$t('kpi_loading')"
  >
    <!-- KPI Cards Skeleton Grid -->
    <v-row class="mb-6">
      <v-col
        v-for="idx in cardCount"
        :key="'kpi-card-skel-' + idx"
        cols="12"
        sm="6"
        lg="4"
        xl="3"
      >
        <v-card class="kpi-skel-card rounded-xl border pa-5 h-100 app-skel-card" elevation="0">
          <div class="d-flex align-start justify-space-between ga-2 mb-4">
            <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
              <v-skeleton-loader type="avatar" width="42" height="42" class="app-skel-cell flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="72%" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="chip" width="90" height="20" class="app-skel-cell" />
              </div>
            </div>
            <v-skeleton-loader type="avatar" width="28" height="28" class="app-skel-cell flex-shrink-0" />
          </div>

          <v-skeleton-loader type="heading" width="60%" class="app-skel-cell mb-3" />

          <div class="d-flex flex-column ga-2 mb-4">
            <div class="d-flex justify-space-between ga-2">
              <v-skeleton-loader type="text" width="45%" class="app-skel-cell" />
              <v-skeleton-loader type="text" width="32%" class="app-skel-cell" />
            </div>
            <div class="d-flex justify-space-between ga-2">
              <v-skeleton-loader type="text" width="52%" class="app-skel-cell" />
              <v-skeleton-loader type="text" width="28%" class="app-skel-cell" />
            </div>
          </div>

          <div class="d-flex align-center justify-space-between ga-2 pt-3 border-t mt-auto">
            <v-skeleton-loader type="chip" width="84" height="22" class="app-skel-cell" />
            <v-skeleton-loader type="button" width="96" height="30" class="app-skel-cell" />
          </div>
        </v-card>
      </v-col>
    </v-row>

    <!-- Charts Skeleton Grid -->
    <v-row>
      <v-col
        v-for="c in chartCount"
        :key="'kpi-chart-skel-' + c"
        cols="12"
        lg="6"
      >
        <v-card class="kpi-skel-chart rounded-xl border pa-5 app-skel-card" elevation="0">
          <div class="d-flex align-center justify-space-between ga-3 mb-4">
            <div class="d-flex align-center ga-3 flex-grow-1 min-w-0">
              <v-skeleton-loader type="avatar" width="38" height="38" class="app-skel-cell flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="54%" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="text" width="36%" class="app-skel-cell" />
              </div>
            </div>
            <v-skeleton-loader type="chip" width="76" height="24" class="app-skel-cell flex-shrink-0" />
          </div>
          <v-divider class="my-3" />
          <v-skeleton-loader type="image" height="260" class="rounded-xl app-skel-transparent mb-3" />
          <div class="d-flex justify-space-between ga-2">
            <v-skeleton-loader
              v-for="t in 6"
              :key="'kpi-tick-' + c + '-' + t"
              type="text"
              width="44"
              class="app-skel-cell"
            />
          </div>
        </v-card>
      </v-col>
    </v-row>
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
  min-height: 248px;
  display: flex;
  flex-direction: column;
}

.kpi-skel-chart {
  min-height: 360px;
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
