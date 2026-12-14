<template>
  <div
    class="home-skel-root"
    role="status"
    aria-busy="true"
    :aria-label="$t('home_loading_workspace')"
  >
    <!-- 1. Hero Command Banner Skeleton -->
    <v-card class="home-skel-hero rounded-xl border pa-5 pa-sm-6 mb-5 app-skel-card" elevation="0">
      <div class="home-skel-hero-row">
        <div class="home-skel-hero-left">
          <v-skeleton-loader
            type="avatar"
            width="64"
            height="64"
            class="app-skel-cell flex-shrink-0 home-skel-avatar-lg"
          />
          <div class="flex-grow-1 min-w-0">
            <div class="d-flex align-center flex-wrap ga-2 mb-3">
              <v-skeleton-loader type="chip" width="96" height="24" class="app-skel-cell" />
              <v-skeleton-loader type="chip" width="124" height="24" class="app-skel-cell" />
              <v-skeleton-loader type="chip" width="136" height="24" class="app-skel-cell" />
              <v-skeleton-loader type="chip" width="88" height="24" class="app-skel-cell" />
            </div>
            <v-skeleton-loader type="heading" width="260" class="app-skel-cell mb-2" />
            <v-skeleton-loader type="text" width="360" max-width="100%" class="app-skel-cell" />
          </div>
        </div>

        <div class="home-skel-hero-actions">
          <v-skeleton-loader type="button" width="132" height="38" class="app-skel-cell" />
          <v-skeleton-loader type="button" width="136" height="38" class="app-skel-cell" />
          <v-skeleton-loader type="button" width="128" height="38" class="app-skel-cell" />
          <v-skeleton-loader type="button" width="96" height="38" class="app-skel-cell" />
        </div>
      </div>
    </v-card>

    <!-- 2. Attention Strip Skeleton -->
    <v-card class="home-skel-surface rounded-xl border px-4 py-3 mb-5 app-skel-card" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-3">
        <div class="d-flex align-center flex-wrap ga-2">
          <v-skeleton-loader type="text" width="130" class="app-skel-cell mr-2" />
          <v-skeleton-loader type="chip" width="142" height="28" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="136" height="28" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="152" height="28" class="app-skel-cell" />
        </div>
        <v-skeleton-loader type="chip" width="148" height="28" class="app-skel-cell" />
      </div>
    </v-card>

    <!-- 3. KPI Summary Strip Skeleton -->
    <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-3">
      <div class="d-flex align-center ga-2">
        <v-skeleton-loader type="avatar" width="22" height="22" class="app-skel-cell" />
        <v-skeleton-loader type="heading" width="160" class="app-skel-cell" />
      </div>
      <div class="d-flex align-center ga-3">
        <v-skeleton-loader type="text" width="108" class="app-skel-cell" />
        <v-skeleton-loader type="button" width="154" height="34" class="app-skel-cell" />
      </div>
    </div>

    <div class="home-skel-kpi-grid mb-6">
      <v-card
        v-for="idx in 5"
        :key="'home-kpi-skel-' + idx"
        class="home-skel-surface home-skel-kpi-card rounded-xl border pa-4 app-skel-card"
        elevation="0"
      >
        <div class="d-flex align-center justify-space-between mb-3">
          <v-skeleton-loader type="avatar" width="40" height="40" class="app-skel-cell" />
          <v-skeleton-loader type="chip" width="64" height="22" class="app-skel-cell" />
        </div>
        <v-skeleton-loader type="text" width="65%" class="app-skel-cell mb-2" />
        <v-skeleton-loader type="heading" width="55%" class="app-skel-cell mb-3" />
        <div class="d-flex align-end justify-space-between ga-2 mt-auto">
          <div class="flex-grow-1 min-w-0">
            <v-skeleton-loader type="text" width="80%" class="app-skel-cell mb-1" />
            <v-skeleton-loader type="text" width="58%" class="app-skel-cell" />
          </div>
          <v-skeleton-loader type="button" width="72" height="28" class="app-skel-cell flex-shrink-0" />
        </div>
      </v-card>
    </div>

    <!-- 4. Dual-Column Core Workspace Skeleton (8/4 Split) -->
    <v-row>
      <v-col cols="12" lg="8">
        <v-card class="home-skel-surface rounded-xl border pa-5 app-skel-card h-100" elevation="0">
          <div class="d-flex align-center justify-space-between flex-wrap ga-3 mb-4">
            <v-skeleton-loader type="heading" width="180" class="app-skel-cell" />
            <v-skeleton-loader type="heading" width="260" height="40" class="app-skel-input" />
          </div>

          <div class="d-flex align-center flex-wrap ga-2 mb-5">
            <v-skeleton-loader type="chip" width="64" height="28" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="96" height="28" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="136" height="28" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="112" height="28" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="132" height="28" class="app-skel-cell" />
          </div>

          <div class="home-skel-modules-grid">
            <div
              v-for="m in 8"
              :key="'home-mod-skel-' + m"
              class="home-skel-module-item rounded-xl border pa-3 d-flex align-center ga-3"
            >
              <v-skeleton-loader type="avatar" width="44" height="44" class="app-skel-cell flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="62%" class="app-skel-cell mb-2" />
                <v-skeleton-loader type="text" width="90%" class="app-skel-cell" />
              </div>
            </div>
          </div>
        </v-card>
      </v-col>

      <v-col cols="12" lg="4">
        <v-card class="home-skel-surface rounded-xl border pa-5 mb-5 app-skel-card" elevation="0">
          <div class="d-flex align-center justify-space-between mb-3">
            <v-skeleton-loader type="heading" width="165" class="app-skel-cell" />
            <v-skeleton-loader type="avatar" width="32" height="32" class="app-skel-cell" />
          </div>

          <div class="d-flex align-center flex-wrap ga-2 mb-4">
            <v-skeleton-loader type="chip" width="54" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="76" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="84" height="24" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="76" height="24" class="app-skel-cell" />
          </div>

          <div class="d-flex flex-column ga-2">
            <div
              v-for="a in 6"
              :key="'home-act-skel-' + a"
              class="home-skel-activity-row rounded-lg border pa-3 d-flex align-center ga-3"
            >
              <v-skeleton-loader type="avatar" width="34" height="34" class="app-skel-cell flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="72%" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="text" width="48%" class="app-skel-cell" />
              </div>
              <v-skeleton-loader type="text" width="48" class="app-skel-cell flex-shrink-0" />
            </div>
          </div>
        </v-card>

        <v-card class="home-skel-surface rounded-xl border pa-5 app-skel-card" elevation="0">
          <div class="d-flex align-center ga-3 mb-4">
            <v-skeleton-loader type="avatar" width="40" height="40" class="app-skel-cell flex-shrink-0" />
            <div class="flex-grow-1 min-w-0">
              <v-skeleton-loader type="text" width="60%" class="app-skel-cell mb-1" />
              <v-skeleton-loader type="text" width="82%" class="app-skel-cell" />
            </div>
          </div>
          <div class="d-flex flex-column ga-2">
            <v-skeleton-loader type="button" width="100%" height="36" class="app-skel-cell" />
            <v-skeleton-loader type="button" width="100%" height="36" class="app-skel-cell" />
            <v-skeleton-loader type="button" width="100%" height="36" class="app-skel-cell" />
          </div>
        </v-card>
      </v-col>
    </v-row>
  </div>
</template>

<script>
export default {
  name: 'HomeSkeleton',
};
</script>

<style scoped>
.home-skel-root {
  max-width: 1480px;
  margin: 0 auto;
  width: 100%;
  overflow-x: hidden;
}

.v-theme--light .home-skel-hero,
.v-theme--light .home-skel-surface {
  background: #ffffff;
  border-color: rgba(15, 23, 42, 0.08) !important;
}

.v-theme--dark .home-skel-hero,
.v-theme--dark .home-skel-surface {
  background: #131b2e;
  border-color: rgba(255, 255, 255, 0.08) !important;
}

.home-skel-hero {
  min-height: 168px;
}

.home-skel-hero-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  flex-wrap: wrap;
}

.home-skel-hero-left {
  display: flex;
  align-items: center;
  gap: 18px;
  flex: 1 1 320px;
  min-width: 0;
}

.home-skel-hero-actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.home-skel-avatar-lg :deep(.v-skeleton-loader__avatar) {
  width: 64px !important;
  height: 64px !important;
  border-radius: 16px !important;
}

.home-skel-kpi-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 16px;
}

.home-skel-kpi-card {
  min-height: 158px;
  display: flex;
  flex-direction: column;
}

.home-skel-modules-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.home-skel-module-item {
  min-height: 76px;
}

.home-skel-activity-row {
  min-height: 58px;
}

.v-theme--light .home-skel-module-item,
.v-theme--light .home-skel-activity-row {
  background: #f8fafc;
  border-color: rgba(15, 23, 42, 0.06) !important;
}

.v-theme--dark .home-skel-module-item,
.v-theme--dark .home-skel-activity-row {
  background: rgba(11, 15, 25, 0.55);
  border-color: rgba(255, 255, 255, 0.06) !important;
}

@media (max-width: 1279px) {
  .home-skel-kpi-grid {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (max-width: 959px) {
  .home-skel-kpi-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .home-skel-kpi-grid,
  .home-skel-modules-grid {
    grid-template-columns: 1fr;
  }
}
</style>
