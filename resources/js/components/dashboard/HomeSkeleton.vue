<template>
  <div
    class="home-skel-root"
    role="status"
    aria-busy="true"
    :aria-label="$t('home_loading_workspace')"
  >
    <!-- 1. Hero Command Banner Skeleton (mirrors .home-hero-banner exact 20px radius & 24/28px padding) -->
    <section class="home-skel-hero mb-5">
      <div class="home-skel-hero-row">
        <div class="home-skel-hero-left">
          <v-skeleton-loader
            type="avatar"
            width="64"
            height="64"
            class="app-skel-cell app-skel-square flex-shrink-0 home-skel-avatar-lg"
            style="border-radius: 16px;"
          />
          <div class="flex-grow-1 min-w-0">
            <!-- Telemetry Pills + Refresh Button -->
            <div class="home-skel-telemetry-row">
              <v-skeleton-loader type="chip" width="94" height="22" class="app-skel-cell rounded-pill" />
              <v-skeleton-loader type="chip" width="118" height="22" class="app-skel-cell rounded-pill" />
              <v-skeleton-loader type="chip" width="144" height="22" class="app-skel-cell rounded-pill" />
              <v-skeleton-loader type="chip" width="102" height="22" class="app-skel-cell rounded-pill" />
              <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg flex-shrink-0" />
            </div>

            <!-- Greeting Title + Role Chip -->
            <div class="home-skel-greeting-row">
              <v-skeleton-loader type="heading" width="260" height="28" max-width="100%" class="app-skel-cell rounded-lg" />
              <v-skeleton-loader type="chip" width="96" height="24" class="app-skel-cell rounded-pill" />
            </div>

            <!-- Hero Subtitle -->
            <v-skeleton-loader type="text" width="360" height="14" max-width="100%" class="app-skel-cell" />
          </div>
        </div>

        <!-- 4 Full-Width-Accurate CTA Buttons (38px height, 8px radius) -->
        <div class="home-skel-hero-actions">
          <v-skeleton-loader type="button" width="132" height="38" class="app-skel-cell rounded-lg home-skel-cta-btn" />
          <v-skeleton-loader type="button" width="136" height="38" class="app-skel-cell rounded-lg home-skel-cta-btn" />
          <v-skeleton-loader type="button" width="128" height="38" class="app-skel-cell rounded-lg home-skel-cta-btn" />
          <v-skeleton-loader type="button" width="104" height="38" class="app-skel-cell rounded-lg home-skel-cta-btn" />
        </div>
      </div>
    </section>

    <!-- 2. Attention Strip Skeleton (mirrors .home-attention-strip) -->
    <v-card class="home-skel-surface rounded-xl border px-4 py-3 mb-5" elevation="0">
      <div class="home-skel-attention-row">
        <div class="home-skel-attention-left">
          <div class="d-flex align-center ga-2 flex-shrink-0">
            <v-skeleton-loader type="avatar" width="18" height="18" class="app-skel-cell rounded flex-shrink-0" />
            <v-skeleton-loader type="text" width="112" height="14" class="app-skel-cell" />
          </div>
          <div class="d-flex align-center flex-wrap ga-2">
            <v-skeleton-loader type="chip" width="142" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="136" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="152" height="26" class="app-skel-cell rounded-lg" />
          </div>
        </div>
        <v-skeleton-loader type="chip" width="148" height="26" class="app-skel-cell rounded-lg flex-shrink-0" />
      </div>
    </v-card>

    <!-- 3. KPI Summary Strip Skeleton (zero collision between 19x19 icon, 18px heading & aligned right controls) -->
    <div class="home-skel-kpi-toolbar">
      <div class="d-flex align-center ga-2">
        <v-skeleton-loader type="avatar" width="19" height="19" class="app-skel-cell rounded flex-shrink-0" />
        <v-skeleton-loader type="heading" width="150" height="18" class="app-skel-cell rounded-lg" />
      </div>
      <div class="home-skel-kpi-controls">
        <v-skeleton-loader type="text" width="112" height="14" class="app-skel-cell" />
        <v-skeleton-loader
          type="button"
          width="154"
          height="34"
          class="app-skel-cell app-skel-radius-inherit"
          style="border-radius: 10px;"
        />
      </div>
    </div>

    <div class="home-skel-kpi-grid mb-6">
      <article
        v-for="idx in 5"
        :key="'home-kpi-skel-' + idx"
        class="home-skel-surface home-skel-kpi-card"
      >
        <div class="d-flex align-center justify-space-between ga-2">
          <v-skeleton-loader type="avatar" width="40" height="40" class="app-skel-cell app-skel-square flex-shrink-0" />
          <v-skeleton-loader type="chip" width="60" height="20" class="app-skel-cell rounded-pill flex-shrink-0" />
        </div>

        <div class="min-w-0">
          <v-skeleton-loader type="text" width="65%" height="11" class="app-skel-cell mb-2" />
          <v-skeleton-loader type="heading" width="58%" height="26" class="app-skel-cell rounded-lg" />
        </div>

        <div class="d-flex align-end justify-space-between ga-2">
          <div class="flex-grow-1 min-w-0">
            <v-skeleton-loader type="text" width="80%" height="11" class="app-skel-cell mb-1" />
            <v-skeleton-loader type="text" width="56%" height="10" class="app-skel-cell" />
          </div>
          <v-skeleton-loader
            type="button"
            width="82"
            height="28"
            class="app-skel-cell app-skel-radius-inherit flex-shrink-0"
            style="border-radius: 6px;"
          />
        </div>
      </article>
    </div>

    <!-- 4. Dual-Column Core Workspace Skeleton (8/4 Split) -->
    <v-row>
      <!-- Left (lg="8"): Categorized & Searchable Module Launchpad -->
      <v-col cols="12" lg="8">
        <v-card class="home-skel-surface rounded-xl border pa-4 pa-sm-5 h-100" elevation="0">
          <div class="home-skel-launchpad-header mb-4">
            <div class="d-flex align-center ga-2">
              <v-skeleton-loader type="avatar" width="20" height="20" class="app-skel-cell rounded flex-shrink-0" />
              <v-skeleton-loader type="heading" width="156" height="18" class="app-skel-cell rounded-lg" />
              <v-skeleton-loader type="chip" width="28" height="20" class="app-skel-cell rounded-pill flex-shrink-0" />
            </div>
            <div class="home-skel-search-box">
              <v-skeleton-loader type="heading" width="100%" height="40" class="app-skel-input" />
            </div>
          </div>

          <div class="d-flex align-center flex-wrap ga-2 mb-4">
            <v-skeleton-loader type="chip" width="64" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="96" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="136" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="112" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="132" height="26" class="app-skel-cell rounded-lg" />
          </div>

          <div class="home-skel-modules-grid">
            <div
              v-for="m in 8"
              :key="'home-mod-skel-' + m"
              class="home-skel-module-item"
            >
              <v-skeleton-loader type="avatar" width="44" height="44" class="app-skel-cell app-skel-square flex-shrink-0" />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="62%" height="13" class="app-skel-cell mb-2" />
                <v-skeleton-loader type="text" width="90%" height="11" class="app-skel-cell" />
              </div>
            </div>
          </div>
        </v-card>
      </v-col>

      <!-- Right (lg="4"): Live Operations Pulse + AI Quick-Ask -->
      <v-col cols="12" lg="4">
        <v-card class="home-skel-surface rounded-xl border pa-4 pa-sm-5 mb-5" elevation="0">
          <div class="d-flex align-center justify-space-between ga-2 mb-3">
            <div class="d-flex align-center ga-2">
              <v-skeleton-loader type="avatar" width="8" height="8" class="app-skel-cell rounded-circle flex-shrink-0" />
              <v-skeleton-loader type="heading" width="156" height="18" class="app-skel-cell rounded-lg" />
            </div>
            <v-skeleton-loader type="button" width="24" height="24" class="app-skel-cell rounded-lg flex-shrink-0" />
          </div>

          <div class="home-skel-feed-filters mb-3">
            <v-skeleton-loader type="chip" width="50" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="72" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="82" height="26" class="app-skel-cell rounded-lg" />
            <v-skeleton-loader type="chip" width="74" height="26" class="app-skel-cell rounded-lg" />
          </div>

          <div class="d-flex flex-column ga-2">
            <div
              v-for="a in 6"
              :key="'home-act-skel-' + a"
              class="home-skel-activity-row"
            >
              <v-skeleton-loader
                type="avatar"
                width="34"
                height="34"
                class="app-skel-cell app-skel-radius-inherit flex-shrink-0"
                style="border-radius: 10px;"
              />
              <div class="flex-grow-1 min-w-0">
                <div class="d-flex align-center justify-space-between ga-2 mb-1">
                  <v-skeleton-loader type="text" width="66%" height="12" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="38" height="10" class="app-skel-cell flex-shrink-0" />
                </div>
                <div class="d-flex align-center justify-space-between ga-2">
                  <v-skeleton-loader type="text" width="50%" height="11" class="app-skel-cell" />
                  <v-skeleton-loader type="text" width="52" height="11" class="app-skel-cell flex-shrink-0" />
                </div>
              </div>
            </div>
          </div>
        </v-card>

        <!-- Compact AI Quick-Prompt Card Skeleton -->
        <v-card class="home-skel-surface rounded-xl border pa-4 pa-sm-5" elevation="0">
          <div class="d-flex align-center justify-space-between ga-3 mb-3">
            <div class="d-flex align-center ga-3 min-w-0 flex-grow-1">
              <v-skeleton-loader
                type="avatar"
                width="38"
                height="38"
                class="app-skel-cell app-skel-radius-inherit flex-shrink-0"
                style="border-radius: 11px;"
              />
              <div class="flex-grow-1 min-w-0">
                <v-skeleton-loader type="text" width="68%" height="13" class="app-skel-cell mb-1" />
                <v-skeleton-loader type="text" width="86%" height="11" class="app-skel-cell" />
              </div>
            </div>
            <v-skeleton-loader type="button" width="74" height="24" class="app-skel-cell rounded-lg flex-shrink-0" />
          </div>

          <div class="d-flex flex-column ga-2">
            <v-skeleton-loader
              v-for="p in 3"
              :key="'home-ai-prompt-' + p"
              type="button"
              width="100%"
              height="38"
              class="app-skel-cell app-skel-radius-inherit"
              style="border-radius: 10px;"
            />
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

.home-skel-hero {
  border-radius: 20px;
  border: 1px solid;
  padding: 24px 28px;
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
  flex: 1 1 360px;
  min-width: 0;
}

.home-skel-telemetry-row {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  margin-bottom: 10px;
}

.home-skel-greeting-row {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
  margin-bottom: 6px;
}

.home-skel-hero-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.home-skel-attention-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
}

.home-skel-attention-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex-wrap: wrap;
  min-width: 0;
}

.home-skel-kpi-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  flex-wrap: wrap;
  margin-bottom: 12px;
}

.home-skel-kpi-controls {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}

.home-skel-kpi-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 16px;
}

.home-skel-kpi-card {
  border-radius: 18px;
  border: 1px solid;
  padding: 16px;
  min-height: 158px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  gap: 10px;
}

.home-skel-launchpad-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  flex-wrap: wrap;
}

.home-skel-search-box {
  width: 270px;
  max-width: 100%;
}

.home-skel-modules-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;
}

.home-skel-module-item {
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 14px 16px;
  min-height: 76px;
  border-radius: 14px;
  border: 1px solid;
  min-width: 0;
}

.home-skel-feed-filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}

.home-skel-activity-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border-radius: 12px;
  border: 1px solid;
  min-height: 56px;
  min-width: 0;
}

.v-theme--light .home-skel-module-item,
.v-theme--light .home-skel-activity-row {
  background: #f8fafc;
  border-color: rgba(15, 23, 42, 0.06) !important;
}

.v-theme--dark .home-skel-module-item,
.v-theme--dark .home-skel-activity-row {
  background: rgba(11, 15, 25, 0.58);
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

@media (max-width: 768px) {
  .home-skel-hero {
    padding: 18px 16px;
  }

  .home-skel-hero-left {
    flex: 1 1 100%;
    align-items: flex-start;
  }

  .home-skel-hero-actions {
    width: 100%;
  }

  .home-skel-search-box {
    width: 100%;
  }
}

@media (max-width: 600px) {
  .home-skel-kpi-grid,
  .home-skel-modules-grid {
    grid-template-columns: 1fr;
  }

  .home-skel-avatar-lg {
    width: 52px !important;
    height: 52px !important;
  }

  .home-skel-cta-btn {
    flex: 1 1 auto;
    min-width: 0;
  }
}

@media (max-width: 520px) {
  .home-skel-hero-left {
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
  }
}

@media (max-width: 460px) {
  .home-skel-cta-btn {
    flex: 1 1 100%;
    width: 100% !important;
  }
}
</style>
