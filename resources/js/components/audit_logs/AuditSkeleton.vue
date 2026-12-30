<template>
  <v-card
    class="audit-skel-root rounded-xl border"
    elevation="0"
    role="status"
    aria-busy="true"
    :aria-label="$t('audit_loading')"
  >
    <!-- Desktop / Tablet 7-Column Table Skeleton (mirrors audit_logs/index.vue) -->
    <div class="d-none d-md-block">
      <v-table density="comfortable" class="audit-skel-table">
        <thead>
          <tr>
            <th class="text-left">#</th>
            <th class="text-left">{{ $t('audit_col_timestamp') }}</th>
            <th class="text-left">{{ $t('audit_col_actor') }}</th>
            <th class="text-left">{{ $t('audit_col_status_action') }}</th>
            <th class="text-left">{{ $t('audit_col_target') }}</th>
            <th class="text-left">{{ $t('audit_col_summary') }}</th>
            <th class="text-right">{{ $t('actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="r in rowCount"
            :key="'audit-row-skel-' + r"
            class="app-skeleton-table-row"
          >
            <td>
              <v-skeleton-loader type="text" width="36" height="12" class="app-skel-cell" />
            </td>
            <td>
              <v-skeleton-loader type="text" width="122" height="12" class="app-skel-cell" />
            </td>
            <td>
              <v-skeleton-loader type="text" :width="r % 2 === 0 ? 104 : 124" height="13" class="app-skel-cell" />
            </td>
            <td>
              <v-skeleton-loader type="chip" width="82" height="20" class="app-skel-cell rounded-pill" />
            </td>
            <td>
              <v-skeleton-loader type="text" :width="r % 3 === 0 ? 112 : 138" height="13" class="app-skel-cell" />
            </td>
            <td>
              <v-skeleton-loader type="text" :width="r % 2 === 0 ? 168 : 210" height="12" class="app-skel-cell" />
            </td>
            <td class="text-right">
              <v-skeleton-loader type="button" width="88" height="24" class="app-skel-cell rounded-pill ml-auto" />
            </td>
          </tr>
        </tbody>
      </v-table>
    </div>

    <!-- Mobile Card List Skeleton (< md, mirrors audit_logs/index.vue) -->
    <div class="d-md-none pa-3 d-flex flex-column ga-3">
      <v-card
        v-for="m in 4"
        :key="'audit-mobile-skel-' + m"
        variant="outlined"
        class="rounded-xl pa-3 audit-skel-mobile-card"
        elevation="0"
      >
        <div class="d-flex align-center justify-space-between ga-2 mb-2">
          <div class="d-flex align-center ga-2">
            <v-skeleton-loader type="text" width="36" height="12" class="app-skel-cell" />
            <v-skeleton-loader type="chip" width="78" height="20" class="app-skel-cell rounded-pill" />
          </div>
          <v-skeleton-loader type="text" width="104" height="12" class="app-skel-cell" />
        </div>

        <v-skeleton-loader type="text" width="68%" height="14" class="app-skel-cell mb-2" />

        <div class="d-flex align-center ga-1 mb-2">
          <v-skeleton-loader type="avatar" width="14" height="14" class="app-skel-cell rounded-circle flex-shrink-0" />
          <v-skeleton-loader type="text" width="118" height="12" class="app-skel-cell" />
        </div>

        <div class="d-flex align-center justify-space-between ga-2 pt-2 border-t">
          <v-skeleton-loader type="text" width="54%" height="12" class="app-skel-cell" />
          <v-skeleton-loader type="button" width="92" height="24" class="app-skel-cell rounded-pill flex-shrink-0" />
        </div>
      </v-card>
    </div>

    <!-- Server Pagination Footer Skeleton -->
    <v-divider />
    <div class="pa-4 d-flex align-center justify-space-between flex-wrap ga-3">
      <v-skeleton-loader type="text" width="176" height="13" class="app-skel-cell" />
      <div class="d-flex align-center ga-1">
        <v-skeleton-loader
          v-for="p in 5"
          :key="'audit-page-skel-' + p"
          type="avatar"
          width="28"
          height="28"
          class="app-skel-cell rounded-circle"
        />
      </div>
    </div>
  </v-card>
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
.v-theme--light .audit-skel-root {
  background: #ffffff;
  border-color: rgba(15, 23, 42, 0.08) !important;
}

.v-theme--dark .audit-skel-root {
  background: #131b2e;
  border-color: rgba(255, 255, 255, 0.08) !important;
}

.audit-skel-table {
  background: transparent !important;
}

.audit-skel-mobile-card {
  border-color: rgba(var(--v-theme-on-surface), 0.1) !important;
}
</style>
