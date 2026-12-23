<template>
  <div
    class="audit-skel-root"
    role="status"
    aria-busy="true"
    :aria-label="$t('audit_loading')"
  >
    <!-- Source Tabs Skeleton -->
    <v-card class="rounded-xl border mb-4 pa-3 app-skel-card" elevation="0">
      <div class="d-flex align-center justify-space-between flex-wrap ga-2">
        <div class="d-flex align-center ga-2 flex-wrap">
          <v-skeleton-loader
            v-for="t in 4"
            :key="'audit-tab-skel-' + t"
            type="chip"
            width="136"
            height="32"
            class="app-skel-cell"
          />
        </div>
        <v-skeleton-loader type="chip" width="110" height="24" class="app-skel-cell" />
      </div>
    </v-card>

    <!-- Desktop Table Skeleton -->
    <v-card class="rounded-xl border pa-4 d-none d-md-block app-skel-card" elevation="0">
      <div class="d-flex align-center justify-space-between mb-3">
        <v-skeleton-loader type="text" width="210" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="90" height="24" class="app-skel-cell" />
      </div>
      <v-divider class="mb-3" />
      <v-skeleton-loader type="table-heading" class="app-skel-cell mb-2" />
      <v-skeleton-loader
        v-for="r in rowCount"
        :key="'audit-row-skel-' + r"
        type="table-row"
        class="app-skel-cell mb-1"
      />
      <v-divider class="my-3" />
      <div class="d-flex align-center justify-space-between">
        <v-skeleton-loader type="text" width="160" class="app-skel-cell" />
        <v-skeleton-loader type="chip" width="220" height="32" class="app-skel-cell" />
      </div>
    </v-card>

    <!-- Mobile Card List Skeleton -->
    <div class="d-md-none d-flex flex-column ga-3">
      <v-card
        v-for="m in 4"
        :key="'audit-mobile-skel-' + m"
        class="rounded-xl border pa-4 app-skel-card"
        elevation="0"
      >
        <div class="d-flex align-center justify-space-between ga-2 mb-3">
          <v-skeleton-loader type="chip" width="96" height="24" class="app-skel-cell" />
          <v-skeleton-loader type="text" width="110" class="app-skel-cell" />
        </div>
        <v-skeleton-loader type="text" width="75%" class="app-skel-cell mb-2" />
        <v-skeleton-loader type="text" width="55%" class="app-skel-cell mb-3" />
        <div class="d-flex justify-end">
          <v-skeleton-loader type="button" width="108" height="30" class="app-skel-cell" />
        </div>
      </v-card>
    </div>
  </div>
</template>

<script>
export default {
  name: 'AuditSkeleton',
  props: {
    rowCount: {
      type: Number,
      default: 8,
    },
  },
};
</script>

<style scoped>
.v-theme--light .app-skel-card {
  background: #ffffff;
  border-color: rgba(15, 23, 42, 0.08) !important;
}

.v-theme--dark .app-skel-card {
  background: #131b2e;
  border-color: rgba(255, 255, 255, 0.08) !important;
}
</style>
